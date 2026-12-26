<?php

namespace App\Services\Warehouse;

use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\StockMovement;
use App\Models\WarehouseStock;
use App\Services\Material\StockMovementService;
use Illuminate\Support\Facades\DB;

/**
 * Keeps materials.stock_quantity in step with the per-warehouse balances (#212).
 *
 * Two views of the same stock exist: the global quantity that allocation, MRP and
 * the shortage reports read, and the per-warehouse balances warehousing works
 * with. Anything that sets warehouse balances from outside (an ERP snapshot, an
 * ERP lot list) must re-derive the global figure, or the two drift apart and an
 * issue posted later drives the global quantity negative while the warehouse
 * still shows stock.
 *
 * A warehouse balance still holds the material running batches have taken until
 * their consumption is booked, while the global quantity does not, so what they
 * have taken and not yet booked is left out.
 *
 * The difference is booked as an `adjustment` in the stock_movements ledger
 * rather than written silently, so the jump has an audit trail.
 */
class MaterialStockReconciler
{
    public function __construct(private StockMovementService $stockMovements) {}

    public function reconcile(int $materialId): void
    {
        DB::transaction(function () use ($materialId) {
            // Locked before the sum is taken: two concurrent syncs would otherwise
            // compute their delta from the same stale stock_quantity and apply both,
            // leaving the global figure adrift from the warehouse totals.
            $material = Material::where('id', $materialId)->lockForUpdate()->first();

            if (! $material) {
                return;
            }

            $delta = round($this->stockFromWarehouses($materialId) - (float) $material->stock_quantity, 4);

            if (abs($delta) < 0.00005) {
                $material->update(['last_stock_sync_at' => now()]);

                return;
            }

            $this->stockMovements->record(
                material: $material,
                movementType: StockMovement::TYPE_ADJUSTMENT,
                signedQuantity: $delta,
                sourceType: StockMovement::SOURCE_ERP_SYNC,
                reason: __('ERP stock sync'),
            );

            $material->update(['last_stock_sync_at' => now()]);
        });
    }

    /**
     * The warehouse total less what open orders have taken and not booked: by
     * running batches, or by finished ones that had no warehouse to book it at.
     * Using more than was given counts too, unless it is already booked, and so
     * off the warehouse total. A correction made while the Warehouses module is
     * off leaves more booked than taken, so this never goes below 0.
     *
     * One statement on purpose. Booking consumption changes a balance and the
     * allocation together, without locking the material: read one after the
     * other, the two sums could come from before and after it.
     */
    private function stockFromWarehouses(int $materialId): float
    {
        // MaterialAllocation::takenQuantity(), in SQL.
        $taken = "(CASE WHEN status = '".MaterialAllocation::STATUS_CONSUMED."' OR consumed_qty + scrap_qty > allocated_qty"
            .' THEN consumed_qty + scrap_qty ELSE allocated_qty END)';
        $sums = Material::whereKey($materialId)
            // Bulk rows only: lot rows are a breakdown of the same stock.
            ->selectSub(WarehouseStock::where('material_id', $materialId)->whereNull('material_lot_id')
                ->selectRaw('COALESCE(SUM(quantity), 0)'), 'balance')
            ->selectSub(MaterialAllocation::takenByOpenOrders()->where('material_id', $materialId)
                // Bookings are kept to four decimals; less than that is rounding.
                ->selectRaw("COALESCE(SUM(CASE WHEN {$taken} - location_deducted_qty >= 0.00005 THEN {$taken} - location_deducted_qty ELSE 0 END), 0)"), 'unbooked')
            ->toBase()->first();

        return round((float) $sums->balance - (float) $sums->unbooked, 4);
    }

    /** @param  iterable<int>  $materialIds */
    public function reconcileMany(iterable $materialIds): void
    {
        foreach ($materialIds as $materialId) {
            $this->reconcile($materialId);
        }
    }
}
