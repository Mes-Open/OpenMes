<?php

namespace App\Services\Material;

use App\Models\Material;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Single point of entry for any change to materials.stock_quantity.
 * Every callsite (allocation, consume, return, receipt, adjustment)
 * routes through here so the stock_movements ledger is the authoritative
 * audit trail and stock_quantity drift can be reconciled later.
 *
 * Use within an existing DB::transaction whenever possible — the method
 * locks the material row and re-reads it post-update to capture the
 * canonical balance_after value.
 */
class StockMovementService
{
    public function record(
        Material $material,
        string $movementType,
        float $signedQuantity,
        ?User $user = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
        ?string $reason = null,
        ?int $warehouseId = null,
        bool $adjustGlobal = true,
    ): StockMovement {
        return DB::transaction(function () use ($material, $movementType, $signedQuantity, $user, $sourceType, $sourceId, $reason, $warehouseId, $adjustGlobal) {
            // Lock + re-read so the balance_after we record is the real
            // post-mutation value, even under concurrency. A location-only
            // movement does not change it, so it takes no lock: a booking holds
            // its location's balance, and must not wait there for the material
            // that a call-off holds while it waits for that balance.
            $locked = Material::where('id', $material->id)->when($adjustGlobal, fn ($query) => $query->lockForUpdate())->first();

            // Location-only movements pass adjustGlobal: false. Shop-floor consumption
            // is the case: the plant-wide quantity already went down when the material
            // was allocated, and moving it again here would count the same material
            // twice. The ledger row is still written — it is what makes the per-location
            // deduction auditable.
            if ($adjustGlobal) {
                if ($signedQuantity >= 0) {
                    $locked->increment('stock_quantity', $signedQuantity);
                } else {
                    $locked->decrement('stock_quantity', abs($signedQuantity));
                }
                \App\Sync\CollectionBroadcaster::flush($locked); // increment/decrement bypass model events
            }

            $locked->refresh();

            return StockMovement::create([
                'material_id' => $locked->id,
                // Warehouse attribution (#212); null for callers that do not
                // work per warehouse (allocation, shop-floor consumption).
                'warehouse_id' => $warehouseId,
                'movement_type' => $movementType,
                'quantity' => $signedQuantity,
                'balance_after' => $locked->stock_quantity,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reason' => $reason,
                'performed_by' => $user?->id,
                'performed_at' => now(),
            ]);
        });
    }
}
