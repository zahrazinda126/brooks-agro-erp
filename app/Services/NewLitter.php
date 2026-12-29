<?php

namespace App\Services;

use App\Models\InventoryItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * New litter in bags, from the order to the house floor. Bags are not labelled, so the oldest bags
 * are taken to leave the store first, and the bags sent to a house first are taken to be laid first.
 */
class NewLitter
{
    public const CODE_PREFIX = 'LITTER-';

    /** type => [stock code, name] */
    public const TYPES = ['husks' => ['LITTER-HUSKS', 'Husks'], 'shavings' => ['LITTER-SHAVINGS', 'Wood shavings']];

    public static function number(int $id): string
    {
        return 'LO-'.str_pad((string) $id, 4, '0', STR_PAD_LEFT);
    }

    /** The store item, made in the Farm Supplies Store the first time it is needed. */
    public static function item(string $type, int $userId): InventoryItem
    {
        [$code, $name] = self::TYPES[$type];

        return InventoryItem::firstOrCreate(['code' => $code], ['inventory_store_id' => self::storeId(), 'name' => 'New litter: '.strtolower($name),
            'category' => 'supplies', 'unit' => 'bag', 'reorder_level' => 0, 'default_location' => 'Main Store', 'created_by' => $userId]);
    }

    public static function storeId(): ?int
    {
        return DB::table('inventory_stores')->where('code', 'farm')->value('id');
    }

    /** Bags in the store now, by type. */
    public static function inStore(): array
    {
        $ids = DB::table('inventory_items')->whereIn('code', array_column(self::TYPES, 0))->pluck('id', 'code');

        return array_map(fn ($type) => isset($ids[$type[0]]) ? InventoryStock::itemBalance((int) $ids[$type[0]]) : 0.0, self::TYPES);
    }

    /** Bags Finance may still buy for an order. */
    public static function leftToBuy(object $order): float
    {
        return max(0, $order->bags - (float) self::receipts()->where('m.litter_order_id', $order->id)->sum('t.quantity'));
    }

    private static function receipts()
    {
        return DB::table('inventory_movements as m')->join('financial_transactions as t', 't.id', '=', 'm.financial_transaction_id')->whereNotNull('m.litter_order_id');
    }

    /** Bags laid in houses, from attendants and from farm tasks. */
    private static function laid(): Collection
    {
        return DB::table('poultry_house_reports')->where('report_type', 'litter_laid')->whereIn('verification_status', ['approved', 'submitted'])
            ->get(['poultry_house_id as house', 'reported_on as day', 'quantity', 'verification_status as status'])
            ->concat(DB::table('farm_task_entries')->whereIn('farm_task_type_id', DB::table('farm_task_types')->where('litter_step', 'laid')->select('id'))
                ->whereIn('verification_status', ['approved', 'submitted'])->get(['poultry_house_id as house', 'done_on as day', 'quantity', 'verification_status as status']))
            ->sortBy('day')->values();
    }

    /** Every bag that left the store, matched to its order and to what was laid. */
    private static function pieces(Collection $laid): array
    {
        $pieces = [];
        $moves = DB::table('inventory_movements as m')->join('inventory_items as i', 'i.id', '=', 'm.inventory_item_id')
            ->whereIn('i.code', array_column(self::TYPES, 0))->where('m.receipt_status', 'confirmed')
            ->orderBy('m.movement_date')->orderBy('m.id')->get(['m.inventory_item_id', 'm.movement_type', 'm.quantity', 'm.poultry_house_id', 'm.litter_order_id', 'm.movement_date']);
        foreach ($moves->groupBy('inventory_item_id') as $rows) {
            $in = $rows->whereIn('movement_type', ['received', 'adjustment_in'])->map(fn ($m) => (object) ['order' => $m->litter_order_id, 'left' => (float) $m->quantity])->values();
            $out = $rows->whereIn('movement_type', ['issued', 'farm_use', 'wastage', 'adjustment_out'])->map(fn ($m) => (object) [
                'house' => $m->poultry_house_id, 'day' => $m->movement_date, 'left' => (float) $m->quantity, 'lost' => in_array($m->movement_type, ['wastage', 'adjustment_out'], true)])->values();
            // Bags brought back cancel the latest bags sent to the same place.
            foreach ($rows->where('movement_type', 'return') as $back) {
                $quantity = (float) $back->quantity;
                foreach ($out->reverse() as $sent) {
                    if ($sent->lost || $sent->house !== $back->poultry_house_id) continue;
                    $take = min($quantity, $sent->left);
                    $sent->left -= $take;
                    $quantity -= $take;
                }
            }
            foreach ($out as $sent) {
                foreach ($in as $receipt) {
                    $take = min($sent->left, $receipt->left);
                    if ($take <= 0) continue;
                    $receipt->left -= $take;
                    $sent->left -= $take;
                    $pieces[] = (object) ['order' => $receipt->order, 'house' => $sent->house, 'day' => $sent->day, 'lost' => $sent->lost, 'bags' => $take, 'laid' => 0.0];
                }
            }
        }
        usort($pieces, fn ($a, $b) => $a->day <=> $b->day);
        foreach ($laid->where('status', 'approved') as $row) {
            $quantity = (float) $row->quantity;
            foreach ($pieces as $piece) {
                if ($piece->lost || ! $piece->house || (int) $piece->house !== (int) $row->house) continue;
                $take = min($quantity, $piece->bags - $piece->laid);
                $piece->laid += $take;
                $quantity -= $take;
            }
        }

        return $pieces;
    }

