<?php

namespace App\Services\Material;

use App\Exceptions\InsufficientStockException;
use App\Models\AllocationLotPick;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Support\Proportion;
use Illuminate\Support\Facades\DB;

/**
 * Picks lots to satisfy an allocation. The picking strategy decides the
 * order in which available lots are considered:
 *
 *   FEFO — first expiring first out (default; right answer for food/medical)
 *   FIFO — oldest received first (right answer for non-perishables)
 *   LIFO — newest received first (rare, for some accounting scenarios)
 *   MANUAL — caller supplies lot ids + quantities
 */
class LotPickingService
{
    /** Floating-point tolerance for quantity comparisons (matches test deltas). */
    private const EPSILON = 0.0001;

    /**
     * Pick lots for the given allocation/material/quantity. Decrements
     * each picked lot's available_qty, marks depleted lots, and writes
     * allocation_lot_picks rows. Returns the picks collection.
     *
     * @throws InsufficientStockException when total available across lots
     *                                    is less than required.
     */
    public function pickForAllocation(
        MaterialAllocation $allocation,
        Material $material,
        float $requiredQty,
        ?string $strategy = null,
    ): array {
        $strategy = $strategy ?? $this->defaultStrategy();

        return DB::transaction(function () use ($allocation, $material, $requiredQty, $strategy) {
            $candidates = $this->orderedAvailableLots($material->id, $strategy);

            $totalAvailable = (float) $candidates->sum(fn ($l) => $l->quantity_available);
            if ($totalAvailable < $requiredQty) {
                throw new InsufficientStockException($material, $requiredQty, $totalAvailable);
            }

            $remaining = $requiredQty;
            $picks = [];

            foreach ($candidates as $lot) {
                if ($remaining <= 0) {
                    break;
                }

                $take = min($remaining, (float) $lot->quantity_available);

                $picks[] = AllocationLotPick::create([
                    'tenant_id' => $allocation->tenant_id,
                    'material_allocation_id' => $allocation->id,
                    'material_lot_id' => $lot->id,
                    'picked_qty' => $take,
                    'picking_strategy' => $strategy,
                ]);

                $lot->decrement('quantity_available', $take);
                $lot->refresh()->markConsumedIfEmpty();
                \App\Sync\CollectionBroadcaster::flush($lot); // decrement bypasses model events

                $remaining -= $take;
            }

            return $picks;
        });
    }

