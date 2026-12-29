<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Poultry litter in bags: approved collections − sales + returns − bags used by the farm.
 * Farm use comes off as soon as it is recorded; only a cancelled record puts the bags back.
 */
class LitterStock
{
    public const PRODUCT = 'MANURE-POULTRY-BAG';

    public static function productId(): ?int
    {
        return DB::table('sale_products')->where('code', self::PRODUCT)->value('id');
    }

    /** Bags attendants recorded for their houses. */
    public static function reports(): Builder
    {
        return DB::table('poultry_house_reports')->where('report_type', 'litter');
    }

    /** Bags other people recorded through a farm task. */
    public static function tasks(): Builder
    {
        return DB::table('farm_task_entries')
            ->whereIn('farm_task_type_id', DB::table('farm_task_types')->where('sale_product_id', self::productId())->select('id'));
    }

    public static function uses(): Builder
    {
        return DB::table('litter_farm_uses')->where('litter_farm_uses.status', '!=', 'cancelled');
    }

    public static function soldLines(): Builder
    {
        return DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')
            ->where('sales.status', '!=', 'void')->where('sale_lines.product_id', self::productId());
    }

    private static function returnedLines(): Builder
    {
        return self::soldLines()->join('sales_returns', 'sales_returns.sale_line_id', '=', 'sale_lines.id');
    }

    /** Bags collected (approved), sold and used, for the chosen dates or since the beginning. */
    public static function totals(?string $from = null, ?string $to = null): array
    {
        $sum = fn (Builder $query, string $date, string $amount) => (float) $query
            ->when($from, fn ($q) => $q->whereDate($date, '>=', $from))->when($to, fn ($q) => $q->whereDate($date, '<=', $to))->sum($amount);

        return [
            'collected' => $sum(self::reports()->where('verification_status', 'approved'), 'reported_on', 'quantity')
                + $sum(self::tasks()->where('verification_status', 'approved'), 'done_on', 'quantity'),
            'sold' => $sum(self::soldLines(), 'sales.sale_date', 'sale_lines.quantity') - $sum(self::returnedLines(), 'sales_returns.returned_on', 'sales_returns.quantity'),
            'used' => $sum(self::uses(), 'used_on', 'bags'),
        ];
    }

    /** Bags left now. */
    public static function balance(): float
    {
        $all = self::totals();

        return round($all['collected'] - $all['sold'] - $all['used'], 2);
    }

    /** One row per house: bags approved, bags waiting for the supervisor, and the weight where it was given. */
    public static function byHouse(string $from, string $to): Collection
    {
        $rows = self::reports()->whereDate('reported_on', '>=', $from)->whereDate('reported_on', '<=', $to)
            ->get(['poultry_house_id', 'quantity', 'weight_kg', 'verification_status'])
            ->concat(self::tasks()->whereDate('done_on', '>=', $from)->whereDate('done_on', '<=', $to)
                ->get(['poultry_house_id', 'quantity', 'verification_status']));
        $names = DB::table('poultry_houses')->pluck('house_number', 'id');

        return $rows->whereIn('verification_status', ['approved', 'submitted'])->groupBy('poultry_house_id')->map(fn ($house, $id) => [
            'house' => $names[$id] ?? 'House not stated',
            'bags' => (float) $house->where('verification_status', 'approved')->sum('quantity'),
            'waiting' => (float) $house->where('verification_status', 'submitted')->sum('quantity'),
            'weight' => (float) $house->where('verification_status', 'approved')->sum(fn ($row) => $row->weight_kg ?? 0),
        ])->sortBy('house', SORT_NATURAL)->values();
    }
}
