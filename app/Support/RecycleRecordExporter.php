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
 *       false → 仅导出 7 个纯数据列（ID/日期/回收人员/重量/金额/备注/图片数量），
 *               不读取/不嵌入任何图片文件，行高紧凑，导出快；
 *       true  → 在数据列右侧连续展开 3 个图片列（现场图片1/2/3，即 H/I/J），
 *               每行最多嵌入前 3 张「原图」（等比盒适配，不读 thumbs/ 缩略图），
 *               有图行固定行高、图片列固定列宽，文件名加「含图」标识；
 *   - 永不导出「图片链接」文本列，避免表格过宽；
 *   - 表头加粗、数据列列宽自适应；末尾追加「合计」行：条数 / 重量合计 / 金额合计；
 *   - 金额为空时该单元格留空（不写 0）。
 *
 * 尺寸口径（单一主口径，避免列宽字符/行高 pt/图片 px 混用漂移）：
 *   - 图片列列宽：IMAGE_COL_WIDTH（字符），由列宽驱动；
 *   - 有图行行高：IMAGE_ROW_HEIGHT（pt），由行高驱动；
 *   - 图片像素：IMAGE_MAX_W × IMAGE_MAX_H（px）盒子，由 setWidthAndHeight 等比适配，
 *     换算只在这一处收敛，不在循环中重复写列宽/行高。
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

    /** 含图片时在数据列右侧连续展开的图片列表头（对应列 H/I/J） */
    public const IMAGE_HEADERS = [
        '现场图片1',
        '现场图片2',
        '现场图片3',
    ];

    /** 金额/重量列的数值显示格式（保留 2 位小数） */
    private const NUMERIC_FORMAT = '0.00';

    /** 重量列（从 1 开始） */
    private const WEIGHT_COL = 4;

    /** 金额列（从 1 开始） */
    private const AMOUNT_COL = 5;

    /** 图片数量列（从 1 开始） */
    private const IMAGE_COUNT_COL = 7;

    /** 第一个图片列（从 1 开始）。三列依次为 8/9/10，对应列字母 H/I/J */
    private const IMAGE_COL_START = 8;

    /** 图片列数量（横向铺开的列数 = 每行最大嵌入张数） */
    private const IMAGE_COL_COUNT = 3;

    /** 每行最多嵌入的图片张数（取前 N 张横向放入 现场图片1..N） */
    private const MAX_EMBED_IMAGES = 3;

    /** 每个图片列的统一列宽（字符宽） */
    private const IMAGE_COL_WIDTH = 20;

    /** 有图行的统一行高（pt）——仅适配单张图片高度，不按图片数量成倍拉高 */
    private const IMAGE_ROW_HEIGHT = 95;

    /** 图片等比盒适配的最大像素尺寸（已含列宽/行高换算后的留白） */
    private const IMAGE_MAX_W = 130;

    private const IMAGE_MAX_H = 115;

    /** 图片在单元格内的留白（px），避免压线或覆盖相邻单元格边框 */
    private const IMAGE_OFFSET_X = 4;

    private const IMAGE_OFFSET_Y = 4;

    /** 含图导出的内存/超时兜底（批量嵌入原图可能占用较高内存） */
    private const MEMORY_LIMIT = '512M';

    private const TIME_LIMIT = 180;

    /** 本次生成过程中产生的临时文件（仅外链下载产生），save 后统一清理 */
    private array $tempFiles = [];

    /**
     * 按开关返回实际导出的表头列。
     *
     * @return array<int, string>
     */
    public static function headers(bool $includeImages = false): array
    {
        return $includeImages ? array_merge(self::HEADERS, self::IMAGE_HEADERS) : self::HEADERS;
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

        // 批量嵌入原图可能占用较高内存，按需放宽内存与超时
        if ($includeImages) {
            @ini_set('memory_limit', self::MEMORY_LIMIT);
            @set_time_limit(self::TIME_LIMIT);
        }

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

        // 4) 列宽（数据列自适应，图片列固定宽度）——只在末尾收敛写一次，避免循环覆盖
        $this->styleColumns($sheet, $lastCol, $row, $includeImages);

        // 5) 输出二进制（Drawing 在 save 时读取文件，故临时文件清理放 finally）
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
        // 图片数量：该条记录的实际总张数（不截断，与实际嵌入张数解耦）
        $imageUrls = $record->full_image_urls;

        // 列序：ID | 日期 | 回收人员 | 重量(kg) | 金额(元) | 备注 | 图片数量 | [现场图片1 现场图片2 现场图片3]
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
     * 把一条记录的图片以「原图」形式横向锚定到右侧连续的 现场图片1/2/3 列。
     * 每行最多嵌入 MAX_EMBED_IMAGES 张（取前 N 张），依次放入 H/I/J 列；
     * 解析失败 / 文件缺失的图片静默跳过，不阻断导出。
     */
    private function embedImages(Worksheet $sheet, int $row, array $relativePaths): int
    {
        // 每行最多前 MAX_EMBED_IMAGES 张，横向依次放入 现场图片1/2/3 列
        $paths = array_slice($relativePaths, 0, self::MAX_EMBED_IMAGES);
        $embedded = 0;

        foreach ($paths as $i => $relative) {
            $file = $this->resolveImageFile($relative);
            if ($file === null) {
                continue;
            }

            // H / I / J（IMAGE_COL_START + 0/1/2）
            $colLetter = Coordinate::stringFromColumnIndex(self::IMAGE_COL_START + $i);

            $drawing = new Drawing();
            // setPath 会读取原图尺寸（setSizesAndType），后续等比缩放才有正确基准
            $drawing->setPath($file);
            $drawing->setCoordinates($colLetter . $row);
            // 等比缩放：把原图按比例适配进 IMAGE_MAX_W × IMAGE_MAX_H 盒子，不拉伸不变形
            $drawing->setResizeProportional(true);
            $drawing->setWidthAndHeight(self::IMAGE_MAX_W, self::IMAGE_MAX_H);
            // 单元格内留白，避免压线或覆盖相邻单元格
            $drawing->setOffsetX(self::IMAGE_OFFSET_X);
            $drawing->setOffsetY(self::IMAGE_OFFSET_Y);
            $drawing->setWorksheet($sheet);

            $embedded++;
        }

        if ($embedded > 0) {
            // 行高仅适配单张图片高度（不按图片数量成倍拉高）；无图行保持默认紧凑行高
            $sheet->getRowDimension($row)->setRowHeight(self::IMAGE_ROW_HEIGHT);
        }

        return $embedded;
    }

    /**
     * 把一条图片路径解析为可直接嵌入的「原图」本地文件绝对路径。
     *  - 本地相对路径 → 返回 public 磁盘上的原图绝对路径（不读 thumbs/ 缩略图）；
     *  - http(s) 外链 → 下载到临时文件并校验；
     *  - 文件不存在 / 无法读取 / 非图片 → 返回 null（调用方静默跳过）。
     *
     * 注意：本地原图路径不加入 tempFiles，避免误删原始文件；仅外链产生的临时文件会被清理。
     */
    private function resolveImageFile(string $path): ?string
    {
        $path = ltrim($path, '/');

        if (str_starts_with($path, 'http')) {
            $blob = $this->downloadRemote($path);
            if ($blob === null) {
                return null;
            }
            $tmp = tempnam(sys_get_temp_dir(), 'rre_img_');
            if ($tmp === false || file_put_contents($tmp, $blob) === false) {
                @unlink($tmp);

                return null;
            }
            if (! $this->isReadableImage($tmp)) {
                @unlink($tmp);

                return null;
            }
            $this->tempFiles[] = $tmp;

            return $tmp;
        }

        $disk = Storage::disk('public');
        if (! $disk->exists($path)) {
            return null;
        }
        $absolute = $disk->path($path);
        if (! $this->isReadableImage($absolute)) {
            return null;
        }

        // 原图路径（如 .../storage/app/public/recycle-records/xxx.jpg），不含 /thumbs/
        return $absolute;
    }

    /** 校验文件存在、可读且为合法图片（getimagesize 能取到宽高） */
    private function isReadableImage(string $file): bool
    {
        if (! is_file($file) || ! is_readable($file)) {
            return false;
        }
        $info = @getimagesize($file);

        return $info !== false && ! empty($info[0]) && ! empty($info[1]);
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
        $imageColEnd = $includeImages ? self::IMAGE_COL_START + self::IMAGE_COL_COUNT - 1 : -1;

        // 单次遍历收敛：数据列自适应，图片列（浮动图片，autosize 测不到内容）固定宽度
        for ($col = 1; $col <= $lastCol; $col++) {
            $letter = Coordinate::stringFromColumnIndex($col);
            if ($includeImages && $col >= self::IMAGE_COL_START && $col <= $imageColEnd) {
                $sheet->getColumnDimension($letter)->setWidth(self::IMAGE_COL_WIDTH);
            } else {
                $sheet->getColumnDimension($letter)->setAutoSize(true);
            }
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
     * @return array{drawings: array<int, array{coordinates:string,width:int,height:int,path:string}>, row_heights: array<int, float>}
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
                    'path'        => $d->getPath(),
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
