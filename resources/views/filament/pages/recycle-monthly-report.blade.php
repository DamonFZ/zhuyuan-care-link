@php
    $stats = $this->monthlyStats();
    $totals = $stats['totals'];
    $yearOptions = $this->yearOptions();
    $userOptions = $this->userOptions();
    $userLabel = $this->userLabel();

    $fmt = static fn ($v) => is_numeric($v) ? number_format((float) $v, 2) : '-';
@endphp

{{-- Livewire 要求组件视图只有一个根元素，故用外层 div 包裹全部内容 --}}
<div class="space-y-6">

{{-- 顶部筛选栏 --}}
<x-filament::card>
    <div class="flex flex-wrap items-end gap-4">
        <div class="flex flex-col gap-1">
            <label for="recycle-report-year" class="text-sm font-medium text-gray-700 dark:text-gray-200">年份</label>
            <select
                id="recycle-report-year"
                wire:model.live="year"
                class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 shadow-sm focus:border-primary-500 focus:ring-1 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
            >
                @foreach ($yearOptions as $y)
                    <option value="{{ $y }}">{{ $y }} 年</option>
                @endforeach
            </select>
        </div>

        <div class="flex flex-col gap-1">
            <label for="recycle-report-user" class="text-sm font-medium text-gray-700 dark:text-gray-200">回收人员</label>
            <select
                id="recycle-report-user"
                wire:model.live="userId"
                class="min-w-[10rem] rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 shadow-sm focus:border-primary-500 focus:ring-1 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
            >
                <option value="">{{ \App\Support\RecycleMonthlyStats::ALL_LABEL }}</option>
                @foreach ($userOptions as $id => $name)
                    <option value="{{ $id }}">{{ $name }}</option>
                @endforeach
            </select>
        </div>

        <div class="ml-auto text-sm text-gray-500 dark:text-gray-400">
            当前口径：<span class="font-medium text-gray-700 dark:text-gray-200">{{ $stats['year'] }} 年 · {{ $userLabel }}</span>
        </div>
    </div>
</x-filament::card>

{{-- 年度核心指标卡片 --}}
<div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
    <x-filament::card>
        <div class="text-sm font-medium text-gray-500 dark:text-gray-400">年度累计回收量</div>
        <div class="mt-2 text-2xl font-bold text-gray-900 dark:text-white">{{ $fmt($totals['weight']) }} <span class="text-sm font-normal text-gray-500 dark:text-gray-400">kg</span></div>
    </x-filament::card>

    <x-filament::card>
        <div class="text-sm font-medium text-gray-500 dark:text-gray-400">年度累计支出</div>
        <div class="mt-2 text-2xl font-bold text-gray-900 dark:text-white">{{ $fmt($totals['amount']) }} <span class="text-sm font-normal text-gray-500 dark:text-gray-400">元</span></div>
    </x-filament::card>

    <x-filament::card>
        <div class="text-sm font-medium text-gray-500 dark:text-gray-400">年度回收笔数</div>
        <div class="mt-2 text-2xl font-bold text-gray-900 dark:text-white">{{ number_format($totals['count']) }} <span class="text-sm font-normal text-gray-500 dark:text-gray-400">笔</span></div>
    </x-filament::card>

    <x-filament::card>
        <div class="text-sm font-medium text-gray-500 dark:text-gray-400">年度平均单价</div>
        <div class="mt-2 text-2xl font-bold text-gray-900 dark:text-white">{{ $fmt($totals['avg_price']) }} <span class="text-sm font-normal text-gray-500 dark:text-gray-400">元/kg</span></div>
    </x-filament::card>
</div>

{{-- 12 个月明细二维表 --}}
<x-filament::card>
    <div class="overflow-x-auto">
        <table class="w-full border-collapse text-sm">
            <thead>
                <tr class="bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200">
                    <th class="border-b border-gray-200 px-4 py-3 text-left font-semibold dark:border-gray-700">月份</th>
                    <th class="border-b border-gray-200 px-4 py-3 text-right font-semibold dark:border-gray-700">回收笔数</th>
                    <th class="border-b border-gray-200 px-4 py-3 text-right font-semibold dark:border-gray-700">累计回收量(kg)</th>
                    <th class="border-b border-gray-200 px-4 py-3 text-right font-semibold dark:border-gray-700">累计支出(元)</th>
                    <th class="border-b border-gray-200 px-4 py-3 text-right font-semibold dark:border-gray-700">平均单价(元/kg)</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($stats['months'] as $row)
                    <tr class="@if ($loop->even) bg-gray-50 dark:bg-gray-900/40 @endif">
                        <td class="border-b border-gray-100 px-4 py-3 text-gray-900 dark:border-gray-800 dark:text-gray-100">{{ $row['month'] }}</td>
                        <td class="border-b border-gray-100 px-4 py-3 text-right tabular-nums text-gray-900 dark:border-gray-800 dark:text-gray-100">{{ $row['count'] }}</td>
                        <td class="border-b border-gray-100 px-4 py-3 text-right tabular-nums text-gray-900 dark:border-gray-800 dark:text-gray-100">{{ number_format($row['weight'], 2) }}</td>
                        <td class="border-b border-gray-100 px-4 py-3 text-right tabular-nums text-gray-900 dark:border-gray-800 dark:text-gray-100">{{ number_format($row['amount'], 2) }}</td>
                        <td class="border-b border-gray-100 px-4 py-3 text-right tabular-nums text-gray-900 dark:border-gray-800 dark:text-gray-100">
                            {{ $row['avg_price'] === null ? '-' : number_format($row['avg_price'], 2) }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr class="bg-amber-50 font-bold text-gray-900 dark:bg-amber-900/20 dark:text-amber-100">
                    <td class="border-t border-gray-200 px-4 py-3 dark:border-gray-700">年度合计</td>
                    <td class="border-t border-gray-200 px-4 py-3 text-right tabular-nums dark:border-gray-700">{{ number_format($totals['count']) }}</td>
                    <td class="border-t border-gray-200 px-4 py-3 text-right tabular-nums dark:border-gray-700">{{ number_format($totals['weight'], 2) }}</td>
                    <td class="border-t border-gray-200 px-4 py-3 text-right tabular-nums dark:border-gray-700">{{ number_format($totals['amount'], 2) }}</td>
                    <td class="border-t border-gray-200 px-4 py-3 text-right tabular-nums dark:border-gray-700">
                        {{ $totals['avg_price'] === null ? '-' : number_format($totals['avg_price'], 2) }}
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
</x-filament::card>

</div>
{{-- /单根元素包裹 --}}
