<?php

namespace Tests\Feature;

use App\Models\RecycleRecord;
use App\Models\User;
use App\Support\RecycleThumbnail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 回收记录图片缩略图测试
 *
 * 覆盖：
 *   1. 上传 dir=recycle-records 时自动生成 thumbs/ 缩略图，响应含 thumb_path/thumb_url
 *   2. 上传 dir=avatars 时不生成缩略图，thumb 字段回退原图
 *   3. 详情接口 thumb_image_urls：缩略图不存在时回退原图 URL（不裂图）
 *   4. 详情接口 thumb_image_urls：缩略图存在时返回 thumbs/ URL
 *   5. 外链图：thumb_image_urls 原样返回外链 URL
 *   6. Artisan 命令 recycle:generate-thumbs 批量补齐历史缩略图
 *
 * 隔离：全程使用 Storage::fake('public')，不污染真实存储。
 */
class RecycleThumbnailTest extends TestCase
{
    use RefreshDatabase;

    /** @var string[] 测试中创建的临时文件，tearDown 清理 */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        parent::tearDown();
    }

    /** 生成一张有噪声的较大 JPEG（确保缩略后体积明显变小） */
    private function makeJpeg(int $w = 2000, int $h = 1500, int $quality = 95): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rec_') . '.jpg';
        $this->tempFiles[] = $path;

        $img = imagecreatetruecolor($w, $h);
        for ($y = 0; $y < $h; $y++) {
            $c = imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
            imageline($img, 0, $y, $w, $y, $c);
        }
        imagejpeg($img, $path, $quality);
        imagedestroy($img);

        return $path;
    }

    private function makeRecycler(): User
    {
        return User::factory()->create([
            'role'     => User::ROLE_RECYCLER,
            'password' => Hash::make('secret123'),
        ]);
    }

    private function makeRecord(User $owner, array $imageUrls): RecycleRecord
    {
        return RecycleRecord::create([
            'user_id'    => $owner->id,
            'image_urls' => $imageUrls,
            'weight'     => 1.0,
        ]);
    }

    /** 1. 上传回收记录图片时自动生成缩略图 */
    public function test_upload_recycle_records_generates_thumbnail(): void
    {
        Storage::fake('public');
        $user = $this->makeRecycler();
        Sanctum::actingAs($user);

        $origPath = $this->makeJpeg(2000, 1500);
        $origSize = filesize($origPath);

        $file = new UploadedFile($origPath, 'photo.jpg', 'image/jpeg', null, true);

        $resp = $this->withHeaders(['Accept' => 'application/json'])
            ->post('/api/upload', ['dir' => 'recycle-records', 'file' => $file]);

        $resp->assertStatus(200)
            ->assertJsonPath('code', 200)
            ->assertJsonStructure(['data' => ['thumb_path', 'thumb_url']]);

        $data = $resp->json('data');
        $relative = $data['path'];

        // 缩略图路径为 recycle-records/thumbs/<同名文件>
        $this->assertSame('recycle-records/thumbs/' . basename($relative), $data['thumb_path']);
        $this->assertStringContainsString('storage/recycle-records/thumbs/', $data['thumb_url']);

        // 缩略图文件真实存在，且体积小于原图
        $disk = Storage::disk('public');
        $this->assertTrue($disk->exists($data['thumb_path']));
        $thumbSize = $disk->size($data['thumb_path']);
        $this->assertLessThan($origSize, $thumbSize, '缩略图应小于原图');

        // 缩略图宽度应 <= 300
        $thumbInfo = getimagesize($disk->path($data['thumb_path']));
        $this->assertNotEmpty($thumbInfo);
        $this->assertLessThanOrEqual(300, $thumbInfo[0], '缩略图宽度应不超过 300px');
    }

    /** 2. 上传头像（avatars）不生成缩略图，thumb 字段回退原图 */
    public function test_upload_avatars_does_not_generate_thumbnail(): void
    {
        Storage::fake('public');
        $user = $this->makeRecycler();
        Sanctum::actingAs($user);

        $origPath = $this->makeJpeg(800, 600);
        $file = new UploadedFile($origPath, 'avatar.jpg', 'image/jpeg', null, true);

        $resp = $this->withHeaders(['Accept' => 'application/json'])
            ->post('/api/upload', ['dir' => 'avatars', 'file' => $file]);

        $resp->assertStatus(200)->assertJsonPath('code', 200);

        $data = $resp->json('data');
        // avatars 目录不生成缩略图：thumb_path/thumb_url 回退等于原图
        $this->assertSame($data['path'], $data['thumb_path']);
        $this->assertStringNotContainsString('thumbs/', $data['thumb_path']);
    }

    /** 3. 缩略图不存在时，thumb_image_urls 回退原图 URL */
    public function test_thumb_image_urls_falls_back_when_missing(): void
    {
        Storage::fake('public');
        $user = $this->makeRecycler();
        Sanctum::actingAs($user);

        $record = $this->makeRecord($user, ['recycle-records/fb.jpg']);

        $resp = $this->getJson("/api/recycle-records/{$record->id}");
        $resp->assertStatus(200);

        // 没有缩略图文件 → thumb_image_urls 回退为原图 URL，与 full_image_urls 一致
        $this->assertSame(
            $resp->json('data.full_image_urls'),
            $resp->json('data.thumb_image_urls')
        );
        $this->assertStringNotContainsString('thumbs/', $resp->json('data.thumb_image_urls.0'));
    }

    /** 4. 缩略图存在时，thumb_image_urls 返回 thumbs/ URL */
    public function test_thumb_image_urls_uses_thumb_when_present(): void
    {
        Storage::fake('public');
        $user = $this->makeRecycler();
        Sanctum::actingAs($user);

        $record = $this->makeRecord($user, ['recycle-records/has.jpg']);

        // 模拟缩略图已存在
        Storage::disk('public')->put('recycle-records/thumbs/has.jpg', 'thumb-blob');

        $resp = $this->getJson("/api/recycle-records/{$record->id}");
        $resp->assertStatus(200);

        $this->assertStringContainsString('storage/recycle-records/thumbs/has.jpg', $resp->json('data.thumb_image_urls.0'));
        // 缩略图存在时不应回退到原图 URL
        $this->assertNotSame(
            $resp->json('data.full_image_urls.0'),
            $resp->json('data.thumb_image_urls.0')
        );
    }

    /** 5. 外链图：thumb_image_urls 原样返回外链 URL（不生成、不裂图） */
    public function test_thumb_image_urls_external_url_returned_as_is(): void
    {
        Storage::fake('public');
        $user = $this->makeRecycler();
        Sanctum::actingAs($user);

        $ext = 'https://cdn.example.com/remote.jpg';
        $record = $this->makeRecord($user, [$ext]);

        $resp = $this->getJson("/api/recycle-records/{$record->id}");
        $resp->assertStatus(200);

        $this->assertSame([$ext], $resp->json('data.thumb_image_urls'));
        // 不会在本地生成外链的缩略图
        $this->assertNull(RecycleThumbnail::thumbRelativePath($ext));
    }

    /** 6. Artisan 命令批量补齐历史缩略图 */
    public function test_generate_thumbs_command_creates_missing_thumbs(): void
    {
        Storage::fake('public');

        // 放入一张原图 + 一条引用它的历史记录
        $origPath = $this->makeJpeg(1600, 1200);
        Storage::disk('public')->put('recycle-records/old.jpg', file_get_contents($origPath));

        $user = $this->makeRecycler();
        $this->makeRecord($user, ['recycle-records/old.jpg']);

        // 执行前：缩略图不存在
        $this->assertFalse(Storage::disk('public')->exists('recycle-records/thumbs/old.jpg'));

        $exit = Artisan::call('recycle:generate-thumbs');

        $this->assertSame(0, $exit);
        $this->assertTrue(Storage::disk('public')->exists('recycle-records/thumbs/old.jpg'));

        // 幂等验证：把已存在的缩略图替换成哨兵内容，再次执行命令；
        // 若命令正确「跳过已存在」，哨兵内容不会被覆盖。
        $thumbRel = 'recycle-records/thumbs/old.jpg';
        Storage::disk('public')->put($thumbRel, 'SENTINEL_SKIP_MARKER');

        $exit2 = Artisan::call('recycle:generate-thumbs');
        $this->assertSame(0, $exit2);
        $this->assertSame('SENTINEL_SKIP_MARKER', Storage::disk('public')->get($thumbRel));
    }

    /** 7. 命令对原图缺失的记录跳过、不报错（容错） */
    public function test_command_skips_when_original_missing(): void
    {
        Storage::fake('public');
        $user = $this->makeRecycler();
        $this->makeRecord($user, ['recycle-records/missing.jpg']);

        $exit = Artisan::call('recycle:generate-thumbs');
        $this->assertSame(0, $exit);
        $this->assertFalse(Storage::disk('public')->exists('recycle-records/thumbs/missing.jpg'));
    }
}
