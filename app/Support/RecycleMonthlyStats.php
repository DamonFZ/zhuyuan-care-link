<?php

namespace App\Support;

use App\Models\RecycleRecord;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 【机构内部回收员工】回收记录「月度统计」数据聚合。
 *
 * ⚠️ 业务隔离：仅查询 recycle_records 表，与居民回收（recycling_orders）、
 *   回收箱巡检（recycle_bin_inspections）完全无关。
 *
 * 设计要点：
 *   - 跨数据库兼容：不硬编码仅 MySQL 可用的 DATE_FORMAT。
 *     取数用 whereBetween 字符串区间（MySQL/SQLite 均支持），
 *     月份拆分在 PHP 侧用 Carbon 完成；年份去重按驱动选择 YEAR()/strftime()。
 *   - 指标计算出口统一：avgPrice() 同时服务于各月明细与年度合计，
 *     保证「明细为 -、合计也为 -」的口径一致（回收量为 0 时返回 null）。
 *   - 无记录月份补 0，确保二维表始终 12 行整齐展示。
 */
class RecycleMonthlyStats
{
    /** 默认「全部人员」的展示文案 */
    public const ALL_LABEL = '全部人员';

    /**
     * 聚合指定年份（及可选人员）的 12 个月统计。
     *
     * @return array{
     *     year:int,
     *     months:array<int, array{month:string,count:int,weight:float,amount:float,avg_price:?float}>,
     *     totals:array{count:int,weight:float,amount:float,avg_price:?float}
     * }
     */
    public static function aggregate(int $year, ?int $userId = null): array
    {
        // 取该年精简字段：用 whereBetween 字符串区间，跨 MySQL/SQLite 兼容
        $query = RecycleRecord::query()
            ->whereBetween('created_at', [
                "{$year}-01-01 00:00:00",
                "{$year}-12-31 23:59:59",
            ])
            ->select(['created_at', 'weight', 'amount']);

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $records = $query->get();

        // 初始化 12 个月（无记录月份自动为 0）
        $buckets = [];
        for ($m = 1; $m <= 12; $m++) {
            $buckets[$m] = ['count' => 0, 'weight' => 0.0, 'amount' => 0.0];
        }

        foreach ($records as $record) {
            // created_at 由 Eloquent 自动转为 Carbon
            $month = (int) ($record->created_at instanceof Carbon
                ? $record->created_at->format('m')
                : Carbon::parse($record->created_at)->format('m'));

            if (! isset($buckets[$month])) {
                continue;
            }

            $buckets[$month]['count']++;
            $buckets[$month]['weight'] += (float) ($record->weight ?? 0);
            // amount 为 null 时按 0 计入（等价 SQL 的 SUM(COALESCE(amount, 0))）
            $buckets[$month]['amount'] += (float) ($record->amount ?? 0);
        }

        $months = [];
        $totCount = 0;
        $totWeight = 0.0;
        $totAmount = 0.0;

        for ($m = 1; $m <= 12; $m++) {
            $b = $buckets[$m];
            $months[] = [
                'month'     => sprintf('%d-%02d', $year, $m),
                'count'     => $b['count'],
                'weight'    => round($b['weight'], 2),
                'amount'    => round($b['amount'], 2),
                'avg_price' => self::avgPrice($b['amount'], $b['weight']),
            ];
            $totCount += $b['count'];
            $totWeight += $b['weight'];
            $totAmount += $b['amount'];
        }

        return [
            'year'   => $year,
            'months' => $months,
            'totals' => [
                'count'     => $totCount,
                'weight'    => round($totWeight, 2),
                'amount'    => round($totAmount, 2),
                'avg_price' => self::avgPrice($totAmount, $totWeight),
            ],
        ];
    }

    /**
     * 平均单价（元/kg）= 累计支出 / 累计回收量，保留 2 位小数；
     * 回收量为 0 时返回 null（前端/导出统一显示为「-」）。
     * 明细与年度合计共用此出口，保证口径一致。
     */
    public static function avgPrice(float $amount, float $weight): ?float
    {
        if ($weight <= 0) {
            return null;
        }

        return round($amount / $weight, 2);
    }

    /**
     * 年份下拉选项：合并数据库已有记录的年份与当前年份，倒序排列。
     *
     * @return int[]
     */
    public static function availableYears(): array
    {
        $driver = DB::connection()->getDriverName();
        $yearExpr = $driver === 'sqlite' ? "strftime('%Y', created_at)" : 'YEAR(created_at)';

        $years = DB::table('recycle_records')
            ->selectRaw("{$yearExpr} as year")
            ->whereNotNull('created_at')
            ->distinct()
            ->pluck('year')
            ->map(static fn ($y): int => (int) $y)
            ->all();

        $years[] = (int) now()->format('Y');
        $years = array_values(array_unique($years));
        rsort($years);

        return $years;
    }

    /**
     * 回收人员下拉选项：在 recycle_records 中有记录的员工（id => 姓名）。
     *
     * @return array<int, string>
     */
    public static function userOptions(): array
    {
        $ids = RecycleRecord::query()
            ->whereNotNull('user_id')
            ->select('user_id')
            ->distinct()
            ->pluck('user_id')
            ->all();

        if (empty($ids)) {
            return [];
        }

        return User::query()
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** 人员筛选的展示文案（用于报表标题与导出文件名）。 */
    public static function userLabel(?int $userId): string
    {
        if ($userId === null) {
            return self::ALL_LABEL;
        }

        return User::query()->where('id', $userId)->value('name') ?? self::ALL_LABEL;
    }
}
