<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * 【机构内部回收员工】回收记录图片缩略图：上传时预生成 + 历史批量补齐 + API 解析。
 *
 * ⚠️ 业务隔离：仅处理 public 磁盘 recycle-records/ 下的图片，
 *   不触碰居民回收（recycling_orders）与回收箱巡检（recycle_bin_inspections）。
 *
 * 路径约定：
 *   原图  recycle-records/xxx.jpg
 *   缩略  recycle-records/thumbs/xxx.jpg   （同目录下 thumbs/ 子目录，同名同扩展名）
 *
 * 缩略策略：
 *   - 等比缩放，最大宽度 300px，不放大原图；
 *   - JPEG / WebP 输出质量 75；
 *   - 优先按 EXIF Orientation 纠正手机拍照方向（需 exif 扩展；缺失时跳过纠正，不报错）；
 *   - PNG / WebP 保留透明通道；GIF 取首帧。
 *
 * 容错：任何生成失败仅记日志、不抛异常、不阻断原图上传；
 *   API 侧解析时若缩略图不存在，会兜底返回原图 URL，保证前端不裂图。
 */
class RecycleThumbnail
{
    /** 缩略图最大宽度（px），高度按宽高比自动计算 */
    public const MAX_WIDTH = 300;

    /** JPEG / WebP 输出质量（0-100） */
    public const QUALITY = 75;

    /** 仅为这些目录生成缩略图（目前仅内部回收记录） */
    public const THUMB_DIRS = ['recycle-records'];

    /** 缩略图子目录名 */
    public const THUMB_SUBDIR = 'thumbs';

