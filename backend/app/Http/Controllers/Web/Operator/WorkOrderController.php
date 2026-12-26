<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\IssueType;
use App\Models\LineStatus;
use App\Models\ScrapReason;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Production\OperatorWorkstationSelection;
use App\Services\WorkOrder\StepDefinitions;
use App\Services\WorkOrder\WorkOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class WorkOrderController extends Controller
{
    public function __construct(
        protected WorkOrderService $workOrderService
    ) {}

    /**
     * Every BOM line of the order against stock, for the Materials tab: what
     * the order needs, what it has (already reserved for it plus usable stock),
     * what is missing, and the store's on-hand and reserved-elsewhere figures.
     * Lines of the same material are summed, as the shortage check sums them.
     *
     * @param  list<array<string, mixed>>  $preview  previewForWorkOrder()
     * @param  list<array<string, mixed>>  $shortages  shortagesForWorkOrders() for this order
     * @return list<array<string, mixed>>
     */
    private function materialLines(array $preview, array $shortages): array
    {
        $keyOf = fn (array $line) => $line['material_code'] ?? $line['material_name'] ?? '';
        $short = collect($shortages)->keyBy($keyOf);

        return collect($preview)
            ->groupBy($keyOf)
            ->map(function ($lines, $key) use ($short) {
                $first = $lines->first();
                $need = (float) $lines->sum('required_qty');
                $missing = (float) ($short->get($key)['missing_qty'] ?? 0);

                return [
                    'material_code' => $first['material_code'],
                    'material_name' => $first['material_name'],
                    'unit_of_measure' => $first['unit_of_measure'],
                    'material_exists' => $first['material_exists'],
                    'need' => round($need, 4),
                    'have' => round(max(0, $need - $missing), 4),
                    'missing' => round($missing, 4),
                    'on_hand' => $first['on_hand_qty'],
                    'reserved' => $first['reserved_qty'],
                    'short' => $short->has($key),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Show work order queue for selected line.
     */
    public function queue(Request $request)
    {
        $lineId = app(OperatorWorkstationSelection::class)->resolveLine($request);

        if (! $lineId) {
            return redirect()->route('operator.select-line');
        }

        // Get active and completed work orders for this line
        $activeWorkOrders = WorkOrder::availableForProduction()->where('line_id', $lineId)
            ->whereIn('status', WorkOrder::ACTIVE_STATUSES)
            ->with(['productType', 'batches.steps.workstation.line', 'lineStatus'])
            ->orderBy('priority', 'desc')
            ->orderBy('due_date', 'asc')
            ->get();

        $activeWorkOrders->each(fn (WorkOrder $order) => $order->setAttribute('uses_step_ledger', $order->usesStepLedger())
            ->setAttribute('output_on_steps', $order->recordsOutputOnSteps()));

        $completedWorkOrders = WorkOrder::availableForProduction()->where('line_id', $lineId)
            ->where('status', WorkOrder::STATUS_DONE)
            ->with(['productType', 'batches', 'lineStatus'])
            ->orderBy('updated_at', 'desc')
            ->limit(10)
            ->get();

        $line = \App\Models\Line::find($lineId);

        $settingRows = DB::table('system_settings')->get()->keyBy('key');
        $workflowMode = json_decode($settingRows['workflow_mode']->value ?? '"status"', true) ?? 'status';
        $trackingMode = json_decode($settingRows['production_tracking_mode']->value ?? '"per_operation"', true) ?? 'per_operation';
        $routingEnabled = json_decode($settingRows['workstation_routing_enabled']->value ?? 'false', true) ?? false;

        // Workstation filter: query param, session, or a workstation account's own.
        // Only constrained to the current line when routing is disabled.
        $selection = app(OperatorWorkstationSelection::class);
        $selectedWorkstation = $selection->resolve($request, (int) $lineId, allowOtherLines: $routingEnabled);

        $lineStatuses = LineStatus::forLine($lineId)->get();

        $issueTypes = IssueType::where('is_active', true)->orderBy('name')->get();

        $doneStatusIds = $lineStatuses->where('is_done_status', true)->pluck('id')->values();

        // In per_operation/hybrid mode with selected workstation: filter to WOs with current step on this workstation
        // plus not-yet-started orders whose routing begins there (shown separately).
        $workstationQueue = collect();
        $workstationNotStarted = collect();
        if (in_array($trackingMode, ['per_operation', 'hybrid']) && $selectedWorkstation) {
            // When routing is enabled, scan all active work orders (steps may route
            // across lines, e.g. a shared packing station); otherwise stay on this line.
            $queueSource = $routingEnabled
                ? WorkOrder::availableForProduction()->whereIn('status', WorkOrder::ACTIVE_STATUSES)
                    ->with(['productType', 'batches.steps.workstation'])
                    ->get()
                : $activeWorkOrders;

            $workstationQueue = $selection->workOrdersAt($queueSource, $selectedWorkstation);
            $workstationNotStarted = $selection->notStartedAt($queueSource, $selectedWorkstation);
            // Routed orders come from their own query: flag them like the line's.
            $workstationQueue->merge($workstationNotStarted)
                ->each(fn (WorkOrder $order) => $order->setAttribute('uses_step_ledger', $order->usesStepLedger())
                    ->setAttribute('output_on_steps', $order->recordsOutputOnSteps()));
        }

        // Load available workstations for this line (for the workstation filter dropdown)
        $lineWorkstations = \App\Models\Workstation::where('line_id', $lineId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        // Downtime reporter data (React replacement for the Livewire DowntimeReporter).
        $downtimeReasons = \App\Models\DowntimeReason::active()->orderBy('name')->get(['id', 'name']);
        $activeDowntime = \App\Models\ProductionDowntime::with('reason:id,name')
            ->where('line_id', $lineId)
            ->whereNull('ended_at')
            ->latest('started_at')
            ->first();

        // The operator's number inputs, when a module replaces them (a keypad).
        $hooks = app(\App\Extension\HookRegistry::class)->renderMany(
            ['display.operator.quantity_field'],
            ['lineId' => (int) $lineId, 'workstationId' => $selectedWorkstation?->id],
        );

        $shiftSummary = app(\App\Services\Production\OperatorShiftSummary::class)->forLine((int) $lineId);
        // The toolbar's workstation picker; a cumulative line does not route work to stations.
        $stationPicker = $trackingMode === 'cumulative' ? [] : app(\App\Services\Production\OperatorStationPicker::class)->forLine((int) $lineId);

        // The panel's Report issue asks for the issue custom fields too.
        $issueCustomFields = app(\App\Services\CustomFieldService::class)->clientConfig('issue');

        return Inertia::render('operator/Queue', compact(
            'hooks', 'shiftSummary', 'stationPicker', 'issueCustomFields',
            'activeWorkOrders', 'completedWorkOrders', 'line', 'selectedWorkstation',
            'lineStatuses', 'issueTypes', 'workflowMode', 'doneStatusIds',
            'trackingMode', 'workstationQueue', 'workstationNotStarted', 'lineWorkstations',
            'downtimeReasons', 'activeDowntime'
        ));
    }

    /**
     * Update the line status (kanban status) of a work order.
     */
    public function updateLineStatus(Request $request, WorkOrder $workOrder)
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $workOrder) {
            $current = WorkOrder::whereKey($workOrder->id)->lockForUpdate()->firstOrFail();

            return $this->updateLineStatusLocked($request, $current);
        });
    }

    private function updateLineStatusLocked(Request $request, WorkOrder $workOrder)
    {
        $workOrder->assertProductionAvailable();
        $lineId = $request->session()->get('selected_line_id');

        if ($workOrder->line_id != $lineId) {
            return back()->with('error', __('This work order does not belong to the selected line.'));
        }

        $validated = $request->validate([
            'line_status_id' => 'nullable|exists:line_statuses,id',
            'produced_qty' => 'nullable|numeric|min:0',
        ]);

        $updates = ['line_status_id' => $validated['line_status_id']];

        // In board_status mode: if the selected status is a "done" status, complete the work order
        if ($validated['line_status_id']) {
            $settingRows = DB::table('system_settings')->get()->keyBy('key');
            $workflowMode = json_decode($settingRows['workflow_mode']->value ?? '"status"', true) ?? 'status';

            if ($workflowMode === 'board_status') {
                $newStatus = LineStatus::find($validated['line_status_id']);
                if ($newStatus && $newStatus->is_done_status) {
                    // Its material has gone back: it has to be reopened first.
                    if (in_array($workOrder->status, WorkOrder::CALLED_OFF_STATUSES, true)) {
                        return back()->with('error', __('Production is stopped for this work order.'));
                    }
                    if ($workOrder->recordsOutputOnSteps()) {
                        return back()->with('error', __('Record production on the work order steps.'));
                    }
                    $updates['status'] = WorkOrder::STATUS_DONE;
                    $updates['completed_at'] = now();
                    if (isset($validated['produced_qty'])) {
                        if (\App\Support\ProductionRules::exceedsPlan($workOrder, (float) $validated['produced_qty'])) {
                            return back()->with('error', \App\Support\ProductionRules::exceedsPlanMessage((float) $workOrder->planned_qty - (float) $workOrder->produced_qty));
                        }
                        $updates['produced_qty'] = $validated['produced_qty'];
                    }
                }
            }
        }

        $workOrder->update($updates);

        return back()->with('success', __('Status updated.'));
    }

    /**
     * JSON endpoint for polling — returns current queue counts.
     */
    public function check(Request $request)
    {
        $lineId = $request->session()->get('selected_line_id');
        if (! $lineId) {
            return response()->json(['active' => 0, 'workstation' => 0]);
        }

        $activeCount = WorkOrder::availableForProduction()->where('line_id', $lineId)
            ->whereIn('status', WorkOrder::ACTIVE_STATUSES)
            ->count();

        $workstationCount = 0;
        $settingRows = DB::table('system_settings')->get()->keyBy('key');
        $trackingMode = json_decode($settingRows['production_tracking_mode']->value ?? '"per_operation"', true) ?? 'per_operation';
        $routingEnabled = json_decode($settingRows['workstation_routing_enabled']->value ?? 'false', true) ?? false;

        // Same selection and order source as queue(): with routing enabled the
        // workstation may sit on another line and steps route across lines.
        $selection = app(OperatorWorkstationSelection::class);
        $workstation = $selection->resolve($request, (int) $lineId, allowOtherLines: $routingEnabled);

        if ($workstation && in_array($trackingMode, ['per_operation', 'hybrid'])) {
            $source = WorkOrder::availableForProduction()->whereIn('status', WorkOrder::ACTIVE_STATUSES)
                ->when(! $routingEnabled, fn ($query) => $query->where('line_id', $lineId))
                ->get();

            // Ready at the workstation or starting there — the queue's two lists.
            $workstationCount = $selection->workOrdersAt($source, $workstation, includeNotStarted: true)->count();
        }

        return response()->json([
            'active' => $activeCount,
            'workstation' => $workstationCount,
            'timestamp' => now()->timestamp,
        ]);
    }

    /**
     * Show work order detail page.
     */
    public function show(Request $request, WorkOrder $workOrder)
    {
        $selection = app(OperatorWorkstationSelection::class);
        $selection->resolveLine($request);
        // Before the access check: a link may carry the workstation (`?workstation=`)
        // that the order is routed through. servesWorkOrder() still decides whether
        // the operator may work there. Also the station whose steps the page
        // unfolds; the other stations' steps are folded away behind it.
        $selectedWorkstation = $selection->resolve(
            $request,
            (int) $workOrder->line_id,
            allowOtherLines: \App\Support\ProductionRules::workstationRoutingEnabled(),
        )?->only(['id', 'name', 'code']);

        // On the selected line, or routed through the operator's workstation.
        if (! $selection->servesWorkOrder($request, $workOrder)) {
            return redirect()->route('operator.queue')
                ->with('error', __('This work order does not belong to the selected line.'));
        }
        $syncLineId = $selection->syncLineId($request, $workOrder);

        $workOrder->load([
            'line',
            'productType',
            'batches.steps.workstation.line',
            'batches.steps.startedBy',
            'batches.steps.completedBy',
            'batches.steps.confirmedBy',
            'batches.steps.documents.validatedBy',
            'batches.steps.checklistCompletions.checkedBy',
            'batches.steps.outputValues.recordedBy',
            'batches.workstation',
            'batches.removedBy:id,name',
            'batches.processConfirmations.confirmedBy',
            'batches.qualityChecks.samples',
            'batches.qualityChecks.checkedBy',
            'batches.packagingChecklist',
            'issues.issueType',
            'issues.reportedBy',
            'scrapEntries.scrapReason',
            'scrapEntries.reportedBy',
        ]);

        $issueTypes = IssueType::where('is_active', true)->orderBy('name')->get();

        $scrapReasons = ScrapReason::active()->ordered()->get();

        // Only show workstations from this line (not all system workstations)
        $workstations = $workOrder->line
            ? Workstation::where('line_id', $workOrder->line_id)->where('is_active', true)->orderBy('name')->get()
            : collect();

        // Auto-select workstation if operator is a workstation account
        $defaultWorkstationId = auth()->user()->workstation_id;

        $line = $workOrder->line;

        // Active label templates (by type) for the React label-print menu —
        // replaces the old <x-label-print-dropdown> Blade component.
        $labelTemplates = \App\Models\LabelTemplate::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'type', 'size', 'barcode_format', 'is_default']);

        // Work instructions for the process this order was built from (photos,
        // media, checklists, typed outputs), keyed by step number. Media,
        // checklists and outputs come frozen from the order's snapshot.
        ['processPhotos' => $processPhotos, 'stepPhotos' => $stepPhotos, 'stepMedia' => $stepMedia,
            'stepChecklists' => $stepChecklists, 'stepOutputs' => $stepOutputs]
            = $this->workInstructions($workOrder);

        $issueCustomFields = app(\App\Services\CustomFieldService::class)->clientConfig('issue');

        // Engineering documents (#179) frozen onto this order at release — read-only
        // for operators (download + interactive view), gated by `view engineering
        // documents` on the client (Operator has it; see the seeder).
        $engineeringDocuments = $workOrder->frozenEngineeringDocuments();

        // What this order cannot be built from, if anything. Shown before the
        // operator starts rather than surfacing as a failed allocation — and a
        // subassembly is named as itself, not as the parts it is made from.
        $allocation = app(\App\Services\Material\MaterialAllocationService::class);
        $materialShortages = $allocation->shortagesForWorkOrders(collect([$workOrder]))[$workOrder->id] ?? [];
        $materialLines = $this->materialLines($allocation->previewForWorkOrder($workOrder), $materialShortages);
        // Without the recipe permission (#344) the material list keeps what and
        // whether it is short, not how much the order needs.
        $recipeVisible = \App\Support\RecipeVisibility::canSee();
        $materialShortages = \App\Support\RecipeVisibility::materialRows($materialShortages);
        $materialLines = \App\Support\RecipeVisibility::materialRows($materialLines);

        $workOrder->scrapEntries->each(fn ($entry) => $entry->setAttribute('can_classify', $request->user()->can('update', $entry)));

        // What a new batch may still take — the Create batch modal prefills and
        // caps with it, and the server refuses more (assertCanCreateBatch).
        $workOrder->setAttribute('batch_capacity', $this->workOrderService->remainingBatchCapacity($workOrder));
        $workOrder->setAttribute('overproduction_allowed', WorkOrderService::overproductionAllowed());

        // pcs-type products are logged in whole pieces (WholePieces rule); the
        // batch modal and the quantity log use it to refuse 1.5 before it
        // reaches the server.
        $wholePieces = (bool) $workOrder->productType?->isCountedInPieces();
        $workOrder->setAttribute('whole_pieces', $wholePieces);

        // Quantity ledger per step (what arrived, what is still waiting) so the
        // page can show and gate the quick quantity log; the flow mode tells it
        // whether finishing a step needs the ledger to be empty first.
        $flowMode = \App\Support\ProductionFlow::mode();
        $manualCorrectionsEnabled = app(\App\Services\WorkOrder\BatchService::class)->manualCorrectionsEnabled();
        foreach ($workOrder->batches as $batch) {
            $productionBlocker = $workOrder->plannedStartBlocker();
            if ($flowMode === \App\Support\ProductionFlow::TRANSFER && ($firstStep = $batch->steps->first())) {
                $firstStep->setRelation('batch', $batch->withoutRelations()->setRelation('workOrder', $workOrder->withoutRelations()));
                $productionBlocker = $firstStep->productionBlocker();
                $firstStep->unsetRelation('batch');
            }
            foreach ($batch->steps as $step) {
                // Point the step at the already-loaded batch (and its steps) so the
                // ledger doesn't lazy-load the batch and re-query its steps per step,
                // then drop that relation again so it isn't serialized into the props.
                $step->setRelation('batch', $batch->withoutRelations()->setRelation('steps', $batch->steps));
                $step->setAttribute('production_blocker', $productionBlocker);
                $step->setAttribute('manual_correction_allowed', $workOrder->counting_source === 'operator' && $manualCorrectionsEnabled
                    && ((int) $step->started_by_id === (int) $request->user()->id || $request->user()->hasAnyRole(['Admin', 'Supervisor'])));
                $step->setAttribute('prerequisites_met', $step->prerequisitesMet());
                $step->setAttribute('can_skip', $step->canSkip());
                $step->setAttribute('incoming_qty', $step->incomingQty());
                $step->setAttribute('available_qty', $step->availableQty());
                $step->setAttribute('whole_pieces', $wholePieces);
                $step->setAttribute('completion_blocker', $step->status === \App\Models\BatchStep::STATUS_IN_PROGRESS ? $step->completionBlocker() : null);
                $step->unsetRelation('batch');
            }
        }

        // Regions an installed module may contribute to: extra sections after the
        // BOM, and a replacement for the operator's number inputs. `{}` when none.
        $hooks = app(\App\Extension\HookRegistry::class)->renderMany(
            ['display.operator.work_order.sections', 'display.operator.quantity_field'],
            ['workOrderId' => $workOrder->id, 'workstationId' => $selectedWorkstation['id'] ?? null],
        );

        // The order's serialised units - PSN, serial number, status and where each
        // was last seen - so the order shows which pieces it is made of, not only counts.
        $serialUnits = $this->serialUnitsOf($workOrder);

        // What a new batch may still add up to; null while overproduction is allowed.
        $batchableQty = \App\Support\ProductionRules::batchableQty($workOrder);

        $lotManualEntry = \App\Services\Lot\BatchLotRules::manualEntryAllowed();

        // Settings → System → Production: may a batch nobody has started be deleted (#478)?
        $batchDeletionEnabled = \App\Support\ProductionRules::batchDeletionEnabled();

        return Inertia::render('operator/WorkOrderDetail', compact('recipeVisible', 'batchableQty', 'batchDeletionEnabled', 'lotManualEntry', 'hooks', 'workOrder', 'issueTypes', 'scrapReasons', 'workstations', 'defaultWorkstationId', 'line', 'labelTemplates', 'processPhotos', 'stepPhotos', 'stepMedia', 'stepChecklists', 'stepOutputs', 'issueCustomFields', 'engineeringDocuments', 'materialShortages', 'materialLines', 'flowMode', 'selectedWorkstation', 'serialUnits', 'syncLineId'));
    }

    /**
     * The execution panel beside the queue and workstation lists: the order's
     * batch being worked, its steps in order, and the current step's work
     * instructions and checklist — what the operator needs to run the step
     * without leaving the list. JSON, re-read after every write; the writes
     * themselves stay on the existing batch-step routes.
     */
    public function panel(Request $request, WorkOrder $workOrder): JsonResponse
    {
        $selection = app(OperatorWorkstationSelection::class);
        $selection->resolveLine($request);
        if (! $selection->servesWorkOrder($request, $workOrder)) {
            return response()->json(['message' => __('This work order does not belong to the selected line.')], 403);
        }

        $workOrder->load([
            'productType',
            'batches.steps.workstation',
            'batches.steps.documents',
            'batches.steps.checklistCompletions',
            'batches.steps.outputValues',
            'batches.steps.timeEntries',
        ]);
        $workOrder->setAttribute('uses_step_ledger', $workOrder->usesStepLedger());

        $selectedWorkstationId = $request->session()->get('selected_workstation_id');
        $openBatches = $workOrder->batches->reject(fn (Batch $b) => in_array($b->status, [Batch::STATUS_DONE, Batch::STATUS_CANCELLED], true));
        // The batch with a step open at the operator's station, else the first
        // unfinished one, else the last (a finished order shows its history).
        $batch = ($selectedWorkstationId
            ? $openBatches->first(fn (Batch $b) => $b->steps->contains(fn (BatchStep $s) => (int) $s->workstation_id === (int) $selectedWorkstationId
                && in_array($s->status, [BatchStep::STATUS_READY, BatchStep::STATUS_IN_PROGRESS], true)))
            : null) ?? $openBatches->first() ?? $workOrder->batches->whereNull('removed_at')->last();

        $instructions = $this->workInstructions($workOrder);
        $transfer = \App\Support\ProductionFlow::isTransfer();

        $steps = collect();
        if ($batch) {
            $time = app(\App\Services\Production\StepTimeService::class);
            $user = $request->user();
            $steps = $batch->steps->sortBy('step_number')->values()->map(function (BatchStep $step) use ($batch, $workOrder, $instructions, $transfer, $time, $user) {
                $step->setRelation('batch', $batch->withoutRelations()->setRelation('workOrder', $workOrder->withoutRelations())->setRelation('steps', $batch->steps));
                $done = $step->checklistCompletions->pluck('checklist_item_id')->all();
                $recorded = $step->outputValues->pluck('output_id')->all();
                $row = [
                    'id' => $step->id,
                    'step_number' => $step->step_number,
                    'name' => $step->name,
                    'status' => $step->status,
                    'instruction' => $step->instruction,
                    'requires_confirmation' => (bool) $step->requires_confirmation,
                    'confirmed_at' => $step->confirmed_at?->toIso8601String(),
                    'estimated_duration_minutes' => $step->estimated_duration_minutes,
                    'workstation' => $step->workstation ? ['id' => $step->workstation->id, 'name' => $step->workstation->name] : null,
                    'started_at' => $step->started_at?->toIso8601String(),
                    'prerequisites_met' => $step->prerequisitesMet(),
                    // An optional or variant step not yet finished: the panel offers Skip.
                    'can_skip' => $step->canSkip(),
                    'production_blocker' => $transfer ? $step->productionBlocker() : $workOrder->plannedStartBlocker(),
                    'completion_blocker' => $step->status === BatchStep::STATUS_IN_PROGRESS ? $step->completionBlocker() : null,
                    // Gates the panel cannot clear itself: the full order page holds those forms.
                    'blocking_documents' => $step->documents->filter(fn ($d) => $d->is_mandatory && $d->requires_validation && ! $d->validated_at)->count(),
                    'pending_outputs' => collect($instructions['stepOutputs'][$step->step_number] ?? [])
                        ->filter(fn ($o) => $o['is_required'] && ! in_array($o['id'], $recorded, true))->pluck('label')->values(),
                    'asks_actual_times' => $step->setup_time_minutes !== null || $step->run_time_per_unit_minutes !== null,
                    'checklist' => collect($instructions['stepChecklists'][$step->step_number] ?? [])
                        ->map(fn ($item) => $item + ['done' => in_array($item['id'], $done, true)])->values(),
                    'photo' => $instructions['stepPhotos'][$step->step_number] ?? null,
                    'media' => $instructions['stepMedia'][$step->step_number] ?? [],
                    // Operator and machine time (#400): totals so far and what is running now.
                    'time' => $this->stepTime($step, $time, $user),
                ];
                $step->unsetRelation('batch');

                return $row;
            });
        }

        return response()->json([
            'work_order' => [
                'id' => $workOrder->id,
                'order_no' => $workOrder->order_no,
                'status' => $workOrder->status,
                'product' => $workOrder->productType?->name,
                'planned_qty' => (float) $workOrder->planned_qty,
                'produced_qty' => (float) $workOrder->produced_qty,
                'due_date' => $workOrder->due_date?->toIso8601String(),
                'priority' => $workOrder->priority,
                'description' => $workOrder->description,
                'uses_step_ledger' => $workOrder->uses_step_ledger,
                'batch_count' => $workOrder->batches->count(),
            ],
            'batch' => $batch ? [
                'id' => $batch->id,
                'batch_number' => $batch->batch_number,
                'lot_number' => $batch->lot_number,
                'status' => $batch->status,
            ] : null,
            'steps' => $steps,
            // Rework sent back to a step of this batch (#400), still to be done.
            'reworks' => $batch ? $this->activeReworks($batch, (int) $request->user()->id) : [],
            'flow_mode' => \App\Support\ProductionFlow::mode(),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function activeReworks(Batch $batch, int $userId): array
    {
        $time = app(\App\Services\Production\StepTimeService::class);

        return \App\Models\ReworkOperation::where('batch_id', $batch->id)
            ->whereIn('status', \App\Models\ReworkOperation::ACTIVE_STATUSES)
            ->with(['sourceStep', 'targetStep', 'timeEntries'])
            ->orderBy('id')
            ->get()
            ->map(function (\App\Models\ReworkOperation $r) use ($time, $userId) {
                $open = $r->timeEntries->whereNull('ended_at');

                return \App\Services\Quality\ReworkService::present($r) + [
                    'time' => $time->liveReworkTotals($r) + [
                        'clocked_on' => $open->contains(fn ($e) => $e->kind === 'labor' && (int) $e->user_id === $userId),
                        'operators_on' => $open->where('kind', 'labor')->count(),
                        'machine_running' => $open->contains('kind', 'machine'),
                    ],
                ];
            })
            ->values()
            ->all();
    }

    /** @return array{labor_minutes: int, machine_minutes: int, clocked_on: bool, operators_on: int, machine_running: bool, labor_note?: string, labor_link?: array{label: string, url: string}} */
    private function stepTime(BatchStep $step, \App\Services\Production\StepTimeService $time, User $user): array
    {
        $open = $step->timeEntries->whereNull('ended_at')->whereNull('rework_operation_id');
        $labor = $open->where('kind', \App\Models\BatchStepTimeEntry::KIND_LABOR);

        return $this->filterStepTime($time->liveTotals($step) + [
            'clocked_on' => $labor->contains(fn ($e) => (int) $e->user_id === (int) $user->id),
            'operators_on' => $labor->count(),
            'machine_running' => $open->contains('kind', \App\Models\BatchStepTimeEntry::KIND_MACHINE),
        ], $step, $user);
    }

    /**
     * Let a module add the operators it clocks on itself (`operator.step_time`):
     * someone sharing their time between several orders has no open entry in core.
     * Only the operator half can change, and only to values the panel can draw.
     *
     * @param  array<string, mixed>  $time
     * @return array<string, mixed>
     */
    private function filterStepTime(array $time, BatchStep $step, User $user): array
    {
        // The panel is how the step gets done: a module that fails loses its
        // addition, never the panel.
        try {
            $filtered = app(\App\Extension\FilterRegistry::class)->filter('operator.step_time', $time, ['step' => $step, 'user' => $user]);
        } catch (\Throwable $e) {
            report($e);

            return $time;
        }
        if (! is_array($filtered)) {
            return $time;
        }

        foreach (['labor_minutes', 'operators_on'] as $key) {
            if (is_numeric($filtered[$key] ?? null)) {
                $time[$key] = max(0, (int) $filtered[$key]);
            }
        }

        $note = $filtered['labor_note'] ?? null;
        if (is_string($note) && trim($note) !== '') {
            $time['labor_note'] = $note;
        }

        // While core's own entry runs, its Clock off is the only thing that ends
        // it, so nothing takes that button's place.
        if ($time['clocked_on'] || ! isset($filtered['labor_link'])) {
            return $time;
        }

        $label = $filtered['labor_link']['label'] ?? null;
        $url = $filtered['labor_link']['url'] ?? null;
        if (! is_string($label) || trim($label) === '' || ! \App\Extension\HookRegistry::isSafeHref($url)) {
            \Log::warning('A module contributed a step time link without a label, or that is neither a path on this site nor an http(s) URL; it is not shown.', [
                'filter' => 'operator.step_time',
            ]);

            return $time;
        }

        // Clocked on by the module counts only along with the way to clock off
        // again: core's button would refuse to end time core does not have.
        $time['labor_link'] = ['label' => $label, 'url' => $url];
        $time['clocked_on'] = ($filtered['clocked_on'] ?? null) === true;

        return $time;
    }

    /**
     * The work instructions of the template an order was built from. Photos are
     * resolved live by the snapshot's template id; media, checklist items and
     * typed outputs are read from the order's process snapshot, so an order in
     * progress keeps the instructions it was released with when the template is
     * edited (orders not started yet are moved onto the edit, see
     * ProcessTemplateChangePropagator). A batch step links back to its template
     * step only by step_number, so everything per step is keyed by it.
     *
     * @return array{processPhotos: \Illuminate\Support\Collection, stepPhotos: array, stepMedia: array, stepChecklists: array, stepOutputs: array}
     */
    private function workInstructions(WorkOrder $workOrder): array
    {
        $templateId = $workOrder->process_snapshot['template_id'] ?? null;

        // Reference photos (work instructions) for the process this order was
        // built from. Loaded live by the snapshot's template id so updated
        // instructions reach in-flight orders; the snapshot itself stays frozen.
        // Served via the authenticated stream route, so any logged-in operator
        // may view them.
        $processPhotos = collect();   // general (non-step) work-instruction gallery
        $stepPhotos = [];             // step_number => photo, shown inline per step
        if ($templateId) {
            $photos = \App\Models\ProcessTemplatePhoto::where('process_template_id', $templateId)
                ->with('templateStep:id,step_number')
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            $shape = fn ($p) => [
                'id' => $p->id,
                'url' => route('process-templates.photos.show', [$templateId, $p->id]),
                'caption' => $p->caption,
                'width' => $p->width,
                'height' => $p->height,
            ];

            $processPhotos = $photos->whereNull('template_step_id')->map($shape)->values();

            // A batch step links back to its template step only by step_number
            // (the snapshot doesn't carry template_step_id), so key by that.
            foreach ($photos->whereNotNull('template_step_id') as $p) {
                $num = $p->templateStep?->step_number;
                if ($num !== null) {
                    $stepPhotos[$num] = $shape($p);
                }
            }
        }

        // Rich work-instruction media (image/PDF/video), checklist items and typed
        // outputs per step, keyed by step_number. Orders released before these
        // were frozen fall back to the live template (StepDefinitions).
        $stepMedia = [];      // step_number => [ {id, url, media_type, title, ...} ]
        foreach (StepDefinitions::forWorkOrder($workOrder, StepDefinitions::MEDIA) as $num => $media) {
            foreach ($media as $m) {
                $stepMedia[$num][] = [
                    'id' => $m['id'],
                    'media_type' => $m['media_type'],
                    'title' => $m['title'],
                    'mime_type' => $m['mime_type'],
                    'original_name' => $m['original_name'],
                    'url' => route('process-templates.media.show', [$m['process_template_id'] ?? $templateId, $m['id']]),
                ];
            }
        }

        $only = fn (array $keys) => fn (array $definitions) => array_map(
            fn (array $d) => array_intersect_key($d, array_flip($keys)),
            $definitions,
        );
        // step_number => [ {id, label, is_required} ]
        $stepChecklists = array_map(
            $only(['id', 'label', 'is_required']),
            StepDefinitions::forWorkOrder($workOrder, StepDefinitions::CHECKLIST),
        );
        // step_number => [ {id, key, label, value_type, unit, options, is_required} ]
        $stepOutputs = array_map(
            $only(['id', 'key', 'label', 'value_type', 'unit', 'options', 'is_required']),
            StepDefinitions::forWorkOrder($workOrder, StepDefinitions::OUTPUTS),
        );

        return compact('processPhotos', 'stepPhotos', 'stepMedia', 'stepChecklists', 'stepOutputs');
    }

    /**
     * The order's serial units, newest first (at most 500), each with its last
     * history row: two queries whatever the count.
     *
     * @return array{total: int, units: array<int, array<string, mixed>>}
     */
    private function serialUnitsOf(WorkOrder $workOrder): array
    {
        $query = \App\Models\SerialUnit::where('work_order_id', $workOrder->id);
        $total = (clone $query)->count();
        if ($total === 0) {
            return ['total' => 0, 'units' => []];
        }
        $units = $query->with(['carton:id,carton_no', 'pallet:id,pallet_no', 'material:id,code,name'])
            ->orderByDesc('id')->limit(500)->get();
        $lastIds = \App\Models\UnitStepHistory::whereIn('serial_unit_id', $units->pluck('id'))
            ->selectRaw('MAX(id) as id')->groupBy('serial_unit_id')->pluck('id');
        $last = \App\Models\UnitStepHistory::whereIn('id', $lastIds)->with('workstation:id,code,name')->get()->keyBy('serial_unit_id');

        return ['total' => $total, 'units' => $units->map(function (\App\Models\SerialUnit $u) use ($last) {
            $h = $last->get($u->id);

            return [
                'id' => $u->id,
                'serial_no' => $u->serial_no,
                'psn' => $u->psn,
                'status' => $u->status,
                'material' => $u->material?->name,
                'carton' => $u->carton?->carton_no,
                'pallet' => $u->pallet?->pallet_no,
                'last' => $h ? [
                    'parameters' => $h->parameters,
                    'result' => $h->result,
                    'workstation' => $h->workstation?->name,
                    'at' => $h->processed_at?->toIso8601String(),
                ] : null,
            ];
        })->values()->all()];
    }
}
