<?php

namespace App\Filament\Resources\RecycleRecordResource\Pages;

use App\Filament\Resources\RecycleRecordResource;
use App\Support\RecycleRecordExporter;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\Pages\ListRecords;

class ListRecycleRecords extends ListRecords
{
    protected static string $resource = RecycleRecordResource::class;

    /**
     * 「导出包含图片」开关，默认关闭。
     *
     * 点击「导出 Excel」时弹出的导出选项弹窗中以同名 Checkbox 呈现（默认不勾选），
     * 其值通过 $data['includeImages'] 传入导出器；这里保留为页面属性以便默认值与状态对齐。
     */
    public bool $includeImages = false;

    protected function getHeaderActions(): array
    {
        return [
            // 导出当前筛选/搜索/排序命中的全部记录，同步生成并直接下载（不依赖队列）
            Actions\Action::make('export')
                ->label('导出 Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('success')
                ->modalHeading('导出选项')
                ->modalSubmitActionLabel('开始导出')
                ->form([
                    Forms\Components\Checkbox::make('includeImages')
                        ->label('导出包含图片（嵌入现场照片，导出较慢）')
                        ->default(fn (): bool => $this->includeImages)
                        ->live(),
                ])
                ->action(function (array $data) {
                    // getFilteredTableQuery() 只含筛选+搜索；getFilteredSortedTableQuery() 额外叠加了分组与排序，
                    // 确保导出顺序与用户在表格上看到的一致，而不是无脑全表导出。
                    return app(RecycleRecordExporter::class)
                        ->downloadQuery(
                            $this->getFilteredSortedTableQuery(),
                            (bool) ($data['includeImages'] ?? false),
                        );
                }),
            Actions\CreateAction::make(),
        ];
    }
}
