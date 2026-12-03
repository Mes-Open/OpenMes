<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Http\Requests\Operator\RecordWorkOrderQuantityRequest;
use App\Http\Requests\SetWorkstationStateRequest;
use App\Models\Batch;
use App\Models\IssueType;
use App\Models\Line;
use App\Models\Shift;
use App\Models\WorkOrder;
use App\Models\WorkOrderShiftEntry;
use App\Models\Workstation;
use App\Models\WorkstationState;
use App\Services\Machine\WorkstationStateMachine;
use App\Services\Production\OperatorWorkstationSelection;
use Illuminate\Http\Request;
use Inertia\Inertia;

class WorkstationController extends Controller
{
    /** Where a module may contribute to the operator's station screen. */
    private const STATION_HOOK = 'display.operator.workstation.actor';

    /** Replaces a whole shift cell (quantity input + correction link). */
    private const SHIFT_CELL_HOOK = 'display.operator.workstation.shift_cell';

    /** Replaces every operator number input on the page. */
    private const QUANTITY_FIELD_HOOK = 'display.operator.quantity_field';

    /**
     * Workstation production view — flat table with inline quantity entry.
     */
    public function index(Request $request)
    {
        $lineId = app(OperatorWorkstationSelection::class)->resolveLine($request);

        if (! $lineId) {
            return redirect()->route('operator.select-line');
        }

        $line = Line::with(['viewColumns', 'viewTemplate'])->findOrFail($lineId);

        $query = WorkOrder::availableForProduction()->where('line_id', $lineId)
            ->whereNotIn('status', [WorkOrder::STATUS_REJECTED, WorkOrder::STATUS_CANCELLED])
            ->with(['productType'])
            ->orderByRaw("CASE WHEN status = 'IN_PROGRESS' THEN 0 WHEN status IN ('PENDING','ACCEPTED') THEN 1 ELSE 2 END")
            ->orderBy('priority', 'desc')
            ->orderBy('due_date', 'asc');

        // Week filter
        $weekFilter = $request->query('week');
        $availableWeeks = WorkOrder::availableForProduction()->where('line_id', $lineId)
            ->whereNotIn('status', [WorkOrder::STATUS_REJECTED, WorkOrder::STATUS_CANCELLED])
            ->whereNotNull('week_number')
            ->distinct()
            ->orderBy('week_number')
            ->pluck('week_number');

        if ($weekFilter && $weekFilter !== 'all') {
            $query->where('week_number', (int) $weekFilter);
        }

        // Search
        $search = $request->query('search');
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->where('order_no', 'ilike', "%{$search}%")
                    ->orWhereHas('productType', fn ($pt) => $pt->where('name', 'ilike', "%{$search}%"))
                    ->orWhereRaw('extra_data::text ilike ?', ["%{$search}%"]);
            });
        }

        $workOrders = $query->get();
        $workOrders->each(fn (WorkOrder $order) => $order->setAttribute('uses_step_ledger', $order->usesStepLedger()));

        $settingRows = \Illuminate\Support\Facades\DB::table('system_settings')->get()->keyBy('key');
        $trackingMode = json_decode($settingRows['production_tracking_mode']->value ?? '"per_operation"', true) ?? 'per_operation';
        $qtyEditPolicy = json_decode($settingRows['production_qty_edit_policy']->value ?? '"none"', true) ?? 'none';
        $qtyEditWindowMinutes = json_decode($settingRows['production_qty_edit_window_minutes']->value ?? '1', true) ?? 1;

        // Selected workstation (shared with the Queue view). Only per_operation/hybrid
        // route steps to workstations; per_line stays a whole-line view.
        //
        // Filters only on a workstation actually selected (query or session), never
        // on a workstation account's assignment alone: this table is where quantities
        // get entered, and it showed the whole line before the filter existed.
        $selectedWorkstation = null;
        if (in_array($trackingMode, ['per_operation', 'hybrid'])) {
            $selection = app(OperatorWorkstationSelection::class);
            $selectedWorkstation = $selection->resolve($request, (int) $lineId, fallBackToAccount: false);
            if ($selectedWorkstation) {
                $workOrders = $selection->workOrdersAt($workOrders, $selectedWorkstation, includeNotStarted: true)
                    ->each->unsetRelation('batches');
            }
        }

        $workOrders->loadMissing('batches.steps.workstation');
        foreach ($workOrders as $order) {
            $targets = collect();
            // The routing graph of the batch being worked (the first one not
            // finished, else the last): step status per node, for the row's
            // fold-out graph.
            $current = $order->batches->first(fn ($b) => $b->status !== Batch::STATUS_DONE) ?? $order->batches->last();
            $order->setAttribute('routing', $order->uses_step_ledger && $current ? $current->steps->sortBy('step_number')->values()->map(fn ($step) => [
                'id' => $step->id,
                'batch_id' => $current->id,
                'step_number' => $step->step_number,
                'name' => $step->name,
                'status' => $step->status,
                'workstation_id' => $step->workstation_id,
                'workstation' => $step->workstation ? ['id' => $step->workstation->id, 'name' => $step->workstation->name] : null,
            ])->all() : []);
            if ($order->uses_step_ledger && $order->counting_source !== 'machine') {
                foreach ($order->batches as $batch) {
                    $batch->setRelation('workOrder', $order);
                    foreach ($batch->steps as $step) {
                        $step->setRelation('batch', $batch);
                        if ($step->status === \App\Models\BatchStep::STATUS_IN_PROGRESS
                            && (! $selectedWorkstation || $step->workstation_id === $selectedWorkstation->id)
                            && ! $step->productionBlocker() && $step->availableQty() >= 1) {
                            $targets->push(['id' => $step->id, 'label' => '#'.$batch->batch_number.' / '.$step->step_number.' / '.$step->name]);
                        }
                        $step->unsetRelation('batch');
                    }
                    $batch->unsetRelation('workOrder');
                }
            }
            $order->setAttribute('quick_count_targets', $targets);
            $order->unsetRelation('batches');
        }

        $issueTypes = IssueType::where('is_active', true)->orderBy('name')->get();

        // Build all available columns: system fields + extra_data keys
        $allColumns = $this->buildAllColumns($workOrders, $line);

        // Shift columns: the shifts that run on this line — a shift another
        // line (or another plant's group of lines) owns is no column here, nor
        // a broader shift that this line's own shift overlaps and replaces.
        $shifts = Shift::effectiveOn((int) $lineId);

        // Load today's shift entries for these work orders
        $today = now()->toDateString();
        $woIds = $workOrders->pluck('id');
        $shiftEntries = WorkOrderShiftEntry::whereIn('work_order_id', $woIds)
            ->where('production_date', $today)
            ->get()
            ->groupBy(fn ($e) => $e->work_order_id.'_'.$e->shift_id);

        // Active label templates (by type) for the React label-print menu —
        // 1:1 with the old workstation Blade's "Print label" button.
        $labelTemplates = \App\Models\LabelTemplate::where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'type', 'size', 'barcode_format', 'is_default']);

        // Machine states (#87): the line's workstations with their current state,
        // so operators can set waiting/cleaning/maintenance etc. from the panel.
        // With a workstation selected, only its own state is shown.
        $machineStates = $this->machineStatesForLine((int) $lineId, $selectedWorkstation?->id);
        $machineStateOptions = WorkstationState::STATES;

        // A region an installed module may contribute to — the station is where
        // a module identifying the person at the machine has something to say,
        // and a module cannot ship its own React into a released install.
        // Empty on a community install, where the prop is `{}`.
        //
        // The shift cell and quantity field points REPLACE a core control when a
        // module contributes; the page checks hasHook() and otherwise draws its own.
        $hooks = app(\App\Extension\HookRegistry::class)->renderMany(
            [self::STATION_HOOK, self::SHIFT_CELL_HOOK, self::QUANTITY_FIELD_HOOK],
            [
                'line' => $line,
                'workstation' => $selectedWorkstation,
                'lineId' => (int) $lineId,
                'workstationId' => $selectedWorkstation?->id,
            ],
        );

        $shiftSummary = app(\App\Services\Production\OperatorShiftSummary::class)->forLine((int) $lineId);
        // The toolbar's workstation picker; a cumulative line does not route work to stations.
        $stationPicker = $trackingMode === 'cumulative' ? [] : app(\App\Services\Production\OperatorStationPicker::class)->forLine((int) $lineId);

        // The panel's Report issue asks for the issue custom fields too.
        $issueCustomFields = app(\App\Services\CustomFieldService::class)->clientConfig('issue');

        return Inertia::render('operator/Workstation', compact(
            'hooks', 'shiftSummary', 'stationPicker', 'issueCustomFields',
            'workOrders', 'line', 'availableWeeks', 'weekFilter', 'search',
            'issueTypes', 'allColumns', 'shifts', 'shiftEntries', 'today', 'trackingMode',
            'qtyEditPolicy', 'qtyEditWindowMinutes', 'labelTemplates',
            'machineStates', 'machineStateOptions', 'selectedWorkstation'
        ));
    }

    /**
     * The line's workstations with their current machine state (#87).
     *
     * @return array<int, array{id: int, name: string, state: string|null}>
     */
    private function machineStatesForLine(int $lineId, ?int $onlyWorkstationId = null): array
    {
        $workstations = Workstation::where('line_id', $lineId)
            ->when($onlyWorkstationId, fn ($q) => $q->whereKey($onlyWorkstationId))
            ->orderBy('name')
            ->get(['id', 'name']);

        $current = WorkstationState::whereIn('workstation_id', $workstations->pluck('id'))
            ->whereNull('ended_at')
            ->get(['workstation_id', 'state'])
            ->keyBy('workstation_id');

        return $workstations->map(fn ($w) => [
            'id' => $w->id,
            'name' => $w->name,
            'state' => $current->get($w->id)?->state,
        ])->all();
    }

    /**
     * Manually set a workstation's machine state (#87). The workstation must
     * belong to the operator's selected line. Recorded with source 'manual'.
     */
    public function setMachineState(SetWorkstationStateRequest $request, Workstation $workstation, WorkstationStateMachine $stateMachine)
    {
        $lineId = $request->session()->get('selected_line_id');

        if (! $lineId || (int) $workstation->line_id !== (int) $lineId) {
            return redirect()->back()->with('error', __('That workstation is not on your selected line.'));
        }

        $note = $request->validated()['note'] ?? null;

        $stateMachine->transition(
            $workstation,
            $request->validated()['state'],
            $note ? ['note' => $note] : [],
            null,
            'manual',
        );

        return redirect()->back()->with('success', __('Machine state updated.'));
    }

    /**
     * JSON endpoint for polling — returns work order count and hash for change detection.
     */
    public function check(Request $request)
    {
        $lineId = $request->session()->get('selected_line_id');
        if (! $lineId) {
            return response()->json(['count' => 0, 'hash' => '']);
        }

        $weekFilter = $request->query('week');
        $query = WorkOrder::availableForProduction()->where('line_id', $lineId)
            ->whereNotIn('status', [WorkOrder::STATUS_REJECTED, WorkOrder::STATUS_CANCELLED]);

        if ($weekFilter && $weekFilter !== 'all') {
            $query->where('week_number', (int) $weekFilter);
        }

        $orders = $query->select('id', 'status', 'produced_qty')->get();
        $hash = md5($orders->map(fn ($o) => "{$o->id}:{$o->status}:{$o->produced_qty}")->implode('|'));

        return response()->json([
            'count' => $orders->count(),
            'hash' => $hash,
            'timestamp' => now()->timestamp,
        ]);
    }

    /**
     * Build complete column list: system fields first, then all extra_data keys.
     */
    private function buildAllColumns($workOrders, Line $line): array
    {
        // System columns — always available
        $systemColumns = [
            ['label' => 'Order No',    'key' => 'order_no',    'source' => 'field',        'default' => true],
            ['label' => 'Product',     'key' => 'product_name', 'source' => 'product_type', 'default' => true],
            ['label' => 'Description', 'key' => 'description', 'source' => 'field',        'default' => false],
            ['label' => 'Status',      'key' => 'status',      'source' => 'field',        'default' => true],
            ['label' => 'Priority',    'key' => 'priority',    'source' => 'field',        'default' => false],
            ['label' => 'Week',        'key' => 'week_number', 'source' => 'field',        'default' => false],
            ['label' => 'Due Date',    'key' => 'due_date',    'source' => 'field',        'default' => false],
        ];

        // Extra data columns — auto-detected from work orders. A component order's
        // `component_specification` is internal BOM identity (the product column
        // already names the component), so it is not offered as a column.
        $extraKeys = collect();
        foreach ($workOrders as $wo) {
            if (is_array($wo->extra_data)) {
                foreach (array_keys($wo->extra_data) as $key) {
                    if ($key !== 'component_specification' && ! $extraKeys->contains($key)) {
                        $extraKeys->push($key);
                    }
                }
            }
        }

        $extraColumns = $extraKeys->map(fn ($key) => [
            'label' => str_replace('_', ' ', ucfirst($key)),
            'key' => $key,
            'source' => 'extra_data',
            'default' => true, // extra_data columns shown by default
        ])->values()->toArray();

        return array_merge($systemColumns, $extraColumns);
    }

    /**
     * Start production on a work order (set IN_PROGRESS).
     */
    public function start(Request $request, WorkOrder $workOrder)
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $workOrder) {
            $current = WorkOrder::whereKey($workOrder->id)->lockForUpdate()->firstOrFail();

            return $this->startLocked($request, $current);
        });
    }

    private function startLocked(Request $request, WorkOrder $workOrder)
    {
        $lineId = $request->session()->get('selected_line_id');

        if ($workOrder->line_id != $lineId) {
            return back()->with('error', __('Work order does not belong to this line.'));
        }

        $workOrder->assertProductionAvailable();

        if (! in_array($workOrder->status, [WorkOrder::STATUS_PENDING, WorkOrder::STATUS_ACCEPTED])) {
            return back()->with('error', __('Work order cannot be started from current status.'));
        }

        $workOrder->update(['status' => WorkOrder::STATUS_IN_PROGRESS]);

        return back()->with('success', __('Production started: :order', ['order' => $workOrder->order_no]));
    }

    /**
     * Add produced quantity to a work order.
     * Auto-starts if PENDING/ACCEPTED, auto-completes if produced >= planned.
     */
    public function complete(RecordWorkOrderQuantityRequest $request, WorkOrder $workOrder)
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $workOrder) {
            $current = WorkOrder::whereKey($workOrder->id)->lockForUpdate()->firstOrFail();

            return $this->completeLocked($request, $current);
        });
    }

    private function completeLocked(RecordWorkOrderQuantityRequest $request, WorkOrder $workOrder)
    {
        $workOrder->assertProductionAvailable();

        if ($workOrder->usesStepLedger()) {
            return back()->withErrors(['produced_qty' => __('Record production on the work order steps.')]);
        }

        $lineId = $request->session()->get('selected_line_id');

        if ($workOrder->line_id != $lineId) {
            return back()->with('error', __('Work order does not belong to this line.'));
        }

        if ($workOrder->status === WorkOrder::STATUS_DONE) {
            return back()->with('error', __('Work order is already completed.'));
        }

        if ($reason = $this->outputStopped($workOrder)) {
            return back()->with('error', $reason);
        }

        if (! $workOrder->allowsOperatorEntry()) {
            return back()->with('error', __('This work order is machine-counted; quantities are recorded automatically from the machine.'));
        }

        $validated = $request->validated();

        $addedQty = (float) $validated['produced_qty'];
        $newProduced = (float) $workOrder->produced_qty + $addedQty;
        $planned = (float) $workOrder->planned_qty;

        if (\App\Support\ProductionRules::exceedsPlan($workOrder, $newProduced)) {
            return back()->with('error', \App\Support\ProductionRules::exceedsPlanMessage($planned - (float) $workOrder->produced_qty));
        }

        $updates = ['produced_qty' => $newProduced];

        // Auto-start if not yet in progress
        if (in_array($workOrder->status, [WorkOrder::STATUS_PENDING, WorkOrder::STATUS_ACCEPTED])) {
            $updates['status'] = WorkOrder::STATUS_IN_PROGRESS;
        }

        // Auto-complete if produced >= planned — unless the order is routed
        // through process steps that are not finished yet.
        if ($newProduced >= $planned) {
            if ($refused = $this->refuseIncompleteCompletion($workOrder, 'produced_qty')) {
                return $refused;
            }
            $updates['status'] = WorkOrder::STATUS_DONE;
            $updates['completed_at'] = now();
        }

        $workOrder->update($updates);

        $remaining = max(0, $planned - $newProduced);

        return back()->with('success', __(':order: +:qty produced (remaining: :remaining)', ['order' => $workOrder->order_no, 'qty' => $addedQty, 'remaining' => $remaining]));
    }

    /**
     * Why new output may not be recorded on this order, if anything: the same
     * stops as a step of the step ledger (BatchStep::productionBlocker()). A
     * paused, held, rejected or cancelled order, or one with an open blocking
     * issue, takes no new pieces. Correcting an earlier shift entry stays open.
     */
    private function outputStopped(WorkOrder $workOrder): ?string
    {
        if (in_array($workOrder->status, [...WorkOrder::TERMINAL_STATUSES, WorkOrder::STATUS_PAUSED, WorkOrder::STATUS_CHANGE_HOLD], true)) {
            return __('Production is stopped for this work order.');
        }
        if ($workOrder->status === WorkOrder::STATUS_BLOCKED || $workOrder->isBlocked()) {
            return __('Resolve the blocking issues before recording production.');
        }

        return null;
    }

    /**
     * Record production quantity for a specific shift.
     */
    public function shiftEntry(\App\Http\Requests\Web\Operator\ShiftEntryRequest $request, WorkOrder $workOrder)
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($request, $workOrder) {
            $current = WorkOrder::whereKey($workOrder->id)->lockForUpdate()->firstOrFail();

            return $this->shiftEntryLocked($request, $current);
        });
    }

    private function shiftEntryLocked(\App\Http\Requests\Web\Operator\ShiftEntryRequest $request, WorkOrder $workOrder)
    {
        $workOrder->assertProductionAvailable();

        if ($workOrder->usesStepLedger()) {
            return back()->withErrors(['quantity' => __('Record production on the work order steps.')]);
        }

        $lineId = $request->session()->get('selected_line_id');

        if ($workOrder->line_id != $lineId) {
            return back()->with('error', __('Work order does not belong to this line.'));
        }

        if ($workOrder->status === WorkOrder::STATUS_DONE) {
            return back()->with('error', __('Work order is already completed.'));
        }

        if ($reason = $this->outputStopped($workOrder)) {
            return back()->with('error', $reason);
        }

        if (! $workOrder->allowsOperatorEntry()) {
            return back()->with('error', __('This work order is machine-counted; quantities are recorded automatically from the machine.'));
        }

        $validated = $request->validated();

        $today = now()->toDateString();
        $qty = (float) $validated['quantity'];

        // Against everything produced, not only the shift entries: quantities
        // added directly (complete()) count towards the same plan.
        $produced = (float) $workOrder->produced_qty;
        if (\App\Support\ProductionRules::exceedsPlan($workOrder, $produced + $qty)) {
            return back()->with('error', \App\Support\ProductionRules::exceedsPlanMessage((float) $workOrder->planned_qty - $produced));
        }

        // Checked before the shift row is written, so a refused entry leaves
        // nothing behind.
        if ($produced + $qty >= (float) $workOrder->planned_qty) {
            if ($refused = $this->refuseIncompleteCompletion($workOrder, 'quantity')) {
                return $refused;
            }
        }

        // Find or create shift entry for today, then add quantity
        $entry = WorkOrderShiftEntry::firstOrCreate(
            [
                'work_order_id' => $workOrder->id,
                'shift_id' => $validated['shift_id'],
                'production_date' => $today,
            ],
            [
                'quantity' => 0,
                'user_id' => auth()->id(),
            ]
        );

        $entry->increment('quantity', $qty);
        $entry->update(['user_id' => auth()->id()]);

        // Add to the stored total rather than re-summing the shift entries,
        // which would drop quantities added directly (complete()).
        $totalProduced = $produced + $qty;

        $planned = (float) $workOrder->planned_qty;
        $updates = ['produced_qty' => $totalProduced];

        // Auto-start
        if (in_array($workOrder->status, [WorkOrder::STATUS_PENDING, WorkOrder::STATUS_ACCEPTED])) {
            $updates['status'] = WorkOrder::STATUS_IN_PROGRESS;
        }

        // Auto-complete
        if ($totalProduced >= $planned) {
            $updates['status'] = WorkOrder::STATUS_DONE;
            $updates['completed_at'] = now();
        }

        $workOrder->update($updates);

        $shift = Shift::find($validated['shift_id']);
        $remaining = max(0, $planned - $totalProduced);

        return back()->with('success', __(':order [:shift]: +:qty (remaining: :remaining)', ['order' => $workOrder->order_no, 'shift' => $shift->code, 'qty' => $qty, 'remaining' => $remaining]));
    }

    /**
     * Whole-batch flow: a quantity that reaches the plan closes the order, which
     * must not skip unfinished process steps, checklists or an open block.
     * As JSON a 422; on the web back with the field error and an error flash,
     * so the workstation (whose quantity modal is already closed) shows a toast.
     */
    private function refuseIncompleteCompletion(WorkOrder $workOrder, string $field): ?\Illuminate\Http\RedirectResponse
    {
        $message = $workOrder->processCompletionBlocker();
        if (! $message) {
            return null;
        }
        if (request()->expectsJson()) {
            throw \Illuminate\Validation\ValidationException::withMessages([$field => $message]);
        }

        return back()->withErrors([$field => $message])->with('error', $message);
    }
}