    /**
     * Pick the exact lots + quantities the operator chose at WO time
     * (ERP-aligned "suggest + override"). Validates that each lot belongs to
     * the material, is released/available, the per-lot quantity fits, and the
     * chosen quantities sum to the required amount. Decrements each lot and
     * writes allocation_lot_picks rows with the MANUAL strategy.
     *
     * @param  array<int, array{material_lot_id: int|string, picked_qty: int|float|string}>  $chosen
     * @return array<int, AllocationLotPick>
     *
     * @throws \DomainException when the chosen lots/quantities are invalid
     * @throws InsufficientStockException when a lot can't cover its line
     */
    public function pickManualForAllocation(
        MaterialAllocation $allocation,
        Material $material,
        float $requiredQty,
        array $chosen,
    ): array {
        // Lots chosen without quantities — by a user who may not read the recipe
        // (#344): fill them, in the order chosen, up to what is required.
        $fill = $chosen !== [] && collect($chosen)->every(fn ($row) => ($row['picked_qty'] ?? null) === null || $row['picked_qty'] === '');

        return DB::transaction(function () use ($allocation, $material, $requiredQty, $chosen, $fill) {
            if ($fill) {
                $chosen = $this->fillChosenLots($material, $requiredQty, $chosen);
            }

            // Normalise + collapse duplicate lot lines: each line is checked on
            // its own against what its lot has.
            $lines = [];
            foreach ($chosen as $row) {
                $lotId = (int) ($row['material_lot_id'] ?? 0);
                $qty = round((float) ($row['picked_qty'] ?? 0), 4);
                if ($lotId <= 0 || $qty <= 0) {
                    throw new \DomainException(__('Each lot pick must reference a lot and a positive quantity.'));
                }
                $lines[$lotId] = ($lines[$lotId] ?? 0) + $qty;
            }

            if (empty($lines)) {
                throw new \DomainException(__('At least one lot must be picked.'));
            }

            if (abs(array_sum($lines) - $requiredQty) > self::EPSILON) {
                throw new \DomainException(__('Quantities must sum to the required amount'));
            }

            // Lock the chosen lots, scoped to this material + released status.
            $lots = MaterialLot::whereIn('id', array_keys($lines))
                ->where('material_id', $material->id)
                ->where('status', MaterialLot::STATUS_RELEASED)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $picks = [];
            foreach ($lines as $lotId => $qty) {
                $lot = $lots->get($lotId);
                if (! $lot) {
                    throw new \DomainException(__('No lots available for this material'));
                }
                if ($lot->isExpired()) {
                    throw new \DomainException(__('Lot :lot expired on :date and cannot be used.', ['lot' => $lot->lot_number, 'date' => $lot->expiry_date->toDateString()]));
                }
                if ($qty > (float) $lot->quantity_available + self::EPSILON) {
                    throw new InsufficientStockException($material, $qty, (float) $lot->quantity_available);
                }

                $picks[] = AllocationLotPick::create([
                    'tenant_id' => $allocation->tenant_id,
                    'material_allocation_id' => $allocation->id,
                    'material_lot_id' => $lot->id,
                    'picked_qty' => $qty,
                    'picking_strategy' => AllocationLotPick::STRATEGY_MANUAL,
                ]);

                $lot->decrement('quantity_available', $qty);
                $lot->refresh()->markConsumedIfEmpty();
                \App\Sync\CollectionBroadcaster::flush($lot); // decrement bypasses model events
            }

            return $picks;
        });
    }

    /**
     * Quantities for lots chosen without them: each chosen lot that can still be
     * used (released, not expired, not empty), in order, gives what it has until
     * the requirement is covered. Runs inside the picking transaction with the
     * lots locked, so what it counts on is what gets taken. The message on a
     * shortfall names no quantity — the user may not read the recipe.
     *
     * @param  array<int, array{material_lot_id: int|string}>  $chosen
     * @return array<int, array{material_lot_id: int, picked_qty: float}>
     */
    private function fillChosenLots(Material $material, float $requiredQty, array $chosen): array
    {
        $ids = collect($chosen)->pluck('material_lot_id')->map(fn ($id) => (int) $id)->unique()->values();
        $lots = $this->availableLotsQuery($material->id)->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');

        $remaining = $requiredQty;
        $filled = [];
        foreach ($ids as $id) {
            if ($remaining <= 0) { // not EPSILON: a need of 0.0001 is a real need
                break;
            }
            $available = (float) ($lots->get($id)?->quantity_available ?? 0);
            $take = round(min($remaining, $available), 4);
            if ($take > 0) {
                $filled[] = ['material_lot_id' => $id, 'picked_qty' => $take];
                $remaining -= $take;
            }
        }

        if ($remaining > self::EPSILON) {
            throw new \DomainException(__('The lots chosen for :material do not cover what this step needs. Add another lot.', ['material' => $material->name]));
        }

        return $filled;
    }

