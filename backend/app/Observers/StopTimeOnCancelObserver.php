<?php

namespace App\Observers;

use App\Models\Batch;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Production\StepTimeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Operator and machine time ends when its batch, or the batch's order, is
 * called off. Their steps keep their status, so nothing else would end it, and
 * open time holds its operator and machine.
 *
 * It runs after the commit, in a transaction of its own:
 *  - cancelling holds the order's lock, and reworks are locked before orders;
 *  - time opened meanwhile either sees the cancellation and is refused, or is
 *    saved before its step's lock is granted here, and is closed.
 */
class StopTimeOnCancelObserver
{
    public function __construct(private StepTimeService $time) {}

    public function updated(Batch|WorkOrder $model): void
    {
        $calledOff = $model instanceof Batch ? [Batch::STATUS_CANCELLED] : StepTimeService::CALLED_OFF;
        if (! $model->wasChanged('status') || ! in_array($model->status, $calledOff, true)) {
            return;
        }

        $at = now();
        $by = auth()->user();

        DB::afterCommit(function () use ($model, $at, $by) {
            try {
                $this->time->closeOpenForBatches(
                    $model instanceof Batch ? [$model->id] : $model->batches()->withTrashed()->pluck('id')->all(),
                    $by instanceof User ? $by : null,
                    $at,
                );
            } catch (\Throwable $e) {
                // The cancellation is already saved, so it must not look failed.
                Log::warning('Open time not ended on a cancelled batch or order', [
                    'model' => $model::class,
                    'id' => $model->getKey(),
                    'message' => $e->getMessage(),
                ]);
            }
        });
    }
}
