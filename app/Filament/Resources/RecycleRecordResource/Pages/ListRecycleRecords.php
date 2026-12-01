<?php

namespace App\Filament\Resources\RecycleRecordResource\Pages;

use App\Filament\Resources\RecycleRecordResource;
use App\Support\RecycleRecordExporter;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListRecycleRecords extends ListRecords
{
    protected static string $resource = RecycleRecordResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // 导出当前筛选/搜索/排序命中的全部记录，同步生成并直接下载（不依赖队列）
            Actions\Action::make('export')
                ->label('导出 Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('success')
                ->action(function () {
                    // getFilteredTableQuery() 只含筛选+搜索；getFilteredSortedTableQuery() 额外叠加了分组与排序，
                    // 确保导出顺序与用户在表格上看到的一致，而不是无脑全表导出。
                    return app(RecycleRecordExporter::class)
                        ->downloadQuery($this->getFilteredSortedTableQuery());
                }),
            Actions\CreateAction::make(),
        ];
    }
}