    /**
     * Read-only proposal for the WO-time picking UI: the strategy that would
     * run, the proposed (lot, qty) split for the required quantity, and the
     * full candidate lot list the operator can pick from. Performs no locking
     * and no mutations (locking outside a transaction is a no-op on Postgres).
     *
     * @return array{strategy: string, proposed: array<int, array{material_lot_id: int, picked_qty: float}>, candidates: array<int, array{id: int, lot_number: string, quantity_available: float, expiry_date: ?string, received_at: ?string, status: string}>}
     */
    public function proposePicks(Material $material, float $requiredQty, ?string $strategy = null): array
    {
        $strategy = $strategy ?? $this->defaultStrategy();

        // Manual strategy proposes nothing; still order candidates by FEFO so
        // the operator sees the most sensible lots first.
        $orderStrategy = $strategy === 'manual' ? 'fefo' : $strategy;
        $lots = $this->applyStrategyOrder($this->availableLotsQuery($material->id), $orderStrategy)->get();

        $proposed = [];
        if ($strategy !== 'manual') {
            $remaining = $requiredQty;
            foreach ($lots as $lot) {
                if ($remaining <= 0) {
                    break;
                }
                $take = min($remaining, (float) $lot->quantity_available);
                $proposed[] = ['material_lot_id' => $lot->id, 'picked_qty' => round($take, 4)];
                $remaining -= $take;
            }
        }

        return [
            'strategy' => $strategy,
            'proposed' => $proposed,
            'candidates' => $lots->map(fn ($lot) => [
                'id' => $lot->id,
                'lot_number' => $lot->lot_number,
                'quantity_available' => (float) $lot->quantity_available,
                'expiry_date' => $lot->expiry_date?->toDateString(),
                'received_at' => $lot->received_at?->toDateString(),
                'status' => $lot->status,
            ])->values()->all(),
        ];
    }

    /**
     * Return only part of an allocation's picked quantity to its lots (#99) —
     * used when the operator hands back surplus mid-batch. Walks the picks
     * newest-first (LIFO), restoring each lot's available quantity and reopening
     * a depleted lot, then shrinks or removes the pick row so
     * Σ picked_qty stays equal to the (now reduced) allocated_qty. What has
     * already been taken off its location was used, so it is not handed back.
     */
    public function returnPartialForAllocation(MaterialAllocation $allocation, float $qty): void
    {
        if ($qty <= 0 || ! $this->isLotTrackingEnabled()) {
            return;
        }

        DB::transaction(function () use ($allocation, $qty) {
            $picks = $allocation->lotPicks()->with('lot')->lockForUpdate()->get()->reverse();
            $remaining = $qty;

            // What is unused first. Then, for a charge that is out of date (a
            // correction that was not booked) or picks that fall short, whatever
            // is left.
            foreach ([true, false] as $onlyUnused) {
                foreach ($picks as $pick) {
                    $charged = (float) $pick->location_deducted_qty;
                    $take = min($remaining, (float) $pick->picked_qty - ($onlyUnused ? $charged : 0));
                    if ($remaining <= 0 || $take <= 0) {
                        continue;
                    }

                    if ($pick->lot) {
                        $pick->lot->increment('quantity_available', $take);
                        $this->reopenIfUsedUp($pick->lot);
                        \App\Sync\CollectionBroadcaster::flush($pick->lot); // increment bypasses model events
                    }

                    $pick->update(['picked_qty' => max(0, round((float) $pick->picked_qty - $take, 4))]);
                    $remaining = round($remaining - $take, 4);
                }
            }

            // One that was charged stays, so a correction still gives it back.
            $picks->filter(fn ($pick) => (float) $pick->picked_qty <= self::EPSILON && (float) $pick->location_deducted_qty <= 0)
                ->each->delete();
        });
    }

