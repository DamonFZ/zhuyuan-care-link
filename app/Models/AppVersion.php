<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * 内部 App（Android）在线更新版本。
 *
 * 业务隔离：仅承载 App 安装包版本发布数据，与居民回收、内部回收记录、
 * 回收箱巡检模块完全独立。
 */
class AppVersion extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = [
        'platform',
        'version_name',
        'version_code',
        'apk_path',
        'file_size',
        'release_notes',
        'is_force',
        'is_active',
    ];

    protected $casts = [
        'version_code' => 'integer',
        'file_size'    => 'integer',
        'is_force'     => 'boolean',
        'is_active'    => 'boolean',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->useLogName('app_version');
    }

    /**
     * 保存钩子：若 apk_path 存在且文件位于 public 磁盘，自动计算并写入 file_size。
     * 文件不存在（例如路径为空或尚未上传完成）时不覆盖已有值。
     */
    protected static function booted(): void
    {
        static::saving(function (self $version): void {
            $path = $version->apk_path;
            if (is_string($path) && $path !== '') {
                $relative = ltrim($path, '/');
                $disk = Storage::disk('public');
                if ($disk->exists($relative)) {
                    $version->file_size = (int) $disk->size($relative);
                }
            }
        });
    }

    /**
     * APK 完整可访问 URL（给 App 端下载）。
     * 形如：https://carelink.neighbors.org.cn/storage/apks/xxx.apk
     */
    public function getDownloadUrlAttribute(): string
    {
        $path = trim((string) $this->apk_path, '/');
        if ($path === '') {
            return '';
        }
        // 已是完整 URL 则原样返回；否则走 public 磁盘 url（APP_URL/storage/...）
        if (str_starts_with($path, 'http')) {
            return $path;
        }

        return Storage::disk('public')->url($path);
    }

    /**
     * 文件大小（MB，保留 2 位小数），列表展示用。
     */
    public function getFileSizeMbAttribute(): ?string
    {
        if (empty($this->file_size)) {
            return null;
        }

        return number_format($this->file_size / 1024 / 1024, 2) . ' MB';
    }
}
