<?php

namespace App\Services\Production;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\BatchStepTimeEntry;
use App\Models\ReworkOperation;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Models\WorkstationState;
use App\Support\ProductionFlow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Independent operator (labor) and machine time per batch step (#400, item 3).
 *
 * The rules that keep the two from being double-counted:
 *  - an operator has at most one open labor entry: clocking onto another step
 *    closes the open one at the same instant (switching jobs);
 *  - a workstation has at most one open machine entry: it cannot run for two
 *    steps at once;
 *  - an entry entered afterwards may not overlap another entry of the same
 *    operator (labor) or the same workstation (machine);
 *  - the step totals merge each operator's and each workstation's intervals
 *    before summing, so time is counted once even if overlapping rows exist.
 *
 * Labor and machine time never constrain each other, which is what lets a
 * machine run unattended while its operator works elsewhere. The step's own
 * start / completion and its confirmed elapsed, setup and run minutes are not
 * touched.
 *
 * Rework (#400, item 2): time spent reworking pieces is recorded on the step
 * being reworked but tagged with the rework operation. It counts towards the
 * rework's totals, never towards the step's own, so the original operation's
 * history stays as it was. The one-open-entry rules above still apply across
 * both, so an operator is never on a step and a rework at the same time.
 */
class StepTimeService
{
    /** How often to start again when the open time keeps moving to another step. */
    private const MAX_ATTEMPTS = 5;

    /**
     * A work order in one of these is called off, and so are its batches. Not
     * DONE: an order can reach its plan while another batch is still running.
     */
    public const CALLED_OFF = [WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_REJECTED];

    /**
     * Clock an operator onto a running step. Idempotent for the same step; an
     * open entry on another step is closed at the same instant.
     *
     * @throws \DomainException
     */
    public function startLabor(BatchStep $step, User $operator, ?User $by = null, ?Carbon $at = null, ?ReworkOperation $rework = null): BatchStepTimeEntry
    {
        $at ??= now();
        $this->assertRunning($step, $rework);

        $mine = fn () => BatchStepTimeEntry::open()
            ->where('kind', BatchStepTimeEntry::KIND_LABOR)
            ->where('user_id', $operator->id);

        return $this->guardOpening(fn () => $this->withOwnersLocked($mine, function (Collection $found) use ($step, $operator, $by, $at, $rework) {
            $this->assertStillRunning($step, $rework);
            $open = $found->first();

            if ($open && (int) $open->batch_step_id === (int) $step->id
                && (int) $open->rework_operation_id === (int) $rework?->id) {
                return $open;
            }

            if ($open) {
                $this->close($open, $at, $by ?? $operator);
            }

            $entry = BatchStepTimeEntry::create([
                'batch_step_id' => $step->id,
                'rework_operation_id' => $rework?->id,
                'kind' => BatchStepTimeEntry::KIND_LABOR,
                'user_id' => $operator->id,
                'started_at' => $at,
                'source' => BatchStepTimeEntry::SOURCE_OPERATOR,
                'created_by_id' => ($by ?? $operator)->id,
            ]);
            $this->recalculateFor($entry);

            return $entry;
        }, $step, $rework), __('You are already clocked onto another step.'));
    }

    /**
     * Clock an operator off a step.
     *
     * @throws \DomainException when the operator is not clocked onto this step
     */
    public function stopLabor(BatchStep $step, User $operator, ?User $by = null, ?Carbon $at = null, ?ReworkOperation $rework = null): BatchStepTimeEntry
    {
        return DB::transaction(function () use ($step, $operator, $by, $at, $rework) {
            $this->lockOwners([$step->id], [$rework?->id]);
            $open = $this->context($step->timeEntries(), $rework)->open()
                ->where('kind', BatchStepTimeEntry::KIND_LABOR)
                ->where('user_id', $operator->id)
                ->lockForUpdate()
                ->first();

            if (! $open) {
                throw new \DomainException(__('You are not clocked onto this step.'));
            }

            $this->close($open, $at ?? now(), $by ?? $operator);

            return $open;
        });
    }

    /**
     * Start machine time on a running step, on the given workstation or the
     * step's own. Idempotent for the same step.
     *
     * @throws \DomainException
     */
    public function startMachine(BatchStep $step, ?Workstation $workstation, User $by, ?Carbon $at = null, ?ReworkOperation $rework = null): BatchStepTimeEntry
    {
        $this->assertRunning($step, $rework);
        $workstation ??= $step->workstation;
        if (! $workstation) {
            throw new \DomainException(__('This step has no workstation. Choose the machine that runs it.'));
        }

        return $this->openMachine($step, $workstation, BatchStepTimeEntry::SOURCE_OPERATOR, $at ?? now(), $by, $rework);
    }

    /**
     * Stop the machine time running on this step (on one workstation, or all).
     *
     * @throws \DomainException when no machine time is running on the step
     */
    public function stopMachine(BatchStep $step, ?Workstation $workstation, User $by, ?Carbon $at = null, ?ReworkOperation $rework = null): Collection
    {
        return DB::transaction(function () use ($step, $workstation, $by, $at, $rework) {
            $this->lockOwners([$step->id], [$rework?->id]);
            $open = $this->context($step->timeEntries(), $rework)->open()
                ->where('kind', BatchStepTimeEntry::KIND_MACHINE)
                ->when($workstation, fn ($q) => $q->where('workstation_id', $workstation->id))
                ->lockForUpdate()
                ->get();

            if ($open->isEmpty()) {
                throw new \DomainException(__('No machine time is running on this step.'));
            }

            $at ??= now();
            $open->each(fn (BatchStepTimeEntry $e) => $this->close($e, $at, $by));

            return $open;
        });
    }

    /**
     * A closed interval entered afterwards by a supervisor (a forgotten clock-on,
     * a machine without connectivity). Rejected when it overlaps time already
     * recorded for the same operator or workstation.
     *
     * @param  array{kind: string, user_id?: int|null, workstation_id?: int|null, started_at: mixed, ended_at: mixed, note?: string|null}  $data
     *
     * @throws \DomainException
     */
    public function addManual(BatchStep $step, array $data, User $by): BatchStepTimeEntry
    {
        $start = Carbon::parse($data['started_at']);
        $end = Carbon::parse($data['ended_at']);
        $labor = $data['kind'] === BatchStepTimeEntry::KIND_LABOR;

        return DB::transaction(function () use ($step, $data, $by, $start, $end, $labor) {
            $ownerColumn = $labor ? 'user_id' : 'workstation_id';
            $ownerId = (int) $data[$ownerColumn];

            // The step's lock does not stop the same period being entered on
            // another step at the same moment, so entries take turns per
            // operator or machine.
            $this->takeTurn("manual-time:{$ownerColumn}:{$ownerId}");
            $this->lockOwners([$step->id]);

            // Only read: these entries belong to other steps, which are not
            // locked here, and nothing is written to them.
            $clash = BatchStepTimeEntry::query()
                ->where('kind', $data['kind'])
                ->where($ownerColumn, $ownerId)
                ->where('started_at', '<', $end)
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $start))
                ->exists();

            if ($clash) {
                throw new \DomainException($labor
                    ? __('This operator already has time recorded in that period.')
                    : __('This machine already has time recorded in that period.'));
            }

            $entry = BatchStepTimeEntry::create([
                'batch_step_id' => $step->id,
                'kind' => $data['kind'],
                'user_id' => $labor ? $ownerId : null,
                'workstation_id' => $labor ? null : $ownerId,
                'started_at' => $start,
                'ended_at' => $end,
                'source' => BatchStepTimeEntry::SOURCE_MANUAL,
                'note' => $data['note'] ?? null,
                'created_by_id' => $by->id,
                'ended_by_id' => $by->id,
            ]);
            $this->recalculateFor($entry);

            return $entry;
        });
    }

    /** Remove an entry (soft delete, audited) and refresh its step's totals. */
    public function delete(BatchStepTimeEntry $entry): void
    {
        DB::transaction(function () use ($entry) {
            $this->lockOwners([$entry->batch_step_id], [$entry->rework_operation_id]);
            $entry->delete();
            $this->recalculateFor($entry);
        });
    }

    /** Close the step's own open time — it was completed at $at. Rework time is the rework's. */
    public function closeOpenForStep(BatchStep $step, ?User $by = null, ?Carbon $at = null): void
    {
        $at ??= now();
        $step->timeEntries()->open()->whereNull('rework_operation_id')->lockForUpdate()->get()
            ->each(fn (BatchStepTimeEntry $e) => $this->close($e, $at, $by));
    }

    /** Close the rework's open time — it was completed or cancelled. */
    public function closeOpenForRework(ReworkOperation $rework, ?User $by = null, ?Carbon $at = null): void
    {
        $at ??= now();
        $rework->timeEntries()->open()->lockForUpdate()->get()
            ->each(fn (BatchStepTimeEntry $e) => $this->close($e, $at, $by));
    }

    /**
     * Close all open time on these batches, their reworks' too: they, or their
     * order, were called off at $at. Every step and rework is locked, not just
     * those with open time: time may be opening on one of them right now.
     *
     * @param  array<int, int>  $batchIds
     */
    public function closeOpenForBatches(array $batchIds, ?User $by = null, ?Carbon $at = null): void
    {
        $at ??= now();
        DB::transaction(function () use ($batchIds, $by, $at) {
            $stepIds = BatchStep::withTrashed()->whereIn('batch_id', $batchIds)->pluck('id');
            $reworkIds = ReworkOperation::withTrashed()->whereIn('batch_id', $batchIds)->pluck('id');
            $orderIds = Batch::withTrashed()->whereKey($batchIds)->pluck('work_order_id');

            // ReworkService's order. With the order locked, no step of it is
            // being completed, which can write to other steps in any order.
            $this->lockOwners([], $reworkIds->all());
            WorkOrder::withTrashed()->whereKey($orderIds)->orderBy('id')->lockForUpdate()->get(['id']);
            $this->lockOwners($stepIds->all());

            BatchStepTimeEntry::open()->whereIn('batch_step_id', $stepIds)->get()
                ->each(fn (BatchStepTimeEntry $e) => $this->close($e, $at, $by));
        });
    }

    /**
     * Machine time from connectivity: a workstation entering RUNNING opens a
     * machine entry on the one step in progress there; leaving RUNNING closes
     * the entry the signal opened. Time an operator started by hand is left to
     * the operator. Does nothing when the station has no single running step
     * ({@see runningStepAt()}).
     *
     * RecordStepMachineTime calls this after the state change is committed. A
     * database error caught here inside that transaction would roll the state
     * change back as well, unnoticed.
     */
    public function onWorkstationStateChanged(Workstation $workstation, ?string $from, string $to, Carbon $at): void
    {
        try {
            if ($from === WorkstationState::RUNNING && $to !== WorkstationState::RUNNING) {
                $running = fn () => BatchStepTimeEntry::open()
                    ->where('kind', BatchStepTimeEntry::KIND_MACHINE)
                    ->where('workstation_id', $workstation->id)
                    ->where('source', BatchStepTimeEntry::SOURCE_MACHINE);
                // Completing the step may have ended the entry meanwhile; it is
                // then no longer among these, and its end time stands.
                $this->withOwnersLocked($running, fn (Collection $open) => $open
                    ->each(fn (BatchStepTimeEntry $e) => $this->close($e, $at, null)));

                return;
            }

            if ($to !== WorkstationState::RUNNING || $from === WorkstationState::RUNNING) {
                return;
            }

            if ($step = $this->runningStepAt($workstation)) {
                $this->openMachine($step, $workstation, BatchStepTimeEntry::SOURCE_MACHINE, $at, null);
            }
        } catch (\Throwable $e) {
            // Time tracking must never break signal ingestion.
            Log::warning('Machine time entry not recorded from a state change', [
                'workstation_id' => $workstation->id,
                'from' => $from,
                'to' => $to,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The one step a machine signal at this workstation belongs to, or null
     * when there is none, or more than one to choose from.
     *
     * A step keeps its status when its batch or order ends without it, so being
     * in progress is not enough:
     *  - on a cancelled batch, or a cancelled or rejected order, it never counts;
     *  - on a paused, blocked or held order nobody works on it, and on a
     *    finished one it may be a leftover, or a batch still running after the
     *    order reached its plan. These count only when no other order has a
     *    step in progress here. In the transfer flow nothing is produced on a
     *    finished order, so there it never counts.
     */
    private function runningStepAt(Workstation $workstation): ?BatchStep
    {
        $inProgress = fn (\Closure $order) => BatchStep::where('workstation_id', $workstation->id)
            ->where('status', BatchStep::STATUS_IN_PROGRESS)
            ->whereHas('batch', fn ($b) => $b->where('status', '!=', Batch::STATUS_CANCELLED)
                ->whereHas('workOrder', $order))
            ->limit(2)
            ->get();

        $steps = $inProgress(fn ($w) => $w->whereNotIn('status', [...WorkOrder::HELD_STATUSES, ...WorkOrder::TERMINAL_STATUSES]));
        if ($steps->isEmpty()) {
            $steps = $inProgress(fn ($w) => $w->whereIn('status', [
                ...WorkOrder::HELD_STATUSES,
                ...(ProductionFlow::isTransfer() ? [] : [WorkOrder::STATUS_DONE]),
            ]));
        }

        return $steps->count() === 1 ? $steps->first() : null;
    }

    /**
     * Write the de-duplicated totals onto the step: each operator's (labor) and
     * each workstation's (machine) intervals merged, then summed. Open entries
     * are not counted until they close.
     */
    public function recalculate(BatchStep $step): void
    {
        $entries = $step->timeEntries()->whereNull('rework_operation_id')->whereNotNull('ended_at')->get();

        $step->forceFill(self::closedTotals($entries))->save();
    }

    /** The same totals for a rework, over the time tagged with it. */
    public function recalculateRework(ReworkOperation $rework): void
    {
        $entries = $rework->timeEntries()->whereNotNull('ended_at')->get();

        $rework->forceFill(self::closedTotals($entries))->save();
    }

    /**
     * @param  Collection<int, BatchStepTimeEntry>  $entries
     * @return array{actual_labor_minutes: int|null, actual_machine_minutes: int|null}
     */
    private static function closedTotals(Collection $entries): array
    {
        $minutes = function (string $kind, string $owner) use ($entries): ?int {
            $ofKind = $entries->where('kind', $kind);
            if ($ofKind->isEmpty()) {
                return null;
            }
            $seconds = $ofKind
                ->groupBy(fn (BatchStepTimeEntry $e) => $e->{$owner} ?? 'entry:'.$e->id)
                ->sum(fn (Collection $group) => self::mergedSeconds($group));

            return (int) round($seconds / 60);
        };

        return [
            'actual_labor_minutes' => $minutes(BatchStepTimeEntry::KIND_LABOR, 'user_id'),
            'actual_machine_minutes' => $minutes(BatchStepTimeEntry::KIND_MACHINE, 'workstation_id'),
        ];
    }

    /** Refresh the totals an entry counts towards: its rework's, else its step's. */
    private function recalculateFor(BatchStepTimeEntry $entry): void
    {
        if ($entry->rework_operation_id) {
            $rework = ReworkOperation::withTrashed()->find($entry->rework_operation_id);
            if ($rework) {
                $this->recalculateRework($rework);
            }

            return;
        }

        // Always read again: a step loaded before its lock was taken holds old
        // totals, and saving the same value over them would write nothing.
        $this->recalculate($entry->batchStep()->firstOrFail());
    }

    /**
     * Seconds covered by a set of intervals, overlaps counted once.
     *
     * @param  Collection<int, BatchStepTimeEntry>  $entries
     */
    public static function mergedSeconds(Collection $entries, ?Carbon $until = null): int
    {
        $until ??= now();
        $intervals = $entries
            ->map(fn (BatchStepTimeEntry $e) => [$e->started_at->getTimestamp(), ($e->ended_at ?? $until)->getTimestamp()])
            ->filter(fn (array $i) => $i[1] > $i[0])
            ->sortBy(fn (array $i) => $i[0])
            ->values();

        $total = 0;
        $current = null;
        foreach ($intervals as [$start, $end]) {
            if ($current === null || $start > $current[1]) {
                if ($current !== null) {
                    $total += $current[1] - $current[0];
                }
                $current = [$start, $end];
            } else {
                $current[1] = max($current[1], $end);
            }
        }
        if ($current !== null) {
            $total += $current[1] - $current[0];
        }

        return $total;
    }

    /**
     * Totals for display, open entries counted up to now.
     *
     * @return array{labor_minutes: int, machine_minutes: int}
     */
    public function liveTotals(BatchStep $step): array
    {
        $entries = ($step->relationLoaded('timeEntries') ? $step->timeEntries : $step->timeEntries()->get())
            ->whereNull('rework_operation_id');

        return self::liveTotalsOf($entries);
    }

    /**
     * Totals for display of a rework, open entries counted up to now.
     *
     * @return array{labor_minutes: int, machine_minutes: int}
     */
    public function liveReworkTotals(ReworkOperation $rework): array
    {
        return self::liveTotalsOf($rework->relationLoaded('timeEntries') ? $rework->timeEntries : $rework->timeEntries()->get());
    }

    /**
     * @param  Collection<int, BatchStepTimeEntry>  $entries
     * @return array{labor_minutes: int, machine_minutes: int}
     */
    private static function liveTotalsOf(Collection $entries): array
    {
        $sum = fn (string $kind, string $owner) => (int) round($entries->where('kind', $kind)
            ->groupBy(fn (BatchStepTimeEntry $e) => $e->{$owner} ?? 'entry:'.$e->id)
            ->sum(fn (Collection $group) => self::mergedSeconds($group)) / 60);

        return [
            'labor_minutes' => $sum(BatchStepTimeEntry::KIND_LABOR, 'user_id'),
            'machine_minutes' => $sum(BatchStepTimeEntry::KIND_MACHINE, 'workstation_id'),
        ];
    }

    /**
     * One operation's times for costing and reporting: the standard, the
     * operator-confirmed split and the recorded labor / machine minutes.
     *
     * @return array<string, mixed>
     */
    public static function operation(BatchStep $step, ?\App\Models\Batch $batch = null): array
    {
        $batch ??= $step->batch;

        return [
            'batch_id' => $batch?->id,
            'batch_number' => $batch?->batch_number,
            'batch_step_id' => $step->id,
            'step_number' => $step->step_number,
            'name' => $step->name,
            'status' => $step->status,
            'workstation' => $step->workstation ? ['id' => $step->workstation->id, 'code' => $step->workstation->code, 'name' => $step->workstation->name] : null,
            'started_at' => $step->started_at?->toIso8601String(),
            'completed_at' => $step->completed_at?->toIso8601String(),
            'standard_setup_minutes' => $step->setup_time_minutes,
            'standard_run_minutes_per_unit' => $step->run_time_per_unit_minutes !== null ? (float) $step->run_time_per_unit_minutes : null,
            'duration_minutes' => $step->duration_minutes,
            'actual_elapsed_minutes' => $step->actual_elapsed_minutes,
            'actual_setup_minutes' => $step->actual_setup_minutes,
            'actual_run_minutes' => $step->actual_run_minutes,
            'actual_labor_minutes' => $step->actual_labor_minutes,
            'actual_machine_minutes' => $step->actual_machine_minutes,
        ];
    }

    private function openMachine(BatchStep $step, Workstation $workstation, string $source, Carbon $at, ?User $by, ?ReworkOperation $rework = null): BatchStepTimeEntry
    {
        $running = fn () => BatchStepTimeEntry::open()
            ->where('kind', BatchStepTimeEntry::KIND_MACHINE)
            ->where('workstation_id', $workstation->id);

        return $this->guardOpening(fn () => $this->withOwnersLocked($running, function (Collection $found) use ($step, $workstation, $source, $at, $by, $rework) {
            $this->assertStillRunning($step, $rework);
            $open = $found->first();

            if ($open && (int) $open->batch_step_id === (int) $step->id
                && (int) $open->rework_operation_id === (int) $rework?->id) {
                return $open;
            }
            if ($open) {
                throw new \DomainException(__('Machine :machine is already running on another step.', ['machine' => $workstation->name]));
            }

            $entry = BatchStepTimeEntry::create([
                'batch_step_id' => $step->id,
                'rework_operation_id' => $rework?->id,
                'kind' => BatchStepTimeEntry::KIND_MACHINE,
                'workstation_id' => $workstation->id,
                'started_at' => $at,
                'source' => $source,
                'created_by_id' => $by?->id,
            ]);
            $this->recalculateFor($entry);

            return $entry;
        }, $step, $rework), __('Machine :machine is already running on another step.', ['machine' => $workstation->name]));
    }

    private function close(BatchStepTimeEntry $entry, Carbon $at, ?User $by): void
    {
        // Never end before the start (a clock skew between terminals).
        $entry->update([
            'ended_at' => $at->lessThan($entry->started_at) ? $entry->started_at : $at,
            'ended_by_id' => $by?->id,
        ]);
        $this->recalculateFor($entry);
    }

    /**
     * Step time needs the step in progress; rework time needs the rework in
     * progress, on the step it reworks (which is usually finished already).
     * Neither opens on a batch or order that was called off.
     *
     * @throws \DomainException
     */
    private function assertRunning(BatchStep $step, ?ReworkOperation $rework = null): void
    {
        $batch = $step->batch;
        if ($batch?->status === Batch::STATUS_CANCELLED || in_array($batch?->workOrder?->status, self::CALLED_OFF, true)) {
            throw new \DomainException(__('Production is stopped for this work order.'));
        }

        if ($rework) {
            if ($rework->status !== ReworkOperation::STATUS_IN_PROGRESS || (int) $rework->target_batch_step_id !== (int) $step->id) {
                throw new \DomainException(__('Time can only be recorded on a rework in progress.'));
            }

            return;
        }

        if ($step->status !== BatchStep::STATUS_IN_PROGRESS) {
            throw new \DomainException(__('Time can only be recorded on a step in progress.'));
        }
    }

    /**
     * Run $write on the open entries $find matches, with everything they belong
     * to locked, plus the step (or rework) time is about to open on.
     *
     * Which rows to lock comes from a read without locks, and an entry may have
     * moved to another step by the time they are granted. Its owner must not be
     * locked late, out of order, so the attempt is rolled back and starts again.
     * The entries themselves need no lock: nobody writes one without its owner.
     *
     * @template T
     *
     * @param  \Closure(): Builder<BatchStepTimeEntry>  $find
     * @param  callable(Collection<int, BatchStepTimeEntry>): T  $write
     * @return T
     */
    private function withOwnersLocked(\Closure $find, callable $write, ?BatchStep $step = null, ?ReworkOperation $rework = null): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($find, $write, $step, $rework) {
                    $expected = $find()->get(['batch_step_id', 'rework_operation_id']);
                    $stepIds = $expected->pluck('batch_step_id')->push($step?->id);
                    $reworkIds = $expected->pluck('rework_operation_id')->push($rework?->id);
                    $this->lockOwners($stepIds->all(), $reworkIds->all());

                    $found = $find()->get();
                    if ($found->pluck('batch_step_id')->diff($stepIds)->isNotEmpty()
                        || $found->pluck('rework_operation_id')->filter()->diff($reworkIds)->isNotEmpty()) {
                        throw new TimeEntryMovedException;
                    }

                    return $write($found);
                });
            } catch (TimeEntryMovedException $e) {
                if ($attempt === self::MAX_ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * With its lock held, check again that the step (or rework) is in progress:
     * it may have been completed since the caller looked. Time opened on it now
     * would never be closed, holding its operator or machine.
     *
     * @throws \DomainException
     */
    private function assertStillRunning(BatchStep $step, ?ReworkOperation $rework): void
    {
        $this->assertRunning(
            BatchStep::whereKey($step->getKey())->firstOrFail(),
            $rework ? ReworkOperation::whereKey($rework->getKey())->firstOrFail() : null,
        );
    }

    /**
     * Every write to a time entry also writes the totals on its step or rework.
     * Completing a step or a rework locks that row first and the entries after
     * it, so every other write has to as well: taken the other way round, a
     * machine that stops just as the operator finishes deadlocks the two.
     * Reworks come before steps (ReworkService's order), each by id.
     *
     * @param  array<int, int|null>  $stepIds
     * @param  array<int, int|null>  $reworkIds
     */
    private function lockOwners(array $stepIds, array $reworkIds = []): void
    {
        foreach ([[ReworkOperation::withTrashed(), $reworkIds], [BatchStep::withTrashed(), $stepIds]] as [$query, $ids]) {
            $ids = array_unique(array_filter($ids));
            if ($ids !== []) {
                $query->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
            }
        }
    }

    /**
     * Wait until every other transaction holding this key has ended. There may
     * be no row to lock yet, and locking the operator's or the workstation's
     * would also hold up other writes that refer to it. Only PostgreSQL needs
     * it: SQLite lets one transaction write at a time.
     */
    private function takeTurn(string $key): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', [$key]);
        }
    }

    /**
     * Entries of one context: the step's own, or one rework's.
     *
     * @template TRelation of \Illuminate\Database\Eloquent\Relations\Relation|\Illuminate\Database\Eloquent\Builder
     *
     * @param  TRelation  $query
     * @return TRelation
     */
    private function context($query, ?ReworkOperation $rework)
    {
        return $rework
            ? $query->where('rework_operation_id', $rework->id)
            : $query->whereNull('rework_operation_id');
    }

    /**
     * Terminals racing to open time for the same operator or machine: the
     * partial unique index lets one through, and one that keeps finding the
     * open time somewhere else gives up. Either way a readable error.
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    private function guardOpening(callable $fn, string $message): mixed
    {
        try {
            return $fn();
        } catch (UniqueConstraintViolationException|TimeEntryMovedException) {
            throw new \DomainException($message);
        }
    }
}