    /**
     * Put back what an allocation did not use, when its batch ends or is
     * cancelled, or its order is called off. A lot that had run out can be picked again.
     *
     * Each lot keeps what its location was charged. If nothing was charged, it
     * keeps its share of what was used, in proportion to what was picked from it,
     * so a lot that may have been used stays traceable.
     *
     * @return list<array{material_lot_id: int, qty: float, strategy: string}> what went back, for {@see pickAgainForAllocation()}
     */
    public function returnUnusedForAllocation(MaterialAllocation $allocation, float $usedQty): array
    {
        return DB::transaction(function () use ($allocation, $usedQty) {
            $picks = $allocation->lotPicks()->with('lot')->orderBy('material_lot_id')->lockForUpdate()->get();
            $picked = (float) $picks->sum('picked_qty');
            $toReturn = round($picked - $usedQty, 4);
            $returned = [];

            if ($toReturn <= self::EPSILON) {
                return $returned;
            }

            $caps = $picks->map(fn ($pick) => (float) $pick->picked_qty)->all();
            $unused = $picks->map(fn ($pick) => max(0.0, (float) $pick->picked_qty - (float) $pick->location_deducted_qty))->all();
            $shares = Proportion::split($toReturn, $unused, $caps);
            // What was charged can be more than was used: a correction may not
            // have been booked, or it was charged before stock had four decimals.
            // The rest goes back to the lots that still have room for it.
            $room = $picks->map(fn ($pick, $index) => max(0.0, round($caps[$index] - $shares[$index], 4)))->all();
            $rest = Proportion::split(round($toReturn - array_sum($shares), 4), $room, $room);

            foreach ($picks as $index => $pick) {
                $pickedQty = $caps[$index];
                $share = round($shares[$index] + $rest[$index], 4);

                if ($share <= 0) {
                    continue;
                }

                if ($pick->lot) {
                    $pick->lot->increment('quantity_available', $share);
                    $this->reopenIfUsedUp($pick->lot);
                    \App\Sync\CollectionBroadcaster::flush($pick->lot); // increment bypasses model events

                    $returned[] = ['material_lot_id' => $pick->material_lot_id, 'qty' => $share, 'strategy' => $pick->picking_strategy];
                }

                // One that was charged stays, so a correction still gives it back.
                if ($pickedQty - $share <= self::EPSILON && (float) $pick->location_deducted_qty <= 0) {
                    $pick->delete();
                } else {
                    $pick->update(['picked_qty' => max(0, round($pickedQty - $share, 4))]);
                }
            }

            return $returned;
        });
    }

    /**
     * A used-up lot that has just got some back can be picked again. Decided on
     * the row as it is now, not as it was loaded: a hold or a release may have
     * changed its status since, and a hold must not be undone here.
     */
    private function reopenIfUsedUp(MaterialLot $lot): void
    {
        MaterialLot::query()->whereKey($lot->getKey())
            ->where('status', MaterialLot::STATUS_CONSUMED)
            ->where('quantity_available', '>', 0)
            ->update(['status' => MaterialLot::STATUS_RELEASED]);
    }

    /**
     * Pick again what {@see returnUnusedForAllocation()} put back, when the order
     * is reopened: from the same lots, which the batch may still have beside it,
     * and from others for whatever those no longer hold.
     *
     * @param  list<array{material_lot_id: int, qty: float|int|string, strategy: string}>  $returned
     *
     * @throws InsufficientStockException when the released lots cannot cover it.
     */
    public function pickAgainForAllocation(MaterialAllocation $allocation, Material $material, array $returned): void
    {
        $required = round((float) collect($returned)->sum('qty'), 4);

        if ($required <= self::EPSILON) {
            return;
        }

        DB::transaction(function () use ($allocation, $material, $returned, $required) {
            $strategy = $this->defaultStrategy() === 'manual' ? AllocationLotPick::STRATEGY_FEFO : $this->defaultStrategy();
            $lots = $this->orderedAvailableLots($material->id, $strategy)->keyBy('id');
            $available = (float) $lots->sum('quantity_available');

            if ($available + self::EPSILON < $required) {
                throw new InsufficientStockException($material, $required, $available);
            }

            $remaining = $required;

            foreach ($returned as $row) {
                if ($lot = $lots->get($row['material_lot_id'])) {
                    $remaining -= $this->addToPick($allocation, $lot, min((float) $row['qty'], (float) $lot->quantity_available), $row['strategy']);
                }
            }

            foreach ($lots as $lot) {
                if ($remaining <= self::EPSILON) {
                    break;
                }
                $remaining -= $this->addToPick($allocation, $lot, min($remaining, (float) $lot->quantity_available), $strategy);
            }
        });
    }

