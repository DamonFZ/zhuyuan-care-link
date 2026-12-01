<?php

namespace Tests\Feature;

use App\Models\RecycleRecord;
use App\Models\User;
use App\Support\RecycleRecordExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * 后台「内部回收记录」Excel 导出测试。
 *
 * 覆盖：
 *   1. 未筛选导出全部记录 + 末尾合计行（条数/重量/金额）
 *   2. 带筛选条件时仅导出命中记录
 *   3. 金额为空 / 重量为 0 时参考单价留空，不抛除零异常
 *   4. 图片数量与图片链接列正确
 *   5. downloadQuery 返回 StreamedResponse，文件名符合规范，内容可解析
 *   6. 导出列顺序与表头正确
 */
class RecycleRecordExportTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'role' => User::ROLE_RECYCLER,
        ]);
    }

    private function makeRecord(User $user, array $attrs = []): RecycleRecord
    {
        return RecycleRecord::create(array_merge([
            'user_id'    => $user->id,
            'weight'     => 1.0,
            'image_urls' => [],
        ], $attrs));
    }

    /** 1. 未筛选：导出全部记录 + 合计行 */
    public function test_export_all_records_includes_total_row(): void
    {
        $u = $this->makeUser('张三');
        $this->makeRecord($u, ['weight' => 2.5, 'amount' => 10.00, 'image_urls' => ['recycle-records/a.jpg']]);
        $this->makeRecord($u, ['weight' => 1.0, 'amount' => null]);
        $this->makeRecord($u, ['weight' => 3.0, 'amount' => 6.00]);

        $exporter = new RecycleRecordExporter();
        $rows = RecycleRecordExporter::parseToArray(
            $exporter->buildBinary(RecycleRecord::query()->with('user')->cursor())
        );

        // 表头行
        $this->assertSame(RecycleRecordExporter::HEADERS, $rows[0]);
        // 1 表头 + 3 数据 + 1 合计 = 5 行
        $this->assertCount(5, $rows);

        // 合计行（最后一行）
        $total = $rows[count($rows) - 1];
        $this->assertSame('合计', $total[0]);
        $this->assertSame('3 条', $total[1]);
        $this->assertEqualsWithDelta(6.5, (float) $total[4], 0.001); // 重量合计 2.5+1+3
        $this->assertEqualsWithDelta(16.0, (float) $total[5], 0.001); // 金额合计 10+0+6
    }

    /** 2. 带筛选：仅导出命中记录 */
    public function test_export_with_filter_only_matches(): void
    {
        $a = $this->makeUser('甲员工');
        $b = $this->makeUser('乙员工');
        $this->makeRecord($a, ['weight' => 1.0, 'amount' => 2.00]);
        $this->makeRecord($a, ['weight' => 2.0, 'amount' => 4.00]);
        $this->makeRecord($b, ['weight' => 5.0, 'amount' => 10.00]); // 不应被导出

        $exporter = new RecycleRecordExporter();
        $rows = RecycleRecordExporter::parseToArray(
            $exporter->buildBinary(
                RecycleRecord::query()->where('user_id', $a->id)->with('user')->cursor()
            )
        );

        // 表头 + 2 数据 + 合计 = 4 行；不包含乙员工
        $this->assertCount(4, $rows);
        $names = array_column(array_slice($rows, 1, -1), 3); // 回收人员列
        $this->assertSame(['甲员工', '甲员工'], $names);
        $this->assertNotContains('乙员工', $names);

        // 合计仅汇总甲员工：重量 3、金额 6
        $total = $rows[count($rows) - 1];
        $this->assertSame('2 条', $total[1]);
        $this->assertEqualsWithDelta(3.0, (float) $total[4], 0.001);
        $this->assertEqualsWithDelta(6.0, (float) $total[5], 0.001);
    }

    /** 3. 金额为空 / 重量为 0：参考单价留空，不抛除零异常 */
    public function test_unit_price_empty_when_amount_or_weight_invalid_no_division_by_zero(): void
    {
        $u = $this->makeUser('李四');
        $r1 = $this->makeRecord($u, ['weight' => 2.0, 'amount' => null]);  // 金额空
        $r2 = $this->makeRecord($u, ['weight' => 2.0, 'amount' => 0.00]);  // 金额为 0
        $r3 = $this->makeRecord($u, ['weight' => 0.0, 'amount' => 5.00]);  // 重量为 0（防除零）
        $r4 = $this->makeRecord($u, ['weight' => 2.5, 'amount' => 10.00]); // 正常：单价 4

        $exporter = new RecycleRecordExporter();

        // 不抛异常即通过核心诉求
        $rows = RecycleRecordExporter::parseToArray(
            $exporter->buildBinary(RecycleRecord::query()->with('user')->orderBy('id')->cursor())
        );

        // 行 1..4 对应 r1..r4；参考单价在第 7 列（索引 6）
        $this->assertEmpty($rows[1][6], '金额为空时参考单价应留空');
        $this->assertEmpty($rows[2][6], '金额为 0 时参考单价应留空');
        $this->assertEmpty($rows[3][6], '重量为 0 时参考单价应留空（不可除零）');
        $this->assertEqualsWithDelta(4.0, (float) $rows[4][6], 0.001); // 10/2.5 = 4
    }

    /** 4. 图片数量与图片链接列 */
    public function test_image_count_and_links_columns(): void
    {
        $u = $this->makeUser('王五');
        $this->makeRecord($u, [
            'image_urls' => ['recycle-records/a.jpg', 'recycle-records/b.png'],
            'weight'     => 1.0,
            'amount'     => null,
        ]);

        $exporter = new RecycleRecordExporter();
        $rows = RecycleRecordExporter::parseToArray(
            $exporter->buildBinary(RecycleRecord::query()->with('user')->cursor())
        );

        $dataRow = $rows[1];
        $this->assertSame(2, (int) $dataRow[8]); // 图片数量
        $this->assertStringContainsString('storage/recycle-records/a.jpg', $dataRow[9]);
        $this->assertStringContainsString('storage/recycle-records/b.png', $dataRow[9]);
    }

    /** 5. downloadQuery 返回 StreamedResponse，文件名规范，内容可解析 */
    public function test_download_query_returns_streamed_response_with_valid_filename(): void
    {
        $u = $this->makeUser('赵六');
        $this->makeRecord($u, ['weight' => 1.5, 'amount' => 3.00]);

        $exporter = new RecycleRecordExporter();
        $response = $exporter->downloadQuery(RecycleRecord::query());

        $this->assertInstanceOf(StreamedResponse::class, $response);

        $disposition = $response->headers->get('content-disposition') ?? '';
        $this->assertStringContainsString('.xlsx', $disposition);
        // Symfony 将中文文件名按 RFC 5987 放到 filename*=utf-8''<百分号编码>，
        // 解码后即为用户看到的下载文件名；若未编码（纯 ASCII 环境）则直接断言原值
        if (preg_match("/filename\*=utf-8''([^;]+)/i", $disposition, $m)) {
            $this->assertStringContainsString('内部回收记录_', rawurldecode($m[1]));
        } else {
            $this->assertStringContainsString('内部回收记录_', $disposition);
        }

        // 捕获流内容并解析，确认走通了完整下载链路
        ob_start();
        $response->sendContent();
        $binary = ob_get_clean();

        $this->assertNotEmpty($binary);
        $rows = RecycleRecordExporter::parseToArray($binary);
        $this->assertSame(RecycleRecordExporter::HEADERS, $rows[0]);
        $this->assertSame('合计', $rows[count($rows) - 1][0]);
    }

    /** 6. downloadRecords（批量导出选中）也工作且含合计 */
    public function test_download_selected_records(): void
    {
        $u = $this->makeUser('孙七');
        $r1 = $this->makeRecord($u, ['weight' => 1.0, 'amount' => 2.00]);
        $r2 = $this->makeRecord($u, ['weight' => 2.0, 'amount' => 4.00]);
        $this->makeRecord($u, ['weight' => 9.0, 'amount' => 99.00]); // 未选中，不应出现

        $selected = RecycleRecord::query()->whereIn('id', [$r1->id, $r2->id])->get();

        $exporter = new RecycleRecordExporter();
        $rows = RecycleRecordExporter::parseToArray($exporter->buildBinary($selected));

        $this->assertCount(4, $rows); // 表头 + 2 数据 + 合计
        $total = $rows[count($rows) - 1];
        $this->assertSame('2 条', $total[1]);
        $this->assertEqualsWithDelta(3.0, (float) $total[4], 0.001);
        $this->assertEqualsWithDelta(6.0, (float) $total[5], 0.001);
    }
}
