<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * 图片缩略图（懒加载 + 本地缓存）。
 *
 * 用途：后台列表等场景只需小图时，避免下载原图（可能 5~10MB）导致页面加载慢。
 * 策略：原图保持不动、上传链路不改；首次访问 /thumb/{path}?w=&h= 时用 GD
 *       生成缩略图并缓存到 public 磁盘的 thumbs/ 目录，后续直接命中缓存。
 *
 * 安全：
 *   - 仅允许 public 磁盘内已存在的文件（Storage::exists 隐式约束根目录，防穿越）；
 *   - 拒绝包含 ".." 的路径；
 *   - 仅白名单扩展名（jpg/jpeg/png/webp/gif）；
 *   - 宽高上限 1920，防止被滥用生成超大图。
 */
class ThumbnailController extends Controller
{
    /** 缩略图宽高上限，防止被滥用生成超大图消耗内存 */
    private const MAX_DIM = 1920;

    /** 允许生成缩略图的扩展名白名单（与上传允许类型一致） */
    private const ALLOWED_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    public function show(Request $request): Response
    {
        // 原图相对路径放在 query 参数 p（避免 URL 以图片扩展名结尾被 nginx 静态规则拦截）
        $path = (string) $request->query('p', '');

        // 去掉前导斜杠，拒绝路径穿越
        $path = ltrim($path, '/');
        if ($path === '' || str_contains($path, '..')) {
            abort(400);
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (! in_array($ext, self::ALLOWED_EXT, true)) {
            abort(400);
        }

        $w = max(1, min(self::MAX_DIM, (int) $request->query('w', 120)));
        $h = max(1, min(self::MAX_DIM, (int) $request->query('h', 120)));

        $disk = Storage::disk('public');

        // 原图必须存在：既校验 404，也防止读取 public 磁盘根目录之外的文件
        if (! $disk->exists($path)) {
            abort(404);
        }

        $cachePath = $this->cachePath($path, $w, $h, $ext);

        // 缓存未命中 → 现场生成（生成失败时回退为直接返回原图，不阻塞展示）
        if (! $disk->exists($cachePath) && ! $this->generateThumbnail($disk, $path, $cachePath, $w, $h)) {
            $cachePath = $path;
        }

        // Storage::response() 返回 StreamedResponse，没有 header() 方法，统一走 headers 包设置
        $response = $disk->response($cachePath);
        $response->headers->set('Cache-Control', 'public, max-age=31536000, immutable');

        return $response;
    }

    /**
     * 缩略图在 public 磁盘上的缓存路径：
     *   thumbs/<原目录>/<原文件名>_w<w>_h<h>.<ext>
     * 不同尺寸对应不同文件，浏览器可长期缓存。
     */
    private function cachePath(string $path, int $w, int $h, string $ext): string
    {
        $dir = pathinfo($path, PATHINFO_DIRNAME);
        $name = pathinfo($path, PATHINFO_FILENAME);
        $prefix = ($dir === '.' || $dir === '') ? '' : trim($dir, '/') . '/';

        return 'thumbs/' . $prefix . $name . '_w' . $w . '_h' . $h . '.' . $ext;
    }

    /**
     * 用 GD 生成缩略图并写入缓存。成功返回 true。
     * 保持宽高比，且不放大原图（ratio 上限 1）。
     */
    private function generateThumbnail($disk, string $srcPath, string $dstPath, int $w, int $h): bool
    {
        // 解码大图可能吃内存，临时放宽
        @ini_set('memory_limit', '256M');

        $src = $disk->path($srcPath);
        $info = @getimagesize($src);
        if ($info === false || empty($info[0]) || empty($info[1])) {
            return false;
        }
        [$srcW, $srcH, $type] = $info;

        $ratio = min($w / $srcW, $h / $srcH, 1);
        $dstW = max(1, (int) round($srcW * $ratio));
        $dstH = max(1, (int) round($srcH * $ratio));

        $source = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($src),
            IMAGETYPE_PNG  => @imagecreatefrompng($src),
            IMAGETYPE_WEBP => @imagecreatefromwebp($src),
            IMAGETYPE_GIF  => @imagecreatefromgif($src),
            default        => null,
        };
        if (! $source) {
            return false;
        }

        $thumb = imagecreatetruecolor($dstW, $dstH);

        // PNG / WebP 保留透明通道
        if (in_array($type, [IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            imagealphablending($thumb, false);
            imagesavealpha($thumb, true);
            $transparent = imagecolorallocatealpha($thumb, 0, 0, 0, 127);
            imagefilledrectangle($thumb, 0, 0, $dstW, $dstH, $transparent);
        }

        imagecopyresampled($thumb, $source, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

        ob_start();
        $written = match ($type) {
            IMAGETYPE_JPEG => imagejpeg($thumb, null, 82),
            IMAGETYPE_PNG  => imagepng($thumb, null, 6),
            IMAGETYPE_WEBP => imagewebp($thumb, null, 82),
            IMAGETYPE_GIF  => imagegif($thumb),
            default        => false,
        };
        $blob = ob_get_clean();

        imagedestroy($source);
        imagedestroy($thumb);

        if (! $written || $blob === false || $blob === '') {
            return false;
        }

        return $disk->put($dstPath, $blob) !== false;
    }
}
