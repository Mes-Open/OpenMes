<?php

namespace App\Services\Material;

use App\Models\AllocationLotPick;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\MaterialAllocation;
use App\Models\StockMovement;
use App\Models\WorkOrder;
use App\Support\Proportion;
use Illuminate\Database\Eloquent\Builder;

/**
 * Material open orders have taken, which a figure from another system still
 * includes: it learns what an order used only once the order is finished. That
 * covers the order's finished and cancelled batches as well as the running ones.
 *
 * "Taken" is what is off the available stock. "Booked" is the part of it that
 * is also off a warehouse's balance, which only happens when the consumption is
 * booked.
 *
 * When a finished order is reopened, only batches that end after that count:
 * the ERP knows about the others.
 *
 * Read these with the row the result is written to locked, so nothing is taken
 * or booked between the two.
 */
class OpenOrderUsage
{
    /** What open orders have taken of a material. */
    public function taken(int $materialId): float
    {
        return (float) MaterialAllocation::takenByOpenOrders()
            ->where('material_id', $materialId)
            ->get()
            ->sum(fn (MaterialAllocation $allocation) => $allocation->takenQuantity());
    }

    /** What open orders have booked off one warehouse's balance of a material. */
    public function bookedAt(int $warehouseId, int $materialId): float
    {
        $batches = Batch::query()
            ->whereHas('workOrder', fn (Builder $order) => $order->whereNotIn('status', WorkOrder::TERMINAL_STATUSES))
            ->whereNotIn('id', MaterialAllocation::knownToErp()->where('material_id', $materialId)->select('batch_id'))
            ->select('id');

        // The movements themselves: an allocation can be booked off several
        // warehouses, and a correction down is a movement back.
        return -(float) StockMovement::query()
            ->where('warehouse_id', $warehouseId)
            ->where('material_id', $materialId)
            ->whereIn('movement_type', [StockMovement::TYPE_CONSUME, StockMovement::TYPE_RETURN])
            ->where(fn (Builder $source) => $source
                ->where(fn (Builder $batch) => $batch
                    ->where('source_type', StockMovement::SOURCE_BATCH)
                    ->whereIn('source_id', $batches))
                ->orWhere(fn (Builder $step) => $step
                    ->where('source_type', StockMovement::SOURCE_BATCH_STEP)
                    ->whereIn('source_id', BatchStep::whereIn('batch_id', $batches)->select('id'))))
            ->sum('quantity');
    }

    /** What open orders have taken from a lot. */
    public function takenFromLot(int $lotId): float
    {
        return (float) MaterialAllocation::takenByOpenOrders()
            ->whereHas('lotPicks', fn (Builder $pick) => $pick->where('material_lot_id', $lotId))
            ->with('lotPicks')
            ->get()
            ->sum(fn (MaterialAllocation $allocation) => collect($this->takenByPick($allocation))
                ->only($allocation->lotPicks->where('material_lot_id', $lotId)->modelKeys())
                ->sum());
    }

    /**
     * An allocation's taken quantity, per pick. Each pick has taken what was
     * charged to it, as that is the lot the usage was booked off; the rest is
     * spread over what each has picked and not been charged. When more was
     * charged than is taken (a correction down that booked nothing), the taken
     * quantity is spread over the charges.
     *
     * @return array<int, float> pick id => quantity
     */
    private function takenByPick(MaterialAllocation $allocation): array
    {
        $taken = $allocation->takenQuantity();
        $picks = $allocation->lotPicks->keyBy('id');
        $charged = $picks->map(fn (AllocationLotPick $pick) => (float) $pick->location_deducted_qty)->all();

        if (array_sum($charged) >= $taken) {
            return Proportion::split($taken, $charged);
        }

        $unused = $picks->map(fn (AllocationLotPick $pick) => max(0.0, (float) $pick->picked_qty - (float) $pick->location_deducted_qty))->all();
        $picked = $picks->map(fn (AllocationLotPick $pick) => (float) $pick->picked_qty)->all();
        $weights = collect([$unused, $picked, $charged])->first(fn (array $weights) => array_sum($weights) > 0)
            ?? array_fill_keys($picks->keys()->all(), 1.0);
        $rest = Proportion::split($taken - array_sum($charged), $weights);

        return collect($charged)->map(fn (float $charge, int $id) => round($charge + $rest[$id], 4))->all();
    }

    /** What open orders have booked off one warehouse's balance of a lot. */
    public function bookedFromLotAt(int $lotId, int $warehouseId): float
    {
        return (float) AllocationLotPick::query()
            ->where('material_lot_id', $lotId)
            ->where('consumption_warehouse_id', $warehouseId)
            ->whereHas('allocation', fn (Builder $allocation) => $allocation->takenByOpenOrders())
            ->sum('location_deducted_qty');
    }

    /**
     * What open orders have booked off warehouse balances without picking lots,
     * so off a material's total there and none of its lot rows.
     *
     * @param  list<int>  $warehouseIds
     * @param  list<int>  $materialIds
     * @return array<string, float> "warehouse id:material id" => quantity
     */
    public function bookedWithoutLots(array $warehouseIds, array $materialIds): array
    {
        return MaterialAllocation::takenByOpenOrders()
            ->whereIn('consumption_warehouse_id', $warehouseIds)
            ->whereIn('material_id', $materialIds)
            ->whereDoesntHave('lotPicks')
            ->selectRaw('consumption_warehouse_id, material_id, sum(location_deducted_qty) as booked')
            ->groupBy('consumption_warehouse_id', 'material_id')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->consumption_warehouse_id.':'.$row->material_id => (float) $row->booked])
            ->all();
    }
}
