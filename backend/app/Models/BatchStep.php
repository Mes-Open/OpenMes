<?php

namespace App\Models;

use App\Models\Concerns\SoftDeletesWithAudit;
use App\Services\WorkOrder\StepDefinitions;
use App\Support\ProductionFlow;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class BatchStep extends Model
{
    use Auditable, HasFactory;
    use SoftDeletesWithAudit;

    const STATUS_PENDING = 'PENDING';

    // Prerequisites met (previous step done/skipped, or first step) but not yet
    // started — the step is "next in line" and the operator may start it. Sits
    // between PENDING (still blocked) and IN_PROGRESS.
    const STATUS_READY = 'READY';

    const STATUS_IN_PROGRESS = 'IN_PROGRESS';

    const STATUS_DONE = 'DONE';

    const STATUS_SKIPPED = 'SKIPPED';

    protected $fillable = [
        'batch_id',
        'step_number',
        'name',
        'kind',
        'config',
        'instruction',
        'requires_confirmation',
        'quantity_entry',
        'passed_qty',
        'scrap_qty',
        'rework_held_qty',
        // Pieces finishing the step passed on that no machine pulse has counted yet.
        'finish_credit_qty',
        'workstation_id',
        'workstation_type_id',
        'estimated_duration_minutes',
        'setup_time_minutes',
        'run_time_per_unit_minutes',
        'status',
        'is_optional',
        'variant_group',
        'skip_reason',
        'started_at',
        'completed_at',
        'confirmed_at',
        'confirmed_by',
        'started_by_id',
        'completed_by_id',
        'duration_minutes',
        'actual_elapsed_minutes',
        'actual_setup_minutes',
        'actual_run_minutes',
        'actual_labor_minutes',
        'actual_machine_minutes',
        'assigned_by_id',
        'assigned_at',
    ];

    protected function casts(): array
    {
        return [
            'step_number' => 'integer',
            'passed_qty' => 'decimal:2',
            'finish_credit_qty' => 'decimal:2',
            'scrap_qty' => 'decimal:2',
            'rework_held_qty' => 'decimal:2',
            'estimated_duration_minutes' => 'integer',
            'setup_time_minutes' => 'integer',
            'run_time_per_unit_minutes' => 'decimal:2',
            'is_optional' => 'boolean',
            'config' => 'array',
            'requires_confirmation' => 'boolean',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'assigned_at' => 'datetime',
            'duration_minutes' => 'integer',
            'actual_elapsed_minutes' => 'integer',
            'actual_setup_minutes' => 'integer',
            'actual_run_minutes' => 'integer',
            'actual_labor_minutes' => 'integer',
            'actual_machine_minutes' => 'integer',
        ];
    }

    /**
     * Get the batch that owns this step.
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(Batch::class);
    }

    /**
     * Get the workstation for this step.
     */
    public function workstation(): BelongsTo
    {
        return $this->belongsTo(Workstation::class);
    }

    /**
     * ISA-95 Equipment Class required for this step (#52), carried from the
     * snapshot — shown when no specific workstation is assigned yet.
     */
    public function workstationType(): BelongsTo
    {
        return $this->belongsTo(WorkstationType::class);
    }

    /** The supervisor who assigned the specific workstation (pool dispatch, #52). */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_id');
    }

    /**
     * Get the user who started this step.
     */
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by_id');
    }

    /**
     * Get the user who completed this step.
     */
    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_id');
    }

    /**
     * The operator who acknowledged reading this step's critical instructions.
     */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    /**
     * Get the issues reported for this step.
     */
    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    /**
     * Material lot consumption events recorded against this step (ISA-95 genealogy).
     */
    public function lotConsumptions(): HasMany
    {
        return $this->hasMany(BatchStepLotConsumption::class);
    }

    /**
     * Documents attached to this step for shop-floor document control. A
     * mandatory, validatable document must be validated before the step can be
     * completed.
     */
    public function documents(): HasMany
    {
        return $this->hasMany(BatchStepDocument::class);
    }

    /** Soft-deleting a step cascades to its attached documents and recorded output values. */
    public function softDeleteCascades(): array
    {
        return [
            [BatchStepDocument::class, 'batch_step_id'],
            [BatchStepOutputValue::class, 'batch_step_id'],
            [BatchStepTimeEntry::class, 'batch_step_id'],
            [ReworkOperation::class, 'source_batch_step_id'],
            [ReworkOperation::class, 'target_batch_step_id'],
        ];
    }

    /** Rework operations holding pieces at this step (#400). */
    public function heldReworks(): HasMany
    {
        return $this->hasMany(ReworkOperation::class, 'source_batch_step_id');
    }

    /** Operator (labor) and machine time recorded against this step (#400). */
    public function timeEntries(): HasMany
    {
        return $this->hasMany(BatchStepTimeEntry::class);
    }

    /** Checklist-item completions recorded against this step (who/when). */
    public function checklistCompletions(): HasMany
    {
        return $this->hasMany(BatchStepChecklistCompletion::class);
    }

    /** Typed output values recorded against this step. */
    public function outputValues(): HasMany
    {
        return $this->hasMany(BatchStepOutputValue::class);
    }

    /**
     * Checklist ticks and typed output values are this step's execution record,
     * written by the operator while the step runs. Before the step starts there is
     * nothing to record yet; once it is done or skipped the record is final, so a
     * tick or a value can no longer be added, removed or overwritten (GMP: a
     * completed record is changed only through a correction with a reason).
     */
    public function recordsLocked(): bool
    {
        return $this->status !== self::STATUS_IN_PROGRESS;
    }

    /**
     * Labels of the step's required checklist items that have not been ticked on
     * this batch step yet - the items that block completion. Empty when none.
     * The items are the ones the order was released with (process snapshot), so
     * a template edit after release neither adds nor removes a gate.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    public function pendingRequiredChecklistLabels(): \Illuminate\Support\Collection
    {
        $required = collect(StepDefinitions::forStep($this, StepDefinitions::CHECKLIST))
            ->filter(fn (array $item) => ! empty($item['is_required']));
        if ($required->isEmpty()) {
            return collect();
        }

        $done = $this->checklistCompletions()->pluck('checklist_item_id')->map(fn ($id) => (int) $id)->all();

        return $required->reject(fn (array $item) => in_array((int) $item['id'], $done, true))
            ->pluck('label')->values();
    }

    /**
     * Labels of required typed outputs on this step that the operator has not yet
     * recorded, from the outputs the order was released with (see
     * pendingRequiredChecklistLabels()). Empty when nothing is pending.
     */
    public function pendingRequiredOutputs(): \Illuminate\Support\Collection
    {
        $required = collect(StepDefinitions::forStep($this, StepDefinitions::OUTPUTS))
            ->filter(fn (array $output) => ! empty($output['is_required']));
        if ($required->isEmpty()) {
            return collect();
        }

        $recorded = $this->outputValues()->pluck('output_id')->map(fn ($id) => (int) $id)->all();

        return $required->reject(fn (array $output) => in_array((int) $output['id'], $recorded, true))
            ->pluck('label')->values();
    }

    /**
     * Mandatory, validatable documents on this step that have not been validated
     * yet - the documents that block completion. Empty when nothing blocks.
     */
    public function blockingDocuments()
    {
        return $this->documents()->blocking();
    }

    /** Whether an unvalidated mandatory document is holding this step. */
    public function isBlockedByDocuments(): bool
    {
        return $this->blockingDocuments()->exists();
    }

    /** Whether the operator has already acknowledged reading the instructions. */
    public function isReadConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    /**
     * Whether this step is holding on an outstanding read-confirmation: it is
     * flagged critical (`requires_confirmation`) and has not been acknowledged
     * yet. This is the completion gate for critical instructions.
     */
    public function needsReadConfirmation(): bool
    {
        return $this->requires_confirmation && ! $this->isReadConfirmed();
    }

    /**
     * Record that the given user has read and acknowledged this step's critical
     * instructions. Idempotent and race-safe: the conditional update only fires
     * when nothing has been recorded yet, so two concurrent acknowledgements
     * can't overwrite each other's audit stamp. Mirrors
     * BatchStepDocument::markValidated().
     *
     * @throws \DomainException when the batch has been deleted (#478)
     */
    public function markReadConfirmed(User $user): void
    {
        DB::transaction(function () use ($user) {
            $this->batch->guardNotDeleted();

            static::whereKey($this->getKey())
                ->whereNull('confirmed_at')
                ->update(['confirmed_at' => now(), 'confirmed_by' => $user->id]);
        });

        $this->refresh();
    }

    public function isPacking(): bool
    {
        return $this->kind === TemplateStep::KIND_PACKING;
    }

    /**
     * Whether this step's sequence prerequisites are met (so it may move from
     * PENDING to READY): any step when sequential enforcement is off, else a
     * step whose earlier steps are all DONE or SKIPPED. Every earlier step, not
     * only the one before: an optional step skipped ahead of time must not open
     * the step after it while the steps before it are still to be done. Does
     * NOT factor in work-order blocking — that's re-checked at start time.
     */
    public function prerequisitesMet(): bool
    {
        if (! \App\Support\ProductionRules::forceSequentialSteps()) {
            return true;
        }

        // Transfer flow: the step opens as soon as pieces are waiting at it,
        // whether or not the previous station has finished the whole batch —
        // and in any case once that station has closed, even if nothing reached
        // this step (everything scrapped upstream), so the batch can still be
        // closed instead of stalling on a step nobody can start.
        if (ProductionFlow::isTransfer()) {
            return $this->inflowClosed() || $this->availableQty() > 0;
        }

        return $this->firstOpenEarlierStep() === null;
    }

    /**
     * The first earlier step of the batch that is neither DONE nor SKIPPED - what
     * sequential enforcement waits for - or null. Reads the batch's loaded steps
     * when the caller holds them (promoteReadySteps, the operator panel).
     */
    public function firstOpenEarlierStep(): ?self
    {
        if ($this->step_number <= 1) {
            return null;
        }

        $closed = [self::STATUS_DONE, self::STATUS_SKIPPED];
        if ($this->batch->relationLoaded('steps')) {
            return $this->batch->steps
                ->filter(fn (self $step) => $step->step_number < $this->step_number && ! in_array($step->status, $closed, true))
                ->sortBy('step_number')
                ->first();
        }

        return $this->batch->steps()
            ->where('step_number', '<', $this->step_number)
            ->whereNotIn('status', $closed)
            ->reorder('step_number')
            ->first();
    }

    // ── Quantity ledger ───────────────────────────────────────────────────
    //
    // Each step counts what left it as good (`passed_qty`) or as scrap
    // (`scrap_qty`). What arrives at a step is whatever the previous
    // non-skipped step passed (the batch quantity for the first step), and the
    // difference is what is still waiting at the station.

    /**
     * The nearest earlier step that is not SKIPPED — the one this step
     * receives its pieces from. Null for the first effective step.
     */
    public function previousEffectiveStep(): ?self
    {
        $steps = $this->batch->relationLoaded('steps')
            ? $this->batch->steps
            : $this->batch->steps()->get();

        return $steps
            ->filter(fn (self $s) => $s->step_number < $this->step_number && $s->status !== self::STATUS_SKIPPED)
            ->sortByDesc('step_number')
            ->first();
    }

    /** Pieces that have reached this step so far. */
    public function incomingQty(): float
    {
        $previous = $this->previousEffectiveStep();

        return $previous ? (float) $previous->passed_qty : (float) $this->batch->target_qty;
    }

    /**
     * Pieces that reached this step and have neither passed it nor been
     * scrapped, less the pieces held here by open rework (#400) — those may not
     * move on until the rework is accepted.
     */
    public function availableQty(): float
    {
        if ($this->status === self::STATUS_SKIPPED) {
            return 0.0;
        }

        return max(0.0, round($this->incomingQty() - (float) $this->passed_qty - (float) $this->scrap_qty - (float) $this->rework_held_qty, 2));
    }

    /** True once nothing more can arrive: the feeding step is closed (or there is none). */
    public function inflowClosed(): bool
    {
        $previous = $this->previousEffectiveStep();

        return $previous === null || $previous->status === self::STATUS_DONE;
    }

    /** A production stop gates repeatable output logs as well as starting work. */
    public function productionBlocker(): ?string
    {
        $order = $this->batch->workOrder;
        if ($message = $order->plannedStartBlocker()) {
            return $message;
        }
        if (ProductionFlow::isTransfer() && $order->isMachineCounted()
            && app(\App\Services\Machine\MachineCountingCompatibility::class)->legacySources($order->line_id)) {
            return __('Migrate legacy machine channels before recording transfer production.');
        }
        if (in_array($this->batch->status, [Batch::STATUS_CANCELLED, Batch::STATUS_DONE], true)
            || in_array($order->status, [...WorkOrder::TERMINAL_STATUSES, WorkOrder::STATUS_PAUSED, WorkOrder::STATUS_CHANGE_HOLD], true)) {
            return __('Production is stopped for this work order.');
        }
        if ($order->isBlocked()) {
            return __('Resolve the blocking issues before recording production.');
        }
        if (QualityControlTask::hasOpenBlockingForBatch($this->batch_id)) {
            return __('A required quality control is outstanding for this batch and must be completed first.');
        }

        return null;
    }

    /**
     * In transfer flow, why this step cannot be finished yet (null when it can).
     * Whole-batch flow never blocks here: finishing passes the remainder along.
     */
    public function completionBlocker(): ?string
    {
        // Both flows: pieces held here by open rework (#400) must come back
        // (accepted or scrapped) or the rework be cancelled first.
        if ((float) $this->rework_held_qty > 0) {
            return __(':qty pieces are held in rework at this step — finish or cancel the rework first.', [
                'qty' => rtrim(rtrim(number_format((float) $this->rework_held_qty, 2, '.', ''), '0'), '.'),
            ]);
        }

        if (! ProductionFlow::isTransfer()) {
            return null;
        }

        if (! $this->inflowClosed()) {
            return __('Pieces can still arrive from :step — finish that step first.', [
                'step' => $this->previousEffectiveStep()?->name,
            ]);
        }

        $waiting = $this->availableQty();
        if ($waiting > 0) {
            return __(':qty pieces are still waiting at this step — log them as good or scrap before finishing.', [
                'qty' => rtrim(rtrim(number_format($waiting, 2, '.', ''), '0'), '.'),
            ]);
        }

        return null;
    }

    /**
     * Check if this step can be started: it must be READY (the normal case,
     * after promotion) or a still-PENDING step whose prerequisites are already
     * met (safety net for steps created outside the promotion path), the work
     * order must not be blocked. The operator UI only offers Start on READY.
     */
    public function canStart(): bool
    {
        if (! in_array($this->status, [self::STATUS_READY, self::STATUS_PENDING], true)) {
            return false;
        }

        if ($this->batch->workOrder->isBlocked() || $this->batch->workOrder->plannedStartBlocker()) {
            return false;
        }

        return $this->prerequisitesMet();
    }

    /**
     * Check if this step can be completed.
     */
    public function canComplete(): bool
    {
        return $this->status === self::STATUS_IN_PROGRESS;
    }

    /**
     * Can this step be skipped? Only optional steps or members of a variant
     * group, and only while still pending/in progress. Never the last variant
     * of its group: one has to be done ({@see Batch::allStepsComplete()}), so
     * with all of them skipped the batch could not finish.
     */
    public function canSkip(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_READY, self::STATUS_IN_PROGRESS], true)
            && ($this->is_optional || $this->variant_group !== null)
            && ! $this->isLastVariant();
    }

    /** In a variant group whose other members are all skipped. */
    public function isLastVariant(): bool
    {
        return $this->variant_group !== null
            && ! $this->variantSiblings()->where('status', '!=', self::STATUS_SKIPPED)->exists();
    }

    /** Other steps in the same variant group within this batch (excludes self). */
    public function variantSiblings()
    {
        return $this->batch->steps()
            ->where('variant_group', $this->variant_group)
            ->where('id', '!=', $this->id);
    }

    /**
     * Scope to filter by status.
     */
    public function scopeStatus($query, string $status)
    {
        return $query->where('status', $status);
    }
}
