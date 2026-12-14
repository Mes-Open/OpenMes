<?php

namespace App\Services\Machine;

use App\Models\BatchStep;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Which work order, batch and step were running on a workstation at a given
 * moment. A machine is assigned to a workstation, not to an order, so this is
 * how its readings are tied to production without the machine knowing any
 * order IDs.
 *
 * A step runs on the workstation from `started_at` up to, but not including,
 * `completed_at` (still open while it is in progress). The step's own
 * workstation decides; a step without one runs on its batch's workstation.
 *
 * Matching uses the reported time, not the time of arrival, so readings a
 * gateway buffered during a network outage land on the step that was running
 * when they were taken. When nothing was running (changeover, downtime) or
 * more than one step was (parallel orders on one station), there is no single
 * answer and null is returned rather than a guess.
 */
class ProductionContextResolver
{
    /**
     * @return array{work_order_id: int, batch_id: int, batch_step_id: int}|null
     */
    public function at(int $workstationId, Carbon $at): ?array
    {
        $moment = $at->format('Y-m-d H:i:s.u');

        $steps = BatchStep::query()
            ->select('batch_steps.id', 'batch_steps.batch_id')
            ->where(function (Builder $q) use ($workstationId) {
                $q->where('batch_steps.workstation_id', $workstationId)
                    ->orWhere(fn (Builder $q) => $q
                        ->whereNull('batch_steps.workstation_id')
                        ->whereHas('batch', fn (Builder $b) => $b->where('workstation_id', $workstationId)));
            })
            ->whereNotNull('batch_steps.started_at')
            ->where('batch_steps.started_at', '<=', $moment)
            ->where(function (Builder $q) use ($moment) {
                $q->where(fn (Builder $q) => $q
                    ->whereNull('batch_steps.completed_at')
                    ->where('batch_steps.status', BatchStep::STATUS_IN_PROGRESS))
                    ->orWhere('batch_steps.completed_at', '>', $moment);
            })
            ->with('batch:id,work_order_id')
            ->limit(2)
            ->get();

        if ($steps->count() !== 1) {
            return null;
        }

        $step = $steps->first();
        $workOrderId = $step->batch?->work_order_id;

        if (! $workOrderId) {
            return null;
        }

        return [
            'work_order_id' => $workOrderId,
            'batch_id' => $step->batch_id,
            'batch_step_id' => $step->id,
        ];
    }
}
