<?php

namespace Tests\Feature;

use App\Models\RecycleRecord;
use App\Models\User;
use App\Support\RecycleMonthlyReportExporter;
use App\Support\RecycleMonthlyStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * 后台「回收统计报表」页面与 Excel 导出测试。
 *
 * ⚠️ 业务隔离：仅触及 recycle_records 表聚合，与居民回收 / 回收箱巡检无关。
 *
 * 覆盖：
 *   1. 报表页面可正常访问（含筛选栏、12 个月明细、年度合计）；
 *   2. 按月聚合口径准确：笔数、回收量、支出（含 amount 为 null）、平均单价、年度合计；
 *   3. 无记录月份补 0；回收量为 0 时平均单价为 null（显示「-」），不除零报错；
 *   4. 按人员 / 按年份筛选生效；
 *   5. 年份选项合并数据库已有年份与当前年份（倒序）；
 *   6. 导出 Excel 文件流：表头、12 个月行、年度合计行齐全，文件名规范。
 */
class RecycleMonthlyReportTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'role' => User::ROLE_RECYCLER,
        ]);
    }

    private function makeRecord(User $user, string $createdAt, float $weight, ?float $amount): RecycleRecord
    {
        return RecycleRecord::create([
            'user_id'    => $user->id,
            'created_at' => $createdAt,
            'weight'     => $weight,
            'amount'     => $amount,
            'image_urls' => [],
        ]);
    }

    /** 构造 2026 年的测试数据：A 在 1/3/12 月，B 在 6 月；另含 2025 年一条 */
    private function seedData(): array
    {
        $a = $this->makeUser('员工甲');
        $b = $this->makeUser('员工乙');
        $c = $this->makeUser('员工丙');

        // 2026-01：2 笔，回收量 30，支出 5（一笔 amount 为 null）
        $this->makeRecord($a, '2026-01-05 10:00:00', 10.0, 5.0);
        $this->makeRecord($a, '2026-01-20 14:00:00', 20.0, null);
        // 2026-03：1 笔，回收量 0 → 平均单价应为 null（防除零）
        $this->makeRecord($a, '2026-03-10 09:00:00', 0.0, 0.0);
        // 2026-06：员工乙 1 笔
        $this->makeRecord($b, '2026-06-15 11:00:00', 100.0, 50.0);
        // 2026-12：员工甲 1 笔，回收量 5，支出 10 → 单价 2.00
        $this->makeRecord($a, '2026-12-01 16:00:00', 5.0, 10.0);
        // 2025 年：员工丙 1 笔（验证年份筛选与年份选项）
        $this->makeRecord($c, '2025-11-01 10:00:00', 8.0, 4.0);

        return [$a, $b, $c];
    }

    /** 1. 报表页面可正常访问 */
    public function test_report_page_is_accessible(): void
    {
        [$a] = $this->seedData();
        $viewer = $this->makeUser('查看员');

        $resp = $this->actingAs($viewer)->get('/admin/recycle-monthly-report');

        $resp->assertStatus(200);
        $resp->assertSee('回收统计报表');
        $resp->assertSee('年度合计');
        // 默认当前年份 2026，应展示 12 个月明细
        $resp->assertSee('2026-01');
        $resp->assertSee('2026-12');
    }

    /** 2. 按月聚合口径准确（全部人员） */
    public function test_monthly_aggregation_is_accurate_for_all_users(): void
    {
        $this->seedData();

        $data = RecycleMonthlyStats::aggregate(2026);
        $months = $data['months'];

        // 1 月：2 笔 / 30kg / 5 元（null 按 0）/ 单价 0.17
        $jan = $months[0];
        $this->assertSame('2026-01', $jan['month']);
        $this->assertSame(2, $jan['count']);
        $this->assertEqualsWithDelta(30.0, $jan['weight'], 0.001);
        $this->assertEqualsWithDelta(5.0, $jan['amount'], 0.001);
        $this->assertEqualsWithDelta(0.17, $jan['avg_price'], 0.001);

        // 3 月：1 笔 / 0kg / 0 元 → 平均单价 null
        $mar = $months[2];
        $this->assertSame(1, $mar['count']);
        $this->assertEqualsWithDelta(0.0, $mar['weight'], 0.001);
        $this->assertNull($mar['avg_price']);

        // 6 月：员工乙 1 笔 / 100kg / 50 元 / 单价 0.50
        $jun = $months[5];
        $this->assertSame(1, $jun['count']);
        $this->assertEqualsWithDelta(100.0, $jun['weight'], 0.001);
        $this->assertEqualsWithDelta(50.0, $jun['amount'], 0.001);
        $this->assertEqualsWithDelta(0.50, $jun['avg_price'], 0.001);

        // 12 月：1 笔 / 5kg / 10 元 / 单价 2.00
        $dec = $months[11];
        $this->assertSame('2026-12', $dec['month']);
        $this->assertSame(1, $dec['count']);
        $this->assertEqualsWithDelta(5.0, $dec['weight'], 0.001);
        $this->assertEqualsWithDelta(10.0, $dec['amount'], 0.001);
        $this->assertEqualsWithDelta(2.0, $dec['avg_price'], 0.001);

        // 年度合计：5 笔 / 135kg / 65 元 / 单价 0.48（65/135≈0.4815）
        $totals = $data['totals'];
        $this->assertSame(5, $totals['count']);
        $this->assertEqualsWithDelta(135.0, $totals['weight'], 0.001);
        $this->assertEqualsWithDelta(65.0, $totals['amount'], 0.001);
        $this->assertEqualsWithDelta(0.48, $totals['avg_price'], 0.001);
    }

    /** 3. 无记录月份补 0；全年无数据时合计与单价均为 0/null */
    public function test_empty_months_are_zero_filled(): void
    {
        $this->seedData();

        $months = RecycleMonthlyStats::aggregate(2026)['months'];

        $this->assertCount(12, $months);
        // 2 月无记录
        $feb = $months[1];
        $this->assertSame('2026-02', $feb['month']);
        $this->assertSame(0, $feb['count']);
        $this->assertEqualsWithDelta(0.0, $feb['weight'], 0.001);
        $this->assertNull($feb['avg_price']);

        // 全年无数据的年份
        $empty = RecycleMonthlyStats::aggregate(2030);
        $this->assertSame(0, $empty['totals']['count']);
        $this->assertEqualsWithDelta(0.0, $empty['totals']['weight'], 0.001);
        $this->assertNull($empty['totals']['avg_price']);
    }

    /** 4. 按人员筛选：仅统计该人员记录 */
    public function test_filter_by_user_only_counts_that_user(): void
    {
        [$a] = $this->seedData();

        $data = RecycleMonthlyStats::aggregate(2026, $a->id);
        $months = $data['months'];

        // 员工甲：1 月 2 笔、3 月 1 笔、12 月 1 笔，不含员工乙的 6 月
        $this->assertSame(2, $months[0]['count']);  // 1 月
        $this->assertSame(0, $months[5]['count']);  // 6 月（员工乙，应被排除）
        $this->assertSame(1, $months[11]['count']); // 12 月

        // 合计：4 笔 / 35kg / 15 元 / 单价 0.43（15/35≈0.4286）
        $this->assertSame(4, $data['totals']['count']);
        $this->assertEqualsWithDelta(35.0, $data['totals']['weight'], 0.001);
        $this->assertEqualsWithDelta(15.0, $data['totals']['amount'], 0.001);
        $this->assertEqualsWithDelta(0.43, $data['totals']['avg_price'], 0.001);
    }

    /** 5. 按年份筛选：不含其它年份数据 */
    public function test_filter_by_year_excludes_other_years(): void
    {
        $this->seedData();

        $data2025 = RecycleMonthlyStats::aggregate(2025);
        // 2025 年仅员工丙 11 月 1 笔
        $this->assertSame(1, $data2025['totals']['count']);
        $this->assertEqualsWithDelta(8.0, $data2025['totals']['weight'], 0.001);
        $this->assertEqualsWithDelta(4.0, $data2025['months'][10]['amount'], 0.001);

        // 2026 年合计不受 2025 数据影响
        $data2026 = RecycleMonthlyStats::aggregate(2026);
        $this->assertSame(5, $data2026['totals']['count']);
    }

    /** 6. 年份选项：合并数据库已有年份与当前年份，倒序 */
    public function test_available_years_merged_and_desc(): void
    {
        $this->seedData();

        $years = RecycleMonthlyStats::availableYears();
        $currentYear = (int) now()->format('Y');

        $this->assertContains(2025, $years);
        $this->assertContains(2026, $years);
        $this->assertContains($currentYear, $years);
        // 倒序
        $sorted = $years;
        rsort($sorted);
        $this->assertSame($sorted, $years);
    }

    /** 7. 人员选项：只列出在 recycle_records 中有记录的员工 */
    public function test_user_options_only_lists_users_with_records(): void
    {
        [$a, $b, $c] = $this->seedData();
        $viewer = $this->makeUser('无记录查看员');

        $options = RecycleMonthlyStats::userOptions();

        $this->assertArrayHasKey($a->id, $options);
        $this->assertArrayHasKey($b->id, $options);
        $this->assertArrayHasKey($c->id, $options);
        $this->assertArrayNotHasKey($viewer->id, $options);
    }

    /** 8. 导出 Excel：返回 xlsx 流，内容含标题、表头、12 个月与年度合计行 */
    public function test_export_returns_xlsx_with_twelve_months_and_total(): void
    {
        $this->seedData();

        $exporter = new RecycleMonthlyReportExporter();

        // download() 返回 StreamedResponse，文件名规范
        $resp = $exporter->download(2026);
        $this->assertInstanceOf(StreamedResponse::class, $resp);
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            $resp->headers->get('content-type') ?? ''
        );
        $disposition = $resp->headers->get('content-disposition') ?? '';
        // 解码 RFC 5987 filename*
        $name = preg_match("/filename\*=utf-8''([^;]+)/i", $disposition, $m)
            ? rawurldecode($m[1])
            : $disposition;
        $this->assertStringContainsString('回收月度统计报表', $name);
        $this->assertStringContainsString('2026', $name);
        $this->assertStringContainsString('全部人员', $name);
        $this->assertStringEndsWith('.xlsx', $name);

        // 解析内容
        ob_start();
        $resp->sendContent();
        $binary = ob_get_clean();
        $rows = RecycleMonthlyReportExporter::parseToArray($binary);

        // 共 15 行：1 标题 + 1 表头 + 12 个月 + 1 年度合计
        $this->assertCount(15, $rows);

        // 第 1 行：标题（合并单元格，首列有值）
        $this->assertStringContainsString('2026', $rows[0][0]);
        $this->assertStringContainsString('全部人员', $rows[0][0]);

        // 第 2 行：表头
        $this->assertSame('月份', $rows[1][0]);
        $this->assertSame('回收笔数', $rows[1][1]);
        $this->assertSame('累计回收量(kg)', $rows[1][2]);
        $this->assertSame('累计支出(元)', $rows[1][3]);
        $this->assertSame('平均单价(元/kg)', $rows[1][4]);

        // 12 个月数据行：首月 2026-01，末月 2026-12
        $this->assertSame('2026-01', $rows[2][0]);
        $this->assertSame('2026-12', $rows[13][0]);

        // 1 月数据：2 笔 / 30 / 5 / 0.17
        $this->assertSame(2, $rows[2][1]);
        $this->assertEqualsWithDelta(30.0, (float) $rows[2][2], 0.001);
        $this->assertEqualsWithDelta(5.0, (float) $rows[2][3], 0.001);
        $this->assertEqualsWithDelta(0.17, (float) $rows[2][4], 0.001);

        // 3 月（rows[4]）回收量为 0 → 平均单价显示「-」
        $this->assertSame('-', $rows[4][4]);

        // 末行：年度合计
        $this->assertSame('年度合计', $rows[14][0]);
        $this->assertSame(5, $rows[14][1]);
        $this->assertEqualsWithDelta(135.0, (float) $rows[14][2], 0.001);
        $this->assertEqualsWithDelta(65.0, (float) $rows[14][3], 0.001);
        $this->assertEqualsWithDelta(0.48, (float) $rows[14][4], 0.001);
    }

    /** 9. 导出联动人员筛选：文件名与内容均反映人员筛选 */
    public function test_export_respects_user_filter(): void
    {
        [$a] = $this->seedData();

        $exporter = new RecycleMonthlyReportExporter();
        $rows = RecycleMonthlyReportExporter::parseToArray($exporter->buildBinary(2026, $a->id));

        // 员工甲合计 4 笔 / 35kg / 15 元（不含员工乙的 6 月数据）
        $this->assertSame('年度合计', $rows[14][0]);
        $this->assertSame(4, $rows[14][1]);
        $this->assertEqualsWithDelta(35.0, (float) $rows[14][2], 0.001);
        $this->assertEqualsWithDelta(15.0, (float) $rows[14][3], 0.001);
    }
}
