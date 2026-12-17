<?php

namespace App\Services\Material;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialReclassification;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\Quality\MaterialHoldService;
use Illuminate\Support\Facades\DB;

/**
 * Material reclassification (#99): move a quantity between material classes
 * (a regrade), or change a lot's status. Both produce an append-only
 * MaterialReclassification audit row; class moves also book a pair of correlated
 * stock movements, and a reject books a scrap movement. Every stock delta routes
 * through StockMovementService so the ledger stays the single source of truth.
 */
class MaterialReclassificationService
{
    public function __construct(
        protected StockMovementService $stockMovements,
        protected MaterialHoldService $holds,
    ) {}

    /**
     * Move a quantity from one material (class) to another — e.g. regrade a batch
     * of raw stock down a grade. Books TYPE_RECLASSIFY on both the source (−) and
     * the target (+), correlated by the audit row's id. If a source lot is given,
     * its available quantity is consumed too, and — when the target material is
     * tracked by lot — the quantity lands in a new lot of the target that keeps
     * the source lot's supplier, dates, warehouse and quality status and points
     * back at it, so the regraded material stays pickable by lot and in traces.
     *
     * @throws \DomainException|\InvalidArgumentException
     */
    public function reclassifyClass(
        Material $source,
        Material $target,
        float $qty,
        User $by,
        ?MaterialLot $sourceLot = null,
        ?string $reason = null,
    ): MaterialReclassification {
        if ($qty <= 0) {
            throw new \InvalidArgumentException('Reclassification quantity must be positive.');
        }
        if ($source->id === $target->id) {
            throw new \DomainException('Source and target material must differ.');
        }
        if ($sourceLot) {
            if ($sourceLot->material_id !== $source->id) {
                throw new \DomainException('The lot does not belong to the source material.');
            }
            if ($qty > (float) $sourceLot->quantity_available + 1e-9) {
                throw new \InvalidArgumentException('Reclassification quantity exceeds the lot available quantity.');
            }
        }

        return DB::transaction(function () use ($source, $target, $qty, $by, $sourceLot, $reason) {
            $record = MaterialReclassification::create([
                'type' => MaterialReclassification::TYPE_CLASS,
                'source_material_id' => $source->id,
                'target_material_id' => $target->id,
                'source_lot_id' => $sourceLot?->id,
                'quantity' => $qty,
                'reason' => $reason,
                'performed_by' => $by->id,
                'performed_at' => now(),
            ]);

            $note = $reason ?? 'Reclassified '.$source->code.' → '.$target->code;

            $this->stockMovements->record(
                $source,
                StockMovement::TYPE_RECLASSIFY,
                -$qty,
                user: $by,
                sourceType: StockMovement::SOURCE_RECLASSIFICATION,
                sourceId: $record->id,
                reason: $note,
            );
            $this->stockMovements->record(
                $target,
                StockMovement::TYPE_RECLASSIFY,
                $qty,
                user: $by,
                sourceType: StockMovement::SOURCE_RECLASSIFICATION,
                sourceId: $record->id,
                reason: $note,
            );

            if ($sourceLot) {
                // Read again under the lock: a batch may have picked from it or
                // given some back meanwhile. After the materials, as batches do.
                $locked = MaterialLot::query()->lockForUpdate()->findOrFail($sourceLot->getKey());
                $statusBefore = $locked->status;

                // Decrements available; flips to CONSUMED when empty.
                $locked->consume($qty);

                if ($this->targetTakesLots($target)) {
                    $targetLot = $this->createTargetLot($locked, $statusBefore, $target, $qty, $record, $by);
                    $record->update(['target_lot_id' => $targetLot->id]);
                }
            }

            return $record->fresh();
        });
    }

    /**
     * Whether the regraded quantity should land in a lot of the target. The same
     * rule a stock receipt follows: the target is tracked by lot and the plant
     * tracks lots. Otherwise it is plain stock, as before.
     */
    private function targetTakesLots(Material $target): bool
    {
        return $target->tracking_type === 'batch'
            && app(LotPickingService::class)->isLotTrackingEnabled();
    }

