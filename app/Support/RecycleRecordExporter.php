<?php

namespace App\Support;

use App\Models\RecycleRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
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
 *   - 表头加粗、列宽自适应、图片链接列自动换行；
 *   - 末尾追加「合计」行：条数 / 重量合计 / 金额合计；
 *   - 参考单价仅在 amount>0 且 weight>0 时计算，无除零风险；金额为空时留空。
 */
class RecycleRecordExporter
{
    /** 导出列顺序（与需求一一对应） */
    public const HEADERS = [
        'ID',
        '日期',
        '录入时间',
        '回收人员',
        '重量(kg)',
        '金额(元)',
        '参考单价(元/kg)',
        '备注',
        '图片数量',
        '图片链接',
    ];

    /** 金额/重量/单价列的数值显示格式（保留 2 位小数） */
    private const NUMERIC_FORMAT = '0.00';

    /** 图片链接所在列（从 1 开始），用于自动换行 */
    private const IMAGE_LINK_COL = 10;

    public static function filename(): string
    {
        return '内部回收记录_' . now()->format('Ymd_His') . '.xlsx';
    }

    /**
     * 导出当前筛选/搜索/排序命中的全部记录（用于列表头部「导出 Excel」按钮）。
     */
    public function downloadQuery(Builder $query, ?string $filename = null): StreamedResponse
    {
        // 预加载关联，避免循环里访问 $record->user 产生 N+1
        $query->with('user');

        return $this->streamResponse(
            $this->buildBinary($query->cursor()),
            $filename
        );
    }

    /**
     * 导出勾选的指定记录（用于表格批量操作「导出选中」）。
     */
    public function downloadRecords(Collection $records, ?string $filename = null): StreamedResponse
    {
        $records->load('user');

        return $this->streamResponse(
            $this->buildBinary($records),
            $filename
        );
    }

    /**
     * 生成 .xlsx 二进制内容（供测试直接解析校验）。
     */
    public function buildBinary(iterable $records): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('回收记录');

        $lastCol = count(self::HEADERS);
        $lastColLetter = Coordinate::stringFromColumnIndex($lastCol);

        // 1) 表头
        foreach (self::HEADERS as $i => $header) {
            $sheet->setCellValue([$i + 1, 1], $header);
        }
        $this->styleHeader($sheet, $lastColLetter);

        // 2) 数据行
        $row = 2;
        $totalWeight = 0.0;
        $totalAmount = 0.0;
        $count = 0;
        foreach ($records as $record) {
            $this->writeRow($sheet, $row, $record);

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
        $sheet->setCellValue([5, $row], round($totalWeight, 2));
        // 金额合计：无任何数据时留空，避免 0.00 误导
        $sheet->setCellValue([6, $row], $count > 0 ? round($totalAmount, 2) : '');
        $this->styleTotalRow($sheet, $row, $lastColLetter);

        // 4) 列宽自适应 + 图片链接列换行
        $this->styleColumns($sheet, $lastCol, $row);

        // 5) 输出二进制
        $writer = new Xlsx($spreadsheet);
        ob_start();
        $writer->save('php://output');
        $content = (string) ob_get_clean();

        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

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

    private function writeRow(Worksheet $sheet, int $row, RecycleRecord $record): void
    {
        $createdAt = $record->created_at instanceof Carbon ? $record->created_at : null;
        $date = $createdAt ? $createdAt->format('Y-m-d') : '';
        $datetime = $createdAt ? $createdAt->format('Y-m-d H:i:s') : '';

        $weight = $record->weight;
        $amount = $record->amount;

        // 参考单价：仅在金额与重量均大于 0 时计算，杜绝除零；否则留空
        $unitPrice = ($amount !== null && (float) $amount > 0 && (float) $weight > 0)
            ? round((float) $amount / (float) $weight, 2)
            : null;

        $imageUrls = $record->full_image_urls;

        $sheet->setCellValue([1, $row], $record->id);
        $sheet->setCellValue([2, $row], $date);
        $sheet->setCellValue([3, $row], $datetime);
        $sheet->setCellValue([4, $row], $record->user?->name ?? '-');

        // 数值列写为真正的数字（非字符串），并应用 2 位小数格式
        if ($weight === null || $weight === '') {
            $sheet->setCellValue([5, $row], '');
        } else {
            $sheet->setCellValue([5, $row], round((float) $weight, 2));
        }
        if ($amount === null || $amount === '') {
            $sheet->setCellValue([6, $row], '');
        } else {
            $sheet->setCellValue([6, $row], round((float) $amount, 2));
        }
        $sheet->setCellValue([7, $row], $unitPrice === null ? '' : $unitPrice);

        $sheet->setCellValue([8, $row], $record->remark ?? '');
        $sheet->setCellValue([9, $row], count($imageUrls));
        $sheet->setCellValue([10, $row], implode("\n", $imageUrls));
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

    private function styleColumns(Worksheet $sheet, int $lastCol, int $lastRow): void
    {
        // 列宽自适应
        for ($col = 1; $col <= $lastCol; $col++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($col))->setAutoSize(true);
        }

        // 数值列统一 2 位小数格式（含合计行）
        $sheet->getStyle("E2:G{$lastRow}")->getNumberFormat()->setFormatCode(self::NUMERIC_FORMAT);

        // 图片链接列自动换行（单元格内 \n 才会显示为多行）
        $imgColLetter = Coordinate::stringFromColumnIndex(self::IMAGE_LINK_COL);
        $sheet->getStyle("{$imgColLetter}2:{$imgColLetter}{$lastRow}")
            ->getAlignment()->setWrapText(true);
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
}
