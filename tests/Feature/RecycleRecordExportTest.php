<?php

namespace Tests\Feature;

use App\Models\RecycleRecord;
use App\Models\User;
use App\Support\RecycleRecordExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * 后台「内部回收记录」Excel 导出测试。
 *
 * 导出列（0-based 索引）：
 *   0 ID | 1 日期 | 2 回收人员 | 3 重量(kg) | 4 金额(元) | 5 备注 | 6 图片数量 | 7 现场图片 | 8 图片链接
 *
 * 覆盖：
 *   1. 未筛选导出全部记录 + 末尾合计行（条数/重量/金额）
 *   2. 带筛选条件时仅导出命中记录
 *   3. 金额为空时金额单元格留空；表头不含已移除的「录入时间」「参考单价」
 *   4. 图片数量与图片链接列正确
 *   5. downloadQuery 返回 StreamedResponse，文件名符合规范，内容可解析
 *   6. 批量导出选中仅含勾选行 + 合计
 *   7. 「现场图片」列内嵌缩略图：成功嵌入 / 超过上限截断 / 文件缺失静默跳过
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

        // 表头行：列数为 9，且不含已移除的「录入时间」「参考单价」
        $this->assertSame(RecycleRecordExporter::HEADERS, $rows[0]);
        $this->assertCount(9, $rows[0]);
        $this->assertNotContains('录入时间', $rows[0]);
        $this->assertNotContains('参考单价(元/kg)', $rows[0]);
        // 1 表头 + 3 数据 + 1 合计 = 5 行
        $this->assertCount(5, $rows);

        // 合计行（最后一行）：索引 3=重量、4=金额
        $total = $rows[count($rows) - 1];
        $this->assertSame('合计', $total[0]);
        $this->assertSame('3 条', $total[1]);
        $this->assertEqualsWithDelta(6.5, (float) $total[3], 0.001); // 重量合计 2.5+1+3
        $this->assertEqualsWithDelta(16.0, (float) $total[4], 0.001); // 金额合计 10+0+6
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
        $names = array_column(array_slice($rows, 1, -1), 2); // 回收人员列（索引 2）
        $this->assertSame(['甲员工', '甲员工'], $names);
        $this->assertNotContains('乙员工', $names);

        // 合计仅汇总甲员工：重量 3、金额 6
        $total = $rows[count($rows) - 1];
        $this->assertSame('2 条', $total[1]);
        $this->assertEqualsWithDelta(3.0, (float) $total[3], 0.001);
        $this->assertEqualsWithDelta(6.0, (float) $total[4], 0.001);
    }

    /** 3. 金额为空时金额单元格留空（不写 0.00），且导出不抛异常 */
    public function test_amount_empty_cell_stays_blank_and_no_error(): void
    {
        $u = $this->makeUser('李四');
        $this->makeRecord($u, ['weight' => 2.0, 'amount' => null]);  // 金额空
        $this->makeRecord($u, ['weight' => 2.0, 'amount' => 0.00]);  // 金额为 0（应写 0.00，非空）
        $this->makeRecord($u, ['weight' => 0.0, 'amount' => 5.00]);  // 重量为 0

        $exporter = new RecycleRecordExporter();

        // 不抛异常即通过核心诉求
        $rows = RecycleRecordExporter::parseToArray(
            $exporter->buildBinary(RecycleRecord::query()->with('user')->orderBy('id')->cursor())
        );

        // 行 1：金额为空 → 金额列（索引 4）应留空
        $this->assertEmpty($rows[1][4], '金额为空时金额单元格应留空');
        // 行 2：金额为 0 → 应写为 0（数值），不是空
        $this->assertEqualsWithDelta(0.0, (float) $rows[2][4], 0.001);
    }

    /** 4. 图片数量与图片链接列（索引 6 / 7） */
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
        $this->assertSame(2, (int) $dataRow[6]); // 图片数量（索引 6）
        $this->assertStringContainsString('storage/recycle-records/a.jpg', $dataRow[8]); // 图片链接（索引 8）
        $this->assertStringContainsString('storage/recycle-records/b.png', $dataRow[8]);
    }

    /** 在 fake public 磁盘上生成一张真实 PNG（200x150，4:3），返回其相对路径 */
    private function putFakeImage(string $relative): string
    {
        $img = imagecreatetruecolor(200, 150);
        $color = imagecolorallocate($img, 255, 0, 0);
        imagefilledrectangle($img, 0, 0, 199, 149, $color);
        ob_start();
        imagepng($img);
        $blob = ob_get_clean();
        imagedestroy($img);
        Storage::disk('public')->put($relative, $blob);

        return $relative;
    }

    /** 7a. 「现场图片」列成功内嵌缩略图，且锚定到正确行 */
    public function test_embed_images_into_excel(): void
    {
        Storage::fake('public');
        $p1 = $this->putFakeImage('recycle-records/embed_a.png');
        $p2 = $this->putFakeImage('recycle-records/embed_b.png');

        $u = $this->makeUser('周八');
        $this->makeRecord($u, [
            'image_urls' => [$p1, $p2],
            'weight'     => 1.0,
            'amount'     => null,
        ]);

        $exporter = new RecycleRecordExporter();
        $binary = $exporter->buildBinary(RecycleRecord::query()->with('user')->cursor());
        $parsed = RecycleRecordExporter::parseDrawings($binary);

        // 2 张图都嵌进去了，且都锚定在第 2 行的「现场图片」列（H 列）；
        // 原图 200x150（4:3）等比缩为 80x60
        $this->assertCount(2, $parsed['drawings']);
        foreach ($parsed['drawings'] as $d) {
            $this->assertSame('H2', $d['coordinates']);
            $this->assertSame(80, $d['width']);
            $this->assertSame(60, $d['height']);
        }
        // 行高被撑开（> 默认 0）
        $this->assertArrayHasKey(2, $parsed['row_heights']);
        $this->assertGreaterThan(60.0, $parsed['row_heights'][2]);

        // 单元格数值仍正确：图片数量=2
        $rows = RecycleRecordExporter::parseToArray($binary);
        $this->assertSame(2, (int) $rows[1][6]);
    }

    /** 7b. 单条记录图片超过上限时，仅嵌入前 9 张，图片数量仍报总数 */
    public function test_embed_images_capped_at_max(): void
    {
        Storage::fake('public');
        $paths = [];
        for ($i = 0; $i < 10; $i++) {
            $paths[] = $this->putFakeImage("recycle-records/cap_{$i}.png");
        }

        $u = $this->makeUser('吴九');
        $this->makeRecord($u, ['image_urls' => $paths, 'weight' => 1.0]);

        $exporter = new RecycleRecordExporter();
        $binary = $exporter->buildBinary(RecycleRecord::query()->with('user')->cursor());
        $parsed = RecycleRecordExporter::parseDrawings($binary);

        $this->assertCount(9, $parsed['drawings'], '最多嵌入 9 张');
        $rows = RecycleRecordExporter::parseToArray($binary);
        $this->assertSame(10, (int) $rows[1][6], '图片数量列仍报全部 10 张');
    }

    /** 7c. 图片文件缺失时静默跳过，不抛异常，图片数量列不受影响 */
    public function test_embed_missing_image_skipped_gracefully(): void
    {
        Storage::fake('public');
        $u = $this->makeUser('郑十');
        $this->makeRecord($u, [
            'image_urls' => ['recycle-records/does_not_exist.png'],
            'weight'     => 1.0,
        ]);

        $exporter = new RecycleRecordExporter();
        // 不抛异常即通过
        $binary = $exporter->buildBinary(RecycleRecord::query()->with('user')->cursor());
        $parsed = RecycleRecordExporter::parseDrawings($binary);

        $this->assertCount(0, $parsed['drawings'], '文件不存在不应嵌入图片');
        $rows = RecycleRecordExporter::parseToArray($binary);
        $this->assertSame(1, (int) $rows[1][6], '图片数量列仍计为 1');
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
        $this->assertEqualsWithDelta(3.0, (float) $total[3], 0.001);
        $this->assertEqualsWithDelta(6.0, (float) $total[4], 0.001);
    }
}
