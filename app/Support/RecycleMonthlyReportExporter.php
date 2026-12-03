<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 内部回收记录「月度统计报表」Excel 导出器。
 *
 * ⚠️ 业务隔离：仅基于 recycle_records 的聚合数据（RecycleMonthlyStats），
 *   与居民回收、回收箱巡检模块无关。
 *
 * 同步生成 .xlsx 并直接 streamDownload，不依赖队列；内容与当前页面筛选
 * （year + userId）完全一致。
 */
class RecycleMonthlyReportExporter
{
    private const HEADERS = [
        '月份',
        '回收笔数',
        '累计回收量(kg)',
        '累计支出(元)',
        '平均单价(元/kg)',
    ];

    private const NUMERIC_FORMAT = '0.00';

    /** 标题所在行、表头所在行、首条数据行（1-based） */
    private const TITLE_ROW = 1;

    private const HEADER_ROW = 2;

    private const FIRST_DATA_ROW = 3;

    /** 列字母：A 月份，B 笔数，C 回收量，D 支出，E 平均单价 */
    private const COL_COUNT = 'B';

    private const COL_WEIGHT = 'C';

    private const COL_AMOUNT = 'D';

    private const COL_AVG = 'E';

    /**
     * 同步下载：导出内容与传入筛选（year + userId）一致。
     */
    public function download(int $year, ?int $userId = null, ?string $filename = null): StreamedResponse
    {
        $data = RecycleMonthlyStats::aggregate($year, $userId);
        $label = RecycleMonthlyStats::userLabel($userId);
        $filename ??= sprintf(
            '回收月度统计报表_%d年_%s_%s.xlsx',
            $year,
            $label,
            now()->format('Ymd_His')
        );

        return response()->streamDownload(
            static function () use ($data, $label, $year): void {
                echo (new self())->buildBinaryFromData($data, $year, $label);
            },
            $filename,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']
        );
    }

    /**
     * 生成 .xlsx 二进制（供测试解析）。
     */
    public function buildBinary(int $year, ?int $userId = null): string
    {
        $data = RecycleMonthlyStats::aggregate($year, $userId);
        $label = RecycleMonthlyStats::userLabel($userId);

        return $this->buildBinaryFromData($data, $year, $label);
    }

    /**
     * @param array{year:int, months:array, totals:array} $data
     */
    private function buildBinaryFromData(array $data, int $year, string $label): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('月度统计');

        $lastCol = count(self::HEADERS); // 5
        $lastColLetter = Coordinate::stringFromColumnIndex($lastCol);

        // 1) 标题行（合并居中）
        $title = sprintf('内部回收月度统计报表（%d年 - %s）', $year, $label);
        $sheet->mergeCells("A1:{$lastColLetter}1");
        $sheet->setCellValue('A1', $title);

        // 2) 表头行
        foreach (self::HEADERS as $i => $header) {
            $sheet->setCellValue([$i + 1, self::HEADER_ROW], $header);
        }

        // 3) 12 个月数据行
        $row = self::FIRST_DATA_ROW;
        foreach ($data['months'] as $m) {
            $sheet->setCellValue("A{$row}", $m['month']);
            $sheet->setCellValue(self::COL_COUNT . $row, $m['count']);
            $sheet->setCellValue(self::COL_WEIGHT . $row, $m['weight']);
            $sheet->setCellValue(self::COL_AMOUNT . $row, $m['amount']);
            // 平均单价为 null（回收量为 0）时显示「-」
            $sheet->setCellValue(
                self::COL_AVG . $row,
                $m['avg_price'] === null ? '-' : $m['avg_price']
            );
            $row++;
        }

        // 4) 年度合计行
        $totals = $data['totals'];
        $sheet->setCellValue("A{$row}", '年度合计');
        $sheet->setCellValue(self::COL_COUNT . $row, $totals['count']);
        $sheet->setCellValue(self::COL_WEIGHT . $row, $totals['weight']);
        $sheet->setCellValue(self::COL_AMOUNT . $row, $totals['amount']);
        $sheet->setCellValue(
            self::COL_AVG . $row,
            $totals['avg_price'] === null ? '-' : $totals['avg_price']
        );
        $totalRow = $row;

        $lastDataRow = $totalRow; // 12 数据 + 合计 = 15 行

        // 5) 样式
        $this->styleTitle($sheet, $lastColLetter);
        $this->styleHeader($sheet, $lastColLetter);
        $this->styleTotalRow($sheet, $totalRow, $lastColLetter);
        $this->applyBorders($sheet, $lastColLetter, $lastDataRow);
        $this->applyNumberAndAlignment($sheet, $lastDataRow);
        $this->autoSizeColumns($sheet, $lastCol);

        ob_start();
        try {
            (new Xlsx($spreadsheet))->save('php://output');
            $content = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        return $content;
    }

    private function styleTitle($sheet, string $lastColLetter): void
    {
        $style = $sheet->getStyle("A1:{$lastColLetter}1");
        $style->getFont()->setBold(true)->setSize(14);
        $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(28);
    }

    private function styleHeader($sheet, string $lastColLetter): void
    {
        $range = "A2:{$lastColLetter}2";
        $style = $sheet->getStyle($range);
        $style->getFont()->setBold(true);
        $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER);
        $style->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB('E5E7EB');
    }

    private function styleTotalRow($sheet, int $row, string $lastColLetter): void
    {
        $range = "A{$row}:{$lastColLetter}{$row}";
        $style = $sheet->getStyle($range);
        $style->getFont()->setBold(true);
        $style->getFill()->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB('FEF3C7');
        $style->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
    }

    private function applyBorders($sheet, string $lastColLetter, int $lastRow): void
    {
        $range = "A1:{$lastColLetter}{$lastRow}";
        $sheet->getStyle($range)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN);
    }

    private function applyNumberAndAlignment($sheet, int $lastRow): void
    {
        // 回收量/支出/平均单价：2 位小数
        $sheet->getStyle(sprintf('%s3:%s%d', self::COL_WEIGHT, self::COL_AVG, $lastRow))
            ->getNumberFormat()->setFormatCode(self::NUMERIC_FORMAT);

        // 数值列右对齐（B~E），月份列居中
        $sheet->getStyle("B3:E{$lastRow}")->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle("A3:A{$lastRow}")->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER);
    }

    private function autoSizeColumns($sheet, int $lastCol): void
    {
        for ($col = 1; $col <= $lastCol; $col++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($col))
                ->setAutoSize(true);
        }
    }

    /**
     * 测试辅助：解析二进制为数组数据。
     *
     * @return array<int, array<int, mixed>>
     */
    public static function parseToArray(string $binary): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'rmr_parse_');
        file_put_contents($tmp, $binary);
        try {
            $spreadsheet = IOFactory::load($tmp);
            $sheet = $spreadsheet->getActiveSheet();

            return array_map(
                static fn (array $r): array => array_values($r),
                $sheet->toArray(null, true, false, false)
            );
        } finally {
            @unlink($tmp);
        }
    }
}