    /** 允许生成缩略图的扩展名白名单（与上传允许类型一致） */
    private const ALLOWED_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /**
     * 由原图相对路径推算缩略图相对路径。
     * 返回 null 表示无法/无需生成（外链图、不在受支持目录、扩展名不支持）。
     */
    public static function thumbRelativePath(?string $relativePath): ?string
    {
        if (empty($relativePath)) {
            return null;
        }
        $path = ltrim($relativePath, '/');

        // 外链图无法本地生成缩略图
        if (str_starts_with($path, 'http')) {
            return null;
        }

        // 仅受支持目录（recycle-records）
        $topDir = strtolower(strstr($path, '/', true) ?: $path);
        if (! in_array($topDir, self::THUMB_DIRS, true)) {
            return null;
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (! in_array($ext, self::ALLOWED_EXT, true)) {
            return null;
        }

        $baseDir = pathinfo($path, PATHINFO_DIRNAME); // 如 recycle-records
        // 防止对已是 thumbs/ 下的路径再套一层
        if (basename($baseDir) === self::THUMB_SUBDIR) {
            return $path;
        }

        $name = pathinfo($path, PATHINFO_BASENAME); // 如 xxx.jpg

        return rtrim($baseDir, '/') . '/' . self::THUMB_SUBDIR . '/' . $name;
    }

    /** 缩略图是否已存在于 public 磁盘 */
    public static function exists(?string $relativePath): bool
    {
        $thumb = self::thumbRelativePath($relativePath);
        if ($thumb === null) {
            return false;
        }
        return Storage::disk('public')->exists($thumb);
    }

    /**
     * 缩略图完整可访问 URL。
     * 仅当缩略图文件存在时返回；否则返回 null（调用方负责兜底原图 URL）。
     */
    public static function url(?string $relativePath): ?string
    {
        $thumb = self::thumbRelativePath($relativePath);
        if ($thumb === null || ! Storage::disk('public')->exists($thumb)) {
            return null;
        }
        return url('storage/' . ltrim($thumb, '/'));
    }

    /**
     * 为一张原图生成缩略图（若已存在则跳过）。
     * 成功返回缩略图相对路径；失败/跳过返回 null。
     * 全程 try/catch，失败仅记日志，不抛异常。
     */
    public static function generate(string $relativePath): ?string
    {
        $thumbPath = self::thumbRelativePath($relativePath);
        if ($thumbPath === null) {
            return null; // 外链或不支持的目录/扩展名，跳过
        }

        $disk = Storage::disk('public');
        if ($disk->exists($thumbPath)) {
            return $thumbPath; // 已存在，跳过
        }

        $srcPath = ltrim($relativePath, '/');
        if (! $disk->exists($srcPath)) {
            return null; // 原图不存在
        }

        try {
            return self::generateUsingGd($disk, $srcPath, $thumbPath) ? $thumbPath : null;
        } catch (\Throwable $e) {
            Log::warning('生成回收记录缩略图失败', [
                'path'  => $srcPath,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * 用 GD 生成缩略图并写入 public 磁盘。成功返回 true。
     */
    private static function generateUsingGd($disk, string $srcPath, string $dstPath): bool
    {
        if (! extension_loaded('gd')) {
            return false;
        }
        @ini_set('memory_limit', '256M');

        $src = $disk->path($srcPath);
        $info = @getimagesize($src);
        if ($info === false || empty($info[0]) || empty($info[1])) {
            return false;
        }
        [$srcW, $srcH, $type] = $info;

        $source = self::createSource($src, $type);
        if (! $source) {
            return false;
        }

        // EXIF 方向纠正（仅 JPEG 且 exif 扩展可用时生效）
        $source = self::correctOrientation($source, $src, $type);

        // 旋转后尺寸可能交换，重新读取
        $srcW = imagesx($source);
        $srcH = imagesy($source);

        // 等比缩放，最大宽度 MAX_WIDTH，不放大原图（ratio 上限 1）
        $ratio = min(self::MAX_WIDTH / $srcW, 1);
        $dstW = max(1, (int) round($srcW * $ratio));
        $dstH = max(1, (int) round($srcH * $ratio));

        $thumb = imagecreatetruecolor($dstW, $dstH);

        // PNG / WebP 保留透明通道
        if (in_array($type, [IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            imagealphablending($thumb, false);
            imagesavealpha($thumb, true);
            $transparent = imagecolorallocatealpha($thumb, 0, 0, 0, 127);
            imagefilledrectangle($thumb, 0, 0, $dstW, $dstH, $transparent);
        }

        imagecopyresampled($thumb, $source, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

        $blob = self::encode($thumb, $type);
        imagedestroy($source);
        imagedestroy($thumb);

        if ($blob === null || $blob === '') {
            return false;
        }

        // put 会自动创建父级目录（thumbs/），返回 false 表示失败
        return $disk->put($dstPath, $blob) !== false;
    }

    private static function createSource(string $src, int $type)
    {
        return match ($type) {
            IMAGETYPE_JPEG => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($src) : null,
            IMAGETYPE_PNG  => function_exists('imagecreatefrompng') ? @imagecreatefrompng($src) : null,
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : null,
            IMAGETYPE_GIF  => function_exists('imagecreatefromgif') ? @imagecreatefromgif($src) : null,
            default        => null,
        };
    }

    /**
     * 按 EXIF Orientation 旋转/翻转，纠正手机拍照方向。
     * 仅 JPEG 且 exif 扩展可用时生效；否则原样返回（不报错）。
     *
     * 注意：imagerotate 返回新资源，原资源需手动销毁；imageflip 为原地操作。
     */
    private static function correctOrientation($source, string $src, int $type)
    {
        if ($type !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return $source;
        }
        $exif = @exif_read_data($src);
        if (! is_array($exif) || empty($exif['Orientation'])) {
            return $source;
        }

        $orientation = (int) $exif['Orientation'];
        $rotated = $source;

        switch ($orientation) {
            case 2: // 水平翻转
                imageflip($rotated, IMG_FLIP_HORIZONTAL);
                break;
            case 3: // 旋转 180°
                $rotated = imagerotate($rotated, 180, 0);
                break;
            case 4: // 垂直翻转
                imageflip($rotated, IMG_FLIP_VERTICAL);
                break;
            case 5: // 水平翻转后逆时针 90°
                imageflip($rotated, IMG_FLIP_HORIZONTAL);
                $rotated = imagerotate($rotated, -90, 0);
                break;
            case 6: // 逆时针 90°
                $rotated = imagerotate($rotated, -90, 0);
                break;
            case 7: // 水平翻转后顺时针 90°
                imageflip($rotated, IMG_FLIP_HORIZONTAL);
                $rotated = imagerotate($rotated, 90, 0);
                break;
            case 8: // 顺时针 90°
                $rotated = imagerotate($rotated, 90, 0);
                break;
            default:
                break;
        }

        // 旋转产生了新资源时，销毁原资源避免内存泄漏
        if ($rotated && $rotated !== $source) {
            imagedestroy($source);
        }

        return $rotated ?: $source;
    }

    private static function encode($thumb, int $type): ?string
    {
        ob_start();
        $written = match ($type) {
            IMAGETYPE_JPEG => function_exists('imagejpeg') ? imagejpeg($thumb, null, self::QUALITY) : false,
            IMAGETYPE_WEBP => function_exists('imagewebp') ? imagewebp($thumb, null, self::QUALITY) : false,
            IMAGETYPE_PNG  => function_exists('imagepng') ? imagepng($thumb, null, 6) : false,
            IMAGETYPE_GIF  => function_exists('imagegif') ? imagegif($thumb) : false,
            default        => false,
        };
        $blob = ob_get_clean();

        return ($written && $blob !== false) ? $blob : null;
    }
}
