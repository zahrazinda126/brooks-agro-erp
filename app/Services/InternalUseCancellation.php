<?php

namespace App\Services;

use App\Models\AnimalGroup;
use App\Models\AuditLog;
use App\Models\FinancialTransaction;
use App\Models\PoultryHouse;
use App\Models\Sale;
use App\Models\SaleProduct;
use App\Models\SalesReturn;

/**
 * Undo farm products taken for internal use when Finance or the CEO rejects the request.
 *
 * Stock leaves when the request is entered, so a rejection has to put it back. The sale is
 * marked void: egg, bird and task-product stock is worked out from sales that are not void.
 */
class InternalUseCancellation
{
    public function cancel(Sale $sale, string $reason, int $userId): void
    {
        if (! $sale->is_staff_consumption || $sale->status === 'void') return;

        foreach ($sale->lines()->get() as $line) {
            $returned = (float) SalesReturn::where('sale_line_id', $line->id)->sum('quantity');
            $product = $line->product_id ? SaleProduct::lockForUpdate()->find($line->product_id) : null;
            if ($product && $product->stock_quantity !== null) {
                $product->increment('stock_quantity', max(0, (float) $line->quantity - $returned));
            }
            if ($line->animal_group_id) $this->returnBirds($sale, $line->animal_group_id, $line->poultry_house_id, (int) $line->quantity);
        }

        FinancialTransaction::where('reference', $sale->invoice_number)->where('transaction_category', 'internal_product_use')
            ->whereNull('reversed_at')->whereNull('reversal_of_id')->get()
            ->each(fn (FinancialTransaction $entry) => $entry->reverseEntry('Internal use rejected: '.$reason, $userId));

        $sale->update(['status' => 'void']);
        AuditLog::record('internal_use_cancelled', $sale, $sale->invoice_number.' was rejected: stock put back and its expense reversed.', null, ['reason' => $reason], 'sales');
    }

    private function returnBirds(Sale $sale, int $batchId, ?int $houseId, int $birds): void
    {
        $batch = AnimalGroup::lockForUpdate()->find($batchId);
        if (! $batch) return;
        $batch->increment('current_quantity', $birds);
        $batch->decrement('total_sold', $birds);

        // Taking the last birds empties a house, so an empty house takes its batch back.
        $house = $houseId ? PoultryHouse::lockForUpdate()->find($houseId) : null;
        if ($batch->isActive() && $house && (! $house->animal_group_id || $house->animal_group_id === $batch->id)) {
            $house->update(['animal_group_id' => $batch->id, 'bird_quantity' => $house->bird_quantity + $birds]);
            return;
        }
        AuditLog::record('birds_need_a_house', $batch, "{$birds} birds from rejected {$sale->invoice_number} are back in {$batch->code}, but their old house is no longer available.", null, null, 'batches');
    }
}
