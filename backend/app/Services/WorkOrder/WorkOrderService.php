<?php

namespace App\Services\WorkOrder;

use App\Exceptions\InsufficientStockException;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Material\MaterialAllocationService;
use App\Support\ProductionFlow;
use App\Support\ProductionRules;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkOrderService
{
    /**
     * The status transitions a user can drive from the list/detail screens.
     *
     * `from` is the set of statuses the transition is legal in; anything else is
     * refused. Bulk and single-order actions both read this table, so the two can
     * never disagree about what is allowed.
     *
     * @return array<string, array{from: list<string>, to: string, verb: string, error: string, success: string, bulk: string}>
     */
    public static function transitions(): array
    {
        $nonTerminal = array_values(array_diff([
            WorkOrder::STATUS_PENDING,
            WorkOrder::STATUS_ACCEPTED,
            WorkOrder::STATUS_IN_PROGRESS,
            WorkOrder::STATUS_BLOCKED,
            WorkOrder::STATUS_PAUSED,
        ], WorkOrder::TERMINAL_STATUSES));

        return [
            'cancel' => [
                'from' => $nonTerminal,
                'to' => WorkOrder::STATUS_CANCELLED,
                'verb' => 'cancelled',
                'success' => 'Work order :order cancelled.',
                'bulk' => ':count work order(s) cancelled.',
                'error' => 'Cannot cancel a work order that is already in a terminal state.',
            ],
            'accept' => [
                'from' => [WorkOrder::STATUS_PENDING],
                'to' => WorkOrder::STATUS_ACCEPTED,
                'verb' => 'accepted',
                'success' => 'Work order :order accepted.',
                'bulk' => ':count work order(s) accepted.',
                'error' => 'Only PENDING work orders can be accepted.',
            ],
            'reject' => [
                'from' => [WorkOrder::STATUS_PENDING, WorkOrder::STATUS_ACCEPTED],
                'to' => WorkOrder::STATUS_REJECTED,
                'verb' => 'rejected',
                'success' => 'Work order :order rejected.',
                'bulk' => ':count work order(s) rejected.',
                'error' => 'Only PENDING or ACCEPTED work orders can be rejected.',
            ],
            'pause' => [
                'from' => [WorkOrder::STATUS_IN_PROGRESS],
                'to' => WorkOrder::STATUS_PAUSED,
                'verb' => 'paused',
                'success' => 'Work order :order paused.',
                'bulk' => ':count work order(s) paused.',
                'error' => 'Only IN_PROGRESS work orders can be paused.',
            ],
            'resume' => [
                'from' => [WorkOrder::STATUS_PAUSED],
                'to' => WorkOrder::STATUS_IN_PROGRESS,
                'verb' => 'resumed',
                'success' => 'Work order :order resumed.',
                'bulk' => ':count work order(s) resumed.',
                'error' => 'Only PAUSED work orders can be resumed.',
            ],
            'reopen' => [
                'from' => WorkOrder::TERMINAL_STATUSES,
                'to' => WorkOrder::STATUS_IN_PROGRESS,
                'verb' => 'reopened',
                'success' => 'Work order :order reopened.',
                'bulk' => ':count work order(s) reopened.',
                'error' => 'Only terminal work orders (DONE, REJECTED, CANCELLED) can be reopened.',
            ],
        ];
    }

    /** The rule for one action, or null when the action isn't a known transition. */
    public static function transition(string $action): ?array
    {
        return self::transitions()[$action] ?? null;
    }

    /** Whether `$action` is legal from this order's current status. */
    public static function canTransition(WorkOrder $workOrder, string $action): bool
    {
        $rule = self::transition($action);

        return $rule !== null && in_array($workOrder->status, $rule['from'], true)
            && (! in_array($rule['to'], [WorkOrder::STATUS_IN_PROGRESS, WorkOrder::STATUS_DONE], true) || ! $workOrder->plannedStartBlocker());
    }

    /**
     * Apply a status transition, or refuse it.
     *
     * @return array{ok: bool, message: string} `message` is the success line or
     *                                          the rule's refusal text.
     */
    public static function applyTransition(WorkOrder $workOrder, string $action): array
    {
        try {
            return DB::transaction(function () use ($workOrder, $action) {
                return self::applyTransitionLocked(WorkOrder::whereKey($workOrder->id)->lockForUpdate()->firstOrFail(), $action);
            });
        } catch (\DomainException|InsufficientStockException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Save an order's new status and move its material along with it: calling
     * the order off puts back what its unfinished batches have not used, and
     * reopening it takes that again. The material goes first: saving the status
     * tells the outside world (webhooks), so nothing may refuse it after that.
     *
     * Call it in a transaction, with the order locked. The status it has already
     * moves nothing.
     *
     * @param  array<string, mixed>  $changes  saved along with the status
     *
     * @throws \DomainException|InsufficientStockException when the material cannot follow, or the order
     *                                                     would be finished without being reopened; the status must then be rolled back.
     */
    public static function changeStatus(WorkOrder $workOrder, string $status, array $changes = []): void
    {
        $materials = app(MaterialAllocationService::class);

        if ($status !== $workOrder->status) {
            $calledOff = in_array($workOrder->status, WorkOrder::CALLED_OFF_STATUSES, true);

            if ($calledOff && $status === WorkOrder::STATUS_DONE) {
                throw new \DomainException(__('Production is stopped for this work order.'));
            }

            if (in_array($status, WorkOrder::CALLED_OFF_STATUSES, true)) {
                $materials->releaseForOrder($workOrder);
            } elseif (! in_array($status, WorkOrder::TERMINAL_STATUSES, true)) {
                // Whatever the order was before: only what was put back is taken.
                $materials->takeAgainForOrder($workOrder);

                // Batches cancelled meanwhile no longer count.
                if ($calledOff && ProductionFlow::isTransfer()
                    && $workOrder->batches()->where('status', Batch::STATUS_CANCELLED)->where('produced_qty', '>', 0)->exists()) {
                    $changes += ['produced_qty' => $workOrder->producedByLiveBatches()];
                }
            }
        }

        $workOrder->update(['status' => $status] + $changes);
    }

    /**
     * Finish an order with the quantity it made. Checked again on the locked
     * order, as it may be called off at the same moment.
     */
    public static function complete(WorkOrder $workOrder, float $producedQty): bool
    {
        return DB::transaction(function () use ($workOrder, $producedQty) {
            $locked = WorkOrder::whereKey($workOrder->id)->lockForUpdate()->firstOrFail();

            return $locked->status === WorkOrder::STATUS_IN_PROGRESS && $locked->update([
                'status' => WorkOrder::STATUS_DONE,
                'produced_qty' => $producedQty,
                'completed_at' => now(),
            ]);
        });
    }

    private static function applyTransitionLocked(WorkOrder $workOrder, string $action): array
    {
        $rule = self::transition($action);
        if ($rule === null) {
            return ['ok' => false, 'message' => 'Unknown action.'];
        }

        if (in_array($rule['to'], [WorkOrder::STATUS_IN_PROGRESS, WorkOrder::STATUS_DONE], true) && ($message = $workOrder->plannedStartBlocker())) {
            return ['ok' => false, 'message' => $message];
        }

        if (! self::canTransition($workOrder, $action)) {
            return ['ok' => false, 'message' => $rule['error']];
        }

        self::changeStatus($workOrder, $rule['to']);

        return ['ok' => true, 'message' => __($rule['success'], ['order' => $workOrder->order_no])];
    }

    /**
     * Apply one transition to many selected orders (a list's bulk-action bar).
     *
     * Orders the transition is illegal for are skipped rather than failing the
     * whole request — a selection spanning mixed statuses is the normal case, and
     * the caller is told how many were skipped. So is an order whose material
     * cannot follow, and the caller is told why. Each order is a transaction of
     * its own: their materials are locked as they come, and held together they
     * could deadlock with someone else's.
     *
     * @param  list<int>  $ids
     * @return string the message to flash back
     */
    public static function applyBulkTransition(array $ids, string $action): string
    {
        $rule = self::transitions()[$action];

        $applied = $skipped = 0;
        $refused = [];

        // Individual updates preserve model events and live notifications.
        foreach (WorkOrder::whereIn('id', $ids)->orderBy('id')->pluck('order_no', 'id') as $id => $orderNo) {
            try {
                DB::transaction(function () use ($id, $rule, $action, &$applied, &$skipped) {
                    $order = WorkOrder::whereKey($id)->lockForUpdate()->first();
                    if ($order === null || ! self::canTransition($order, $action)) {
                        $skipped++;

                        return;
                    }
                    self::changeStatus($order, $rule['to']);
                    $applied++;
                });
            } catch (\DomainException|InsufficientStockException $e) {
                $refused[] = $orderNo.': '.$e->getMessage();
            }
        }

        $message = __($rule['bulk'], ['count' => $applied]);

        if ($skipped > 0) {
            $message .= ' '.__(':count skipped (not applicable in their current status).', ['count' => $skipped]);
        }

        foreach ($refused as $reason) {
            $message .= ' '.$reason;
        }

        return $message;
    }

    /**
     * Create a new work order with process snapshot.
     *
     * @throws \Exception
     */
    public function createWorkOrder(array $data): WorkOrder
    {
        return DB::transaction(function () use ($data) {
            // Build the immutable process snapshot from the selected BOM(s).
            // With no explicit selection this resolves the single active template
            // for the product type - the legacy single-BOM behaviour.
            $processSnapshot = $this->buildProcessSnapshot(
                $data['product_type_id'] ?? null,
                $data['bom_template_ids'] ?? [],
            );

            // Embed an immutable revision block (#180) so the order always shows
            // which product revision it was released under, even if a newer
            // revision is released later or the revision is edited/obsoleted.
            $processSnapshot = $this->attachRevisionSnapshot($processSnapshot, $data['product_revision_id'] ?? null);

            // Freeze the released engineering documents (#179) active for this
            // product/revision at release time, so a newer document revision
            // uploaded later never alters this (or any historical) work order.
            $processSnapshot = $this->attachEngineeringSnapshot($processSnapshot, $data);

            // Create work order
            $workOrder = WorkOrder::create([
                'order_no' => $data['order_no'],
                'customer_order_no' => $data['customer_order_no'] ?? null,
                'customer_id' => $data['customer_id'] ?? null,
                'line_id' => $data['line_id'] ?? null,
                'product_type_id' => $data['product_type_id'] ?? null,
                'product_revision_id' => $data['product_revision_id'] ?? null,
                'process_snapshot' => $processSnapshot,
                'planned_qty' => $data['planned_qty'],
                'unit_price' => $data['unit_price'] ?? null,
                'produced_qty' => 0,
                'counting_source' => $data['counting_source'] ?? WorkOrder::COUNTING_OPERATOR,
                'status' => WorkOrder::STATUS_PENDING,
                'priority' => $data['priority'] ?? 0,
                'due_date' => $data['due_date'] ?? null,
                'planned_start_at' => $data['planned_start_at'] ?? null,
                'description' => $data['description'] ?? null,
                'extra_data' => $data['extra_data'] ?? null,
                'custom_fields' => $data['custom_fields'] ?? null,
            ]);

            // Record which BOMs back the snapshot so the selection can be shown
            // and switched later. Nothing to record when the order has no template.
            if (! empty($processSnapshot['bom_template_ids'])) {
                $this->syncBomSelection($workOrder, $processSnapshot['bom_template_ids']);
            }

            return $workOrder;
        });
    }

    /**
     * Merge an immutable `revision` block into the process snapshot for the given
     * product revision (#180). Returns the snapshot unchanged when no revision is
     * selected; initialises an array snapshot when the order has no BOM/template.
     */
    private function attachRevisionSnapshot(?array $snapshot, ?int $revisionId): ?array
    {
        if (! $revisionId) {
            return $snapshot;
        }

        $revision = \App\Models\ProductRevision::find($revisionId);
        if (! $revision) {
            return $snapshot;
        }

        $snapshot ??= [];
        $snapshot['revision'] = [
            'revision_id' => $revision->id,
            'revision_code' => $revision->revision_code,
            'lifecycle_at_release' => $revision->lifecycle_status?->value,
            'process_template_id' => $revision->process_template_id,
            'released_at' => $revision->released_at?->toIso8601String(),
            'snapshotted_at' => now()->toIso8601String(),
        ];

        return $snapshot;
    }

    /**
     * Freeze the RELEASED engineering documents (#179) active for the order's
     * product revision and product type at release time. Stored as compact
     * references (id + revision + checksum + lifecycle) in the immutable process
     * snapshot, so uploading a newer document revision later never rewrites this
     * or any historical work order. Returns the snapshot unchanged when nothing
     * is attached.
     *
     * @param  array<string, mixed>  $data
     */
    private function attachEngineeringSnapshot(?array $snapshot, array $data): ?array
    {
        $owners = [];
        if (! empty($data['product_revision_id'])) {
            $owners[] = ['product_revision', (int) $data['product_revision_id']];
        }
        if (! empty($data['product_type_id'])) {
            $owners[] = ['product_type', (int) $data['product_type_id']];
        }
        if (! $owners) {
            return $snapshot;
        }

        // Only freeze documents that are RELEASED and in their effectivity window
        // at snapshot time — a future-dated or expired release is not active yet /
        // any more and must not be captured onto the order. effective_from/to are
        // DATE columns, so compare against today's DATE (not the full datetime), or
        // a document effective "through today" is dropped once the clock passes
        // midnight.
        $today = now()->toDateString();
        $docs = \App\Models\EngineeringDocument::query()
            ->where('lifecycle_status', \App\Enums\EngineeringDocumentLifecycle::Released)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $today))
            ->where(function ($q) use ($owners) {
                foreach ($owners as [$type, $id]) {
                    $q->orWhere(fn ($qq) => $qq->where('entity_type', $type)->where('entity_id', $id));
                }
            })
            ->get();

        if ($docs->isEmpty()) {
            return $snapshot;
        }

        $snapshot ??= [];
        $snapshot['engineering_documents'] = $docs->map(fn ($d) => [
            'document_id' => $d->id,
            'entity_type' => $d->entity_type,
            'entity_id' => $d->entity_id,
            // Frozen display fields so the operator view is self-sufficient (no
            // live lookup needed) and shows exactly what was released.
            'original_filename' => $d->original_filename,
            'entry_point' => $d->entry_point,
            'file_size' => $d->file_size,
            'revision' => $d->revision,
            'package_type' => $d->package_type->value,
            'checksum' => $d->checksum,
            'lifecycle_at_release' => $d->lifecycle_status->value,
            'released_at' => $d->released_at?->toIso8601String(),
        ])->values()->all();
        $snapshot['engineering_snapshotted_at'] = now()->toIso8601String();

        return $snapshot;
    }

    /**
     * Re-select the BOM(s) backing an existing work order and rebuild its
     * snapshot. An empty selection falls back to the single active template for
     * the product type. Blocked once production has started - the snapshot is
     * the frozen recipe batches were built against, so changing it mid-flight
     * would desync requirements from what was already allocated/consumed.
     *
     * @param  array<int, int|string>  $templateIds
     *
     * @throws \Exception
     */
    public function updateBomSelection(WorkOrder $workOrder, array $templateIds): WorkOrder
    {
        return DB::transaction(function () use ($workOrder, $templateIds) {
            // Serialize against createBatch() on this work order: hold the row lock
            // while checking for batches so a concurrent batch can't slip in between
            // the check and the snapshot rewrite (the snapshot is the frozen recipe
            // batches are built from).
            WorkOrder::whereKey($workOrder->getKey())->lockForUpdate()->first();

            if ($workOrder->batches()->exists()) {
                throw new \Exception('Cannot change BOMs after production has started.');
            }

            $snapshot = $this->buildProcessSnapshot($workOrder->product_type_id, $templateIds);

            // Preserve the immutable frozen blocks verbatim. The revision (#180) and
            // engineering documents (#179) were snapshotted at work-order creation;
            // BOM reselection rebuilds only the BOM/structure and must NOT re-query
            // those from (possibly newer) live records, or the "immutable snapshot"
            // guarantee would break. Copy them across unchanged.
            $existing = $workOrder->process_snapshot ?? [];
            foreach (['revision', 'engineering_documents', 'engineering_snapshotted_at'] as $key) {
                if (array_key_exists($key, $existing)) {
                    $snapshot ??= [];
                    $snapshot[$key] = $existing[$key];
                }
            }

            $workOrder->update(['process_snapshot' => $snapshot]);
            $this->syncBomSelection($workOrder, $snapshot['bom_template_ids'] ?? []);

            return $workOrder->fresh();
        });
    }

    /**
     * Build the immutable process snapshot for a work order from its BOM
     * selection. The snapshot keeps the flat `bom` list every downstream
     * consumer (requirements, allocation, costing) already reads - but that list
     * is now the material-deduplicated UNION of all selected BOMs, so a material
     * appearing in several BOMs contributes its summed requirement exactly once.
     *
     * Process structure (steps, timing) comes from the FIRST selected BOM (the
     * "primary" template); the others contribute their materials only.
     *
     * @param  array<int, int|string>  $templateIds  Explicit BOM (process template) selection; empty = legacy auto-pick.
     * @return array<string, mixed>|null Null when no template applies (order without a BOM).
     */
    public function buildProcessSnapshot(?int $productTypeId, array $templateIds = []): ?array
    {
        return $this->snapshotOf($this->resolveBomTemplates($productTypeId, $templateIds));
    }

    /**
     * {@see buildProcessSnapshot()} of templates already resolved.
     *
     * @param  EloquentCollection<int, ProcessTemplate>  $templates
     * @return array<string, mixed>|null
     */
    private function snapshotOf(EloquentCollection $templates): ?array
    {
        if ($templates->isEmpty()) {
            return null;
        }

        // Snapshot each selected template once, then stitch: structure from the
        // primary, merged materials from all of them.
        $snapshots = $templates->map(fn (ProcessTemplate $t) => $t->toSnapshot());

        $snapshot = $snapshots->first();
        $merged = $this->mergeBoms($snapshots->pluck('bom')->all());
        // Steps come from the primary BOM only, so a `during` item pulled in from a
        // secondary BOM may reference a step that isn't in this order's flow - it
        // would then never be allocated. Degrade such items to `start` so the
        // material is still consumed (single-BOM orders are unaffected: their
        // `during` items always reference an existing step).
        $stepNumbers = array_column($snapshot['steps'] ?? [], 'step_number');
        $snapshot['bom'] = $this->degradeOrphanDuringItems($merged, $stepNumbers);
        $snapshot['bom_template_ids'] = $templates->pluck('id')->values()->all();
        $snapshot['bom_templates'] = $templates->map(fn (ProcessTemplate $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'version' => $t->version,
        ])->values()->all();

        return $snapshot;
    }

    /**
     * The BOM an order of each product gets when none is chosen, as
     * {@see buildProcessSnapshot()} builds it, for many products at once.
     *
     * @param  list<int>  $productTypeIds
     * @return array<int, list<array<string, mixed>>|null> by product type id. A
     *                                                     product without a process is absent, and null means a component
     *                                                     has been deleted, so no order can be created with that BOM.
     */
    public function defaultBoms(array $productTypeIds): array
    {
        $templates = $this->defaultTemplates()
            ->whereIn('product_type_id', $productTypeIds)
            ->get()
            ->unique('product_type_id')
            ->load(['bomItems.material.materialType', 'bomItems.productType', 'bomItems.templateStep']);

        return $templates->mapWithKeys(fn (ProcessTemplate $template) => [
            $template->product_type_id => $this->hasDeletedMaterial($template) ? null : $this->mergeBoms([$template->bomSnapshot()]),
        ])->all();
    }

    /**
     * The BOM an order of a product would be created with from this choice
     * of BOMs, as {@see buildProcessSnapshot()} builds it. `process` is false
     * when no process applies, and `bom` null when a material in it has been
     * deleted, so no order can be created with it.
     *
     * @param  array<int, int|string>  $templateIds
     * @return array{process: bool, bom: list<array<string, mixed>>|null}
     */
    public function chosenBom(?int $productTypeId, array $templateIds = []): array
    {
        $templates = $this->resolveBomTemplates($productTypeId, $templateIds)->load('bomItems.material');
        if ($templates->isEmpty()) {
            return ['process' => false, 'bom' => null];
        }
        if ($templates->contains(fn (ProcessTemplate $template) => $this->hasDeletedMaterial($template))) {
            return ['process' => true, 'bom' => null];
        }

        // From the templates just checked, so a material deleted meanwhile is not read.
        return ['process' => true, 'bom' => $this->snapshotOf($templates)['bom'] ?? []];
    }

    /** A material line whose material has been deleted. Its BOM items load. */
    private function hasDeletedMaterial(ProcessTemplate $template): bool
    {
        return $template->bomItems->contains(fn ($item) => ! $item->product_type_id && $item->material === null);
    }

    /** Active templates, the one a product's orders use by default first. */
    private function defaultTemplates(): Builder
    {
        return ProcessTemplate::query()->where('is_active', true)->orderByDesc('version');
    }

    /**
     * Resolve the process templates backing an order, in selection order.
     * Explicit ids win (deduplicated, order preserved); otherwise fall back to
     * the single highest-version active template for the product type.
     *
     * @param  array<int, int|string>  $templateIds
     * @return EloquentCollection<int, ProcessTemplate>
     *
     * @throws \InvalidArgumentException When a selected id is unknown or belongs to another product type.
     */
    protected function resolveBomTemplates(?int $productTypeId, array $templateIds): EloquentCollection
    {
        $ids = $this->normalizeIds($templateIds);

        if (! empty($ids)) {
            $found = ProcessTemplate::whereIn('id', $ids)
                ->where('product_type_id', $productTypeId)
                ->get()
                ->keyBy('id');

            // Fail loud rather than silently dropping an id that doesn't exist or
            // belongs to another product type. HTTP requests are already validated,
            // but this is a public service boundary (non-HTTP callers, deletion races).
            if ($found->count() !== count($ids)) {
                throw new \InvalidArgumentException(
                    'Every selected BOM must exist and belong to the work order product type.'
                );
            }

            // Preserve the caller's selection order.
            return new EloquentCollection(
                collect($ids)->map(fn ($id) => $found->get($id))->values()->all(),
            );
        }

        if ($productTypeId === null) {
            return new EloquentCollection;
        }

        $active = $this->defaultTemplates()->where('product_type_id', $productTypeId)->first();

        return new EloquentCollection($active ? [$active] : []);
    }

    /**
     * Merge several snapshot `bom` lists into one, keyed by material so a
     * material shared across BOMs is summed rather than duplicated (the
     * allocation engine keys on material per batch, so duplicates would silently
     * drop the second line). Non-material rows (defensive) pass through verbatim.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $bomLists
     * @return array<int, array<string, mixed>>
     */
    protected function mergeBoms(array $bomLists): array
    {
        $merged = [];
        $passthrough = [];

        foreach ($bomLists as $bom) {
            foreach ($bom as $row) {
                $materialId = $row['material_id'] ?? null;
                if ($materialId === null) {
                    $passthrough[] = $row;

                    continue;
                }

                $merged[$materialId] = isset($merged[$materialId])
                    ? $this->mergeBomRows($merged[$materialId], $row)
                    : $row;
            }
        }

        return array_merge(array_values($merged), $passthrough);
    }

    /**
     * Combine two BOM rows for the same material. When the scrap rate matches we
     * sum the per-unit quantities and keep the rate; when it differs we fold each
     * line's scrap into an effective per-unit quantity (rate → 0) so the total
     * required quantity stays exact. Timing collapses to the earliest either BOM
     * asks for the material.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    protected function mergeBomRows(array $a, array $b): array
    {
        $qtyA = (float) ($a['quantity_per_unit'] ?? 0);
        $qtyB = (float) ($b['quantity_per_unit'] ?? 0);
        $scrapA = (float) ($a['scrap_percentage'] ?? 0);
        $scrapB = (float) ($b['scrap_percentage'] ?? 0);

        if (abs($scrapA - $scrapB) < 1e-9) {
            $a['quantity_per_unit'] = $qtyA + $qtyB;
            $a['scrap_percentage'] = $scrapA;
        } else {
            $a['quantity_per_unit'] = $qtyA * (1 + $scrapA / 100) + $qtyB * (1 + $scrapB / 100);
            $a['scrap_percentage'] = 0.0;
        }

        $aAt = $a['consumed_at'] ?? 'start';
        $bAt = $b['consumed_at'] ?? 'start';
        $a['consumed_at'] = $this->earliestConsumedAt($aAt, $bAt);

        $aStep = $a['step_number'] ?? null;
        $bStep = $b['step_number'] ?? null;

        if ($a['consumed_at'] === 'during') {
            // Consume at the earliest step that needs the material, considering only
            // the rows that are themselves `during` (a start/end row's step is
            // irrelevant to timing), so selection order can't push it to a later step.
            $duringSteps = array_filter(
                [$aAt === 'during' ? $aStep : null, $bAt === 'during' ? $bStep : null],
                fn ($s) => $s !== null,
            );
            $step = $duringSteps ? min($duringSteps) : ($aStep ?? $bStep);
            if ($step !== $aStep) {
                $a = $this->withStepOf($a, $b);
            }
        } elseif ($aStep === null && $bStep !== null) {
            $a = $this->withStepOf($a, $b);
        }

        return $a;
    }

    /**
     * $row consumed at $from's step: the number together with the step's identity
     * and name, so the three never point at different steps.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, mixed>  $from
     * @return array<string, mixed>
     */
    private function withStepOf(array $row, array $from): array
    {
        $row['step_number'] = $from['step_number'] ?? null;
        $row['template_step_id'] = $from['template_step_id'] ?? null;
        $row['step_name'] = $from['step_name'] ?? null;

        return $row;
    }

    /**
     * Re-time any `during` BOM row whose step isn't part of this order's flow to
     * `start`, so a material carried in from a secondary BOM is still consumed
     * rather than silently stranded on a step that never runs.
     *
     * @param  array<int, array<string, mixed>>  $bom
     * @param  array<int, int>  $stepNumbers  Step numbers present in the primary snapshot.
     * @return array<int, array<string, mixed>>
     */
    protected function degradeOrphanDuringItems(array $bom, array $stepNumbers): array
    {
        return array_map(function (array $row) use ($stepNumbers) {
            if (($row['consumed_at'] ?? null) === 'during'
                && ! in_array($row['step_number'] ?? null, $stepNumbers, true)) {
                $row['consumed_at'] = 'start';
            }

            return $row;
        }, $bom);
    }

    /** Earliest of two consumption timings (start < during < end). */
    protected function earliestConsumedAt(string $a, string $b): string
    {
        $rank = ['start' => 0, 'during' => 1, 'end' => 2];

        return ($rank[$a] ?? 0) <= ($rank[$b] ?? 0) ? $a : $b;
    }

    /**
     * Sync the work order → BOM pivot to exactly the given selection, all active,
     * preserving order via sort_order.
     *
     * @param  array<int, int|string>  $templateIds
     */
    public function syncBomSelection(WorkOrder $workOrder, array $templateIds): void
    {
        $payload = [];
        foreach ($this->normalizeIds($templateIds) as $i => $id) {
            $payload[$id] = ['is_active' => true, 'sort_order' => $i];
        }

        $workOrder->bomTemplates()->sync($payload);
    }

    /**
     * Normalize a raw id list: cast to int, drop empties, dedupe, keep order.
     *
     * @param  array<int, int|string|null>  $ids
     * @return array<int, int>
     */
    protected function normalizeIds(array $ids): array
    {
        $seen = [];
        $out = [];
        foreach ($ids as $id) {
            if ($id === null || $id === '') {
                continue;
            }
            $id = (int) $id;
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = $id;
        }

        return $out;
    }

    /**
     * Rebuild a work order's frozen configuration for an approved change (#182).
     *
     * Unlike {@see updateBomSelection()}, this DOES re-resolve the revision block
     * (#180) and the released engineering documents (#179) from live records — that
     * is the point of an engineering change: the order is deliberately moving onto a
     * different revision and its current documents. The previous configuration is not
     * lost, because the caller writes this as a NEW snapshot version and the old one
     * stays readable as its own row.
     *
     * @param  array<int, int|string>  $templateIds
     * @return array<string, mixed>|null Null when the product type has no applicable BOM.
     */
    public function rebuildProcessSnapshot(?int $productTypeId, array $templateIds, ?int $revisionId): ?array
    {
        $snapshot = $this->buildProcessSnapshot($productTypeId, $templateIds);

        // No applicable BOM means there is no process structure to move onto. Report
        // that as null so the caller keeps the current configuration: attaching the
        // revision block to an empty snapshot would return a non-null configuration
        // with no `steps`, and regenerating pending batches from it would delete
        // their steps and rebuild nothing.
        if ($snapshot === null) {
            return null;
        }

        $snapshot = $this->attachRevisionSnapshot($snapshot, $revisionId);

        return $this->attachEngineeringSnapshot($snapshot, [
            'product_revision_id' => $revisionId,
            'product_type_id' => $productTypeId,
        ]);
    }

    /**
     * Generate a batch's steps from a process snapshot. Public so the change-control
     * workflow can re-generate the steps of a batch that has not started yet (#182);
     * batches with executed steps are never regenerated.
     *
     * @param  array<string, mixed>  $processSnapshot
     */
    public function regenerateBatchSteps(Batch $batch, array $processSnapshot): void
    {
        $this->createBatchStepsFromSnapshot($batch, $processSnapshot);
    }

    /**
     * Update an existing work order.
     */
    public function updateWorkOrder(WorkOrder $workOrder, array $data): WorkOrder
    {
        return DB::transaction(function () use ($workOrder, $data) {
            return $this->updateWorkOrderLocked(WorkOrder::whereKey($workOrder->id)->lockForUpdate()->firstOrFail(), $data);
        });
    }

    private function updateWorkOrderLocked(WorkOrder $workOrder, array $data): WorkOrder
    {
        // Don't allow updates to completed work orders
        if ($workOrder->status === WorkOrder::STATUS_DONE) {
            throw new \Exception('Cannot update completed work order');
        }

        $workOrder->update([
            'customer_order_no' => array_key_exists('customer_order_no', $data)
                ? $data['customer_order_no']
                : $workOrder->customer_order_no,
            'customer_id' => array_key_exists('customer_id', $data)
                ? $data['customer_id']
                : $workOrder->customer_id,
            'planned_qty' => $data['planned_qty'] ?? $workOrder->planned_qty,
            'unit_price' => array_key_exists('unit_price', $data)
                ? $data['unit_price']
                : $workOrder->unit_price,
            'priority' => $data['priority'] ?? $workOrder->priority,
            'due_date' => $data['due_date'] ?? $workOrder->due_date,
            'planned_start_at' => array_key_exists('planned_start_at', $data) ? $data['planned_start_at'] : $workOrder->planned_start_at,
            'description' => $data['description'] ?? $workOrder->description,
        ]);

        return $workOrder->fresh();
    }

    /**
     * Quantity a new batch may still take: planned minus what the existing
     * batches already account for. A finished batch counts what it produced
     * (a short batch frees the rest for a replacement), an open one its full
     * target, a cancelled one nothing.
     */
    public function remainingBatchCapacity(WorkOrder $workOrder): float
    {
        return max(0.0, (float) $workOrder->planned_qty - ProductionRules::batchedQty($workOrder));
    }

    /**
     * Refuse a batch a user asks for when the order is closed or the batch would
     * plan more than the order still needs (unless overproduction is allowed in
     * Settings → Production). The planner and importers create batches through
     * createBatch() directly and are not subject to this check. Callers that
     * must not race another batch run it under the work-order row lock.
     *
     * @throws \DomainException when the order is closed (message meant for the user)
     * @throws ValidationException on `target_qty`: a fraction of a piece, or more than the order still needs
     */
    public function assertCanCreateBatch(WorkOrder $workOrder, float $targetQty): void
    {
        if (in_array($workOrder->status, WorkOrder::TERMINAL_STATUSES, true)) {
            throw new \DomainException(__('Work order :order is :status — no new batches can be created.', [
                'order' => $workOrder->order_no,
                'status' => __(ucfirst(strtolower($workOrder->status))),
            ]));
        }

        $productType = $workOrder->productType;
        if ($productType?->isCountedInPieces() && abs($targetQty - round($targetQty)) > 0.000001) {
            throw ValidationException::withMessages(['target_qty' => __('Enter whole pieces — :product is counted in :unit.', [
                'product' => $productType->name,
                'unit' => $productType->unit_of_measure ?: 'pcs',
            ])]);
        }

        if (self::overproductionAllowed()) {
            return;
        }

        $remaining = $this->remainingBatchCapacity($workOrder);
        if ($targetQty - $remaining > 0.0001) {
            throw ValidationException::withMessages(['target_qty' => __('Batch quantity :qty exceeds what the order still needs (:remaining). Allow overproduction in Settings → Production to plan more.', [
                'qty' => rtrim(rtrim(number_format($targetQty, 4, '.', ''), '0'), '.'),
                'remaining' => rtrim(rtrim(number_format($remaining, 4, '.', ''), '0'), '.'),
            ])]);
        }
    }

    /** Settings → Production "Allow overproduction" — see ProductionRules. */
    public static function overproductionAllowed(): bool
    {
        return ProductionRules::allowOverproduction();
    }

    /**
     * Create a new batch for a work order.
     */
    public function createBatch(WorkOrder $workOrder, float $targetQty, ?int $workstationId = null, ?string $lotNumber = null): Batch
    {
        return DB::transaction(function () use ($workOrder, $targetQty, $workstationId, $lotNumber) {
            // Serialize against updateBomSelection() (see there): holding the
            // work-order row lock guarantees this batch is built from the committed
            // snapshot, never one that a concurrent BOM change is mid-rewrite.
            WorkOrder::whereKey($workOrder->getKey())->lockForUpdate()->first();
            $workOrder->refresh();

            // Calculate next batch number. Deleted batches count too: their number
            // is still taken (unique per order), and reusing it would also make
            // the trash and the audit trail ambiguous.
            $lastBatch = $workOrder->batches()->withTrashed()->reorder('batch_number', 'desc')->first();
            $batchNumber = $lastBatch ? $lastBatch->batch_number + 1 : 1;

            // Create batch
            $batch = Batch::create([
                'work_order_id' => $workOrder->id,
                // Stamp the configuration version this batch is generated from (#182),
                // so production before and after an applied change stays attributable
                // to the configuration it was actually built under.
                'snapshot_version' => $workOrder->snapshot_version ?? 1,
                'batch_number' => $batchNumber,
                'target_qty' => $targetQty,
                'produced_qty' => 0,
                'status' => Batch::STATUS_PENDING,
                'workstation_id' => $workstationId,
                'lot_number' => $lotNumber,
                'lot_assigned_at' => $lotNumber ? Batch::LOT_ON_START : null,
            ]);

            // Create batch steps from process snapshot (skipped if no snapshot)
            if (! empty($workOrder->process_snapshot)) {
                $this->createBatchStepsFromSnapshot($batch, $workOrder->process_snapshot);
            }

            return $batch;
        });
    }

    /**
     * Delete a batch nobody has worked on yet (#478) — undoing one created by
     * mistake. It is not hidden: it is cancelled and marked as deleted, by whom
     * and when, so lists and traceability keep showing it as "Deleted"; its
     * number is not reused. Its LOT is freed, so the batch can be created again
     * with the same LOT (the old value stays in the audit trail). Everything
     * that skips a cancelled batch (planned quantity, open batches, completion)
     * skips it too. Refused on a closed or held order, and for a batch an open
     * change request is to take effect from.
     *
     * @throws \DomainException when deleting is switched off, or the batch has been worked on
     */
    public function deleteUntouchedBatch(Batch $batch, User $user): void
    {
        if (! \App\Support\ProductionRules::batchDeletionEnabled()) {
            throw new \DomainException(__('Deleting batches is turned off in Settings → System → Production.'));
        }

        DB::transaction(function () use ($batch, $user) {
            // The order first, as createBatch() and the step services lock it.
            $order = WorkOrder::whereKey($batch->work_order_id)->lockForUpdate()->firstOrFail();
            $locked = Batch::whereKey($batch->getKey())->lockForUpdate()->firstOrFail();

            if (in_array($order->status, [...WorkOrder::TERMINAL_STATUSES, WorkOrder::STATUS_PAUSED, WorkOrder::STATUS_CHANGE_HOLD], true)) {
                throw new \DomainException(__('Work order :order is :status — its batches cannot be deleted.', [
                    'order' => $order->order_no,
                    'status' => __(ucfirst(strtolower(str_replace('_', ' ', $order->status)))),
                ]));
            }

            $pendingChange = \App\Models\WorkOrderChangeRequest::where('effective_from_batch_id', $locked->id)
                ->whereIn('status', [
                    \App\Enums\ChangeRequestStatus::Draft->value,
                    \App\Enums\ChangeRequestStatus::Submitted->value,
                    \App\Enums\ChangeRequestStatus::Approved->value,
                ])
                ->exists();
            if ($pendingChange) {
                throw new \DomainException(__('A change request is to take effect from batch #:number, so it cannot be deleted.', ['number' => $locked->batch_number]));
            }

            if ($locked->status === Batch::STATUS_CANCELLED) {
                throw new \DomainException(__('Batch #:number is already cancelled or deleted.', ['number' => $locked->batch_number]));
            }

            if (! $locked->isUntouched()) {
                throw new \DomainException(__('Batch #:number has already been worked on, so it cannot be deleted.', ['number' => $locked->batch_number]));
            }

            $locked->update([
                'status' => Batch::STATUS_CANCELLED,
                'removed_at' => now(),
                'removed_by_id' => $user->id,
                'lot_number' => null,
                'lot_assigned_at' => null,
            ]);
        });
    }

    /**
     * Create batch steps from work order process snapshot.
     */
    protected function createBatchStepsFromSnapshot(Batch $batch, array $processSnapshot): void
    {
        $steps = $processSnapshot['steps'] ?? [];

        // Resolve the pre-selected step per variant group: the one flagged as
        // default, else the lowest step_number in the group. Siblings start
        // SKIPPED so the operator sees only the chosen path (and can switch).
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

        foreach ($steps as $stepData) {
            $group = $stepData['variant_group'] ?? null;
            $status = BatchStep::STATUS_PENDING;
            if ($group !== null && isset($chosen[$group]) && $stepData['step_number'] !== $chosen[$group]) {
                $status = BatchStep::STATUS_SKIPPED;
            }

            BatchStep::create([
                'batch_id' => $batch->id,
                'step_number' => $stepData['step_number'],
                'name' => $stepData['name'],
                'kind' => $stepData['kind'] ?? \App\Models\TemplateStep::KIND_PRODUCTION,
                'config' => $stepData['config'] ?? null,
                'instruction' => $stepData['instruction'] ?? null,
                'requires_confirmation' => $stepData['requires_confirmation'] ?? false,
                'quantity_entry' => $stepData['quantity_entry'] ?? \App\Models\TemplateStep::QUANTITY_ENTRY_QUANTITIES,
                'workstation_id' => $stepData['workstation_id'] ?? null,
                // ISA-95 (#52): carry the required Equipment Class + planning times
                // down from the snapshot so pool dispatch and the actual-vs-standard
                // comparison have their reference data on the batch step.
                'workstation_type_id' => $stepData['workstation_type_id'] ?? null,
                'estimated_duration_minutes' => $stepData['estimated_duration_minutes'] ?? null,
                'setup_time_minutes' => $stepData['setup_time_minutes'] ?? null,
                'run_time_per_unit_minutes' => $stepData['run_time_per_unit_minutes'] ?? null,
                'status' => $status,
                'is_optional' => $stepData['is_optional'] ?? false,
                'variant_group' => $group,
            ]);
        }

        // Mark the first eligible step(s) READY ("next in line") so the operator
        // can start straight away; the rest stay PENDING until their turn.
        $batch->promoteReadySteps();
    }

    /**
     * Update work order status based on batches and issues.
     */
    public function updateWorkOrderStatus(WorkOrder $workOrder): void
    {
        // Check if blocked by issues
        if ($workOrder->isBlocked()) {
            $workOrder->update(['status' => WorkOrder::STATUS_BLOCKED]);

            return;
        }

        $hasInProgressBatch = $workOrder->batches()
            ->where('status', Batch::STATUS_IN_PROGRESS)
            ->exists();

        // Check if complete. In transfer flow the produced quantity is rolled up
        // live, so it can reach the plan while the last station is still
        // finishing its step — the order closes with its last batch, not before.
        // Whole-batch flow keeps closing the moment the plan is reached.
        $waitForBatches = $hasInProgressBatch && ProductionFlow::isTransfer();
        if ($workOrder->isComplete() && ! $waitForBatches) {
            // A batch can still run after that: the order stays finished when it was.
            if ($workOrder->status !== WorkOrder::STATUS_DONE) {
                $workOrder->update([
                    'status' => WorkOrder::STATUS_DONE,
                    'completed_at' => now(),
                ]);
            }

            return;
        }

        // A finished batch means the order has started, in either flow: between
        // two batches, or after one that fell short (including 100% scrap), it is
        // still on the floor. Back at PENDING it could be deleted or rejected with
        // parts already made, could not be paused, and MRP would plan its whole
        // material demand again.
        $hasFinishedBatch = $workOrder->batches()
            ->where('status', Batch::STATUS_DONE)->exists();
        if ($hasInProgressBatch || $hasFinishedBatch) {
            $workOrder->update(['status' => WorkOrder::STATUS_IN_PROGRESS]);

            return;
        }

        // Nothing run yet: back to waiting - but an order a supervisor already
        // accepted stays accepted (skipping an optional step ahead of time must
        // not undo the acceptance).
        if (! in_array($workOrder->status, [WorkOrder::STATUS_PENDING, WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_DONE], true)) {
            $workOrder->update(['status' => WorkOrder::STATUS_PENDING]);
        }
    }

    /**
     * Get work orders for a specific user's assigned lines.
     *
     * @param  \App\Models\User  $user
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getWorkOrdersForUser($user, array $filters = [])
    {
        return $this->queryWorkOrdersForUser($user, $filters)->get();
    }

    /** Relations the work-order list has always eager-loaded. */
    public const LIST_RELATIONS = ['line', 'productType', 'batches.steps'];

    /**
     * The scalar columns of a summary listing (`fields=summary`). Leaves out the
     * JSON blobs (`process_snapshot`, `extra_data`, `custom_fields`), which make
     * up most of a full row. `id`, `line_id` and `product_type_id` must stay:
     * the eager-loaded relations are matched on them.
     */
    public const LIST_SUMMARY_COLUMNS = [
        'id', 'order_no', 'customer_order_no', 'status', 'priority',
        'planned_qty', 'produced_qty', 'line_id', 'product_type_id',
        'due_date', 'planned_start_at', 'planned_end_at', 'completed_at',
        'description', 'created_at', 'updated_at',
    ];

    /**
     * The work orders a user may see, filtered and in priority order: the query
     * behind `GET /api/v1/work-orders`, left unexecuted so the caller can page it.
     *
     * Filters (all optional): `status` (one or a list), `line_id`, `search`
     * (case-insensitive substring of the order number, customer order number,
     * description, or product type name/code), `due_from` / `due_to` (inclusive
     * calendar dates compared against `due_date`).
     *
     * `$columns` limits the selected work_orders columns (e.g.
     * LIST_SUMMARY_COLUMNS); null selects every column, as the list always has.
     *
     * @param  \App\Models\User  $user
     * @param  list<string>  $relations
     * @param  list<string>|null  $columns
     * @return \Illuminate\Database\Eloquent\Builder<WorkOrder>
     */
    public function queryWorkOrdersForUser($user, array $filters = [], array $relations = self::LIST_RELATIONS, ?array $columns = null)
    {
        $query = WorkOrder::forUser($user)->with($relations);

        if ($columns !== null) {
            $query->select(array_map(fn (string $column) => 'work_orders.'.$column, $columns));
        }

        if ($user->hasRole('Operator') && ! $user->hasAnyRole(['Admin', 'Supervisor'])) {
            $query->availableForProduction();
        }

        // Apply filters
        if (isset($filters['status'])) {
            $query->status($filters['status']);
        }

        if (isset($filters['line_id'])) {
            $query->forLine($filters['line_id']);
        }

        if (isset($filters['search']) && $filters['search'] !== '') {
            $search = $filters['search'];
            // An uncorrelated `IN (SELECT id …)` rather than whereHas's correlated
            // EXISTS; ProductType::query() keeps the soft-delete scope whereHas had.
            $productTypeIds = ProductType::query()
                ->where(fn ($p) => $this->whereContains($p, 'name', $search)
                    ->orWhere(fn ($c) => $this->whereContains($c, 'code', $search)))
                ->select('id');

            $query->where(function ($q) use ($search, $productTypeIds) {
                $this->whereContains($q, 'work_orders.order_no', $search)
                    ->orWhere(fn ($c) => $this->whereContains($c, 'work_orders.customer_order_no', $search))
                    ->orWhere(fn ($c) => $this->whereContains($c, 'work_orders.description', $search))
                    ->orWhereIn('work_orders.product_type_id', $productTypeIds);
            });
        }

        // `due_date` is a timestamp: a day filter covers that whole calendar day,
        // as explicit bounds (no `::date` cast, so an index on due_date can serve it).
        if (isset($filters['due_from'])) {
            $query->where('due_date', '>=', Carbon::createFromFormat('!Y-m-d', $filters['due_from']));
        }

        if (isset($filters['due_to'])) {
            $query->where('due_date', '<', Carbon::createFromFormat('!Y-m-d', $filters['due_to'])->addDay());
        }

        // Default ordering
        $query->byPriority();

        return $query;
    }

    /**
     * Case-insensitive literal substring match: `%`, `_` and `\` in the term
     * match themselves, not as LIKE wildcards.
     *
     * Laravel's whereLike() cannot emit an ESCAPE clause and SQLite's LIKE has
     * no default escape character, so the clause is written out. Only the
     * (wrapped, code-supplied) column name is interpolated; the term is bound.
     * ILIKE on Postgres, LIKE (ASCII case-insensitive) elsewhere.
     *
     * The escape character is `!`, not a backslash: PDO's pgsql placeholder
     * parser reads `'\'` as an escaped quote that never closes, swallows the
     * `?` after it and fails every search with "parameter was not defined".
     *
     * @template TBuilder of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    private function whereContains($query, string $column, string $term)
    {
        $operator = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';

        return $query->whereRaw(
            $query->getGrammar()->wrap($column)." {$operator} ? escape '!'",
            [$pattern],
        );
    }
}