    /**
     * Take more from a lot for an allocation that may already have a pick from
     * it. A pick is charged to one warehouse: if the lot has moved since, what
     * is taken now is a pick of its own.
     */
    private function addToPick(MaterialAllocation $allocation, MaterialLot $lot, float $qty, string $strategy): float
    {
        if ($qty <= 0) {
            return 0.0;
        }

        $pick = $allocation->lotPicks()
            ->when($lot->warehouse_id, fn ($picks) => $picks->where(fn ($here) => $here
                ->whereNull('consumption_warehouse_id')->orWhere('consumption_warehouse_id', $lot->warehouse_id)))
            ->orderBy('id')
            ->firstOrNew(
                ['material_lot_id' => $lot->id],
                ['tenant_id' => $allocation->tenant_id, 'picked_qty' => 0, 'picking_strategy' => $strategy],
            );
        $pick->picked_qty = (float) $pick->picked_qty + $qty;
        $pick->save();

        $lot->decrement('quantity_available', $qty);
        $lot->refresh()->markConsumedIfEmpty();
        \App\Sync\CollectionBroadcaster::flush($lot); // decrement bypasses model events

        return $qty;
    }

    public function isLotTrackingEnabled(): bool
    {
        try {
            $row = DB::table('system_settings')->where('key', 'lot_tracking_enabled')->value('value');

            return (bool) json_decode($row ?? 'false', true);
        } catch (\Throwable) {
            return false;
        }
    }

    public function defaultStrategy(): string
    {
        try {
            $row = DB::table('system_settings')->where('key', 'lot_picking_strategy')->value('value');
            $val = json_decode($row ?? '"fefo"', true);

            return in_array($val, ['fefo', 'fifo', 'lifo', 'manual'], true) ? $val : 'fefo';
        } catch (\Throwable) {
            return 'fefo';
        }
    }

    /**
     * Locked, strategy-ordered available lots for the auto-pick path.
     * 'manual' returns empty - the caller supplies lots via pickManualForAllocation().
     *
     * @return \Illuminate\Support\Collection<int, MaterialLot>
     */
    private function orderedAvailableLots(int $materialId, string $strategy): \Illuminate\Support\Collection
    {
        if ($strategy === 'manual') {
            return collect(); // caller chooses
        }

        return $this->applyStrategyOrder(
            $this->availableLotsQuery($materialId)->lockForUpdate(),
            $strategy,
        )->get();
    }

    /**
     * Base query for released, unexpired lots with stock on hand (no lock, no
     * ordering). Without the expiry filter FEFO would propose an expired lot
     * first - it has the earliest date of all.
     */
    private function availableLotsQuery(int $materialId): \Illuminate\Database\Eloquent\Builder
    {
        return MaterialLot::where('material_id', $materialId)
            ->where('status', MaterialLot::STATUS_RELEASED)
            ->where('quantity_available', '>', 0)
            ->notExpired();
    }

    /**
     * Apply the picking-strategy ordering to a lot query.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<MaterialLot>  $q
     * @return \Illuminate\Database\Eloquent\Builder<MaterialLot>
     */
    private function applyStrategyOrder(\Illuminate\Database\Eloquent\Builder $q, string $strategy): \Illuminate\Database\Eloquent\Builder
    {
        return match ($strategy) {
            'fifo' => $q->orderBy('received_at')->orderBy('id'),
            'lifo' => $q->orderByDesc('received_at')->orderByDesc('id'),
            // default FEFO: nulls last (no expiry → use later)
            default => $q->orderByRaw('expiry_date IS NULL, expiry_date ASC')->orderBy('received_at'),
        };
    }
}