    /** Orders with how many bags reached each step and who each one waits for. */
    public static function orders(): Collection
    {
        $pieces = collect(self::pieces(self::laid()))->whereNotNull('order')->groupBy('order');
        $receipts = self::receipts()->get(['m.id', 'm.litter_order_id', 'm.receipt_status', 'm.quantity', 't.quantity as bought', 't.counterparty', 't.amount', 'm.movement_date'])->groupBy('litter_order_id');

        return DB::table('litter_orders as o')->join('users as u', 'u.id', '=', 'o.ordered_by')->leftJoin('users as d', 'd.id', '=', 'o.decided_by')
            ->orderByDesc('o.id')->limit(200)->get(['o.*', 'u.name as orderer', 'd.name as decider'])->map(function ($order) use ($pieces, $receipts) {
                $mine = $receipts->get($order->id, collect());
                $arrived = $mine->where('receipt_status', 'confirmed');
                $out = $pieces->get($order->id, collect());
                $order->number = self::number($order->id);
                $order->receipts = $mine;
                $order->bought = (float) $mine->sum('bought');
                $order->received = (float) $arrived->sum('quantity');
                $order->short = (float) $arrived->sum('bought') - $order->received;
                $order->sent = (float) $out->where('lost', false)->whereNotNull('house')->sum('bags');
                $order->elsewhere = (float) $out->where('lost', false)->whereNull('house')->sum('bags');
                $order->lost = (float) $out->where('lost', true)->sum('bags');
                $order->laid = (float) $out->sum('laid');
                $order->left = round($order->received - $order->sent - $order->elsewhere - $order->lost, 2);
                $order->step = self::step($order, $mine->where('receipt_status', 'pending')->isNotEmpty());

                return $order;
            });
    }

    /** [status colour, what it waits for] */
    private static function step(object $order, bool $onTheWay): array
    {
        $bags = fn ($n) => \App\Support\MixedFeedStock::kg((float) $n).((float) $n === 1.0 ? ' bag' : ' bags');

        return match (true) {
            $order->status === 'waiting' => ['pending', 'Waiting for Finance to approve'],
            $order->status === 'rejected' => ['rejected', 'Refused'],
            $order->status === 'cancelled' => ['inactive', 'Cancelled'],
            ! $order->bought => ['pending', 'Approved, waiting for Finance to buy'],
            $onTheWay => ['pending', 'Bought, waiting for the store to receive'],
            $order->left > 0 => ['approved', $bags($order->left).' in the store'],
            $order->sent > $order->laid => ['pending', $bags($order->sent - $order->laid).' sent, not laid yet'],
            $order->bought < $order->bags => ['pending', $bags($order->bags - $order->bought).' not bought yet'],
            default => ['approved', 'Finished'],
        };
    }

    /** For each house: when old litter went out, when new litter went in, and what was sent but not laid. */
    public static function houses(): Collection
    {
        $laid = self::laid();
        $sent = collect(self::pieces($laid))->where('lost', false)->whereNotNull('house')->groupBy('house');
        $removed = LitterStock::reports()->where('verification_status', 'approved')->get(['poultry_house_id as house', 'reported_on as day'])
            ->concat(LitterStock::tasks()->where('verification_status', 'approved')->get(['poultry_house_id as house', 'done_on as day']))->groupBy('house')->map(fn ($rows) => substr($rows->max('day'), 0, 10));

        return DB::table('poultry_houses')->where('is_active', true)->get(['id', 'house_number'])->sortBy('house_number', SORT_NATURAL)->map(function ($house) use ($laid, $sent, $removed) {
            $mine = $laid->where('house', $house->id);
            $approved = $mine->where('status', 'approved');
            $out = $removed->get($house->id);
            // The litter on the floor now is what was laid since the last removal.
            $current = $approved->filter(fn ($row) => ! $out || substr($row->day, 0, 10) >= $out);
            $since = $current->isEmpty() ? null : Carbon::parse($current->min('day'));

            return (object) ['house' => $house->house_number, 'removed' => $out ? Carbon::parse($out) : null, 'since' => $since,
                'days' => $since ? (int) $since->copy()->startOfDay()->diffInDays(today()) : null, 'bags' => (float) $current->sum('quantity'),
                'waiting' => (float) $mine->where('status', 'submitted')->sum('quantity'),
                // Below zero: more was laid than the store recorded sending.
                'unlaid' => (float) $sent->get($house->id, collect())->sum('bags') - (float) $approved->sum('quantity')];
        })->values();
    }
}
