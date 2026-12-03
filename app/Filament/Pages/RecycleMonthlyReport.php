<?php

namespace App\Filament\Pages;

use App\Support\RecycleMonthlyReportExporter;
use App\Support\RecycleMonthlyStats;
use Filament\Actions;
use Filament\Pages\Page;

/**
 * 【机构内部回收员工】回收记录「月度统计报表」自定义页面。
 *
 * ⚠️ 业务隔离：仅统计 recycle_records 表，与居民回收、回收箱巡检无关。
 *
 * 功能：
 *   - 顶部年份 / 回收人员筛选（Livewire 响应式联动，变更即刷新报表）；
 *   - 年度核心指标卡片 + 12 个月明细二维表 + 年度合计行；
 *   - 右上角「导出报表 Excel」同步下载，内容与当前筛选一致。
 */
class RecycleMonthlyReport extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationLabel = '回收统计报表';

    protected static ?string $title = '回收统计报表';

    protected static ?string $navigationGroup = '回收业务';

    /** 紧跟在「回收箱巡检」(sort=3) 之后 */
    protected static ?int $navigationSort = 4;

    protected static string $view = 'filament.pages.recycle-monthly-report';

    protected static ?string $slug = 'recycle-monthly-report';

    /** 筛选年份，默认当前年份 */
    public int $year;

    /** 筛选回收人员，null 表示全部人员 */
    public ?int $userId = null;

    public function mount(): void
    {
        $this->year = (int) now()->format('Y');
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('export')
                ->label('导出报表 Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('success')
                ->action(fn () => app(RecycleMonthlyReportExporter::class)->download(
                    (int) $this->year,
                    $this->resolvedUserId(),
                )),
        ];
    }

    /** 当前生效的人员筛选（空字符串/未填 → null，即全部人员）。 */
    private function resolvedUserId(): ?int
    {
        return filled($this->userId) ? (int) $this->userId : null;
    }

    /** 年份下拉选项（供 Blade 渲染）。 */
    public function yearOptions(): array
    {
        return RecycleMonthlyStats::availableYears();
    }

    /** 回收人员下拉选项（供 Blade 渲染）。 */
    public function userOptions(): array
    {
        return RecycleMonthlyStats::userOptions();
    }

    /** 当前筛选下的 12 个月统计 + 年度合计（供 Blade 渲染与导出共用）。 */
    public function monthlyStats(): array
    {
        return RecycleMonthlyStats::aggregate((int) $this->year, $this->resolvedUserId());
    }

    /** 当前人员筛选的展示文案（标题/导出文件名用）。 */
    public function userLabel(): string
    {
        return RecycleMonthlyStats::userLabel($this->resolvedUserId());
    }
}
