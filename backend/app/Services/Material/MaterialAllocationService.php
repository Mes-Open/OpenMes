<?php

namespace App\Services\Material;

use App\Exceptions\InsufficientStockException;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\BatchStepLotConsumption;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\ConsistentRead;
use App\Support\StockMovementReason;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MaterialAllocationService
{
    public function __construct(
        protected StockMovementService $stockMovements,
        protected LotPickingService $lotPicking,
        protected ConsumptionLocationService $consumptionLocation,
    ) {}

    /**
     * @param  array<int, array<int, array{material_lot_id: int|string, picked_qty: int|float|string}>>  $picksByMaterial
     *                                                                                                                     Operator-chosen lot picks keyed by material id (WO-time override).
     * @param  int|null  $attributeStepId  Step to attribute these allocations to for
     *                                     genealogy (sets batch_step_id without changing the stock-movement source).
     */
    public function allocateForBatch(Batch $batch, User $user, array $picksByMaterial = [], ?int $attributeStepId = null): Collection
    {
        return $this->allocateMatching(
            $batch,
            $user,
            fn ($bom) => $this->isStartItem($bom),
            picksByMaterial: $picksByMaterial,
            attributeStepId: $attributeStepId,
        );
    }

    /**
     * @param  array<int, array<int, array{material_lot_id: int|string, picked_qty: int|float|string}>>  $picksByMaterial
     */
    public function allocateForStep(BatchStep $step, User $user, array $picksByMaterial = []): Collection
    {
        $batch = $step->batch;
        $stepNumber = $step->step_number;

        return $this->allocateMatching(
            $batch,
            $user,
            fn ($bom) => $this->isDuringItem($bom) && (int) ($bom['step_number'] ?? 0) === $stepNumber,
            stepId: $step->id,
            picksByMaterial: $picksByMaterial,
        );
    }

    /**
     * @param  array<int, array<int, array{material_lot_id: int|string, picked_qty: int|float|string}>>  $picksByMaterial
     */
    public function allocateForBatchEnd(Batch $batch, User $user, array $picksByMaterial = [], ?int $attributeStepId = null): Collection
    {
        return $this->allocateMatching(
            $batch,
            $user,
            fn ($bom) => $this->isEndItem($bom),
            picksByMaterial: $picksByMaterial,
            attributeStepId: $attributeStepId,
        );
    }

    public function previewForBatch(Batch $batch): array
    {
        return $this->previewBom(
            $batch->workOrder->process_snapshot['bom'] ?? [],
            (float) $batch->target_qty,
        );
    }

    /**
     * The same component check one level up: can this work order's planned
     * quantity be covered at all?
     *
     * Asked while the order is still only scheduled — before any batch exists —
     * so the planner and the order screen can flag a shortage rather than
     * letting it surface when an operator tries to start.
     *
     * A subassembly kept as a material is a BOM line like any other here: the
     * snapshot is read as written, so "not enough pleat packs" is reported as
     * such rather than being resolved into the media it would be made from. A
     * line for another product that is not kept as a material is left out.
     */
    public function previewForWorkOrder(WorkOrder $workOrder): array
    {
        return $this->previewBom(
            $workOrder->process_snapshot['bom'] ?? [],
            (float) $workOrder->planned_qty,
        );
    }

    /**
     * Which of these work orders current stock cannot cover, and by what.
     *
     * Every material across every snapshot is loaded in one pass, so a planner
     * board can be flagged without a query per tile. By default each order is
     * measured on its own against on-hand — orders are not netted against each
     * other, so this answers "could this one run today", not "can the whole week".
     *
     * With `$netted`, orders are taken in the given sequence and each covered
     * order consumes the stock it needs before the next is measured — the
     * question a scheduler asks ("can all of these run, in this order?"). An
     * order that is short consumes nothing: it will not run, so it does not
     * take stock from the orders behind it. Unless it is in progress: that one
     * runs, so it keeps what there is of everything it still needs.
     *
     * `$claimed` is stock spoken for before the first of these orders, as
     * returned by {@see claimsOf()}. It is left out of what is available.
     *
     * @param  Collection<int, WorkOrder>  $workOrders
     * @param  array<int, float>  $claimed  material id => quantity
     * @return array<int, list<array<string, mixed>>> short lines keyed by work
     *                                                order id; covered orders are absent
     */
    public function shortagesForWorkOrders(Collection $workOrders, bool $netted = false, array $claimed = []): array
    {
        return $this->measure($workOrders, $netted, $claimed)['short'];
    }

    /**
     * What these orders, taken in the given sequence, still have to take from
     * stock. Read together with the shortages it was worked out from, so the
     * two can never disagree.
     *
     * @param  Collection<int, WorkOrder>  $workOrders  in the order they take stock
     * @return array{short: array<int, list<array<string, mixed>>>, claimed: array<int, float>}
     */
    public function claimsOf(Collection $workOrders): array
    {
        return $this->measure($workOrders, true);
    }

    /**
     * How much of a product this BOM can be made from the stock left after
     * `$claimed`, and which component runs out first. Null when no line of the
     * BOM uses anything, so nothing limits the quantity.
     *
     * @param  array<int, array<string, mixed>>  $bom
     * @param  array<int, float>  $claimed  material id => quantity
     * @return array{quantity: float, limited_by: array<string, mixed>}|null
     */
    public function producible(array $bom, array $claimed = [], int $decimals = 2): ?array
    {
        $result = $this->producibleEach([$bom], $claimed, [$decimals])[0];

        return $result['quantity'] === null ? null : ['quantity' => $result['quantity'], 'limited_by' => $result['limited_by']];
    }

    /**
     * {@see producible()} of many BOMs, each on its own: they can share
     * materials, so the quantities don't add up. `from_stock` is the quantity
     * without `$claimed`, from the same stock. `unchecked` are the lines for
     * another product, which limit nothing: its name, or null when that product
     * has been deleted.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $boms
     * @param  array<int, float>  $claimed  material id => quantity
     * @param  array<int, int>  $decimals  by the key of the BOM
     * @return array<int, array{quantity: float|null, from_stock: float|null, limited_by: array<string, mixed>|null, unchecked: list<string|null>}> by the key of the BOM
     */
    public function producibleEach(array $boms, array $claimed = [], array $decimals = []): array
    {
        [$byId, $byCode] = $this->materialsOf($boms);
        $stock = $this->stockOf($byId, $byCode);
        $result = [];
        foreach ($boms as $key => $bom) {
            $components = $this->components($bom, $byId, $byCode);
            $limit = $this->limitOf($components, $stock, $claimed, $decimals[$key] ?? 2);
            $unchecked = array_filter($bom, fn (array $item) => $this->isForAnotherProduct($item)
                && $this->materialOf($item, $byId, $byCode) === null);
            $result[$key] = [
                'quantity' => $limit['quantity'] ?? null,
                'from_stock' => $this->limitOf($components, $stock, [], $decimals[$key] ?? 2)['quantity'] ?? null,
                'limited_by' => $limit['limited_by'] ?? null,
                'unchecked' => array_values(array_map(fn (array $item) => $item['material_name'] ?? $item['material_code'] ?? null, $unchecked)),
            ];
        }

        return $result;
    }

    /**
     * @param  list<array{material: Material|null, material_id: int|null, item: array<string, mixed>, lines: list<array<string, mixed>>}>  $components
     * @param  array<int, array{available: float, on_hand: float, reserved: float}>  $stock
     * @param  array<int, float>  $claimed
     * @return array{quantity: float, limited_by: array<string, mixed>}|null
     */
    private function limitOf(array $components, array $stock, array $claimed, int $decimals): ?array
    {
        $scale = 10 ** $decimals;
        $lowest = null;

        foreach ($components as $component) {
            ['material' => $material, 'material_id' => $materialId, 'item' => $item] = $component;
            $perUnit = 0.0;
            foreach ($component['lines'] as $line) {
                $perUnit += ($line['quantity_per_unit'] ?? 0) * (1 + ($line['scrap_percentage'] ?? 0) / 100);
            }
            if ($perUnit <= 0) {
                continue;
            }

            $available = $material ? max(0, $stock[$materialId]['available'] - ($claimed[$materialId] ?? 0)) : 0.0;
            $possible = $available / $perUnit;
            $steps = $this->largestCovered($component, $available, $perUnit, $scale);

            // Whole pieces hide which one runs out first, so a tie goes to the
            // component with less to spare.
            if ($lowest === null || [$steps, $possible] < [$lowest['steps'], $lowest['possible']]) {
                $lowest = [
                    'steps' => $steps,
                    'possible' => $possible,
                    'limited_by' => [
                        'material_code' => $item['material_code'] ?? $material?->code,
                        'material_name' => $item['material_name'] ?? $material?->name,
                        'unit_of_measure' => $item['unit_of_measure'] ?? $material?->unit_of_measure,
                        'available_qty' => round($available, 4),
                        // As fine as it is measured: 10 g per carton of 500 is 0.00002 kg.
                        'per_unit_qty' => round($perUnit, 8),
                        'material_exists' => $material !== null,
                    ],
                ];
            }
        }

        return $lowest === null ? null : [
            'quantity' => $lowest['steps'] / $scale,
            'limited_by' => $lowest['limited_by'],
        ];
    }

    /**
     * The most steps of 1 / `$scale` an order can ask for and still have this
     * component covered, checked exactly as the order check does it: each BOM
     * line rounded on its own, the stock compared to four decimals. Rounding
     * moves that away from what the stock divided by `$perUnit` gives by a
     * little, so the answer is looked for around it.
     *
     * @param  array{lines: list<array<string, mixed>>}  $component
     */
    private function largestCovered(array $component, float $available, float $perUnit, int $scale): int
    {
        $covers = fn (int $steps) => round($available - $this->requiredOf($component, $steps / $scale), 4) >= 0;
        // Each line, and the comparison, is off by at most half a last decimal.
        $slack = (count($component['lines']) + 1) * 0.0001 / $perUnit;
        $low = max(0, (int) floor(($available / $perUnit - $slack) * $scale) - 1);
        $high = (int) ceil(($available / $perUnit + $slack) * $scale) + 1;
        if (! $covers($low)) {
            $low = 0;
        }
        // The largest covered number of steps lies in [low, high).
        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);
            $covers($middle) ? $low = $middle : $high = $middle;
        }

        return $low;
    }

    /**
     * @param  Collection<int, WorkOrder>  $workOrders
     * @param  array<int, float>  $consumed  material id => quantity already spoken for
     * @return array{short: array<int, list<array<string, mixed>>>, claimed: array<int, float>}
     */
    private function measure(Collection $workOrders, bool $netted, array $consumed = []): array
    {
        // Stock and what the orders have taken of it, as they were at one moment.
        return ConsistentRead::run(fn () => $this->measureNow($workOrders, $netted, $consumed));
    }

    /**
     * @param  Collection<int, WorkOrder>  $workOrders
     * @param  array<int, float>  $consumed
     * @return array{short: array<int, list<array<string, mixed>>>, claimed: array<int, float>}
     */
    private function measureNow(Collection $workOrders, bool $netted, array $consumed): array
    {
        $workOrders = $workOrders->reject(fn ($order) => in_array($order->status, ['DONE', 'CANCELLED', 'REJECTED'], true));

        // A plan can hold thousands of orders, and those of one product mostly
        // share their BOM. So each different BOM, and each material's stock, is
        // read once and not for every order.
        $boms = [];
        $bomOf = [];
        foreach ($workOrders as $workOrder) {
            $snapshot = $workOrder->getAttributes()['process_snapshot'] ?? '';
            $bomOf[$workOrder->id] = $snapshot;
            $boms[$snapshot] ??= $workOrder->process_snapshot['bom'] ?? [];
        }
        $boms = array_filter($boms);

        if ($boms === []) {
            return ['short' => [], 'claimed' => $consumed];
        }

        [$byId, $byCode] = $this->materialsOf($boms);
        $components = array_map(fn (array $bom) => $this->components($bom, $byId, $byCode), $boms);

        $stock = $this->stockOf($byId, $byCode);

        // What each batch of an order has already taken off stock, per material.
        $byBatch = [];
        MaterialAllocation::whereIntegerInRaw('work_order_id', $workOrders->pluck('id'))
            ->where('status', '!=', MaterialAllocation::STATUS_RETURNED)
            ->whereHas('batch', fn ($query) => $query->where('status', '!=', 'CANCELLED'))
            ->groupBy('work_order_id', 'batch_id', 'material_id')
            // What operators returned has already come off allocated_qty. A
            // finished batch gave back what it did not use or scrap, so only
            // that counts for it. Using more than it took came off no stock.
            ->selectRaw(
                'work_order_id, batch_id, material_id, sum(case when status = ? and coalesce(consumed_qty, 0) + coalesce(scrap_qty, 0) < allocated_qty then coalesce(consumed_qty, 0) + coalesce(scrap_qty, 0) else allocated_qty end) as covered_qty',
                [MaterialAllocation::STATUS_CONSUMED],
            )
            ->toBase()
            ->get()
            ->each(function ($row) use (&$byBatch) {
                $byBatch[$row->work_order_id][$row->material_id][$row->batch_id] = (float) $row->covered_qty;
            });

        // What packing on a pallet has booked (backflush) is off stock already.
        // In a batch it replaces taking material to the batch, so there the
        // larger of the two counts; across batches they add up. It stays
        // booked when the pallet is deleted. A cancelled batch is made again,
        // with material of its own.
        DB::table('stock_movements')
            ->join('pallets', 'pallets.id', '=', 'stock_movements.source_id')
            ->leftJoin('batches', 'batches.id', '=', 'pallets.batch_id')
            ->where(fn ($query) => $query->whereNull('batches.id')->orWhere('batches.status', '!=', 'CANCELLED'))
            ->where('stock_movements.source_type', StockMovement::SOURCE_PALLET)
            ->where('stock_movements.movement_type', StockMovement::TYPE_CONSUME)
            ->whereIntegerInRaw('pallets.work_order_id', $workOrders->pluck('id'))
            ->groupBy('pallets.work_order_id', 'batches.id', 'stock_movements.material_id')
            ->selectRaw('pallets.work_order_id, batches.id as batch_id, stock_movements.material_id, -sum(stock_movements.quantity) as booked_qty')
            ->get()
            ->each(function ($row) use (&$byBatch) {
                // A pallet without a batch shares none with an allocation.
                $taken = &$byBatch[$row->work_order_id][$row->material_id][$row->batch_id ?? 'pallets'];
                $taken = max($taken ?? 0, (float) $row->booked_qty);
            });

        $covered = [];
        foreach ($byBatch as $orderId => $materials) {
            foreach ($materials as $materialId => $batches) {
                $covered[$orderId][$materialId] = array_sum($batches);
            }
        }
        $out = [];

        foreach ($workOrders as $workOrder) {
            $short = [];
            $takes = [];
            // Read before the loop: an attribute is slow next to what is done there.
            $orderId = $workOrder->id;
            $plannedQty = (float) $workOrder->planned_qty;
            $orderCovered = $covered[$orderId] ?? [];

            foreach ($components[$bomOf[$orderId]] ?? [] as $component) {
                ['material' => $material, 'material_id' => $materialId, 'item' => $bomItem] = $component;
                $required = max(0, $this->requiredOf($component, $plannedQty) - ($orderCovered[$materialId] ?? 0));
                if ($required <= 0) {
                    continue;
                }
                $available = $material ? max(0, $stock[$materialId]['available'] - ($consumed[$materialId] ?? 0)) : 0.0;

                if ($material) {
                    $takes[$materialId] = min($available, $required);
                }
                // To four decimals, as quantities are stored: 1.2 - 1 covers 0.2.
                if ($material && round($available - $required, 4) >= 0) {
                    continue;
                }

                $short[] = [
                    'material_code' => $bomItem['material_code'] ?? $material?->code,
                    'material_name' => $bomItem['material_name'] ?? $material?->name,
                    'unit_of_measure' => $bomItem['unit_of_measure'] ?? $material?->unit_of_measure,
                    'required_qty' => round($required, 4),
                    'available_qty' => round($available, 4),
                    'missing_qty' => round(max(0, $required - $available), 4),
                    'material_exists' => $material !== null,
                    // Available is on-hand minus what running batches have already
                    // taken, so a full store can still read as zero available.
                    // Carry both halves: without them the shortage looks like the
                    // system losing stock rather than stock being spoken for.
                    'on_hand_qty' => $stock[$materialId]['on_hand'] ?? 0.0,
                    'reserved_qty' => $stock[$materialId]['reserved'] ?? 0.0,
                    // Spoken for by orders ahead of this one. It is still on the
                    // shelf, so it is in none of the figures above.
                    'claimed_qty' => round($consumed[$materialId] ?? 0, 4),
                ];
            }

            if ($short !== []) {
                $out[$orderId] = $short;
            }
            if ($netted && ($short === [] || $workOrder->isUnderway())) {
                foreach ($takes as $materialId => $qty) {
                    $consumed[$materialId] = ($consumed[$materialId] ?? 0) + $qty;
                }
            }
        }

        return ['short' => $out, 'claimed' => $consumed];
    }

    /**
     * Every material the BOMs name, in one pass.
     *
     * @param  array<array-key, array<int, array<string, mixed>>>  $boms
     * @return array{0: Collection<int, Material>, 1: Collection<string, Material>} by id, by code
     */
    private function materialsOf(array $boms): array
    {
        $ids = [];
        $codes = [];
        foreach ($boms as $bom) {
            foreach ($bom as $item) {
                if (! empty($item['material_id'])) {
                    $ids[$item['material_id']] = true;
                } elseif (! empty($item['material_code'])) {
                    $codes[$item['material_code']] = true;
                }
            }
        }

        return [
            $ids !== [] ? Material::whereIn('id', array_keys($ids))->get()->keyBy('id') : collect(),
            $codes !== [] ? Material::whereIn('code', array_map(strval(...), array_keys($codes)))->get()->keyBy('code') : collect(),
        ];
    }

    /**
     * Each material's stock, read once: its decimal casts are slow next to
     * what is done with them.
     *
     * @param  Collection<array-key, Material>  ...$materials
     * @return array<int, array{available: float, on_hand: float, reserved: float}> by material id
     */
    private function stockOf(Collection ...$materials): array
    {
        $stock = [];
        foreach ($materials as $group) {
            foreach ($group as $material) {
                $stock[$material->id] ??= [
                    'available' => (float) $material->available_quantity,
                    'on_hand' => $material->on_hand_quantity,
                    'reserved' => round((float) $material->reserved_quantity, 4),
                ];
            }
        }

        return $stock;
    }

    /**
     * The BOM's lines per material: the same component can be on several lines,
     * and they share its stock. A line for another product is left out, unless
     * it names a material by its code: starting a batch takes that one.
     *
     * @param  array<int, array<string, mixed>>  $bom
     * @param  Collection<int, Material>  $byId
     * @param  Collection<string, Material>  $byCode
     * @return list<array{material: Material|null, material_id: int|null, item: array<string, mixed>, lines: list<array<string, mixed>>}>
     */
    private function components(array $bom, Collection $byId, Collection $byCode): array
    {
        $components = [];
        foreach ($bom as $bomItem) {
            $material = $this->materialOf($bomItem, $byId, $byCode);
            if (! $material && $this->isForAnotherProduct($bomItem)) {
                continue;
            }

            $key = $material ? 'id:'.$material->id : 'missing:'.($bomItem['material_id'] ?? $bomItem['material_code'] ?? json_encode($bomItem));
            $components[$key] ??= ['material' => $material, 'material_id' => $material?->id, 'item' => $bomItem, 'lines' => []];
            $components[$key]['lines'][] = $bomItem;
        }

        return array_values($components);
    }

    /**
     * The material a BOM line takes: the one it names by id, or else by code.
     *
     * @param  array<string, mixed>  $bomItem
     * @param  Collection<int, Material>  $byId
     * @param  Collection<string, Material>  $byCode
     */
    private function materialOf(array $bomItem, Collection $byId, Collection $byCode): ?Material
    {
        $material = ! empty($bomItem['material_id']) ? $byId->get($bomItem['material_id']) : null;
        if (! $material && ! empty($bomItem['material_code'])) {
            $material = $byCode->get($bomItem['material_code']);
        }

        return $material;
    }

    /** @param  array{lines: list<array<string, mixed>>}  $component */
    private function requiredOf(array $component, float $quantity): float
    {
        $required = 0.0;
        foreach ($component['lines'] as $bomItem) {
            $required += $this->calculateRequiredQty($bomItem, $quantity);
        }

        return $required;
    }

    /**
     * @param  array<int, array<string, mixed>>  $bom
     */
    private function previewBom(array $bom, float $quantity): array
    {
        $preview = [];

        // Bulk load materials referenced by the BOM to avoid N+1. The
        // preview is read-only, so we deliberately skip lockForUpdate
        // (also: locking outside a transaction is a no-op on Postgres
        // and only adds noise/contention on SQLite).
        $materialIds = [];
        $materialCodes = [];
        foreach ($bom as $bomItem) {
            if (! empty($bomItem['material_id'])) {
                $materialIds[] = $bomItem['material_id'];
            } elseif (! empty($bomItem['material_code'])) {
                $materialCodes[] = $bomItem['material_code'];
            }
        }

        $materialsById = ! empty($materialIds)
            ? Material::whereIn('id', array_unique($materialIds))->get()->keyBy('id')
            : collect();
        $materialsByCode = ! empty($materialCodes)
            ? Material::whereIn('code', array_unique($materialCodes))->get()->keyBy('code')
            : collect();

        foreach ($bom as $bomItem) {
            $material = null;
            if (! empty($bomItem['material_id'])) {
                $material = $materialsById->get($bomItem['material_id']);
            }
            if (! $material && ! empty($bomItem['material_code'])) {
                $material = $materialsByCode->get($bomItem['material_code']);
            }
            // As in components().
            if (! $material && $this->isForAnotherProduct($bomItem)) {
                continue;
            }
            $requiredQty = $this->calculateRequiredQty($bomItem, $quantity);
            $available = $material?->available_quantity ?? 0;

            $preview[] = [
                'material_name' => $bomItem['material_name'] ?? $material?->name,
                'material_code' => $bomItem['material_code'] ?? $material?->code,
                'unit_of_measure' => $bomItem['unit_of_measure'] ?? $material?->unit_of_measure,
                'required_qty' => $requiredQty,
                // Available = on-hand minus what running batches have taken.
                'available_qty' => $available,
                'on_hand_qty' => $material?->on_hand_quantity ?? 0.0,
                'reserved_qty' => (float) ($material?->reserved_quantity ?? 0),
                'sufficient' => $material ? $available >= $requiredQty : false,
                'material_exists' => $material !== null,
                'consumed_at' => $bomItem['consumed_at'] ?? 'start',
                'step_number' => $bomItem['step_number'] ?? null,
                'estimated_cost' => $material?->unit_price
                    ? round((float) $material->unit_price * $requiredQty, 2)
                    : null,
                'currency' => $material?->price_currency,
            ];
        }

        return $preview;
    }

    /**
     * Build the WO-time lot-picking proposal for starting a given step: per
     * lot-tracked material that this step start would allocate, the required
     * quantity, the system's proposed lot split, and the candidate lots. Returns
     * an empty array when lot tracking is off or nothing needs picking - the UI
     * then skips the modal and starts the step directly. Read-only.
     *
     * @return array<int, array{material_id: int, material_name: ?string, material_code: ?string, unit_of_measure: ?string, required_qty: float, strategy: string, proposed: array, candidates: array}>
     */
    public function pickPreviewForStep(BatchStep $step): array
    {
        if (! $this->lotPicking->isLotTrackingEnabled()) {
            return [];
        }

        $batch = $step->batch;
        $bom = $batch->workOrder->process_snapshot['bom'] ?? [];
        if (empty($bom)) {
            return [];
        }

        // Start-items only allocate on the first start (batch still PENDING),
        // mirroring BatchService::startStep's $wasPending gate.
        $batchPending = $batch->status === Batch::STATUS_PENDING;
        $stepNumber = $step->step_number;

        $out = [];
        foreach ($bom as $bomItem) {
            $isStart = $this->isStartItem($bomItem) && $batchPending;
            $isDuringThisStep = $this->isDuringItem($bomItem)
                && (int) ($bomItem['step_number'] ?? 0) === $stepNumber;

            if (! $isStart && ! $isDuringThisStep) {
                continue;
            }

            $material = $this->resolveMaterialReadonly($bomItem);
            if (! $material) {
                continue;
            }

            // Phase 1: lots/batches only - serial-tracked materials are handled elsewhere.
            if ($material->tracking_type === 'serial') {
                continue;
            }

            // Skip materials already allocated for this batch (mirror allocateMatching's guard).
            $alreadyAllocated = MaterialAllocation::where('batch_id', $batch->id)
                ->where('material_id', $material->id)
                ->exists();
            if ($alreadyAllocated) {
                continue;
            }

            $requiredQty = $this->calculateRequiredQty($bomItem, (float) $batch->target_qty);
            $proposal = $this->lotPicking->proposePicks($material, $requiredQty);

            $out[] = [
                'material_id' => $material->id,
                'material_name' => $bomItem['material_name'] ?? $material->name,
                'material_code' => $bomItem['material_code'] ?? $material->code,
                'unit_of_measure' => $bomItem['unit_of_measure'] ?? $material->unit_of_measure,
                'required_qty' => $requiredQty,
                'strategy' => $proposal['strategy'],
                'proposed' => $proposal['proposed'],
                'candidates' => $proposal['candidates'],
            ];
        }

        return $out;
    }

    /**
     * Mark allocations as consumed when batch is completed. Reads each
     * allocation's consumed_qty (set by recordConsumption) and falls back
     * to allocated_qty for any rows where the operator did not record an
     * explicit number. Also releases the reservation and applies any
     * leftover difference (returned + scrap) back to stock.
     */
    public function consumeForBatch(Batch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $allocations = MaterialAllocation::where('batch_id', $batch->id)
                ->where('status', MaterialAllocation::STATUS_ALLOCATED)
                ->lockForUpdate()
                ->with(['material', 'lotPicks'])
                ->get();

            foreach ($allocations as $allocation) {
                // Bridge the picked lots into the ISA-95 genealogy table so
                // forward/backward traceability reflects what was actually
                // consumed. consumeForBatch runs once per batch (allocations
                // flip to CONSUMED), so this never double-writes.
                $this->writeGenealogy($allocation);

                // Use the operator-declared quantity when consumption was recorded —
                // including an explicit zero (nothing used, return everything). Only
                // fall back to the planned quantity when nothing was ever declared.
                $actualConsumed = $allocation->consumption_recorded
                    ? (float) $allocation->consumed_qty
                    : (float) $allocation->allocated_qty;

                $leftoverToReturn = max(0, (float) $allocation->allocated_qty - $actualConsumed - (float) $allocation->scrap_qty);

                $this->releaseReservation($allocation->material, (float) $allocation->allocated_qty);

                if ($leftoverToReturn > 0 && $allocation->material) {
                    $this->stockMovements->record(
                        $allocation->material,
                        StockMovement::TYPE_RETURN,
                        $leftoverToReturn,
                        sourceType: StockMovement::SOURCE_BATCH,
                        sourceId: $batch->id,
                        reason: StockMovementReason::make('Batch #:batch completed — leftover returned to stock', ['batch' => $batch->id]),
                    );
                }

                if ((float) $allocation->scrap_qty > 0 && $allocation->material) {
                    $this->stockMovements->record(
                        $allocation->material,
                        StockMovement::TYPE_SCRAP,
                        0, // scrap is a status change, not a stock delta — already left stock at allocation time
                        sourceType: StockMovement::SOURCE_BATCH,
                        sourceId: $batch->id,
                        reason: StockMovementReason::make('Batch #:batch scrap qty recorded', ['batch' => $batch->id]),
                    );
                }

                // Finalise the location balance against the quantity that actually
                // stands. Deducts only the part not already booked by the operator's
                // own entries, so a batch whose consumption was recorded step by step
                // is not deducted twice. Scrap counts: it physically left the store
                // too — only the leftover being returned above stayed behind.
                $this->consumptionLocation->deduct(
                    $allocation,
                    $actualConsumed + (float) $allocation->scrap_qty,
                );

                $allocation->update([
                    'status' => MaterialAllocation::STATUS_CONSUMED,
                    'consumed_qty' => $actualConsumed,
                    'consumed_at' => now(),
                    // Snapshot the price so historical cost reports stay stable.
                    'unit_price_snapshot' => $actualConsumed > 0 ? $allocation->material?->unit_price : null,
                    'price_currency_snapshot' => $actualConsumed > 0 ? $allocation->material?->price_currency : null,
                ]);
            }
        });
    }

    public function returnForBatch(Batch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $allocations = MaterialAllocation::where('batch_id', $batch->id)
                ->where('status', MaterialAllocation::STATUS_ALLOCATED)
                ->lockForUpdate()
                ->with('material')
                ->get();

            foreach ($allocations as $allocation) {
                if ($allocation->material) {
                    $this->stockMovements->record(
                        $allocation->material,
                        StockMovement::TYPE_RETURN,
                        (float) $allocation->allocated_qty,
                        sourceType: StockMovement::SOURCE_BATCH,
                        sourceId: $allocation->batch_id,
                        reason: StockMovementReason::make('Batch #:batch cancelled — return to stock', ['batch' => $allocation->batch_id]),
                    );
                    $this->releaseReservation($allocation->material, (float) $allocation->allocated_qty);
                }

                // Give back anything already taken off the location: a cancelled batch
                // consumed nothing, so a location that was debited by an operator's
                // entry must be made whole again.
                $this->consumptionLocation->reverse($allocation);

                // Lot tracking: return picked qty back to each lot.
                $this->lotPicking->returnPicksForAllocation($allocation);

                $allocation->update([
                    'status' => MaterialAllocation::STATUS_RETURNED,
                    'returned_qty' => $allocation->allocated_qty,
                ]);
            }
        });
    }

    /**
     * Record actual consumed quantity for a single allocation. Operator
     * calls this from the post-step UI. Optionally records scrap.
     */
    public function recordConsumption(
        MaterialAllocation $allocation,
        float $actualConsumed,
        float $scrap = 0,
        ?string $notes = null,
    ): MaterialAllocation {
        if ($allocation->status !== MaterialAllocation::STATUS_ALLOCATED) {
            throw new \DomainException('Allocation must be in `allocated` status to record consumption.');
        }
        if ($actualConsumed < 0 || $scrap < 0) {
            throw new \InvalidArgumentException('Consumed and scrap quantities must be non-negative.');
        }

        return DB::transaction(function () use ($allocation, $actualConsumed, $scrap) {
            $allocation->update([
                'consumed_qty' => $actualConsumed,
                'consumption_recorded' => true,
                'scrap_qty' => $scrap,
                // Snapshot the price so historical cost reports stay stable.
                'unit_price_snapshot' => $actualConsumed > 0 ? $allocation->material?->unit_price : null,
                'price_currency_snapshot' => $actualConsumed > 0 ? $allocation->material?->price_currency : null,
            ]);

            // Take it off the location it came from — consumed plus scrap, since both
            // physically left the store. Same transaction as the quantity itself, so a
            // refused deduction (location short, plant blocks negatives) leaves no
            // consumed_qty claiming material that never moved.
            $this->consumptionLocation->deduct($allocation->fresh(), $actualConsumed + $scrap);

            return $allocation->fresh();
        });
    }

    /**
     * Mid-batch material adjustment (e.g. "operator added 5kg extra").
     * Decrements stock + reserved by the delta and bumps allocated_qty.
     */
    public function adjustAllocation(
        MaterialAllocation $allocation,
        float $deltaQty,
        User $user,
        ?string $reason = null,
    ): MaterialAllocation {
        if ($allocation->status !== MaterialAllocation::STATUS_ALLOCATED) {
            throw new \DomainException('Can only adjust allocations in `allocated` status.');
        }
        if ($deltaQty === 0.0) {
            return $allocation;
        }

        $newAllocated = (float) $allocation->allocated_qty + $deltaQty;
        if ($newAllocated < 0) {
            throw new \InvalidArgumentException('Adjustment would make allocated_qty negative.');
        }

        return DB::transaction(function () use ($allocation, $deltaQty, $user, $reason) {
            $material = $allocation->material;

            if (! $material) {
                throw new \DomainException('Allocation has no associated material.');
            }

            $this->stockMovements->record(
                $material,
                StockMovement::TYPE_ADJUSTMENT,
                -$deltaQty,
                user: $user,
                sourceType: StockMovement::SOURCE_BATCH,
                sourceId: $allocation->batch_id,
                reason: $reason ?? StockMovementReason::make('Adjustment on batch #:batch', ['batch' => $allocation->batch_id]),
            );

            if ($deltaQty > 0) {
                $material->increment('reserved_quantity', $deltaQty);
            } else {
                $material->decrement('reserved_quantity', abs($deltaQty));
            }
            \App\Sync\CollectionBroadcaster::flush($material); // increment/decrement bypass model events

            $allocation->update([
                'allocated_qty' => (float) $allocation->allocated_qty + $deltaQty,
                'adjustment_qty' => (float) $allocation->adjustment_qty + $deltaQty,
            ]);

            return $allocation->fresh();
        });
    }

    /**
     * Return a leftover quantity from an in-flight allocation to stock (#99) —
     * e.g. the operator over-issued and hands the surplus back before the batch
     * completes. Books TYPE_RETURN, releases the reservation and restores the
     * picked lots for the returned quantity.
     *
     * Crucially it DECREMENTS allocated_qty by the returned amount so the
     * completion reconciler (consumeForBatch: leftover = allocated − consumed −
     * scrap) never returns the same quantity a second time.
     *
     * @throws \DomainException|\InvalidArgumentException
     */
    public function returnQuantity(
        MaterialAllocation $allocation,
        float $qty,
        User $user,
        ?string $reason = null,
    ): MaterialAllocation {
        if ($qty <= 0) {
            throw new \InvalidArgumentException('Return quantity must be positive.');
        }

        return DB::transaction(function () use ($allocation, $qty, $user, $reason) {
            // Lock and re-read inside the transaction so two concurrent returns can't
            // both validate the same returnable quantity and over-return.
            $allocation = MaterialAllocation::query()->lockForUpdate()->findOrFail($allocation->getKey());

            if ($allocation->status !== MaterialAllocation::STATUS_ALLOCATED) {
                throw new \DomainException('Can only return material from an `allocated` allocation.');
            }

            $returnable = (float) $allocation->allocated_qty
                - (float) $allocation->consumed_qty
                - (float) $allocation->scrap_qty;
            if ($qty > $returnable + 1e-9) {
                throw new \InvalidArgumentException('Return quantity exceeds the unconsumed allocated quantity.');
            }

            $material = $allocation->material;

            if (! $material) {
                throw new \DomainException('Allocation has no associated material.');
            }

            $this->stockMovements->record(
                $material,
                StockMovement::TYPE_RETURN,
                $qty,
                user: $user,
                sourceType: StockMovement::SOURCE_BATCH,
                sourceId: $allocation->batch_id,
                reason: $reason ?? StockMovementReason::make('Batch #:batch — unused material returned to stock', ['batch' => $allocation->batch_id]),
            );

            $this->releaseReservation($material, $qty);

            // Lot tracking: hand the returned quantity back to the picked lots.
            $this->lotPicking->returnPartialForAllocation($allocation, $qty);

            $allocation->update([
                // Shrink the allocation so consumeForBatch's leftover calc excludes what we just returned.
                'allocated_qty' => (float) $allocation->allocated_qty - $qty,
                'returned_qty' => (float) $allocation->returned_qty + $qty,
            ]);

            return $allocation->fresh();
        });
    }

    // ── internals ─────────────────────────────────────────────────────────────

    /**
     * @param  array<int, array<int, array{material_lot_id: int|string, picked_qty: int|float|string}>>  $picksByMaterial
     * @param  int|null  $stepId  Drives the stock-movement source (during-items) and batch_step_id.
     * @param  int|null  $attributeStepId  Sets batch_step_id only (start/end-items), leaving the
     *                                     stock-movement source as the batch - keeps genealogy attributable without changing accounting.
     */
    private function allocateMatching(
        Batch $batch,
        User $user,
        \Closure $filter,
        ?int $stepId = null,
        array $picksByMaterial = [],
        ?int $attributeStepId = null,
    ): Collection {
        $bom = $batch->workOrder->process_snapshot['bom'] ?? [];

        if (empty($bom)) {
            return collect();
        }

        $blockNegative = $this->blockNegativeStockEnabled();
        $genealogyStepId = $stepId ?? $attributeStepId;

        return DB::transaction(function () use ($batch, $user, $bom, $filter, $stepId, $genealogyStepId, $picksByMaterial, $blockNegative) {
            $allocations = collect();

            foreach ($bom as $bomItem) {
                if (! $filter($bomItem)) {
                    continue;
                }

                $existing = MaterialAllocation::where('batch_id', $batch->id)
                    ->where('material_id', $bomItem['material_id'] ?? null)
                    ->first();
                if ($existing) {
                    $allocations->push($existing);

                    continue;
                }

                $material = $this->resolveMaterial($bomItem);
                if (! $material) {
                    continue;
                }

                $requiredQty = $this->calculateRequiredQty($bomItem, (float) $batch->target_qty);

                if ($blockNegative && $material->available_quantity < $requiredQty) {
                    throw new InsufficientStockException(
                        $material,
                        $requiredQty,
                        $material->available_quantity,
                    );
                }

                // Stock leaves the warehouse + reservation increases.
                $this->stockMovements->record(
                    $material,
                    StockMovement::TYPE_ALLOCATION,
                    -$requiredQty,
                    user: $user,
                    sourceType: $stepId ? StockMovement::SOURCE_BATCH_STEP : StockMovement::SOURCE_BATCH,
                    sourceId: $stepId ?: $batch->id,
                    reason: $stepId
                        ? StockMovementReason::make('Allocated to batch #:batch (step :step)', ['batch' => $batch->id, 'step' => $stepId])
                        : StockMovementReason::make('Allocated to batch #:batch', ['batch' => $batch->id]),
                );
                $material->increment('reserved_quantity', $requiredQty);
                \App\Sync\CollectionBroadcaster::flush($material); // increment bypasses model events

                $newAllocation = MaterialAllocation::create([
                    'batch_id' => $batch->id,
                    'batch_step_id' => $genealogyStepId,
                    'material_id' => $material->id,
                    'work_order_id' => $batch->work_order_id,
                    'allocated_qty' => $requiredQty,
                    'expected_qty' => $requiredQty,
                    'status' => MaterialAllocation::STATUS_ALLOCATED,
                    'allocated_by' => $user->id,
                    'allocated_at' => now(),
                ]);

                // Lot picking (opt-in via setting). Errors here roll back
                // the surrounding transaction so stock/reserved stay consistent.
                // When the operator supplied an explicit pick for this material
                // (WO-time "suggest + override"), honour it; otherwise auto-pick.
                if ($this->lotPicking->isLotTrackingEnabled()) {
                    $chosen = $picksByMaterial[$material->id] ?? null;
                    if (! empty($chosen)) {
                        $this->lotPicking->pickManualForAllocation($newAllocation, $material, $requiredQty, $chosen);
                    } else {
                        $this->lotPicking->pickForAllocation($newAllocation, $material, $requiredQty);
                    }
                }

                $allocations->push($newAllocation);
            }

            return $allocations;
        });
    }

    /**
     * Record one BatchStepLotConsumption row per picked lot for this allocation.
     * Requires a step to attribute to (batch_step_id is NOT NULL); allocations
     * without a step or without picks are skipped - genealogy stays optional.
     */
    private function writeGenealogy(MaterialAllocation $allocation): void
    {
        if (! $allocation->batch_step_id || $allocation->lotPicks->isEmpty()) {
            return;
        }

        foreach ($allocation->lotPicks as $pick) {
            BatchStepLotConsumption::create([
                'batch_step_id' => $allocation->batch_step_id,
                'material_lot_id' => $pick->material_lot_id,
                'sublot_id' => null, // sublots are phase 2
                'quantity_consumed' => $pick->picked_qty,
                'consumed_at' => now(),
                'recorded_by_id' => null, // system-recorded at batch completion
            ]);
        }
    }

    private function releaseReservation(?Material $material, float $qty): void
    {
        if (! $material || $qty <= 0) {
            return;
        }
        $material->decrement('reserved_quantity', $qty);
        \App\Sync\CollectionBroadcaster::flush($material); // decrement bypasses model events
    }

    private function isForAnotherProduct(array $bomItem): bool
    {
        return ($bomItem['component_kind'] ?? 'material') === 'product_type';
    }

    private function isStartItem(array $bomItem): bool
    {
        $at = $bomItem['consumed_at'] ?? 'start';

        return $at === 'start';
    }

    private function isDuringItem(array $bomItem): bool
    {
        return ($bomItem['consumed_at'] ?? null) === 'during';
    }

    private function isEndItem(array $bomItem): bool
    {
        return ($bomItem['consumed_at'] ?? null) === 'end';
    }

    private function resolveMaterial(array $bomItem): ?Material
    {
        $query = Material::query()->lockForUpdate();

        if (! empty($bomItem['material_id'])) {
            return $query->find($bomItem['material_id']);
        }

        if (! empty($bomItem['material_code'])) {
            return $query->where('code', $bomItem['material_code'])->first();
        }

        return null;
    }

    /** Resolve a BOM item's material without locking (for read-only previews). */
    private function resolveMaterialReadonly(array $bomItem): ?Material
    {
        if (! empty($bomItem['material_id'])) {
            return Material::find($bomItem['material_id']);
        }
        if (! empty($bomItem['material_code'])) {
            return Material::where('code', $bomItem['material_code'])->first();
        }

        return null;
    }

    private function calculateRequiredQty(array $bomItem, float $targetQty): float
    {
        $baseQty = ($bomItem['quantity_per_unit'] ?? 0) * $targetQty;
        $scrapQty = $baseQty * (($bomItem['scrap_percentage'] ?? 0) / 100);

        return round($baseQty + $scrapQty, 4);
    }

    private function blockNegativeStockEnabled(): bool
    {
        try {
            $row = DB::table('system_settings')->where('key', 'block_negative_stock')->value('value');

            return (bool) json_decode($row ?? 'false', true);
        } catch (\Throwable) {
            return false;
        }
    }
}
