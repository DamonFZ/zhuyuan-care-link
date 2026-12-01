<?php

namespace App\Support;

use App\Models\RecycleRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 【机构内部回收员工】回收记录 Excel 导出器。
 *
 * ⚠️ 业务隔离：仅导出 recycle_records 表数据，与居民回收（recycling_orders）、
 *   回收箱巡检（recycle_bin_inspections）完全无关。
 *
 * 特性：
 *   - 同步生成 .xlsx 并直接 streamDownload，不依赖队列，Nginx + PHP-FPM 点击即下载；
 *   - 基于传入的查询（已含筛选/搜索/排序）导出，不绕过表格筛选；
 *   - 预加载 with('user') 避免 N+1；
 *   - 「导出包含图片」开关（默认 false）：
 *       false → 仅导出纯数据列（ID/日期/回收人员/重量/金额/备注/图片数量），
 *               不读取/不嵌入任何图片文件，行高紧凑，导出快；
 *       true  → 额外追加「现场图片」列并嵌入缩略图（本地优先用方向校正后的缓存缩略图，
 *               外链下载后嵌入），文件名加「含图」标识；
 *   - 永不导出「图片链接」文本列，避免表格过宽；
 *   - 表头加粗、列宽自适应；末尾追加「合计」行：条数 / 重量合计 / 金额合计；
 *   - 金额为空时该单元格留空（不写 0）。
 */
class RecycleRecordExporter
{
    /** 纯数据列（不含图片时的完整列） */
    public const HEADERS = [
        'ID',
        '日期',
        '回收人员',
        '重量(kg)',
        '金额(元)',
        '备注',
        '图片数量',
    ];

    /** 含图片时在末尾追加的列名 */
    public const IMAGE_HEADER = '现场图片';

    /** 金额/重量列的数值显示格式（保留 2 位小数） */
    private const NUMERIC_FORMAT = '0.00';

    /** 重量列（从 1 开始） */
    private const WEIGHT_COL = 4;

    /** 金额列（从 1 开始） */
    private const AMOUNT_COL = 5;

    /** 图片数量列（从 1 开始） */
    private const IMAGE_COUNT_COL = 7;

    /** 内嵌缩略图列（从 1 开始，仅 $includeImages=true 时存在） */
    private const IMAGE_EMBED_COL = 8;

    /** 单条记录最多内嵌多少张图（控制行高与文件体积） */
    private const MAX_EMBED_IMAGES = 9;

    /** 内嵌缩略图边长（px，等比缩放） */
    private const THUMB_SIZE = 80;

    /** 本次生成过程中产生的临时文件，save 后统一清理 */
    private array $tempFiles = [];

    /**
     * 按开关返回实际导出的表头列。
     *
     * @return array<int, string>
     */
    public static function headers(bool $includeImages = false): array
    {
        return $includeImages ? array_merge(self::HEADERS, [self::IMAGE_HEADER]) : self::HEADERS;
    }

    public static function filename(bool $includeImages = false): string
    {
        return '内部回收记录_' . ($includeImages ? '含图_' : '') . now()->format('Ymd_His') . '.xlsx';
    }

    /**
     * 导出当前筛选/搜索/排序命中的全部记录（用于列表头部「导出 Excel」按钮）。
     */
    public function downloadQuery(Builder $query, bool $includeImages = false, ?string $filename = null): StreamedResponse
    {
        // 预加载关联，避免循环里访问 $record->user 产生 N+1
        $query->with('user');

        return $this->streamResponse(
            $this->buildBinary($query->cursor(), $includeImages),
            $filename ?? static::filename($includeImages)
        );
    }

    /**
     * 导出勾选的指定记录（用于表格批量操作「导出选中」）。
     */
    public function downloadRecords(Collection $records, bool $includeImages = false, ?string $filename = null): StreamedResponse
    {
        $records->load('user');

        return $this->streamResponse(
            $this->buildBinary($records, $includeImages),
            $filename ?? static::filename($includeImages)
        );
    }

