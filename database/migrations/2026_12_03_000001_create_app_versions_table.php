<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * 内部 App（Android）在线更新版本表。
     *
     * 业务隔离：本表（app_versions）仅承载 App 安装包版本发布数据，
     * 与居民回收预约（recycling_orders）、内部回收称重记录（recycle_records）、
     * 回收箱巡检（recycle_bin_inspections）完全独立，互不干扰。
     */
    public function up(): void
    {
        Schema::create('app_versions', function (Blueprint $table) {
            $table->id();
            // 平台标识，预留多平台（当前仅 android）
            $table->string('platform', 20)->default('android')->comment('平台：android/ios');
            // 展示用版本号，如 1.0.5
            $table->string('version_name', 50)->comment('展示版本号，如 1.0.5');
            // 构建号，对应 Flutter pubspec.yaml 中 + 后的整数，用于大小比对
            $table->unsignedInteger('version_code')->comment('构建号（整数，严格递增）');
            // APK 在 public 磁盘下的相对路径，如 apks/carelink-1.0.5.apk
            $table->string('apk_path')->comment('APK 相对路径（public 磁盘）');
            // APK 文件字节数（保存时自动计算）
            $table->unsignedBigInteger('file_size')->nullable()->comment('APK 文件字节数');
            // 更新说明文案
            $table->text('release_notes')->nullable()->comment('更新说明');
            // 是否强制更新
            $table->boolean('is_force')->default(false)->comment('是否强制更新');
            // 是否启用发布（关闭后接口不下发，便于紧急撤回）
            $table->boolean('is_active')->default(true)->comment('是否启用发布');
            $table->timestamps();

            // 接口按 platform + is_active 取 version_code 最大的一条
            $table->index(['platform', 'version_code']);
            $table->index('version_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_versions');
    }
};
