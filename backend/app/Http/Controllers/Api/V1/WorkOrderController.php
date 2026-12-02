<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListWorkOrdersRequest;
use App\Http\Requests\WorkOrder\ResumeWorkOrderRequest;
use App\Models\WorkOrder;
use App\Services\WorkOrder\WorkOrderService;
use App\Services\WorkOrder\WorkOrderStopService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class WorkOrderController extends Controller
{
    public function __construct(
        protected WorkOrderService $workOrderService
    ) {}

    /**
     * Get list of work orders (filtered by user's assigned lines).
     *
     * Without `page` the response is the legacy one: every matching order in a
     * bare `data` array. With `page` it is a page of `per_page` orders plus a
     * `meta` block. See ListWorkOrdersRequest for the full query contract.
     */
    public function index(ListWorkOrdersRequest $request): JsonResponse
    {
        // Authorized (viewAny) by ListWorkOrdersRequest, before validation.
        $query = $this->workOrderService->queryWorkOrdersForUser(
            $request->user(),
            $request->filters(),
            $request->relations(),
            $request->columns(),
        );

        if (! $request->wantsPagination()) {
            return response()->json([
                'data' => $query->get(),
            ]);
        }

        // The priority ordering can tie; the id tie-breaker keeps pages stable.
        $page = $query->orderBy('work_orders.id')->paginate($request->perPage());

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /**
     * Get a specific work order.
     */
    public function show(WorkOrder $workOrder): JsonResponse
    {
        $this->authorize('view', $workOrder);

        $workOrder->load([
            'line',
            'productType',
            'batches.steps.startedBy',
            'batches.steps.completedBy',
            'issues.issueType',
        ]);

        // ISA-95 L4 standard production target (#52), computed from the snapshot.
        $workOrder->setAttribute('estimated_standard_production_minutes', $workOrder->estimatedStandardProductionMinutes());

        return response()->json([
            'data' => $workOrder,
        ]);
    }

    /**
     * Create a new work order.
     */
    public function store(\App\Http\Requests\Api\V1\StoreWorkOrderRequest $request): JsonResponse
    {
        $this->authorize('create', WorkOrder::class);

        $validated = $request->validated();

        $workOrder = $this->workOrderService->createWorkOrder($validated);

        return response()->json([
            'message' => 'Work order created successfully',
            'data' => $workOrder->load(['line', 'productType']),
        ], 201);
    }

    /**
     * Update a work order.
     */
    public function update(\App\Http\Requests\Api\V1\UpdateWorkOrderRequest $request, WorkOrder $workOrder): JsonResponse
    {
        $this->authorize('update', $workOrder);

        $validated = $request->validated();

        $workOrder = $this->workOrderService->updateWorkOrder($workOrder, $validated);

        return response()->json([
            'message' => 'Work order updated successfully',
            'data' => $workOrder->load(['line', 'productType']),
        ]);
    }

    /**
     * Delete a work order.
     */
    public function destroy(WorkOrder $workOrder): JsonResponse
    {
        $this->authorize('delete', $workOrder);

        // Only allow deletion of pending work orders
        if ($workOrder->status !== WorkOrder::STATUS_PENDING) {
            return response()->json([
                'message' => 'Only pending work orders can be deleted',
            ], 422);
        }

        $workOrder->delete();

        return response()->json([
            'message' => 'Work order deleted successfully',
        ]);
    }

    // ── Status transitions ──────────────────────────────────────────────────

    public function accept(WorkOrder $workOrder): JsonResponse
    {
        return $this->transition($workOrder, WorkOrder::STATUS_ACCEPTED, [WorkOrder::STATUS_PENDING],
            'Only PENDING work orders can be accepted.');
    }

    public function reject(WorkOrder $workOrder): JsonResponse
    {
        return $this->transition($workOrder, WorkOrder::STATUS_REJECTED,
            [WorkOrder::STATUS_PENDING, WorkOrder::STATUS_ACCEPTED],
            'Only PENDING or ACCEPTED work orders can be rejected.');
    }

    public function cancel(WorkOrder $workOrder): JsonResponse
    {
        $this->authorize('update', $workOrder);
        $error = $this->changeStatus($workOrder, WorkOrder::STATUS_CANCELLED,
            fn (WorkOrder $order) => ! in_array($order->status, WorkOrder::TERMINAL_STATUSES, true),
            'Cannot cancel a work order that is already in a terminal state.');
        if ($error) {
            return response()->json(['message' => $error], 422);
        }

        return response()->json([
            'message' => 'Work order cancelled',
            'data' => $workOrder->fresh(['line', 'productType']),
        ]);
    }

    public function pause(WorkOrder $workOrder): JsonResponse
    {
        return $this->transition($workOrder, WorkOrder::STATUS_PAUSED, [WorkOrder::STATUS_IN_PROGRESS],
            'Only IN_PROGRESS work orders can be paused.');
    }

    /**
     * Resume production (#182).
     *
     * Delegates to the stop service so a structured stop is closed, its duration
     * recorded and the change-hold gate enforced. An order paused the simple way has
     * no stop record and resumes on an empty body exactly as before.
     */
    public function resume(ResumeWorkOrderRequest $request, WorkOrder $workOrder, WorkOrderStopService $stops): JsonResponse
    {
        $this->authorize('update', $workOrder);

        try {
            $stop = $stops->resume($workOrder, $request->validated(), $request->user());
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Work order status set to '.WorkOrder::STATUS_IN_PROGRESS,
            'data' => $workOrder->fresh(['line', 'productType']),
            'stop' => $stop,
        ]);
    }

    public function reopen(WorkOrder $workOrder): JsonResponse
    {
        return $this->transition($workOrder, WorkOrder::STATUS_IN_PROGRESS,
            WorkOrder::TERMINAL_STATUSES,
            'Only terminal work orders (DONE/REJECTED/CANCELLED) can be reopened.');
    }

    public function complete(WorkOrder $workOrder): JsonResponse
    {
        return $this->transition($workOrder, WorkOrder::STATUS_DONE, [WorkOrder::STATUS_IN_PROGRESS],
            'Only IN_PROGRESS work orders can be completed.');
    }

    private function transition(WorkOrder $workOrder, string $target, array $allowedFrom, string $errorMessage): JsonResponse
    {
        $this->authorize('update', $workOrder);

        $error = $this->changeStatus($workOrder, $target,
            fn (WorkOrder $order) => in_array($order->status, $allowedFrom, true), $errorMessage);
        if ($error) {
            return response()->json(['message' => $error], 422);
        }

        return response()->json([
            'message' => "Work order status set to {$target}",
            'data' => $workOrder->fresh(['line', 'productType']),
        ]);
    }

    /**
     * Change the status, checked on the locked order, and its material with it.
     *
     * @param  \Closure(WorkOrder): bool  $allowed
     * @return string|null why it was refused
     */
    private function changeStatus(WorkOrder $workOrder, string $target, \Closure $allowed, string $refusal): ?string
    {
        try {
            return DB::transaction(function () use ($workOrder, $target, $allowed, $refusal) {
                $locked = WorkOrder::whereKey($workOrder->id)->lockForUpdate()->firstOrFail();
                if (! $allowed($locked)) {
                    return $refusal;
                }
                WorkOrderService::changeStatus($locked, $target);

                return null;
            });
        } catch (\DomainException|InsufficientStockException $e) {
            return $e->getMessage();
        }
    }
}