    /**
     * 生成 .xlsx 二进制内容（供测试直接解析校验）。
     */
    public function buildBinary(iterable $records, bool $includeImages = false): string
    {
        $this->tempFiles = [];

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('回收记录');

        $headers = self::headers($includeImages);
        $lastCol = count($headers);
        $lastColLetter = Coordinate::stringFromColumnIndex($lastCol);

        // 1) 表头
        foreach ($headers as $i => $header) {
            $sheet->setCellValue([$i + 1, 1], $header);
        }
        $this->styleHeader($sheet, $lastColLetter);

        // 2) 数据行
        $row = 2;
        $totalWeight = 0.0;
        $totalAmount = 0.0;
        $count = 0;
        foreach ($records as $record) {
            $this->writeRow($sheet, $row, $record, $includeImages);

            $totalWeight += (float) ($record->weight ?? 0);
            if ($record->amount !== null) {
                $totalAmount += (float) $record->amount;
            }
            $count++;
            $row++;
        }

        // 3) 合计行（数据行末尾）
        $sheet->setCellValue([1, $row], '合计');
        $sheet->setCellValue([2, $row], $count . ' 条');
        $sheet->setCellValue([self::WEIGHT_COL, $row], round($totalWeight, 2));
        // 金额合计：无任何数据时留空，避免 0.00 误导
        $sheet->setCellValue([self::AMOUNT_COL, $row], $count > 0 ? round($totalAmount, 2) : '');
        $this->styleTotalRow($sheet, $row, $lastColLetter);

        // 4) 列宽自适应（含图时现场图片列单独固定宽度）
        $this->styleColumns($sheet, $lastCol, $row, $includeImages);

        // 5) 输出二进制（Drawing 在 save 时读取临时文件，故临时文件清理放 finally）
        ob_start();
        try {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
            $content = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            $spreadsheet->disconnectWorksheets();
            foreach ($this->tempFiles as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            $this->tempFiles = [];
        }

        return $content;
    }

    private function streamResponse(string $content, ?string $filename): StreamedResponse
    {
        return response()->streamDownload(
            static function () use ($content): void {
                echo $content;
            },
            $filename ?? static::filename(),
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]
        );
    }

    private function writeRow(Worksheet $sheet, int $row, RecycleRecord $record, bool $includeImages): void
    {
        $createdAt = $record->created_at instanceof Carbon ? $record->created_at : null;
        $date = $createdAt ? $createdAt->format('Y-m-d') : '';

        $weight = $record->weight;
        $amount = $record->amount;
        $imageUrls = $record->full_image_urls;

        // 列序：ID | 日期 | 回收人员 | 重量(kg) | 金额(元) | 备注 | 图片数量 | [现场图片]
        $sheet->setCellValue([1, $row], $record->id);
        $sheet->setCellValue([2, $row], $date);
        $sheet->setCellValue([3, $row], $record->user?->name ?? '-');

        // 数值列写为真正的数字（非字符串），并应用 2 位小数格式；为空时留空
        if ($weight === null || $weight === '') {
            $sheet->setCellValue([self::WEIGHT_COL, $row], '');
        } else {
            $sheet->setCellValue([self::WEIGHT_COL, $row], round((float) $weight, 2));
        }
        if ($amount === null || $amount === '') {
            $sheet->setCellValue([self::AMOUNT_COL, $row], '');
        } else {
            $sheet->setCellValue([self::AMOUNT_COL, $row], round((float) $amount, 2));
        }

        $sheet->setCellValue([6, $row], $record->remark ?? '');
        $sheet->setCellValue([self::IMAGE_COUNT_COL, $row], count($imageUrls));

        // 仅开关打开时才嵌入图片（不读取任何图片文件，保证默认导出快且行高紧凑）
        if ($includeImages) {
            $this->embedImages($sheet, $row, $record->display_image_paths);
        }
    }

