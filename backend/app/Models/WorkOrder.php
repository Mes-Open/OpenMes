<?php

namespace App\Models;

use App\Models\Concerns\HasCustomFields;
use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use App\Support\CurrencyRegistry;
use App\Support\IsoWeek;
use App\Traits\Auditable;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkOrder extends Model
{
    use Auditable, HasCustomFields, HasFactory, HasTenant;
    use SoftDeletesWithAudit;

    /**
     * Recompute the automatic priority score from the configured rules whenever
     * a work order is saved (create or update). No-op until at least one active
     * priority rule exists, so manual priorities are preserved until scoring is
     * configured. Runs with persist=false because a save is already in flight.
     */
    protected static function booted(): void
    {
        static::saving(function (self $workOrder): void {
            if ($workOrder->exists && $workOrder->isDirty(['planned_start_at', 'planned_end_at'])
                && $workOrder->planned_start_at && $workOrder->planned_end_at
                && $workOrder->planned_end_at->lte($workOrder->planned_start_at)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'planned_start_at' => __('Planned end must be after planned start.'),
                ]);
            }
            if ($workOrder->exists && $workOrder->isDirty('planned_start_at') && $workOrder->planned_start_at?->isFuture()) {
                $started = ! in_array($workOrder->getOriginal('status'), [self::STATUS_PENDING, self::STATUS_ACCEPTED], true)
                    || (float) $workOrder->getOriginal('produced_qty') > 0
                    || $workOrder->batches()->whereHas('steps', fn ($q) => $q->whereNotNull('started_at'))->exists();
                if ($started) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'planned_start_at' => __('An order that has started cannot be postponed into the future.'),
                    ]);
                }
            }
            if ($workOrder->exists && (($workOrder->isDirty('status') && in_array($workOrder->status, [self::STATUS_IN_PROGRESS, self::STATUS_DONE], true))
                || $workOrder->isDirty('produced_qty'))) {
                $workOrder->assertProductionAvailable();
            }

            // Whichever way an order is finished. A reopened order keeps the time
            // it was last finished, and OpenOrderUsage reads it: the ERP knows
            // what had been used by then.
            if ($workOrder->exists && $workOrder->isDirty('status')
                && $workOrder->status === self::STATUS_DONE && ! $workOrder->isDirty('completed_at')) {
                $workOrder->completed_at = now();
            }

            // Recompute only when a scoring-relevant field changed (or the row is
            // new); other saves — status transitions, produced_qty ticks — skip
            // the rule query. Time-based rules are kept fresh by priority:recalculate.
            if ($workOrder->exists
                && ! $workOrder->isDirty(['customer_id', 'planned_qty', 'due_date'])) {
                return;
            }

            app(\App\Services\WorkOrder\PriorityScoringService::class)->apply($workOrder, persist: false);
        });

        // Roll a completed order into its customer's aggregate metrics (order
        // count, revenue, auto tier promotion), once per order. Covers both a
        // transition into DONE (updated) and an order inserted already DONE
        // (created — e.g. a historical import). recordCompletion is idempotent.
        $accrue = function (self $workOrder): void {
            if ($workOrder->status === self::STATUS_DONE && ! $workOrder->customer_totals_counted) {
                app(\App\Services\Customer\CustomerMetricsService::class)->recordCompletion($workOrder);
            }
        };

        static::created($accrue);
        static::updated(function (self $workOrder) use ($accrue): void {
            if ($workOrder->wasChanged('status')) {
                $accrue($workOrder);
            }
        });
    }

    public function scopeAvailableForProduction($query)
    {
        return $query->where(fn ($q) => $q->whereNull('planned_start_at')->orWhere('planned_start_at', '<=', now()));
    }

    public function plannedStartBlocker(): ?string
    {
        return $this->planned_start_at?->isFuture()
            ? __('Production is available from :start (plant time).', ['start' => $this->planned_start_at->format('Y-m-d H:i')])
            : null;
    }

    public function assertProductionAvailable(): void
    {
        if ($message = $this->plannedStartBlocker()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['planned_start_at' => $message]);
        }
    }

    const STATUS_PENDING = 'PENDING';

    const STATUS_ACCEPTED = 'ACCEPTED';

    const STATUS_IN_PROGRESS = 'IN_PROGRESS';

    const STATUS_BLOCKED = 'BLOCKED';

    const STATUS_PAUSED = 'PAUSED';

    /**
     * Stopped because the product, process or documentation must change before work
     * can continue (#182). Distinct from PAUSED so the board shows the difference
     * between "we will be back after the break" and "nobody may build this until a
     * change is approved" — and so resuming can demand an applied change request.
     */
    const STATUS_CHANGE_HOLD = 'CHANGE_HOLD';

    const STATUS_DONE = 'DONE';

    const STATUS_REJECTED = 'REJECTED';

    const STATUS_CANCELLED = 'CANCELLED';

    /** Counting source — which path is authoritative for produced_qty. */
    const COUNTING_OPERATOR = 'operator';

    const COUNTING_MACHINE = 'machine';

    const COUNTING_BOTH = 'both';

    const COUNTING_SOURCES = [self::COUNTING_OPERATOR, self::COUNTING_MACHINE, self::COUNTING_BOTH];

    /**
     * The columns that say WHERE and WHEN the order is scheduled. A write that
     * touches any of them is a schedule change, wherever it came from — the
     * planner, the admin edit form or an ERP import — which is what
     * WorkOrderEventObserver watches to fire WorkOrderScheduled, and what
     * SchedulePlannerService snapshots for the undo log.
     */
    const PLACEMENT_FIELDS = [
        'line_id',
        'due_date',
        'week_number',
        'production_year',
        'shift_number',
        'end_date',
        'end_shift_number',
        'planned_start_at',
        'planned_end_at',
    ];

    /** Statuses that allow operators to work on the order */
    const ACTIVE_STATUSES = [self::STATUS_PENDING, self::STATUS_ACCEPTED, self::STATUS_IN_PROGRESS, self::STATUS_BLOCKED];

    /** Terminal statuses - no further transitions */
    const TERMINAL_STATUSES = [self::STATUS_DONE, self::STATUS_REJECTED, self::STATUS_CANCELLED];

    /** Closed without being finished. Nothing more is made until the order is reopened. */
    const CALLED_OFF_STATUSES = [self::STATUS_REJECTED, self::STATUS_CANCELLED];

    /**
     * Statuses a blocking issue may move to BLOCKED. A PAUSED or CHANGE_HOLD
     * order is already stopped and resumes through WorkOrderStopService, which
     * a block-then-unblock round trip would bypass.
     */
    const BLOCKABLE_STATUSES = [self::STATUS_PENDING, self::STATUS_ACCEPTED, self::STATUS_IN_PROGRESS];

    /** Stopped states an order can be resumed from. */
    const HELD_STATUSES = [self::STATUS_PAUSED, self::STATUS_BLOCKED, self::STATUS_CHANGE_HOLD];

    /** All valid work order statuses (used for API filter validation). */
    const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACCEPTED,
        self::STATUS_IN_PROGRESS,
        self::STATUS_BLOCKED,
        self::STATUS_PAUSED,
        self::STATUS_CHANGE_HOLD,
        self::STATUS_DONE,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'order_no',
        'customer_order_no',
        // Where an ERP-imported order came from (#T3) — read only in the UI.
        'external_system',
        'external_ref',
        'customer_name',
        'customer_id',
        'line_id',
        'product_type_id',
        'product_revision_id',
        'process_snapshot',
        // Which work_order_snapshots version `process_snapshot` currently holds (#182).
        'snapshot_version',
        'planned_qty',
        'unit_price',
        'price_currency',
        'produced_qty',
        'counting_source',
        'status',
        'status_before_block',
        'line_status_id',
        'priority',
        'priority_score',
        'customer_totals_counted',
        'due_date',
        'end_date',
        'week_number',
        'shift_number',
        'end_shift_number',
        'planned_start_at',
        'planned_end_at',
        'month_number',
        'production_year',
        'description',
        'extra_data',
        'completed_at',
        'tenant_id',
    ];

    /**
     * What leaves for the browser or an API client. A user who may not read the
     * recipe (#344) gets the process snapshot without its BOM quantities. Only the
     * serialised copy changes: code reading $this->process_snapshot keeps the
     * full recipe, so allocation and consumption work as before.
     */
    public function toArray(): array
    {
        $array = parent::toArray();

        if (array_key_exists('process_snapshot', $array) && ! \App\Support\RecipeVisibility::canSee()) {
            $array['process_snapshot'] = \App\Support\RecipeVisibility::withoutQuantities($array['process_snapshot']);
        }

        return $array;
    }

    protected function casts(): array
    {
        return [
            'process_snapshot' => 'array',
            'extra_data' => 'array',
            'planned_qty' => 'decimal:2',
            'unit_price' => 'decimal:2',
            // Write through the model: WorkOrderOutputObserver logs every change
            // to the output ledger, and a query-builder update would skip it.
            'produced_qty' => 'decimal:2',
            'priority' => 'integer',
            'priority_score' => 'integer',
            'snapshot_version' => 'integer',
            'customer_totals_counted' => 'boolean',
            'due_date' => 'datetime',
            'end_date' => 'datetime',
            'planned_start_at' => 'datetime',
            'planned_end_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * A digest of everything the finite scheduler reads from this order: its
     * status, priority, deadline, placement, quantities, frozen routing and the
     * state of its batch steps. A schedule generated from one digest is stale
     * once it differs — detected regardless of how fast the change followed,
     * where `updated_at` (whole seconds) would miss an edit in the same second.
     */
    public function schedulingFingerprint(): string
    {
        $steps = $this->relationLoaded('batches')
            ? $this->batches->flatMap(fn ($batch) => $batch->relationLoaded('steps') ? $batch->steps : [])
                ->map(fn ($step) => [$step->id, $step->status, $step->workstation_id, $step->started_at?->toIso8601String()])
                ->sortBy(fn ($row) => $row[0])->values()->all()
            : [];

        return md5(json_encode([
            $this->status, $this->priority, $this->priority_score,
            $this->due_date?->toDateString(), $this->line_id,
            $this->planned_start_at?->toIso8601String(), $this->planned_end_at?->toIso8601String(),
            (string) $this->planned_qty, (string) $this->produced_qty,
            $this->process_snapshot, $steps, $this->updated_at?->toIso8601String(),
        ]));
    }

    /**
     * Determine whether this work order has minute-level planning timestamps
     * set on both ends. Used by the hourly schedule view to decide between
     * absolute time positioning and a legacy fallback (due_date-based block).
     */
    public function hasMinutePlanning(): bool
    {
        return $this->planned_start_at !== null && $this->planned_end_at !== null;
    }

    /**
     * Return the planned duration in whole minutes when minute planning is
     * set, otherwise null. Cross-midnight spans are reported as the raw
     * difference between the two timestamps without clamping.
     */
    public function plannedDurationMinutes(): ?int
    {
        if (! $this->hasMinutePlanning()) {
            return null;
        }

        return (int) $this->planned_start_at->diffInMinutes($this->planned_end_at, false);
    }

    /**
     * Best-effort estimate of total planned work in minutes for orders that do
     * NOT have minute-level planning timestamps (those use
     * {@see plannedDurationMinutes()} instead). Falls back through concrete
     * batch-step durations, then the product's process-snapshot step estimates.
     *
     * Returns null when neither source yields a positive duration
     * ("unestimated") so callers can surface the order rather than silently
     * treating it as zero load.
     */
    public function estimatedDurationMinutes(): ?int
    {
        // 1. Concrete batch-step durations (actual planned runtimes per step).
        if ($this->relationLoaded('batches')) {
            $sum = 0;
            foreach ($this->batches as $batch) {
                if (! $batch->relationLoaded('steps')) {
                    continue;
                }
                foreach ($batch->steps as $step) {
                    $sum += (int) ($step->duration_minutes ?? 0);
                }
            }
            if ($sum > 0) {
                return $sum;
            }
        }

        // 2. Process-snapshot step estimates captured from the product template.
        // Steps may carry fractions of a minute; sum them first, then round the
        // total up to whole minutes.
        $sum = 0.0;
        foreach ($this->process_snapshot['steps'] ?? [] as $step) {
            $sum += (float) ($step['estimated_duration_minutes'] ?? 0);
        }

        return $sum > 0 ? (int) ceil($sum) : null;
    }

    /**
     * ISA-95 L4 standard production time (#52): from the frozen snapshot's standard
     * times, Σ(setup + run_per_unit × planned_qty) across steps. This is the
     * planning/costing target that flows down from the ERP BOM, distinct from the
     * total estimate above. Null when no step carries standard times.
     */
    public function estimatedStandardProductionMinutes(): ?int
    {
        $steps = $this->process_snapshot['steps'] ?? [];
        $qty = (float) ($this->planned_qty ?? 0);
        $total = 0.0;
        $hasStandard = false;

        // Mirror batch materialization: within a variant group only the selected
        // path runs (default flag, else the lowest step_number), so the standard
        // must not sum skipped siblings — that would inflate the costing target.
        $chosen = $this->selectedVariantSteps($steps);

        foreach ($steps as $step) {
            $group = $step['variant_group'] ?? null;
            if ($group !== null && isset($chosen[$group]) && ($step['step_number'] ?? null) !== $chosen[$group]) {
                continue;
            }

            $setup = $step['setup_time_minutes'] ?? null;
            $run = $step['run_time_per_unit_minutes'] ?? null;
            if ($setup === null && $run === null) {
                continue;
            }
            $hasStandard = true;
            $total += (float) ($setup ?? 0) + (float) ($run ?? 0) * $qty;
        }

        return $hasStandard ? (int) round($total) : null;
    }

    /**
     * The pre-selected step_number per variant group: the one flagged default,
     * else the lowest step_number in the group. Mirrors
     * WorkOrderService::createBatchStepsFromSnapshot so estimates match execution.
     *
     * @param  array<int, array<string, mixed>>  $steps
     * @return array<string, int>
     */
    public function selectedVariantSteps(array $steps): array
    {
        $chosen = [];
        $explicit = [];
        foreach ($steps as $s) {
            $group = $s['variant_group'] ?? null;
            if ($group === null) {
                continue;
            }
            $num = $s['step_number'];
            if (! empty($s['is_default_variant'])) {
                if (empty($explicit[$group])) {
                    $chosen[$group] = $num;
                    $explicit[$group] = true;
                }
            } elseif (empty($explicit[$group])) {
                $chosen[$group] = isset($chosen[$group]) ? min($chosen[$group], $num) : $num;
            }
        }

        return $chosen;
    }

    /**
     * The engineering documents (#179) frozen onto this order at release, as
     * immutable snapshot references. Backfills the display fields
     * (original_filename/entry_point/file_size) for orders snapshotted before
     * those were frozen, by joining the live document by id (withTrashed).
     *
     * @return array<int, array<string, mixed>>
     */
    public function frozenEngineeringDocuments(): array
    {
        $refs = $this->process_snapshot['engineering_documents'] ?? [];

        $missing = collect($refs)
            ->reject(fn ($r) => array_key_exists('original_filename', $r))
            ->pluck('document_id')
            ->filter()
            ->all();

        if ($missing) {
            $live = EngineeringDocument::withTrashed()->findMany($missing)->keyBy('id');
            $refs = array_map(function (array $r) use ($live) {
                if (! array_key_exists('original_filename', $r) && ($d = $live->get($r['document_id'] ?? null))) {
                    $r['original_filename'] = $d->original_filename;
                    $r['entry_point'] = $d->entry_point;
                    $r['file_size'] = $d->file_size;
                }

                return $r;
            }, $refs);
        }

        return array_values($refs);
    }

    /**
     * Labor multiplier turning this order's machine-hours into person-hours for
     * the schedule-capacity crew axis: the duration-weighted average operators
     * across its process-snapshot steps — i.e. Σ(step minutes × operators) ÷
     * Σ(step minutes), so true person-hours = machine-hours × this factor.
     *
     * Falls back to the heaviest step's operator count when no step has a
     * duration, and to 1 when the snapshot has no steps/operators. A step with
     * a missing or zero operator count is treated as needing one operator.
     */
    public function operatorFactor(): float
    {
        $totalMinutes = 0;
        $weighted = 0;
        $maxOperators = 0;

        foreach ($this->process_snapshot['steps'] ?? [] as $step) {
            $operators = max(1, (int) ($step['required_operators'] ?? 1));
            $minutes = (float) ($step['estimated_duration_minutes'] ?? 0);
            $maxOperators = max($maxOperators, $operators);
            if ($minutes > 0) {
                $totalMinutes += $minutes;
                $weighted += $minutes * $operators;
            }
        }

        if ($totalMinutes > 0) {
            return $weighted / $totalMinutes;
        }

        return max(1, $maxOperators);
    }

    /**
     * The currency `unit_price` is in: the one the ERP sent, else the
     * installation currency. Null when the order has no price at all.
     */
    public function effectivePriceCurrency(): ?string
    {
        if ($this->unit_price === null) {
            return null;
        }

        return $this->price_currency ?: CurrencyRegistry::current();
    }

    /**
     * Get the customer this work order was placed for (nullable).
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Get the line that owns this work order.
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(Line::class);
    }

    /**
     * Whether machine counter signals should drive produced_qty for this order
     * (counting_source is machine or both).
     */
    public function isMachineCounted(): bool
    {
        return in_array($this->counting_source, [self::COUNTING_MACHINE, self::COUNTING_BOTH], true);
    }

    /**
     * Whether operators may manually enter produced quantities for this order
     * (counting_source is operator or both). Machine-only orders block manual
     * entry so the machine stays the single source of truth.
     */
    public function allowsOperatorEntry(): bool
    {
        return in_array($this->counting_source, [self::COUNTING_OPERATOR, self::COUNTING_BOTH], true)
            || $this->counting_source === null;
    }

    /** Routed transfer orders derive output from their batch steps. */
    public function usesStepLedger(): bool
    {
        if (! \App\Support\ProductionFlow::isTransfer()) {
            return false;
        }

        return ! empty($this->process_snapshot['steps'])
            || $this->batches()->where('status', '!=', Batch::STATUS_CANCELLED)->whereHas('steps')->exists();
    }

    /**
     * Whether this order's output is recorded through its batch steps, so a
     * quantity must not be added straight onto the order: always for a routed
     * order in transfer flow, and in whole-batch flow as soon as a step of a
     * live batch has started. Adding a quantity there closed the order while
     * its batches were still mid-routing, and posted the receipt without the
     * batches' lots. A routed order nobody has started stays countable by
     * quantity, for lines that only count at the station.
     */
    public function recordsOutputOnSteps(): bool
    {
        if ($this->usesStepLedger()) {
            return true;
        }

        // Pages that list orders already hold the batches and their steps:
        // answer from those instead of a query per order.
        if ($this->relationLoaded('batches') && $this->batches->every(fn (Batch $b) => $b->relationLoaded('steps'))) {
            return $this->batches->contains(fn (Batch $b) => $b->status !== Batch::STATUS_CANCELLED
                && $b->steps->contains(fn ($step) => $step->started_at !== null));
        }

        return $this->batches()
            ->where('status', '!=', Batch::STATUS_CANCELLED)
            ->whereHas('steps', fn ($q) => $q->whereNotNull('started_at'))
            ->exists();
    }

    /**
     * Extra schedule segments beyond the primary placement — the order also
     * runs on these lines/dates (a multi-line staircase or concurrent runs).
     */
    public function extraPlacements(): HasMany
    {
        return $this->hasMany(WorkOrderPlacement::class)->orderBy('due_date')->orderBy('shift_number');
    }

    /**
     * Get the product type for this work order.
     */
    public function productType(): BelongsTo
    {
        return $this->belongsTo(ProductType::class);
    }

    /** The product revision this order is producing (#180); null for legacy orders. */
    public function productRevision(): BelongsTo
    {
        return $this->belongsTo(ProductRevision::class);
    }

    /**
     * BOMs (process templates) linked to this work order. An order may reference
     * more than one BOM (variant / alternative bills of materials); all linked
     * BOMs drive its requirements and consumption via the merged snapshot. Orders
     * with no rows here fall back to the legacy single auto-picked active template
     * - see {@see WorkOrderService::buildProcessSnapshot()}. The pivot's
     * `is_active` flag (always true today) is reserved for per-link deactivation.
     */
    public function bomTemplates(): BelongsToMany
    {
        return $this->belongsToMany(ProcessTemplate::class, 'work_order_boms')
            ->withPivot(['is_active', 'sort_order'])
            ->withTimestamps()
            ->orderByPivot('sort_order');
    }

    /**
     * Get the line status (kanban status) for this work order.
     */
    public function lineStatus(): BelongsTo
    {
        return $this->belongsTo(LineStatus::class);
    }

    /** Structured production stops (#182), newest first. */
    public function stops(): HasMany
    {
        return $this->hasMany(WorkOrderStop::class)->orderByDesc('stopped_at');
    }

    /** Controlled change requests raised against this order (#182). */
    public function changeRequests(): HasMany
    {
        return $this->hasMany(WorkOrderChangeRequest::class)->orderByDesc('id');
    }

    /** Every configuration this order has run under, oldest first (#182). */
    public function snapshots(): HasMany
    {
        return $this->hasMany(WorkOrderSnapshot::class)->orderBy('version');
    }

    /**
     * The stop currently holding production, if any. At most one is open at a time —
     * WorkOrderStopService refuses a second.
     */
    public function openStop(): ?WorkOrderStop
    {
        return $this->stops()->whereNull('resumed_at')->first();
    }

    /** Held for a configuration change, so resuming needs an applied change request. */
    public function isOnChangeHold(): bool
    {
        return $this->status === self::STATUS_CHANGE_HOLD;
    }

    /**
     * Get the batches for this work order.
     */
    public function batches(): HasMany
    {
        return $this->hasMany(Batch::class)->orderBy('batch_number');
    }

    /** Material allocations pulled for this work order (#99 reconciliation). */
    public function allocations(): HasMany
    {
        return $this->hasMany(MaterialAllocation::class);
    }

    /** Serialised units built for this order (unit-level tracking). */
    public function serialUnits(): HasMany
    {
        return $this->hasMany(SerialUnit::class);
    }

    /** Pallets packed for this work order. */
    public function pallets(): HasMany
    {
        return $this->hasMany(Pallet::class);
    }

    /**
     * Get the issues for this work order.
     */
    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    public function eans(): HasMany
    {
        return $this->hasMany(WorkOrderEan::class);
    }

    /**
     * Get the scrap entries reported against this work order.
     */
    public function scrapEntries(): HasMany
    {
        return $this->hasMany(ScrapEntry::class);
    }

    /**
     * Manually-recorded additional costs booked against this work order.
     */
    public function additionalCosts(): HasMany
    {
        return $this->hasMany(AdditionalCost::class);
    }

    /**
     * Employee time blocks (tachograph activities) attributed to this work order.
     */
    public function employeeActivities(): HasMany
    {
        return $this->hasMany(EmployeeActivity::class);
    }

    /**
     * Material allocations (and their actual consumption) for this work order.
     */
    public function materialAllocations(): HasMany
    {
        return $this->hasMany(MaterialAllocation::class);
    }

    /**
     * Get the open blocking issues for this work order: its own, plus any
     * issue holding its whole line stopped (filed on another order of the
     * same line). Every start/resume gate goes through this, so a line block
     * holds all the line's orders, not only the one it was reported on.
     */
    public function openBlockingIssues()
    {
        return Issue::query()
            ->blocking()
            ->where(fn ($q) => $q
                ->where('work_order_id', $this->id)
                ->when($this->line_id !== null, fn ($q) => $q->orWhere(fn ($q) => $q
                    ->where('blocks_line', true)
                    ->whereHas('productionDowntime', fn ($d) => $d->where('line_id', $this->line_id)))))
            ->get();
    }

    /**
     * Check if this work order is blocked by any open issues.
     */
    public function isBlocked(): bool
    {
        return $this->openBlockingIssues()->isNotEmpty();
    }

    /**
     * Check if this work order is complete.
     */
    /** Transfer flow: what its batches have made, without cancelled ones. */
    public function producedByLiveBatches(): float
    {
        return (float) $this->batches()->where('status', '!=', Batch::STATUS_CANCELLED)->sum('produced_qty');
    }

    public function isComplete(): bool
    {
        $allowOverproduction = \App\Support\ProductionRules::allowOverproduction();

        if ($allowOverproduction) {
            return $this->produced_qty >= $this->planned_qty;
        }

        return (float) $this->produced_qty >= (float) $this->planned_qty;
    }

    /**
     * Total scrap quantity reported against this work order.
     *
     * Reads from the loaded relation when available (avoids an extra query
     * after eager loading) and otherwise aggregates in the database.
     */
    public function totalScrapQty(): float
    {
        if ($this->relationLoaded('scrapEntries')) {
            return (float) $this->scrapEntries->sum('quantity');
        }

        return (float) $this->scrapEntries()->sum('quantity');
    }

    /**
     * Quality metric for this work order: the share of produced units that
     * were not scrapped, as a percentage. Scrap entries automatically pull
     * this down. Returns null when nothing has been produced yet.
     */
    public function qualityPct(): ?float
    {
        $produced = (float) $this->produced_qty;

        if ($produced <= 0) {
            return null;
        }

        $good = max(0.0, $produced - $this->totalScrapQty());

        return round(($good / $produced) * 100, 2);
    }

    /**
     * Scope to filter by status. Accepts a single value or an array — mobile
     * uses `?status[]=A&status[]=B` to match multiple statuses at once.
     */
    public function scopeStatus($query, string|array $status)
    {
        if (is_array($status)) {
            return $query->whereIn('status', $status);
        }

        return $query->where('status', $status);
    }

    /**
     * Production has started and is to go on, also while it is stopped. A
     * status alone does not say so: an order can be set to paused or blocked
     * before it has started. Only a running one can be put on change hold.
     */
    public function isUnderway(): bool
    {
        if (! in_array($this->status, self::HELD_STATUSES, true)) {
            return $this->status === self::STATUS_IN_PROGRESS;
        }

        return $this->status === self::STATUS_CHANGE_HOLD
            || ($this->status === self::STATUS_BLOCKED && $this->status_before_block === self::STATUS_IN_PROGRESS)
            || (float) $this->produced_qty > 0
            || $this->batches->whereIn('status', [Batch::STATUS_IN_PROGRESS, Batch::STATUS_DONE])->isNotEmpty();
    }

    /** Scope to orders that are underway, see {@see isUnderway()}. */
    public function scopeUnderway($query)
    {
        return $query->where(fn ($query) => $query
            ->whereIn('status', [self::STATUS_IN_PROGRESS, self::STATUS_CHANGE_HOLD])
            ->orWhere(fn ($blocked) => $blocked
                ->where('status', self::STATUS_BLOCKED)
                ->where('status_before_block', self::STATUS_IN_PROGRESS))
            ->orWhere(fn ($stopped) => $stopped
                ->whereIn('status', [self::STATUS_PAUSED, self::STATUS_BLOCKED])
                ->where(fn ($started) => $started
                    ->where('produced_qty', '>', 0)
                    ->orWhereHas('batches', fn ($batch) => $batch->whereIn('status', [Batch::STATUS_IN_PROGRESS, Batch::STATUS_DONE])))));
    }

    /**
     * The Monday of the week the order is planned for. With a week number,
     * `production_year` is the ISO year the week belongs to. Without a year it
     * is the week nearest to today. Null when there is no such week: only some
     * years have a week 53. Such an order is in the backlog.
     */
    public function weekStart(): ?Carbon
    {
        $week = (int) $this->week_number;
        if ($week === 0) {
            return null;
        }
        $year = $this->production_year ?? IsoWeek::nearestYear($week, now());

        return $year !== null && IsoWeek::exists($year, $week) ? IsoWeek::monday($year, $week) : null;
    }

    /**
     * Scope to orders without a week, or with one that does not exist, as
     * {@see weekStart()} reads it. Never unknown to SQL, so it can be negated.
     */
    public function scopeWithoutWeek($query)
    {
        return $query->where(fn ($query) => $query
            ->whereNull('week_number')
            ->orWhereNotBetween('week_number', [1, 53])
            ->orWhere(fn ($last) => $last
                ->where('week_number', 53)
                ->where(fn ($year) => $year
                    ->where(fn ($saved) => $saved
                        ->whereNotNull('production_year')
                        ->whereNotIn('production_year', IsoWeek::yearsWithWeek53()))
                    ->when(IsoWeek::nearestYear(53, now()) === null, fn ($year) => $year->orWhereNull('production_year')))));
    }

    /**
     * Scope to orders planned for one of the weeks a range touches, as
     * {@see weekStart()} reads them.
     */
    public function scopePlannedForWeeks($query, Carbon $from, Carbon $to)
    {
        return $query->where(function ($weeks) use ($from, $to) {
            for ($monday = $from->copy()->startOfWeek(); $monday->lte($to); $monday->addWeek()) {
                [$year, $week] = [$monday->isoWeekYear, $monday->isoWeek()];
                $weeks->orWhere(fn ($query) => $query
                    ->where('week_number', $week)
                    ->where(fn ($query) => $query
                        ->where('production_year', $year)
                        ->when(IsoWeek::nearestYear($week, now()) === $year, fn ($query) => $query->orWhereNull('production_year'))));
            }
        });
    }

    /**
     * The production planner's backlog — the one definition of it: active
     * orders with no line, or with nothing that places them in time (no due
     * date, planned start or week that exists). The planner board and the
     * dashboard's "Orders not scheduled" tile both read it, so they agree.
     */
    public function scopePlannerBacklog($query)
    {
        return $query->whereIn('status', self::ACTIVE_STATUSES)
            ->where(function ($q) {
                $q->whereNull('line_id')
                    ->orWhere(function ($q2) {
                        $q2->whereNull('due_date')->withoutWeek()->whereNull('planned_start_at');
                    });
            });
    }

    /**
     * Scope to filter by line.
     */
    public function scopeForLine($query, int $lineId)
    {
        return $query->where('line_id', $lineId);
    }

    /**
     * Scope to get work orders for a specific user's assigned lines.
     */
    public function scopeForUser($query, User $user)
    {
        // Admins and Supervisors see all work orders regardless of line assignment
        if ($user->hasAnyRole(['Admin', 'Supervisor'])) {
            return $query;
        }

        $lineIds = $user->lines()->pluck('lines.id');

        return $query->whereIn('line_id', $lineIds);
    }

    /**
     * Scope to order by priority and due date.
     */
    public function scopeByPriority($query)
    {
        return $query->orderBy('priority_score', 'desc')
            ->orderBy('priority', 'desc')
            ->orderBy('due_date', 'asc')
            ->orderBy('created_at', 'asc');
    }

    /**
     * Scope to filter by packable state.
     * Packable work orders must be in DONE or IN_PROGRESS state.
     */
    public function scopePackable($query)
    {
        return $query->whereIn('status', [self::STATUS_DONE, self::STATUS_IN_PROGRESS]);
    }

    /** Children soft-deleted/restored together with this model (mirrors DB FK cascades). */
    public function softDeleteCascades(): array
    {
        return [
            [\App\Models\Batch::class, 'work_order_id'],
            [\App\Models\WorkOrderEan::class, 'work_order_id'],
            [\App\Models\AdditionalCost::class, 'work_order_id'],
            [\App\Models\ScrapEntry::class, 'work_order_id'],
            [\App\Models\WorkOrderShiftEntry::class, 'work_order_id'],
            [\App\Models\Issue::class, 'work_order_id'],
            [\App\Models\Pallet::class, 'work_order_id'],
        ];
    }
}
