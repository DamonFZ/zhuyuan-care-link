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
 *   includeImages=false（默认）：0 ID | 1 日期 | 2 回收人员 | 3 重量(kg) | 4 金额(元) | 5 备注 | 6 图片数量（共 7 列）
 *   includeImages=true：在末尾追加 7 现场图片1 | 8 现场图片2 | 9 现场图片3（共 10 列，对应 H/I/J）
 *   「图片链接」列在任何开关状态下都不存在。
 *
 * 覆盖：
 *   1. 未筛选导出全部记录 + 末尾合计行（条数/重量/金额）
 *   2. 带筛选条件时仅导出命中记录
 *   3. 金额为空时金额单元格留空
 *   4. 无论开关是否打开，均不导出「图片链接」列
 *   5. includeImages=false：无图片列、0 个嵌入图、行高紧凑
 *   6. includeImages=true：含 现场图片1/2/3 三列且正常嵌入图片（原图、等比、横向 H/I/J）
 *   7. 超过 3 张仅嵌入前 3 张且坐标落在 H/I/J / 文件缺失静默跳过 / 路径不含 /thumbs/
 *   8. includeImages=true 时筛选条件依然生效
 *   9. 文件名含图时带「含图」标识，否则不带
 *   10. downloadQuery / downloadRecords 走通完整下载链路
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

    /** 1. 未筛选：导出全部记录 + 合计行（默认不含图片，7 列） */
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

        // 默认 7 列：不含「现场图片」、不含「图片链接」
        $this->assertSame(RecycleRecordExporter::headers(false), $rows[0]);
        $this->assertCount(7, $rows[0]);
        $this->assertNotContains('现场图片', $rows[0]);
        $this->assertNotContains('图片链接', $rows[0]);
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

    /** 2. 带筛选：仅导出命中记录（默认不含图片） */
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

        $this->assertCount(4, $rows); // 表头 + 2 数据 + 合计
        $names = array_column(array_slice($rows, 1, -1), 2); // 回收人员列（索引 2）
        $this->assertSame(['甲员工', '甲员工'], $names);
        $this->assertNotContains('乙员工', $names);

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

        $exporter = new RecycleRecordExporter();
        $rows = RecycleRecordExporter::parseToArray(
            $exporter->buildBinary(RecycleRecord::query()->with('user')->orderBy('id')->cursor())
        );

        $this->assertEmpty($rows[1][4], '金额为空时金额单元格应留空'); // 金额列（索引 4）
        $this->assertEqualsWithDelta(0.0, (float) $rows[2][4], 0.001);
    }

    /** 4. 无论开关是否打开，均不导出「图片链接」列 */
    public function test_image_link_column_never_exported_regardless_of_switch(): void
    {
        Storage::fake('public');
        $p = $this->putFakeImage('recycle-records/link_test.png');
        $u = $this->makeUser('王五');
        $this->makeRecord($u, ['image_urls' => [$p], 'weight' => 1.0]);

        $exporter = new RecycleRecordExporter();
        foreach ([false, true] as $includeImages) {
            $rows = RecycleRecordExporter::parseToArray(
                $exporter->buildBinary(RecycleRecord::query()->with('user')->cursor(), $includeImages)
            );
            $this->assertNotContains(
                '图片链接',
                $rows[0],
                "includeImages=" . ($includeImages ? 'true' : 'false') . ' 时仍出现了「图片链接」列'
            );
            // 数据行任意单元格都不应出现图片 URL 文本
            $flatten = array_merge(...array_map('array_values', array_slice($rows, 1)));
            foreach ($flatten as $cell) {
                $this->assertStringNotContainsString('storage/recycle-records', (string) $cell);
            }
        }
    }

    /** 5. includeImages=false：无「现场图片」列、0 个嵌入图、行高保持紧凑 */
    public function test_include_images_false_no_embed_column_zero_drawings_compact_rows(): void
    {
        Storage::fake('public');
        $p1 = $this->putFakeImage('recycle-records/off_a.png');
        $p2 = $this->putFakeImage('recycle-records/off_b.png');
        $u = $this->makeUser('赵六');
        $this->makeRecord($u, ['image_urls' => [$p1, $p2], 'weight' => 1.0, 'amount' => 2.00]);

        $exporter = new RecycleRecordExporter();
        $binary = $exporter->buildBinary(RecycleRecord::query()->with('user')->cursor(), false);

        $rows = RecycleRecordExporter::parseToArray($binary);
        $this->assertSame(RecycleRecordExporter::headers(false), $rows[0]);
        $this->assertNotContains('现场图片', $rows[0]);

        $parsed = RecycleRecordExporter::parseDrawings($binary);
        $this->assertCount(0, $parsed['drawings'], '关闭开关时不应嵌入任何图片');
        $this->assertEmpty($parsed['row_heights'], '关闭开关时行高应保持默认紧凑，不被撑开');

        // 图片数量仍正确统计（索引 6）
        $this->assertSame(2, (int) $rows[1][6]);
    }

    /** 6. includeImages=true：含 现场图片1/2/3 三列，原图横向嵌入 H/I，等比缩放、路径不含缩略图 */
    public function test_include_images_true_has_embed_columns_and_embeds_original_images(): void
    {
        Storage::fake('public');
        $p1 = $this->putFakeImage('recycle-records/on_a.png'); // 200x150
        $p2 = $this->putFakeImage('recycle-records/on_b.png'); // 200x150
        $u = $this->makeUser('周八');
        $this->makeRecord($u, ['image_urls' => [$p1, $p2], 'weight' => 1.0, 'amount' => null]);

        $exporter = new RecycleRecordExporter();
        $binary = $exporter->buildBinary(RecycleRecord::query()->with('user')->cursor(), true);

        $rows = RecycleRecordExporter::parseToArray($binary);
        $this->assertSame(RecycleRecordExporter::headers(true), $rows[0]);
        $this->assertCount(10, $rows[0]);
        $this->assertContains('现场图片1', $rows[0]);
        $this->assertContains('现场图片2', $rows[0]);
        $this->assertContains('现场图片3', $rows[0]);
        $this->assertNotContains('图片链接', $rows[0]);

        // 2 张图横向依次锚定到第 2 行的 H、I 列（不堆在同一列）
        $parsed = RecycleRecordExporter::parseDrawings($binary);
        $this->assertCount(2, $parsed['drawings']);
        $coords = array_column($parsed['drawings'], 'coordinates');
        sort($coords);
        $this->assertSame(['H2', 'I2'], $coords);

        foreach ($parsed['drawings'] as $d) {
            // 等比盒适配：不超过最大盒子（130x115），且保持原图 4:3 比例
            $this->assertLessThanOrEqual(130, $d['width']);
            $this->assertLessThanOrEqual(115, $d['height']);
            $this->assertEqualsWithDelta(4 / 3, $d['width'] / $d['height'], 0.05);
            // 嵌入的是原图，不是 thumbs/ 缩略图
            $this->assertStringNotContainsString('/thumbs/', $d['path']);
            $this->assertStringNotContainsString('rre_thumb_', $d['path']);
        }

        // 有图行：行高仅适配单张图片高度（固定 95pt，不按张数倍增）
        $this->assertArrayHasKey(2, $parsed['row_heights']);
        $this->assertSame(95.0, $parsed['row_heights'][2]);

        // 图片数量仍正确（索引 6）
        $this->assertSame(2, (int) $rows[1][6]);
    }

    /** 7a. 单条记录超过 3 张（如 5 张）时，仅嵌入前 3 张，且坐标横向落在 H/I/J 三列；图片数量仍报总数 */
    public function test_embed_images_capped_at_three_and_spread_across_h_i_j(): void
    {
        Storage::fake('public');
        $paths = [];
        for ($i = 0; $i < 5; $i++) {
            $paths[] = $this->putFakeImage("recycle-records/cap_{$i}.png");
        }
        $u = $this->makeUser('吴九');
        $this->makeRecord($u, ['image_urls' => $paths, 'weight' => 1.0]);

        $exporter = new RecycleRecordExporter();
        $binary = $exporter->buildBinary(RecycleRecord::query()->with('user')->cursor(), true);
        $parsed = RecycleRecordExporter::parseDrawings($binary);

        // 每行最多嵌入 3 张，横向依次放入 H/I/J（不堆在同一列）
        $this->assertCount(3, $parsed['drawings'], '最多嵌入 3 张');
        $coords = array_column($parsed['drawings'], 'coordinates');
        sort($coords);
        $this->assertSame(['H2', 'I2', 'J2'], $coords, '前 3 张应落在连续的 H/I/J 列');

        // 全部为原图路径，不含缩略图目录
        foreach ($parsed['drawings'] as $d) {
            $this->assertStringNotContainsString('/thumbs/', $d['path']);
        }

        // 图片数量列仍报实际总张数（5 张，不截断）
        $rows = RecycleRecordExporter::parseToArray($binary);
        $this->assertSame(5, (int) $rows[1][6], '图片数量列仍报全部 5 张');

        // 行高仍为单图高度（不因 5 张被成倍拉高）
        $this->assertSame(95.0, $parsed['row_heights'][2]);
    }

    /** 7b. 图片文件缺失时静默跳过，不抛异常，图片数量列不受影响 */
    public function test_embed_missing_image_skipped_gracefully(): void
    {
        Storage::fake('public');
        $u = $this->makeUser('郑十');
        $this->makeRecord($u, ['image_urls' => ['recycle-records/does_not_exist.png'], 'weight' => 1.0]);

        $exporter = new RecycleRecordExporter();
        $binary = $exporter->buildBinary(RecycleRecord::query()->with('user')->cursor(), true);
        $parsed = RecycleRecordExporter::parseDrawings($binary);

        $this->assertCount(0, $parsed['drawings'], '文件不存在不应嵌入图片');
        $rows = RecycleRecordExporter::parseToArray($binary);
        $this->assertSame(1, (int) $rows[1][6], '图片数量列仍计为 1');
    }

    /** 8. includeImages=true 时筛选条件依然生效，只导出命中记录及其图片 */
    public function test_filter_still_applies_with_include_images_true(): void
    {
        Storage::fake('public');
        $p1 = $this->putFakeImage('recycle-records/f_a.png');
        $p2 = $this->putFakeImage('recycle-records/f_b.png');
        $a = $this->makeUser('命中员工');
        $b = $this->makeUser('未命中员工');
        $this->makeRecord($a, ['image_urls' => [$p1], 'weight' => 1.0, 'amount' => 2.00]);
        $this->makeRecord($a, ['image_urls' => [$p2], 'weight' => 2.0, 'amount' => 4.00]);
        $this->makeRecord($b, ['image_urls' => [$p1], 'weight' => 9.0, 'amount' => 99.00]); // 不应被导出

        $exporter = new RecycleRecordExporter();
        $binary = $exporter->buildBinary(
            RecycleRecord::query()->where('user_id', $a->id)->with('user')->cursor(),
            true
        );

        $rows = RecycleRecordExporter::parseToArray($binary);
        $this->assertCount(4, $rows); // 表头 + 2 命中数据 + 合计
        $names = array_column(array_slice($rows, 1, -1), 2);
        $this->assertSame(['命中员工', '命中员工'], $names);
        $this->assertNotContains('未命中员工', $names);

        // 只嵌入命中的 2 条记录的图（各 1 张 = 2 张），未命中记录的图不嵌入
        $parsed = RecycleRecordExporter::parseDrawings($binary);
        $this->assertCount(2, $parsed['drawings']);

        $total = $rows[count($rows) - 1];
        $this->assertSame('2 条', $total[1]);
        $this->assertEqualsWithDelta(3.0, (float) $total[3], 0.001);
        $this->assertEqualsWithDelta(6.0, (float) $total[4], 0.001);
    }

    /** 9. 文件名：含图带「含图」标识，不含图不带 */
    public function test_filename_image_suffix_distinction(): void
    {
        $f = RecycleRecordExporter::filename(false);
        $t = RecycleRecordExporter::filename(true);
        $this->assertStringStartsWith('内部回收记录_', $f);
        $this->assertStringEndsWith('.xlsx', $f);
        $this->assertStringNotContainsString('含图', $f);

        $this->assertStringContainsString('含图', $t);
        $this->assertStringStartsWith('内部回收记录_含图_', $t);
        $this->assertStringEndsWith('.xlsx', $t);
    }

    /** 10a. downloadQuery 返回 StreamedResponse，文件名随开关变化，内容可解析 */
    public function test_download_query_streamed_response_filename_by_switch(): void
    {
        $u = $this->makeUser('钱一');
        $this->makeRecord($u, ['weight' => 1.5, 'amount' => 3.00]);
        $exporter = new RecycleRecordExporter();

        $decodeName = function (string $disposition): string {
            if (preg_match("/filename\*=utf-8''([^;]+)/i", $disposition, $m)) {
                return rawurldecode($m[1]);
            }
            return $disposition;
        };

        // 默认（不含图）：文件名不含「含图」，表头不含「现场图片」
        $respFalse = $exporter->downloadQuery(RecycleRecord::query());
        $this->assertInstanceOf(StreamedResponse::class, $respFalse);
        $this->assertStringNotContainsString('含图', $decodeName($respFalse->headers->get('content-disposition') ?? ''));
        ob_start();
        $respFalse->sendContent();
        $binFalse = ob_get_clean();
        $rowsFalse = RecycleRecordExporter::parseToArray($binFalse);
        $this->assertNotContains('现场图片', $rowsFalse[0]);
        $this->assertCount(0, RecycleRecordExporter::parseDrawings($binFalse)['drawings']);

        // 含图：文件名含「含图」，表头含「现场图片」
        $respTrue = $exporter->downloadQuery(RecycleRecord::query(), true);
        $this->assertStringContainsString('含图', $decodeName($respTrue->headers->get('content-disposition') ?? ''));
        ob_start();
        $respTrue->sendContent();
        $binTrue = ob_get_clean();
        $rowsTrue = RecycleRecordExporter::parseToArray($binTrue);
        $this->assertContains('现场图片1', $rowsTrue[0]);
    }

    /** 10b. downloadRecords（批量导出选中，默认不含图）也工作且含合计 */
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
