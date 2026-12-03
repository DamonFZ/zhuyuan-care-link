<?php

namespace Tests\Feature;

use App\Models\AppVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 内部 App（Android）在线更新：版本检查 API + 模型行为测试。
 *
 * 业务隔离：仅触及 app_versions 表与 /api/app/latest-version 公开路由，
 * 与居民回收、内部回收记录、回收箱巡检无关。
 */
class AppVersionApiTest extends TestCase
{
    use RefreshDatabase;

    /** 辅助：创建一条 AppVersion（默认 android、启用）。 */
    private function makeVersion(string $name, int $code, array $attrs = []): AppVersion
    {
        return AppVersion::create(array_merge([
            'platform'      => 'android',
            'version_name'  => $name,
            'version_code'  => $code,
            'apk_path'      => "apks/{$name}.apk",
            'release_notes' => "更新说明 {$name}",
            'is_force'      => false,
            'is_active'     => true,
        ], $attrs));
    }

    /** 1. 无已发布版本时返回 data: null */
    public function test_returns_null_when_no_active_version(): void
    {
        $resp = $this->getJson('/api/app/latest-version');

        $resp->assertStatus(200)
            ->assertJson(['code' => 200, 'message' => '获取成功', 'data' => null]);
        $this->assertNull($resp->json('data'));
    }

    /** 2. 存在多个版本时返回 is_active=true 且 version_code 最大的一条 */
    public function test_returns_highest_active_version(): void
    {
        $this->makeVersion('1.0.3', 3);
        $this->makeVersion('1.0.5', 5, [
            'release_notes' => "1. 优化历史记录缩略图加载\n2. 修复已知问题",
            'is_force'      => true,
        ]);
        // version_code 更大但已停用 → 不应返回
        $this->makeVersion('1.0.6', 6, ['is_active' => false]);
        // 其它平台 → 不应干扰 android 默认查询
        $this->makeVersion('2.0.0', 10, ['platform' => 'ios']);

        $resp = $this->getJson('/api/app/latest-version');
        $resp->assertStatus(200);

        $data = $resp->json('data');
        $this->assertSame('1.0.5', $data['version_name']);
        $this->assertSame(5, $data['version_code']);
        $this->assertTrue($data['is_force']);
        $this->assertSame("1. 优化历史记录缩略图加载\n2. 修复已知问题", $data['release_notes']);
        $this->assertStringContainsString('storage/apks/1.0.5.apk', $data['download_url']);
        $this->assertArrayHasKey('file_size', $data);
        $this->assertArrayHasKey('published_at', $data);
        $this->assertNotEmpty($data['published_at']);
    }

    /** 3. platform 筛选：传入 ios 返回 ios 的最高启用版本 */
    public function test_platform_filter_returns_correct_platform(): void
    {
        $this->makeVersion('1.0.5', 5, ['platform' => 'android']);
        $this->makeVersion('2.0.0', 10, ['platform' => 'ios']);

        $resp = $this->getJson('/api/app/latest-version?platform=ios');
        $this->assertSame('2.0.0', $resp->json('data.version_name'));
        $this->assertSame(10, $resp->json('data.version_code'));

        // 默认 android
        $respDefault = $this->getJson('/api/app/latest-version');
        $this->assertSame(5, $respDefault->json('data.version_code'));
    }

    /** 4. 停用最高版本后自动回落返回次高启用版本；全部停用则返回 null */
    public function test_falls_back_to_next_active_when_highest_deactivated(): void
    {
        $v5 = $this->makeVersion('1.0.5', 5);
        $v6 = $this->makeVersion('1.0.6', 6);

        // 初始：最高启用为 6
        $this->assertSame(6, $this->getJson('/api/app/latest-version')->json('data.version_code'));

        // 停用 6 → 回落 5
        $v6->update(['is_active' => false]);
        $this->assertSame(5, $this->getJson('/api/app/latest-version')->json('data.version_code'));

        // 停用 5 → 无启用版本 → null
        $v5->update(['is_active' => false]);
        $resp = $this->getJson('/api/app/latest-version');
        $resp->assertStatus(200);
        $this->assertNull($resp->json('data'));
    }

    /** 5. 模型 saving 钩子：apk 文件存在时自动写入 file_size；download_url 访问器正确 */
    public function test_saving_hook_computes_file_size_and_download_url(): void
    {
        Storage::fake('public');
        $bytes = 2048;
        Storage::disk('public')->put('apks/size-test.apk', str_repeat('x', $bytes));

        $version = AppVersion::create([
            'platform'     => 'android',
            'version_name' => '1.0.0',
            'version_code' => 1,
            'apk_path'     => 'apks/size-test.apk',
            'is_active'    => true,
        ]);

        $this->assertSame($bytes, $version->file_size);
        $this->assertStringEndsWith('storage/apks/size-test.apk', $version->download_url);

        // file_size_mb 访问器
        $this->assertSame('0.00 MB', $version->file_size_mb);
    }

    /** 6. 模型 saving 钩子：文件不存在时不抛错、不覆盖已有 file_size */
    public function test_saving_hook_silent_when_file_missing(): void
    {
        Storage::fake('public');

        $version = AppVersion::create([
            'platform'     => 'android',
            'version_name' => '1.0.0',
            'version_code' => 1,
            'apk_path'     => 'apks/not-exist.apk',
            'is_active'    => true,
        ]);

        $this->assertNull($version->file_size);
    }
}