    /**
     * 把一条记录的图片以内嵌缩略图形式锚定到「现场图片」列，竖排排列。
     * 最多嵌入 MAX_EMBED_IMAGES 张；解析失败的图片静默跳过，不阻断导出。
     */
    private function embedImages(Worksheet $sheet, int $row, array $relativePaths): int
    {
        $colLetter = Coordinate::stringFromColumnIndex(self::IMAGE_EMBED_COL);
        $embedded = 0;
        $offsetY = 2;
        $limit = min(count($relativePaths), self::MAX_EMBED_IMAGES);

        for ($i = 0; $i < $limit; $i++) {
            $file = $this->resolveThumbFile($relativePaths[$i]);
            if ($file === null) {
                continue;
            }
            $this->tempFiles[] = $file;

            // 按缩略图实际尺寸显示（makeThumb 已把最长边压到 ≤80 且保持比例），
            // 关闭比例缩放，避免 setWidth/setHeight 互相覆盖导致尺寸漂移
            $info = @getimagesize($file);
            $w = $info ? (int) $info[0] : self::THUMB_SIZE;
            $h = $info ? (int) $info[1] : self::THUMB_SIZE;

            $drawing = new Drawing();
            $drawing->setPath($file);
            $drawing->setCoordinates($colLetter . $row);
            $drawing->setResizeProportional(false);
            $drawing->setWidth($w);
            $drawing->setHeight($h);
            $drawing->setOffsetX(2);
            $drawing->setOffsetY($offsetY);
            $drawing->setWorksheet($sheet);

            $offsetY += $h + 4;
            $embedded++;
        }

        if ($embedded > 0) {
            // 行高按实际堆叠高度撑开（px → pt，1px ≈ 0.75pt），避免图片被相邻行遮挡
            $sheet->getRowDimension($row)->setRowHeight(($offsetY + 6) * 0.75);
        }

        return $embedded;
    }

    /**
     * 把一条图片路径解析为可嵌入的本地缩略图文件路径（80px JPEG 临时文件）。
     * 失败返回 null（调用方跳过该图）。
     */
    private function resolveThumbFile(string $path): ?string
    {
        $path = ltrim($path, '/');

        if (str_starts_with($path, 'http')) {
            // 外链：下载到临时文件再缩放（allow_url_fopen 需开启）
            $blob = $this->downloadRemote($path);
            if ($blob === null) {
                return null;
            }
            $src = tempnam(sys_get_temp_dir(), 'rre_src_');
            file_put_contents($src, $blob);
            try {
                return $this->makeThumb($src);
            } finally {
                @unlink($src);
            }
        }

        // 本地图：优先用方向已校正的缓存缩略图，不存在则现场生成并缓存，失败回退原图
        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            return null;
        }
        $thumbRel = RecycleThumbnail::exists($path)
            ? RecycleThumbnail::thumbRelativePath($path)
            : RecycleThumbnail::generate($path);
        $srcRel = $thumbRel ?? $path;

