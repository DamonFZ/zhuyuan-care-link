<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppVersion;
use Illuminate\Http\Request;

class AppVersionController extends Controller
{
    /**
     * 公开：获取最新已发布的 App 版本（供 App 启动时检查更新）。
     *
     * 公开路由、无需 Sanctum 鉴权——确保司机在未登录或登录页遇到强更时也能拉取。
     * GET /api/app/latest-version?platform=android（默认 android）
     *
     * 返回该平台下 is_active=true 且 version_code 最大的一条；
     * 若无已发布版本，data 为 null。
     */
    public function latestVersion(Request $request)
    {
        $platform = (string) $request->query('platform', 'android');

        $latest = AppVersion::query()
            ->where('platform', $platform)
            ->where('is_active', true)
            ->orderByDesc('version_code')
            ->orderByDesc('id')
            ->first();

        if (! $latest) {
            return response()->json([
                'code'    => 200,
                'message' => '获取成功',
                'data'    => null,
            ], 200);
        }

        return response()->json([
            'code'    => 200,
            'message' => '获取成功',
            'data'    => [
                'version_name'  => $latest->version_name,
                'version_code'  => $latest->version_code,
                'download_url'  => $latest->download_url,
                'file_size'     => $latest->file_size,
                'release_notes' => $latest->release_notes,
                'is_force'      => $latest->is_force,
                'published_at'  => $latest->created_at?->format('Y-m-d H:i:s'),
            ],
        ], 200);
    }
}