    /**
     * The target material's lot for a regraded quantity. It carries over what a
     * recall or an audit needs from the source lot: supplier references, dates,
     * the warehouse and the quality status (a lot on hold stays on hold). It is
     * not an output of the source lot's batch, so it does not take its
     * source_batch_id; traces reach that batch through reclassified_from_lot_id.
     * Lot numbers are unique per tenant, so it takes the source number with the
     * reclassification's id appended (and a counter in the unlikely case that is
     * taken too).
     */
    private function createTargetLot(
        MaterialLot $source,
        string $statusBefore,
        Material $target,
        float $qty,
        MaterialReclassification $record,
        User $by,
    ): MaterialLot {
        $status = $statusBefore === MaterialLot::STATUS_CONSUMED ? MaterialLot::STATUS_RELEASED : $statusBefore;
        $onHold = $status === MaterialLot::STATUS_QUARANTINE;

        return MaterialLot::create([
            'tenant_id' => $source->tenant_id,
            'material_id' => $target->id,
            'lot_number' => $this->freeLotNumber($source->lot_number.'-R'.$record->id, $source->tenant_id),
            'warehouse_id' => $source->warehouse_id,
            'quantity_received' => $qty,
            'quantity_available' => $qty,
            'unit_of_measure' => $target->unit_of_measure ?: $source->unit_of_measure,
            'received_at' => $source->received_at ?? now(),
            'manufacturing_date' => $source->manufacturing_date,
            'expiry_date' => $source->expiry_date,
            'status' => $status,
            'supplier_lot_no' => $source->supplier_lot_no,
            'supplier_reference' => $source->supplier_reference,
            'source_container_no' => $source->source_container_no,
            'inspection_id' => $source->inspection_id,
            'issue_id' => $onHold ? $source->issue_id : null,
            'hold_reason' => $onHold ? $source->hold_reason : null,
            'held_at' => $onHold ? $source->held_at : null,
            'held_by_id' => $onHold ? $source->held_by_id : null,
            'released_at' => $source->released_at,
            'released_by_id' => $source->released_by_id,
            'reclassified_from_lot_id' => $source->id,
            'created_by_id' => $by->id,
        ]);
    }

    private function freeLotNumber(string $base, ?int $tenantId): string
    {
        $taken = fn (string $candidate) => MaterialLot::withTrashed()
            ->where('lot_number', $candidate)
            ->where('tenant_id', $tenantId)
            ->exists();

        $number = $base;
        for ($n = 2; $taken($number); $n++) {
            $number = $base.'-'.$n;
        }

        return $number;
    }

    /**
     * Change a lot's status. released↔quarantine reuse the manual hold/release
     * path (no stock delta). A move to `rejected` scraps the lot's remaining
     * available quantity out of stock and zeroes it.
     *
     * @throws \DomainException|\InvalidArgumentException
     */
    public function reclassifyStatus(
        MaterialLot $lot,
        string $toStatus,
        User $by,
        ?string $reason = null,
    ): MaterialReclassification {
        if (! in_array($toStatus, [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_QUARANTINE, MaterialLot::STATUS_REJECTED], true)) {
            throw new \InvalidArgumentException("Unsupported target status: {$toStatus}.");
        }

        return DB::transaction(function () use ($lot, $toStatus, $by, $reason) {
            // The material before its lot, as batches lock them: rejecting a lot
            // takes it off the material's stock as well.
            Material::whereKey($lot->material_id)->lockForUpdate()->first();

            // Lock and re-read so two concurrent rejects can't both scrap the same
            // available quantity and double-decrement stock.
            $lot = MaterialLot::query()->lockForUpdate()->findOrFail($lot->getKey());
            $fromStatus = $lot->status;

            // Create the audit row first so the reject scrap movement can point at it.
            $record = MaterialReclassification::create([
                'type' => MaterialReclassification::TYPE_STATUS,
                'source_material_id' => $lot->material_id,
                'source_lot_id' => $lot->id,
                'from_status' => $fromStatus,
                'to_status' => $toStatus,
                'reason' => $reason,
                'performed_by' => $by->id,
                'performed_at' => now(),
            ]);

            switch ($toStatus) {
                case MaterialLot::STATUS_QUARANTINE:
                    $this->holds->hold($lot, $reason ?? '', $by);
                    break;

                case MaterialLot::STATUS_RELEASED:
                    $this->holds->release($lot, $by);
                    break;

                case MaterialLot::STATUS_REJECTED:
                    if (in_array($lot->status, [MaterialLot::STATUS_CONSUMED, MaterialLot::STATUS_REJECTED], true)) {
                        throw new \DomainException("Cannot reject a {$lot->status} lot.");
                    }
                    $remaining = (float) $lot->quantity_available;
                    if ($remaining > 0 && $lot->material) {
                        $this->stockMovements->record(
                            $lot->material,
                            StockMovement::TYPE_SCRAP,
                            -$remaining,
                            user: $by,
                            sourceType: StockMovement::SOURCE_RECLASSIFICATION,
                            sourceId: $record->id,
                            reason: $reason ?? 'Lot '.$lot->lot_number.' rejected — scrapped from stock',
                        );
                    }
                    $lot->update([
                        'status' => MaterialLot::STATUS_REJECTED,
                        'quantity_available' => 0,
                    ]);
                    break;
            }

            return $record->fresh();
        });
    }
}
