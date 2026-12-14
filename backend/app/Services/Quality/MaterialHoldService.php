<?php

namespace App\Services\Quality;

use App\Models\Issue;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Manual quality hold/release on a material lot. Putting a lot on hold moves it
 * to QUARANTINE (so the allocation engine won't pick it); releasing moves it
 * back to RELEASED. A hold can be linked to the Issue (non-conformance) that
 * triggered it. Inbound-inspection dispositions still drive lot status via
 * DispositionService — this is the general, manual path.
 */
class MaterialHoldService
{
    public function hold(MaterialLot $lot, string $reason, User $by, ?Issue $issue = null): MaterialLot
    {
        // A lot that has run out can still get back what a running batch has
        // picked and does not use. On hold, that cannot be picked again.
        if ($lot->status === MaterialLot::STATUS_REJECTED
            || ($lot->status === MaterialLot::STATUS_CONSUMED && ! $this->usedUpButPicked()->whereKey($lot->id)->exists())) {
            throw new \DomainException("Cannot hold a {$lot->status} lot.");
        }

        $lot->update([
            'status' => MaterialLot::STATUS_QUARANTINE,
            'hold_reason' => $reason,
            'held_at' => now(),
            'held_by_id' => $by->id,
            'issue_id' => $issue?->id ?? $lot->issue_id,
            'released_at' => null,
            'released_by_id' => null,
        ]);

        return $lot->fresh();
    }

    /**
     * Lots that have run out but can still get some back from a running batch.
     *
     * @return Builder<MaterialLot>
     */
    public function usedUpButPicked(): Builder
    {
        return MaterialLot::query()
            ->where('status', MaterialLot::STATUS_CONSUMED)
            ->whereHas('picks.allocation', fn (Builder $allocation) => $allocation->where('status', MaterialAllocation::STATUS_ALLOCATED));
    }

    public function release(MaterialLot $lot, User $by): MaterialLot
    {
        if (! in_array($lot->status, [MaterialLot::STATUS_QUARANTINE, MaterialLot::STATUS_RECEIVED], true)) {
            throw new \DomainException("Only a quarantined/received lot can be released (is {$lot->status}).");
        }

        return DB::transaction(function () use ($lot, $by) {
            // Read again under the lock: a batch may have given some back.
            $lot = MaterialLot::query()->lockForUpdate()->findOrFail($lot->getKey());

            $lot->update([
                // One that was used up is used up again: released, an ERP figure
                // that is out of date could make it pickable. One that never had
                // any, such as a part's lot before its receipt, is just empty.
                'status' => (float) $lot->quantity_available <= 0 && $lot->picks()->exists()
                    ? MaterialLot::STATUS_CONSUMED
                    : MaterialLot::STATUS_RELEASED,
                'released_at' => now(),
                'released_by_id' => $by->id,
            ]);

            return $lot->fresh();
        });
    }
}
