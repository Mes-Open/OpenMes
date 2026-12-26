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
use App\Support\ProductionFlow;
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
     * leftover difference (returned + scrap) back to stock and to its lots.
     */
    public function consumeForBatch(Batch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $allocations = $this->lockedByMaterial()
                ->where('batch_id', $batch->id)
                ->where('status', MaterialAllocation::STATUS_ALLOCATED)
                ->get();

            // Use the operator-declared quantity when consumption was recorded —
            // including an explicit zero (nothing used, return everything). Only
            // fall back to the planned quantity when nothing was ever declared.
            $consumed = $allocations->mapWithKeys(fn (MaterialAllocation $allocation) => [$allocation->id => $allocation->consumption_recorded
                ? (float) $allocation->consumed_qty
                : (float) $allocation->allocated_qty]);
            $this->bookLocations($allocations, $consumed->all());

            foreach ($allocations as $allocation) {
                $actualConsumed = $consumed[$allocation->id];

                $this->settle($allocation, $actualConsumed, 'Batch #:batch completed — leftover returned to stock');
                // The leftover goes back to its lots as well, not only to stock.
                $this->lotPicking->returnUnusedForAllocation($allocation, $actualConsumed + (float) $allocation->scrap_qty);

                $allocation->update([
                    'status' => MaterialAllocation::STATUS_CONSUMED,
                    'consumed_qty' => $actualConsumed,
                    'consumed_at' => now(),
                    ...$this->priceSnapshot($allocation, $actualConsumed),
                ]);

                // Bridge the picked lots, less what was just returned, into the
                // ISA-95 genealogy table so forward/backward traceability
                // reflects what was actually consumed. consumeForBatch runs once
                // per batch (allocations flip to CONSUMED), so this never
                // double-writes.
                $this->writeGenealogy($allocation->load('lotPicks'));
            }
        });
    }

    /**
     * The order was called off: its unfinished batches keep what they have used
     * and the rest goes back to stock and to its lots.
     *
     * The batches stay as they are, because the order can be reopened. What each
     * allocation gave up is kept on it for {@see takeAgainForOrder()}. Batches
     * that had finished or were cancelled were settled then.
     *
     * Call it in the transaction that changes the order's status, with the order
     * locked: starting and finishing steps lock it as well.
     */
    public function releaseForOrder(WorkOrder $workOrder): void
    {
        DB::transaction(function () use ($workOrder) {
            $allocations = $this->inUnfinishedBatches($workOrder)
                ->where('status', MaterialAllocation::STATUS_ALLOCATED)
                ->get();
            $consumed = $allocations->mapWithKeys(fn (MaterialAllocation $allocation) => [$allocation->id => $this->consumedSoFar($allocation)])->all();
            $this->bookLocations($allocations, $consumed);

            foreach ($allocations as $allocation) {
                $released = $this->returnUnused($allocation, 'Batch #:batch — order called off, unused material returned to stock', $consumed[$allocation->id]);

                $allocation->update(['released_qty' => $released['qty'], 'released_lots' => $released['lots'] ?: null]);
            }
        });
    }

    /**
     * The order was reopened: its unfinished batches take back what calling it
     * off returned, and hold it again as if nothing had happened.
     *
     * @throws InsufficientStockException when that material has gone elsewhere and
     *                                    the plant blocks negative stock, or no lots are left to cover it.
     */
    public function takeAgainForOrder(WorkOrder $workOrder): void
    {
        $blockNegative = $this->blockNegativeStockEnabled();

        DB::transaction(function () use ($workOrder, $blockNegative) {
            $allocations = $this->inUnfinishedBatches($workOrder)->whereNotNull('released_qty')->get();

            foreach ($allocations as $allocation) {
                $released = (float) $allocation->released_qty;
                $this->removeGenealogy($allocation);

                // Locked before it is checked, so two orders cannot both take the last of it.
                $material = Material::whereKey($allocation->material_id)->lockForUpdate()->first();

                if ($material === null && $released > 0) {
                    throw new \DomainException(__('Material :material has been deleted. Restore it before reopening this order.', [
                        'material' => Material::withTrashed()->whereKey($allocation->material_id)->value('name') ?? '#'.$allocation->material_id,
                    ]));
                }

                if ($material) {
                    // To four decimals, as stock is stored. Nothing to take is never too much.
                    if ($blockNegative && $released > 0 && round($material->available_quantity - $released, 4) < 0) {
                        throw new InsufficientStockException($material, $released, $material->available_quantity);
                    }

                    if ($released > 0) {
                        $this->stockMovements->record(
                            $material,
                            StockMovement::TYPE_ALLOCATION,
                            -$released,
                            sourceType: StockMovement::SOURCE_BATCH,
                            sourceId: $allocation->batch_id,
                            reason: StockMovementReason::make('Batch #:batch — order reopened, material taken again', ['batch' => $allocation->batch_id]),
                        );
                    }

                    $material->increment('reserved_quantity', (float) $allocation->allocated_qty);
                    \App\Sync\CollectionBroadcaster::flush($material); // increment bypasses model events

                    $this->lotPicking->pickAgainForAllocation($allocation, $material, $allocation->released_lots ?? []);
                }

                $allocation->update([
                    'status' => MaterialAllocation::STATUS_ALLOCATED,
                    'returned_qty' => (float) $allocation->returned_qty - $released,
                    'released_qty' => null,
                    'released_lots' => null,
                    'consumed_at' => null,
                    // Nobody recorded it: it was worked out when the order was called
                    // off, and is worked out again when the batch ends.
                    ...($allocation->consumption_recorded ? [] : ['consumed_qty' => 0, ...$this->priceSnapshot($allocation, 0)]),
                ]);
            }
        });
    }

    /**
     * The batch was cancelled: it keeps what it has used, and the rest goes back
     * to stock and to its lots, as when its order is called off. For good, as a
     * cancelled batch does not start again.
     *
     * Call it in the transaction that cancels the batch, with its order locked:
     * starting and finishing steps lock it as well.
     */
    public function returnForBatch(Batch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $allocations = $this->lockedByMaterial()
                ->where('batch_id', $batch->id)
                ->where('status', MaterialAllocation::STATUS_ALLOCATED)
                ->get();
            $consumed = $allocations->mapWithKeys(fn (MaterialAllocation $allocation) => [$allocation->id => $this->consumedSoFar($allocation)])->all();
            $this->bookLocations($allocations, $consumed);

            foreach ($allocations as $allocation) {
                $this->returnUnused($allocation, 'Batch #:batch cancelled — return to stock', $consumed[$allocation->id]);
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
        if ($actualConsumed < 0 || $scrap < 0) {
            throw new \InvalidArgumentException('Consumed and scrap quantities must be non-negative.');
        }

        return DB::transaction(function () use ($allocation, $actualConsumed, $scrap) {
            // Its batch may be finishing, or its order being called off, right now:
            // once that has settled the allocation, nothing more can be recorded.
            $allocation = MaterialAllocation::query()->lockForUpdate()->findOrFail($allocation->getKey());

            if ($allocation->status !== MaterialAllocation::STATUS_ALLOCATED) {
                throw new \DomainException('Allocation must be in `allocated` status to record consumption.');
            }

            $allocation->update([
                'consumed_qty' => $actualConsumed,
                'consumption_recorded' => true,
                'scrap_qty' => $scrap,
                ...$this->priceSnapshot($allocation, $actualConsumed),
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

        // By material, as settling and reopening lock them, so that batches
        // starting and ending at the same time cannot deadlock.
        $items = collect($bom)->filter($filter)
            ->sortBy(fn (array $item) => $item['material_id'] ?? $this->resolveMaterialReadonly($item)?->id);

        return DB::transaction(function () use ($batch, $user, $items, $stepId, $genealogyStepId, $picksByMaterial, $blockNegative) {
            $allocations = collect();

            foreach ($items as $bomItem) {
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

        // Charges are kept to four decimals, as picks are, and each share of one is
        // rounded. They are out of date when they add up to more than was used: a
        // correction could not be booked, for example with the Warehouses module off.
        $rounding = 0.00005 * $allocation->lotPicks->count();
        $upToDate = (float) $allocation->lotPicks->sum('location_deducted_qty')
            <= (float) $allocation->consumed_qty + (float) $allocation->scrap_qty + $rounding;

        // A lot that moved between warehouses can have a pick in each.
        foreach ($allocation->lotPicks->groupBy('material_lot_id') as $lotId => $picks) {
            // What was charged to it, when that is more than was picked: used
            // beyond the pick, or after the pick was returned.
            $charged = (float) $picks->sum('location_deducted_qty');
            $picked = (float) $picks->sum('picked_qty');
            $used = $upToDate && $charged - $picked > 0.00005 * $picks->count() ? $charged : $picked;
            if ($used <= 0) {
                continue;
            }

            BatchStepLotConsumption::create([
                'batch_step_id' => $allocation->batch_step_id,
                'material_lot_id' => $lotId,
                'sublot_id' => null, // sublots are phase 2
                'quantity_consumed' => $used,
                // The allocation's own time once it is settled, so these rows can be told apart.
                'consumed_at' => $allocation->consumed_at ?? now(),
                'recorded_by_id' => null, // system-recorded at batch completion
            ]);
        }
    }

    /**
     * Take back the genealogy written when the order was called off: the batch
     * carries on, and writes it once it ends. Rows people recorded stay.
     */
    private function removeGenealogy(MaterialAllocation $allocation): void
    {
        if (! $allocation->batch_step_id || ! $allocation->consumed_at) {
            return;
        }

        BatchStepLotConsumption::where('batch_step_id', $allocation->batch_step_id)
            ->whereIn('material_lot_id', $allocation->lotPicks()->pluck('material_lot_id'))
            ->whereNull('recorded_by_id')
            ->where('consumed_at', $allocation->consumed_at)
            ->delete();
    }

    /**
     * Allocations to settle, locked. By material, so two batches or orders
     * called off at the same time lock their materials in the same order.
     *
     * @return \Illuminate\Database\Eloquent\Builder<MaterialAllocation>
     */
    private function lockedByMaterial(): \Illuminate\Database\Eloquent\Builder
    {
        return MaterialAllocation::query()
            ->orderBy('material_id')->orderBy('id')
            ->lockForUpdate()
            ->with(['material', 'lotPicks', 'batch', 'batchStep']);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<MaterialAllocation> */
    private function inUnfinishedBatches(WorkOrder $workOrder): \Illuminate\Database\Eloquent\Builder
    {
        return $this->lockedByMaterial()
            ->whereIn('batch_id', Batch::query()
                ->where('work_order_id', $workOrder->id)
                ->whereNotIn('status', [Batch::STATUS_DONE, Batch::STATUS_CANCELLED])
                ->select('id'));
    }

    /**
     * Settle an allocation whose batch stops before it is finished: what it has
     * used stays used and traceable, and the rest goes back to stock and its lots.
     *
     * @return array{qty: float, lots: list<array{material_lot_id: int, qty: float, strategy: string}>} what went back
     */
    private function returnUnused(MaterialAllocation $allocation, string $reason, float $consumed): array
    {
        $used = $consumed + (float) $allocation->scrap_qty;
        $returned = $this->settle($allocation, $consumed, $reason);
        $lots = $this->lotPicking->returnUnusedForAllocation($allocation, $used);

        $allocation->update([
            'status' => $used > 0 ? MaterialAllocation::STATUS_CONSUMED : MaterialAllocation::STATUS_RETURNED,
            'consumed_qty' => $consumed,
            'consumed_at' => $used > 0 ? now() : null,
            'returned_qty' => (float) $allocation->returned_qty + $returned,
            ...$this->priceSnapshot($allocation, $consumed),
        ]);

        $this->writeGenealogy($allocation->load('lotPicks'));

        return ['qty' => $returned, 'lots' => $lots];
    }

    /**
     * What an unfinished batch has consumed of an allocation: what was recorded.
     * If nothing was, the pieces its step has dealt with have used their share:
     * passed on, scrapped or held for rework (the pieces the batch made, when it
     * has no step). So have pieces reported on the order itself.
     *
     * Material taken at the start is for the whole batch, though it is linked to
     * the step started first. If that one was skipped after all, or another
     * variant was chosen, the first step that has been worked on counts instead.
     */
    private function consumedSoFar(MaterialAllocation $allocation): float
    {
        if ($allocation->consumption_recorded) {
            return (float) $allocation->consumed_qty;
        }

        $allocated = (float) $allocation->allocated_qty;
        $target = (float) $allocation->batch->target_qty;
        $pieces = $this->piecesOnSteps($allocation)['all'] + $this->piecesReportedOnOrder($allocation);

        // Material handed back meanwhile was not used, so the share is of what
        // the whole batch needed, up to what is still here.
        return $target > 0
            ? round(min($allocated, max($allocated, (float) $allocation->expected_qty) * $pieces / $target), 4)
            : 0.0;
    }

    /**
     * Pieces its step has dealt with: the good ones it passed on, and all of
     * them with those scrapped or held for rework.
     *
     * @return array{good: float, all: float}
     */
    private function piecesOnSteps(MaterialAllocation $allocation): array
    {
        $batch = $allocation->batch;
        $step = $allocation->batchStep;
        if ($step?->status === BatchStep::STATUS_SKIPPED && $this->takenAtStart($allocation)) {
            $step = $batch->steps()
                ->where(fn ($query) => $query->whereIn('status', [BatchStep::STATUS_IN_PROGRESS, BatchStep::STATUS_DONE])
                    ->orWhere(fn ($left) => $left->where('status', '!=', BatchStep::STATUS_SKIPPED)
                        ->where(fn ($pieces) => $pieces->where('passed_qty', '>', 0)->orWhere('scrap_qty', '>', 0))))
                ->reorder('step_number')->first();
        }
        if ($step === null) {
            return ['good' => (float) $batch->produced_qty, 'all' => (float) $batch->produced_qty];
        }

        $good = (float) $step->passed_qty;
        $all = $good + (float) $step->scrap_qty + (float) $step->rework_held_qty;

        // A machine used to finish a step without recording its pieces, so none
        // reached the steps after it either. Otherwise a finished step without
        // any had none to work on.
        if ($all <= 0 && $step->status === BatchStep::STATUS_DONE && ! ProductionFlow::isTransfer()
            && $batch->steps()->where('step_number', '<=', $step->step_number)
                ->where('status', BatchStep::STATUS_DONE)->whereNull('completed_by_id')
                ->where('passed_qty', '<=', 0)->where('scrap_qty', '<=', 0)->exists()) {
            $good = $all = (float) $batch->target_qty;
        }

        return ['good' => $good, 'all' => $all];
    }

    /**
     * This batch's share of the pieces reported on its order itself. In transfer
     * flow all of them are on the steps.
     *
     * Which batch made them is not known, so those that took this material share
     * them by what each has left to make. First comes off what is accounted for:
     * finished batches' pieces, good ones on the steps of the others (the order
     * counts no scrap), and good ones that cancelled batches were charged for. So
     * no piece is charged twice, in whichever order batches are cancelled.
     */
    private function piecesReportedOnOrder(MaterialAllocation $allocation): float
    {
        $order = $allocation->batch->workOrder;
        if ($order === null || ProductionFlow::isTransfer()) {
            return 0.0;
        }

        $reported = (float) $order->produced_qty - (float) $order->batches()->where('status', Batch::STATUS_DONE)->sum('produced_qty');
        if ($reported <= 0) {
            return 0.0;
        }

        $taken = MaterialAllocation::query()
            ->where('material_id', $allocation->material_id)
            ->whereIn('batch_id', $order->batches()->where('status', '!=', Batch::STATUS_DONE)->select('id'))
            ->with(['batch', 'batchStep'])->get();
        $room = [];

        foreach ($taken as $one) {
            $target = (float) $one->batch->target_qty;

            $pieces = $this->piecesOnSteps($one);

            if ($one->batch->status === Batch::STATUS_CANCELLED) {
                // Never more than it was to make: the rest was waste. Pieces that
                // were not good used material too, unless that is recorded as
                // scrap, which is not part of what was consumed.
                $needed = max((float) $one->allocated_qty, (float) $one->expected_qty);
                $made = fn (float $quantity) => $needed > 0 ? min($target, $target * $quantity / $needed) : 0.0;
                $notGood = max(0.0, $pieces['all'] - $pieces['good'] - $made((float) $one->scrap_qty));
                $reported -= max($pieces['good'], $made((float) $one->consumed_qty) - $notGood);

                continue;
            }

            $reported -= $pieces['good'];
            $room[$one->id] = max(0.0, $target - $pieces['all']);
        }

        $total = array_sum($room);

        return $reported > 0 && $total > 0 ? ($room[$allocation->id] ?? 0.0) * min(1, $reported / $total) : 0.0;
    }

    private function takenAtStart(MaterialAllocation $allocation): bool
    {
        return collect($allocation->batch->workOrder?->process_snapshot['bom'] ?? [])->contains(
            fn (array $item) => $this->isStartItem($item) && (! empty($item['material_id'])
                ? (int) $item['material_id'] === (int) $allocation->material_id
                : ($item['material_code'] ?? null) === $allocation->material?->code)
        );
    }

    /**
     * Bring the location balances of all these allocations in line before any
     * of their materials is touched. Recording consumption and posting documents
     * lock a balance before its material. Settling one allocation after another
     * would hold the material of the first while it waits for the balance of the
     * next one, which such a booking may hold while it waits for that material.
     *
     * @param  Collection<int, MaterialAllocation>  $allocations
     * @param  array<int, float>  $consumed  by allocation id
     */
    private function bookLocations(Collection $allocations, array $consumed): void
    {
        foreach ($allocations as $allocation) {
            $this->consumptionLocation->deduct($allocation, $consumed[$allocation->id] + (float) $allocation->scrap_qty);
        }
    }

    /**
     * Close an allocation's books: end its reservation, put back what was not
     * used and bring its location's balance in line. The caller saves the
     * outcome on the allocation.
     *
     * @return float what went back to stock (nothing, if the material was deleted)
     */
    private function settle(MaterialAllocation $allocation, float $consumed, string $leftoverReason): float
    {
        $scrap = (float) $allocation->scrap_qty;
        $leftover = max(0, (float) $allocation->allocated_qty - $consumed - $scrap);

        // Finalise the location balance against the quantity that actually
        // stands. Deducts only the part not already booked by the operator's
        // own entries, so a batch whose consumption was recorded step by step
        // is not deducted twice. Scrap counts: it physically left the store
        // too — only the leftover returned below stayed behind.
        //
        // Before the material is touched: recording consumption and posting
        // documents lock the balance first too.
        $this->consumptionLocation->deduct($allocation, $consumed + $scrap);

        $this->releaseReservation($allocation->material, (float) $allocation->allocated_qty);

        if ($leftover > 0 && $allocation->material) {
            $this->stockMovements->record(
                $allocation->material,
                StockMovement::TYPE_RETURN,
                $leftover,
                sourceType: StockMovement::SOURCE_BATCH,
                sourceId: $allocation->batch_id,
                reason: StockMovementReason::make($leftoverReason, ['batch' => $allocation->batch_id]),
            );
        }

        if ($scrap > 0 && $allocation->material) {
            $this->stockMovements->record(
                $allocation->material,
                StockMovement::TYPE_SCRAP,
                0, // scrap is a status change, not a stock delta — already left stock at allocation time
                sourceType: StockMovement::SOURCE_BATCH,
                sourceId: $allocation->batch_id,
                reason: StockMovementReason::make('Batch #:batch scrap qty recorded', ['batch' => $allocation->batch_id]),
            );
        }

        return $allocation->material ? $leftover : 0.0;
    }

    /**
     * The price at the time, so historical cost reports stay stable.
     *
     * @return array{unit_price_snapshot: mixed, price_currency_snapshot: mixed}
     */
    private function priceSnapshot(MaterialAllocation $allocation, float $consumed): array
    {
        return [
            'unit_price_snapshot' => $consumed > 0 ? $allocation->material?->unit_price : null,
            'price_currency_snapshot' => $consumed > 0 ? $allocation->material?->price_currency : null,
        ];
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
