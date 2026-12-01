<?php

namespace App\Console\Commands;

use App\Models\RecycleRecord;
use App\Support\RecycleThumbnail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * 为 recycle_records 历史图片批量补齐缩略图。
 *
 * 扫描 recycle_records 表所有记录的 image_urls（以及旧字段 clothes_image / scale_image），
 * 对 recycle-records/ 下、尚未生成缩略图的本地图片，批量生成 recycle-records/thumbs/ 缩略图。
 * 外链图 / 已存在 / 不支持格式 计为跳过；生成异常计为失败但不中断整体流程。
 *
 * 用法：php artisan recycle:generate-thumbs
 */
class GenerateRecycleThumbs extends Command
{
    protected $signature = 'recycle:generate-thumbs
                            {--chunk=200 : 分批扫描记录数，避免一次性加载过多}
                            {--dry-run : 仅预览将处理哪些图片，不实际生成}';

    protected $description = '为 recycle_records 历史图片批量补齐缩略图（recycle-records/thumbs/）';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $chunk  = max(1, (int) $this->option('chunk'));

        $this->info($dryRun ? '【dry-run】预览将处理的回收记录图片...' : '开始为 recycle_records 补齐缩略图...');

        $success = 0;
        $skipped = 0;
        $failed  = 0;
        $scanned = 0;

        $disk = Storage::disk('public');

        RecycleRecord::query()
            ->select(['id', 'image_urls', 'clothes_image', 'scale_image'])
            ->orderBy('id')
            ->chunk($chunk, function ($records) use ($disk, $dryRun, &$success, &$skipped, &$failed, &$scanned) {
                foreach ($records as $record) {
                    // display_image_paths 已归一化合并 image_urls + 旧字段 + 去重
                    foreach ($record->display_image_paths as $path) {
                        $scanned++;

                        $thumb = RecycleThumbnail::thumbRelativePath($path);
                        if ($thumb === null) {
                            $skipped++; // 外链图或不支持的目录/扩展名
                            continue;
                        }
                        if ($disk->exists($thumb)) {
                            $skipped++; // 已存在
                            continue;
                        }
                        if (! $disk->exists(ltrim($path, '/'))) {
                            $skipped++; // 原图缺失
                            $this->warn("  原图缺失，跳过：{$path}");
                            continue;
                        }

                        if ($dryRun) {
                            $this->line("  [dry-run] 将生成：{$path} -> {$thumb}");
                            $skipped++;
                            continue;
                        }

                        $result = RecycleThumbnail::generate($path);
                        if ($result) {
                            $success++;
                            $this->line("  ✓ {$path}");
                        } else {
                            $failed++;
                            $this->error("  ✗ {$path}（生成失败，详见日志）");
                        }
                    }
                }
            });

        $this->newLine();
        $this->info(sprintf(
            '扫描图片 %d 张：成功 %d，跳过 %d（已存在/外链/不支持/原图缺失%s），失败 %d',
            $scanned,
            $success,
            $skipped,
            $dryRun ? '/dry-run' : '',
            $failed
        ));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