        return $this->makeThumb($disk->path($srcRel));
    }

    /** 下载远程图片二进制，失败返回 null */
    private function downloadRemote(string $url): ?string
    {
        $ctx = stream_context_create([
            'http'  => ['timeout' => 8, 'ignore_errors' => true],
            'https' => ['timeout' => 8, 'ignore_errors' => true],
        ]);
        $blob = @file_get_contents($url, false, $ctx);

        return ($blob === false || $blob === '') ? null : $blob;
    }

    /**
     * 用 GD 把源图等比缩放为 THUMB_SIZE 见方的 JPEG，写入临时文件并返回其路径。
     * 任何失败返回 null，不抛异常。
     */
    private function makeThumb(string $srcPath): ?string
    {
        if (! extension_loaded('gd') || ! is_file($srcPath)) {
            return null;
        }
        $info = @getimagesize($srcPath);
        if ($info === false || empty($info[0]) || empty($info[1])) {
            return null;
        }
        [$sw, $sh, $type] = $info;

        $source = match ($type) {
            IMAGETYPE_JPEG => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($srcPath) : null,
            IMAGETYPE_PNG  => function_exists('imagecreatefrompng') ? @imagecreatefrompng($srcPath) : null,
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($srcPath) : null,
            IMAGETYPE_GIF  => function_exists('imagecreatefromgif') ? @imagecreatefromgif($srcPath) : null,
            default        => null,
        };
        if (! $source) {
            return null;
        }

        // 等比缩放至 THUMB_SIZE 见方内（不放大原图）
        $ratio = min(self::THUMB_SIZE / $sw, self::THUMB_SIZE / $sh, 1);
        $dw = max(1, (int) round($sw * $ratio));
        $dh = max(1, (int) round($sh * $ratio));

        $thumb = imagecreatetruecolor($dw, $dh);
        $white = imagecolorallocate($thumb, 255, 255, 255);
        imagefilledrectangle($thumb, 0, 0, $dw, $dh, $white);
        imagecopyresampled($thumb, $source, 0, 0, 0, 0, $dw, $dh, $sw, $sh);

        $tmp = tempnam(sys_get_temp_dir(), 'rre_thumb_') . '.jpg';
        $ok = imagejpeg($thumb, $tmp, 75);

        imagedestroy($source);
        imagedestroy($thumb);

        return $ok ? $tmp : null;
    }

    private function styleHeader(Worksheet $sheet, string $lastColLetter): void
    {
        $range = "A1:{$lastColLetter}1";
        $style = $sheet->getStyle($range);
        $style->getFont()->setBold(true);
        $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $style->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $style->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB('E5E7EB');
    }

    private function styleTotalRow(Worksheet $sheet, int $row, string $lastColLetter): void
    {
        $range = "A{$row}:{$lastColLetter}{$row}";
        $style = $sheet->getStyle($range);
        $style->getFont()->setBold(true);
        $style->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB('FEF3C7');
    }

    private function styleColumns(Worksheet $sheet, int $lastCol, int $lastRow, bool $includeImages): void
    {
        // 列宽自适应；「现场图片」列是浮动图片，autosize 测不到内容，需单独固定宽度
        for ($col = 1; $col <= $lastCol; $col++) {
            if ($includeImages && $col === self::IMAGE_EMBED_COL) {
                continue;
            }
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($col))->setAutoSize(true);
        }
        if ($includeImages) {
            $embedColLetter = Coordinate::stringFromColumnIndex(self::IMAGE_EMBED_COL);
            $sheet->getColumnDimension($embedColLetter)->setWidth(12);
        }

        // 数值列统一 2 位小数格式（含合计行）
        $wCol = Coordinate::stringFromColumnIndex(self::WEIGHT_COL);
        $aCol = Coordinate::stringFromColumnIndex(self::AMOUNT_COL);
        $sheet->getStyle("{$wCol}2:{$aCol}{$lastRow}")->getNumberFormat()->setFormatCode(self::NUMERIC_FORMAT);
    }

    /**
     * 测试辅助：把二进制内容解析为数组数据（首行表头 + 数据行 + 合计行）。
     *
     * @return array<int, array<int, mixed>>
     */
    public static function parseToArray(string $binary): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rre_parse_');
        file_put_contents($tmp, $binary);
        try {
            $spreadsheet = IOFactory::load($tmp);
            $sheet = $spreadsheet->getActiveSheet();

            // formatData=false：取原始值（数字仍是数字，便于断言）；calculateFormulas=true 保留公式结果
            return array_map(
                static fn (array $row): array => array_values($row),
                $sheet->toArray(null, true, false, false)
            );
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * 测试辅助：解析二进制中的内嵌图片集合与各行行高，便于断言插图是否成功。
     *
     * @return array{drawings: array<int, array{coordinates:string,width:int,height:int}>, row_heights: array<int, float>}
     */
    public static function parseDrawings(string $binary): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rre_draw_');
        file_put_contents($tmp, $binary);
        try {
            $spreadsheet = IOFactory::load($tmp);
            $sheet = $spreadsheet->getActiveSheet();

            $drawings = [];
            foreach ($sheet->getDrawingCollection() as $d) {
                $drawings[] = [
                    'coordinates' => $d->getCoordinates(),
                    'width'       => $d->getWidth(),
                    'height'      => $d->getHeight(),
                ];
            }

            $rowHeights = [];
            foreach ($sheet->getRowDimensions() as $idx => $dim) {
                if ($dim->getRowHeight() > 0) {
                    $rowHeights[$idx] = (float) $dim->getRowHeight();
                }
            }

            return ['drawings' => $drawings, 'row_heights' => $rowHeights];
        } finally {
            @unlink($tmp);
        }
    }
}
