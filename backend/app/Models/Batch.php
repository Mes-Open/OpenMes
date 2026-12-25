<?php

namespace App\Models;

use App\Casts\CalendarDate;
use App\Models\Concerns\HasCustomFields;
use App\Models\Concerns\SoftDeletesWithAudit;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Batch extends Model
{
    use Auditable, HasCustomFields, HasFactory;
    use SoftDeletesWithAudit;

    /**
     * Fire the BatchCreated domain event on creation so module hooks see every
     * new batch, whatever path created it.
     */
    protected $dispatchesEvents = [
        'created' => \App\Events\Batch\BatchCreated::class,
    ];

    const STATUS_PENDING = 'PENDING';

    const STATUS_IN_PROGRESS = 'IN_PROGRESS';

    const STATUS_DONE = 'DONE';

    const STATUS_CANCELLED = 'CANCELLED';

    const LOT_ON_START = 'on_start';

    const LOT_ON_RELEASE = 'on_release';

    const RELEASE_FOR_PRODUCTION = 'for_production';

    const RELEASE_FOR_SALE = 'for_sale';

    protected $fillable = [
        'work_order_id',
        // Which work-order configuration version generated this batch (#182), so
        // production before and after an applied change stays distinguishable.
        'snapshot_version',
        'batch_number',
        'lot_number',
        'lot_assigned_at',
        'workstation_id',
        'target_qty',
        'produced_qty',
        'status',
        'started_at',
        'completed_at',
        'expiry_date',
        'released_at',
        'released_by',
        'release_type',
        'udi_code',
        'scrap_qty',
        'notes',
        // Deleted by a user (#478): cancelled, kept visible as "Deleted".
        'removed_at',
        'removed_by_id',
    ];

    protected static function booted(): void
    {
        // LOT unique among live batches; expiry from the product's shelf life.
        static::creating(fn (self $batch) => app(\App\Services\Lot\BatchLotRules::class)->creating($batch));
        static::updating(fn (self $batch) => app(\App\Services\Lot\BatchLotRules::class)->updating($batch));
        static::restoring(fn (self $batch) => app(\App\Services\Lot\BatchLotRules::class)->restoring($batch));
    }

    protected function casts(): array
    {
        return [
            'batch_number' => 'integer',
            'target_qty' => 'decimal:2',
            'produced_qty' => 'decimal:2',
            'scrap_qty' => 'decimal:2',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'released_at' => 'datetime',
            'removed_at' => 'datetime',
            'expiry_date' => CalendarDate::class,
        ];
    }

    /**
     * Get the work order that owns this batch.
     */
    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    /**
     * Whether anything on this batch has been executed, and is therefore untouchable.
     *
     * A step SKIPPED *by somebody* counts as executed: skipping records who, when and
     * why, and choosing a variant skips its siblings the same way — operator decisions
     * with their own audit trail. Such a batch can still sit at PENDING, so checking
     * the batch status alone would let regeneration erase them.
     *
     * Variant siblings skipped at generation time are NOT execution: they have no
     * `completed_by_id`, and treating them as executed would freeze every batch with a
     * variant group against any change.
     */
    public function hasExecution(): bool
    {
        return (float) $this->produced_qty > 0
            || $this->steps()
                ->where(fn ($q) => $q
                    ->whereIn('status', [BatchStep::STATUS_IN_PROGRESS, BatchStep::STATUS_DONE])
                    ->orWhere(fn ($qq) => $qq
                        ->where('status', BatchStep::STATUS_SKIPPED)
                        ->whereNotNull('completed_by_id')
                    )
                )
                ->exists();
    }

    /**
     * Nobody has worked on this batch yet: it is still pending, has produced
     * nothing, no step was started, finished or skipped by hand, and nothing was
     * recorded against it — no material set aside or consumed, no confirmation,
     * quality check, packaging checklist, serial unit or pallet, and no issue,
     * document, checklist tick, output value or time entry on a step. Such a batch
     * can be deleted (a mistake undone); once anything is recorded it can only be
     * cancelled.
     */
    public function isUntouched(): bool
    {
        if ($this->status !== self::STATUS_PENDING || (float) $this->produced_qty > 0) {
            return false;
        }

        $worked = $this->steps()
            ->where(fn ($q) => $q->whereNotNull('started_at')
                ->orWhereNotNull('completed_at')
                ->orWhereIn('status', [BatchStep::STATUS_IN_PROGRESS, BatchStep::STATUS_DONE])
                ->orWhereHas('issues')
                ->orWhereHas('lotConsumptions')
                ->orWhereHas('documents')
                ->orWhereHas('timeEntries')
                ->orWhereHas('checklistCompletions')
                ->orWhereHas('outputValues'))
            ->exists();

        return ! $worked
            && ! MaterialAllocation::where('batch_id', $this->id)->exists()
            && ! $this->processConfirmations()->exists()
            && ! $this->qualityChecks()->exists()
            && ! $this->packagingChecklist()->exists()
            && ! $this->pallets()->exists()
            && ! SerialUnit::where('batch_id', $this->id)->exists();
    }

    /**
     * Refuse to record anything on a deleted batch (#478). Run it inside the
     * transaction that writes the record: it locks the order, then the batch, in
     * the order deleting does, so a deletion cannot slip in between.
     *
     * @throws \DomainException when the batch has been deleted (message meant for the user)
     */
    public function guardNotDeleted(): void
    {
        WorkOrder::withoutGlobalScopes()->whereKey($this->work_order_id)->lockForUpdate()->first(['id']);
        $current = self::withoutGlobalScopes()->whereKey($this->getKey())->lockForUpdate()
            ->first(['id', 'batch_number', 'removed_at']);

        if ($current?->removed_at !== null) {
            throw new \DomainException(__('Batch #:number has been deleted; nothing can be recorded on it.', ['number' => $current->batch_number]));
        }
    }

    /** Who deleted it (#478) — still named after their account is deleted. */
    public function removedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by_id')->withTrashed();
    }

    /**
     * Get the steps for this batch.
     */
    public function steps(): HasMany
    {
        return $this->hasMany(BatchStep::class)->orderBy('step_number');
    }

    /**
     * Check if all steps are complete. Every step must be DONE or SKIPPED, and
     * each variant group must have one executed (DONE) step — a fully-skipped
     * group means no variant was chosen, so the batch isn't finished.
     */
    public function allStepsComplete(): bool
    {
        $pending = $this->steps()
            ->whereNotIn('status', [BatchStep::STATUS_DONE, BatchStep::STATUS_SKIPPED])
            ->exists();

        if ($pending) {
            return false;
        }

        $variantSteps = $this->steps()->whereNotNull('variant_group')->get(['variant_group', 'status']);

        foreach ($variantSteps->groupBy('variant_group') as $rows) {
            if (! $rows->contains(fn ($s) => $s->status === BatchStep::STATUS_DONE)) {
                return false; // a variant group with nothing executed
            }
        }

        return true;
    }

    public function processConfirmations(): HasMany
    {
        return $this->hasMany(ProcessConfirmation::class)->orderByDesc('confirmed_at');
    }

    public function qualityChecks(): HasMany
    {
        return $this->hasMany(QualityCheck::class)->orderByDesc('checked_at');
    }

    public function packagingChecklist()
    {
        return $this->hasOne(PackagingChecklist::class);
    }

    /** Pallets packed from this batch (one batch per pallet). */
    public function pallets(): HasMany
    {
        return $this->hasMany(Pallet::class);
    }

    /** Human-facing label for pickers/dropdowns, e.g. "#2 · LOT-0007". */
    public function displayLabel(): string
    {
        return '#'.$this->batch_number.($this->lot_number ? ' · '.$this->lot_number : '');
    }

    /**
     * Material lots produced by this batch (semi-finished / multi-stage output).
     * The inverse of MaterialLot::sourceBatch().
     */
    public function outputLots(): HasMany
    {
        return $this->hasMany(MaterialLot::class, 'source_batch_id');
    }

    /**
     * Promote every PENDING step whose sequence prerequisites are now met to
     * READY ("next in line"). Idempotent — safe to call after any step
     * transition or right after a batch's steps are created.
     */
    public function promoteReadySteps(): void
    {
        // Evaluate every step against one snapshot of the batch's steps instead
        // of letting each prerequisite check lazy-load the batch and re-query its
        // steps. Promoting to READY never changes another step's prerequisites
        // (they depend on DONE/SKIPPED and passed quantities), so the snapshot
        // stays valid for the whole loop. A relation-free copy of the batch keeps
        // the snapshot off this instance, which callers keep using afterwards.
        $steps = $this->steps()->get();
        $batch = $this->withoutRelations()->setRelation('steps', $steps);

        $steps->where('status', BatchStep::STATUS_PENDING)
            ->each(function (BatchStep $step) use ($batch) {
                $step->setRelation('batch', $batch);
                if ($step->prerequisitesMet()) {
                    $step->update(['status' => BatchStep::STATUS_READY]);
                }
            });
    }

    /** The last step that is not SKIPPED — the one whose output is the batch's output. */
    public function lastEffectiveStep(): ?BatchStep
    {
        return $this->steps()
            ->where('status', '!=', BatchStep::STATUS_SKIPPED)
            ->reorder('step_number', 'desc')
            ->first();
    }

    /**
     * Get the current (in progress or next ready/pending) step.
     *
     * Uses the loaded `steps` relation when present, so a list checking many
     * batches (the operator queue / workstation filter) doesn't query per batch.
     */
    public function currentStep()
    {
        if ($this->relationLoaded('steps')) {
            // Same answer as the queries below. The relation is ordered by
            // step_number, and that ordering is applied before the READY-first
            // CASE, so step_number decides between a READY and a PENDING step.
            $steps = $this->steps->sortBy('step_number');

            return $steps->firstWhere('status', BatchStep::STATUS_IN_PROGRESS)
                ?? $steps->first(fn ($step) => in_array($step->status, [BatchStep::STATUS_READY, BatchStep::STATUS_PENDING], true));
        }

        // First check for in-progress step
        $inProgress = $this->steps()
            ->where('status', BatchStep::STATUS_IN_PROGRESS)
            ->first();

        if ($inProgress) {
            return $inProgress;
        }

        // Otherwise the next actionable step — READY first, then PENDING.
        return $this->steps()
            ->whereIn('status', [BatchStep::STATUS_READY, BatchStep::STATUS_PENDING])
            ->orderByRaw("CASE status WHEN '".BatchStep::STATUS_READY."' THEN 0 ELSE 1 END")
            ->orderBy('step_number')
            ->first();
    }

    /**
     * Get the workstation assigned to this batch.
     */
    public function workstation(): BelongsTo
    {
        return $this->belongsTo(Workstation::class);
    }

    /**
     * Get the user who released this batch.
     */
    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }

    public function isReleased(): bool
    {
        return $this->released_at !== null;
    }

    public function canRelease(): bool
    {
        return $this->status === self::STATUS_DONE && ! $this->isReleased();
    }

    /**
     * Scope to filter by status.
     */
    public function scopeStatus($query, string $status)
    {
        return $query->where('status', $status);
    }

    public function scopeReleased($query)
    {
        return $query->whereNotNull('released_at');
    }

    public function scopeUnreleased($query)
    {
        return $query->whereNull('released_at')->where('status', self::STATUS_DONE);
    }

    public function scopeForWorkstation($query, int $workstationId)
    {
        return $query->where('workstation_id', $workstationId);
    }

    public function scopeActive($query)
    {
        return $query->whereIn('status', [self::STATUS_PENDING, self::STATUS_IN_PROGRESS]);
    }

    /** Children soft-deleted/restored together with this model (mirrors DB FK cascades). */
    public function softDeleteCascades(): array
    {
        return [
            [\App\Models\BatchStep::class, 'batch_id'],
        ];
    }
}
