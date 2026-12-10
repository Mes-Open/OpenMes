<?php

namespace App\Services\Warehouse;

use App\Models\Batch;
use App\Models\BatchStepLotConsumption;
use App\Models\BomItem;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StockDocument;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Material\LotPickingService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns production into warehouse paperwork (#212).
 *
 * When a work order is concluded, the raw-material warehouse owes a release for
 * what was consumed and the finished-goods warehouse owes a receipt for what was
 * produced. Both are created as DRAFTS: a warehouse keeper (or an ERP that pulls
 * them) decides when they are real. Material the shop floor allocated was
 * already taken off stock when it was consumed; its release lines are flagged
 * booked_at_source, and posting them only confirms the paperwork.
 *
 * Material lines come from what was actually consumed per lot when the shop floor
 * recorded it, and fall back to the order's BOM × produced quantity when it did
 * not — a bakery that books flour by recipe still gets a correct release. What
 * cancelled batches used is listed either way, as it is gone from stock too.
 *
 * A semi-finished part — a product type that makes a material something else is
 * made with — is received as that material into the raw-material warehouse, with
 * one released lot per batch when lot tracking is on. Booked as a product it would
 * never reach the material the next BOM level consumes, so MRP, allocation and lot
 * genealogy would all lose it between levels.
 *
 * A product for sale is received as a product even when it makes a material. With
 * lot tracking on, its batches still get lots, for tracing only: the stock is the
 * product's, so those lots stay empty.
 */
class WorkOrderStockDocumentService
{
    public function __construct(
        private StockDocumentService $documents,
        private LotPickingService $lots,
    ) {}

    /**
     * Create the draft documents a completed work order implies. Idempotent: an
     * order that already has a document of a given type is left alone, so
     * re-completing (or a replayed event) cannot duplicate paperwork.
     *
     * @return array<int, StockDocument>
     */
    public function generateForCompletion(WorkOrder $workOrder): array
    {
        $created = [];

        foreach ([StockDocument::TYPE_MATERIAL_ISSUE, StockDocument::TYPE_PRODUCT_RECEIPT] as $type) {
            if ($this->alreadyHas($workOrder, $type)) {
                continue;
            }
            // Booked pallet by pallet instead: an order that packs onto pallets has
            // its pallets carry the receipt; one that never palletises keeps this one.
            // That holds for a semi-finished part too: a second, material receipt
            // would book the same output twice.
            if ($type === StockDocument::TYPE_PRODUCT_RECEIPT && PalletStockDocumentService::mode() !== PalletStockDocumentService::OFF
                && \App\Models\BatchStep::where('kind', \App\Models\TemplateStep::KIND_PACKING)->whereHas('batch', fn ($q) => $q->where('work_order_id', $workOrder->id))->exists()) {
                continue;
            }

            $document = $type === StockDocument::TYPE_MATERIAL_ISSUE
                ? $this->generateMaterialIssue($workOrder)
                : $this->generateOutputReceipt($workOrder);

            if ($document) {
                $created[] = $document;
            }
        }

        return $created;
    }

    /**
     * The receipt of what the order made: as its material when the product is a
     * semi-finished part, and otherwise as the product.
     */
    private function generateOutputReceipt(WorkOrder $workOrder): ?StockDocument
    {
        $material = $this->producedMaterial($workOrder);

        // Maybe while the product still counted as a part, or made another material.
        if ($this->isReceivedAsMaterial($workOrder, $material)) {
            return null;
        }
        if (! $material) {
            return $this->generateProductReceipt($workOrder);
        }

        return $this->isPart($material, $workOrder)
            ? $this->generateSemiFinishedReceipt($workOrder, $material)
            : $this->generateTracedProductReceipt($workOrder, $material);
    }

    /**
     * Draft release of the materials this work order used. Returns null when the
     * order consumed nothing traceable (no lot consumption and no BOM) or no
     * raw-material warehouse exists.
     */
    public function generateMaterialIssue(WorkOrder $workOrder, ?float $quantity = null): ?StockDocument
    {
        if (! Warehouse::resolveDefault(Warehouse::KIND_RAW_MATERIAL)) {
            return null;
        }

        // What cancelled batches used comes on lines of its own, as the lots the
        // others recorded and the BOM both leave it out.
        $lines = [
            ...$this->markBookedAtSource(
                $this->consumedLines($workOrder, cancelled: false) ?: $this->withoutUnused(
                    $workOrder,
                    $this->bomLines($workOrder, $quantity ?? $this->producedQuantity($workOrder)),
                ),
                $this->bookedMaterials($workOrder, cancelled: false),
            ),
            ...$this->markBookedAtSource(
                $this->consumedLines($workOrder, cancelled: true),
                $this->bookedMaterials($workOrder, cancelled: true),
            ),
            ...$this->usedWithoutLots($this->bookedMaterials($workOrder, cancelled: true)),
        ];

        if ($lines === []) {
            return null;
        }

        return $this->documents->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'work_order_id' => $workOrder->id,
            'notes' => __('Material released for work order :order', ['order' => $workOrder->order_no]),
            'lines' => $lines,
        ]);
    }

    /**
     * Draft receipt of the product this work order made. Returns null when
     * nothing was produced or no finished-goods warehouse exists.
     */
    public function generateProductReceipt(WorkOrder $workOrder, ?float $quantity = null): ?StockDocument
    {
        if (! Warehouse::resolveDefault(Warehouse::KIND_FINISHED_GOODS)) {
            return null;
        }

        $produced = $quantity ?? $this->producedQuantity($workOrder);

        if ($produced <= 0 || $workOrder->product_type_id === null) {
            return null;
        }

        return $this->documents->createDraft([
            'type' => StockDocument::TYPE_PRODUCT_RECEIPT,
            'work_order_id' => $workOrder->id,
            'notes' => __('Product received from work order :order', ['order' => $workOrder->order_no]),
            'lines' => [[
                'product_type_id' => $workOrder->product_type_id,
                'quantity' => $produced,
                'unit_of_measure' => $workOrder->productType?->unit_of_measure,
            ]],
        ]);
    }

    /**
     * The product receipt of a product for sale that makes a material. With lot
     * tracking on, each batch that produced something gets a lot of that material
     * linked to it, so the product can be traced. Nothing can be picked from these
     * lots: posting the receipt puts the pieces in stock as the product.
     */
    private function generateTracedProductReceipt(WorkOrder $workOrder, Material $material): ?StockDocument
    {
        return DB::transaction(function () use ($workOrder, $material) {
            if ($this->lots->isLotTrackingEnabled()) {
                $workOrder->batches()
                    ->where('status', '!=', Batch::STATUS_CANCELLED)
                    ->where('produced_qty', '>', 0)
                    ->orderBy('batch_number')
                    ->get()
                    ->each(fn (Batch $batch) => $this->lotForBatch($workOrder, $batch, $material));
            }

            return $this->generateProductReceipt($workOrder);
        });
    }

    /**
     * Draft receipt of a semi-finished part as the material it is. With lot
     * tracking on, each batch that produced something gets a released lot linked
     * to it (source_batch_id), empty until the receipt is posted. Returns null when
     * nothing was produced or no raw-material warehouse exists.
     */
    public function generateSemiFinishedReceipt(WorkOrder $workOrder, Material $material): ?StockDocument
    {
        if (! Warehouse::resolveDefault(Warehouse::KIND_RAW_MATERIAL)) {
            return null;
        }

        $batches = $workOrder->batches()->where('status', '!=', Batch::STATUS_CANCELLED)
            ->where('produced_qty', '>', 0)->orderBy('batch_number')->get();
        $trackLots = $this->lots->isLotTrackingEnabled() && $batches->isNotEmpty();

        if (! $trackLots) {
            $produced = $this->producedQuantity($workOrder);

            return $produced > 0 ? $this->createSemiFinishedReceipt($workOrder, [[
                'material_id' => $material->id,
                'quantity' => $produced,
                'unit_of_measure' => $material->unit_of_measure,
            ]]) : null;
        }

        return DB::transaction(function () use ($workOrder, $material, $batches) {
            $lines = $batches->map(function (Batch $batch) use ($workOrder, $material) {
                $lot = $this->lotForBatch($workOrder, $batch, $material);

                return [
                    'material_id' => $material->id,
                    'material_lot_id' => $lot->id,
                    'lot_number' => $lot->lot_number,
                    'quantity' => (float) $batch->produced_qty,
                    'unit_of_measure' => $material->unit_of_measure,
                ];
            })->all();

            return $this->createSemiFinishedReceipt($workOrder, $lines);
        });
    }

    /**
     * The material this order's product is made into: the one manufactured
     * material whose producing template belongs to the order's product type. Any
     * technology of that product makes the same material. None, or more than one
     * (no way to tell which), keeps the plain product receipt.
     */
    private function producedMaterial(WorkOrder $workOrder): ?Material
    {
        if ($workOrder->product_type_id === null) {
            return null;
        }

        $materials = Material::query()
            ->where('is_manufactured', true)
            ->whereHas('producingTemplate', fn ($q) => $q->where('product_type_id', $workOrder->product_type_id))
            ->limit(2)
            ->get();

        if ($materials->count() > 1) {
            Log::warning('Several materials are produced by one product type; receiving it as a product', [
                'work_order_id' => $workOrder->id,
                'product_type_id' => $workOrder->product_type_id,
            ]);

            return null;
        }

        return $materials->first();
    }

    /**
     * Whether the material an order's product makes is a semi-finished part: it
     * is of that type, or something is made with it. A product for sale can have
     * such a material too, to trace its lots.
     */
    private function isPart(Material $material, WorkOrder $workOrder): bool
    {
        return (bool) $material->materialType?->isSemiFinished()
            || $this->isInBom($material, $workOrder)
            || $this->isSubAssembly($material, $workOrder)
            || $this->isInOpenOrder($material, $workOrder);
    }

    /**
     * Active or not, a BOM can list the material, or the product itself when the
     * BOM is another product's.
     */
    private function isInBom(Material $material, WorkOrder $workOrder): bool
    {
        return BomItem::query()
            ->where(fn (Builder $line) => $line
                ->where('material_id', $material->id)
                ->whereHas('processTemplate'))
            ->orWhere(fn (Builder $line) => $line
                ->where('product_type_id', $workOrder->product_type_id)
                ->whereHas('processTemplate', fn (Builder $template) => $template->where('product_type_id', '!=', $workOrder->product_type_id)))
            ->exists();
    }

    /**
     * No BOM has to list a sub-assembly: operators can register it for the order
     * on the label station, and scan it into a unit. A part taken out again,
     * such as one scanned by mistake, doesn't count.
     */
    private function isSubAssembly(Material $material, WorkOrder $workOrder): bool
    {
        return SerialUnit::where('work_order_id', $workOrder->id)
            ->where('material_id', $material->id)
            ->whereHas('history', fn (Builder $step) => $step->where('parameters->event', 'subassembly_registered'))
            ->exists()
            || $this->isInstalled($material, (int) $workOrder->product_type_id);
    }

    /**
     * What was scanned says what it is: its lot or unit. The material picked on
     * the screen can be left over from the scan before, so it counts only when
     * they have none. With none picked either, a unit goes by the product of its
     * order when it is inside a unit of another product.
     */
    private function isInstalled(Material $material, int $productTypeId): bool
    {
        $order = fn (string $operator) => fn (Builder $order) => $order->withTrashed()->where('product_type_id', $operator, $productTypeId);

        return SerialUnitComponent::installed()
            ->where(fn (Builder $component) => $component
                ->whereHas('materialLot', fn (Builder $lot) => $lot->withTrashed()->where('material_id', $material->id))
                ->orWhereHas('componentUnit', fn (Builder $unit) => $unit->where('material_id', $material->id))
                ->orWhere(fn (Builder $picked) => $picked->where('material_id', $material->id)
                    ->whereNull('material_lot_id')
                    ->whereDoesntHave('componentUnit', fn (Builder $unit) => $unit->whereNotNull('material_id')))
                ->orWhere(fn (Builder $none) => $none->whereNull('material_id')
                    ->whereHas('componentUnit', fn (Builder $unit) => $unit->whereNull('material_id')->whereHas('workOrder', $order('=')))
                    ->whereHas('unit.workOrder', $order('!='))))
            ->exists();
    }

    /**
     * An open order keeps the BOM it was created with, so it can still need a
     * part that no BOM lists any more. Only a line that names neither a material
     * nor a product goes by the material's code, which another tenant can use
     * too. Each different BOM is read once: many orders share one.
     */
    private function isInOpenOrder(Material $material, WorkOrder $workOrder): bool
    {
        return WorkOrder::query()
            ->whereNotIn('status', WorkOrder::TERMINAL_STATUSES)
            ->select(['tenant_id', 'product_type_id', 'process_snapshot->bom as bom'])
            ->distinct()
            ->toBase()
            ->get()
            ->contains(fn (object $order) => collect(json_decode((string) $order->bom, true))
                ->filter(fn ($line) => is_array($line))
                ->contains(fn (array $line) => match (true) {
                    ! empty($line['material_id']) => (int) $line['material_id'] === $material->id,
                    ! empty($line['product_type_id']) => (int) $line['product_type_id'] === (int) $workOrder->product_type_id
                        && (int) $order->product_type_id !== (int) $workOrder->product_type_id,
                    default => ($line['material_code'] ?? null) === $material->code
                        && (int) $order->tenant_id === (int) $workOrder->tenant_id,
                }));
    }

    /** @param  array<int, array<string, mixed>>  $lines */
    private function createSemiFinishedReceipt(WorkOrder $workOrder, array $lines): StockDocument
    {
        return $this->documents->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
            'work_order_id' => $workOrder->id,
            'notes' => __('Semi-finished part received from work order :order', ['order' => $workOrder->order_no]),
            'lines' => $lines,
        ]);
    }

    /**
     * The output lot of one batch: released, so the next level can pick a part once
     * its receipt is posted, and empty until then; that of a product for sale stays
     * empty. Named after the batch's lot number (or order-batch), suffixed until the
     * number is free.
     */
    private function lotForBatch(WorkOrder $workOrder, Batch $batch, Material $material): MaterialLot
    {
        $existing = MaterialLot::where('source_batch_id', $batch->id)
            ->where('material_id', $material->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $base = $batch->lot_number ?: $workOrder->order_no.'-'.$batch->batch_number;
        $taken = fn (string $candidate) => MaterialLot::withTrashed()
            ->where('lot_number', $candidate)
            ->where('tenant_id', $workOrder->tenant_id)
            ->exists();

        // The base, then base-<batch id>, then base-<batch id>-2, -3 … until one is free.
        $number = $base;
        for ($n = 1; $taken($number); $n++) {
            $number = $base.'-'.$batch->id.($n > 1 ? '-'.$n : '');
        }

        return MaterialLot::create([
            'tenant_id' => $workOrder->tenant_id,
            'material_id' => $material->id,
            'lot_number' => $number,
            'unit_of_measure' => $material->unit_of_measure ?? 'pcs',
            'quantity_received' => (float) $batch->produced_qty,
            'quantity_available' => 0,
            'received_at' => $batch->completed_at ?? now(),
            'manufacturing_date' => ($batch->completed_at ?? now())->toDateString(),
            'expiry_date' => $batch->expiry_date,
            'source_batch_id' => $batch->id,
            'status' => MaterialLot::STATUS_RELEASED,
        ]);
    }

    private function alreadyHas(WorkOrder $workOrder, string $type): bool
    {
        return StockDocument::where('work_order_id', $workOrder->id)
            ->where('type', $type)
            ->exists();
    }

    /**
     * Whether the order has its material receipt: one generated here, which has
     * no author, or one someone made of the material and didn't cancel. Someone's
     * receipt of anything else, such as a return from the floor, is not the
     * order's output.
     */
    private function isReceivedAsMaterial(WorkOrder $workOrder, ?Material $material): bool
    {
        return StockDocument::where('work_order_id', $workOrder->id)
            ->where('type', StockDocument::TYPE_MATERIAL_RECEIPT)
            ->where(fn (Builder $receipt) => $receipt
                ->whereNull('created_by_id')
                ->when($material, fn (Builder $query) => $query->orWhere(fn (Builder $byHand) => $byHand
                    ->where('status', '!=', StockDocument::STATUS_CANCELLED)
                    ->whereHas('lines', fn (Builder $line) => $line->where('material_id', $material->id)))))
            ->exists();
    }

    /**
     * Produced quantity, falling back to the plan for orders that never counted.
     * An order whose every batch was cancelled did count: it made nothing, and
     * what those batches used is listed on its own.
     */
    private function producedQuantity(WorkOrder $workOrder): float
    {
        $produced = (float) $workOrder->produced_qty;

        if ($produced > 0) {
            return $produced;
        }

        $batches = $workOrder->batches();
        $onlyCancelled = (clone $batches)->exists()
            && ! (clone $batches)->where('status', '!=', Batch::STATUS_CANCELLED)->exists();

        return $onlyCancelled ? 0.0 : (float) $workOrder->planned_qty;
    }

    /**
     * Actual consumption recorded against the order's batch steps, one line per
     * (material, lot) so the release keeps lot traceability: those of cancelled
     * batches, or of all the others.
     *
     * @return array<int, array<string, mixed>>
     */
    private function consumedLines(WorkOrder $workOrder, bool $cancelled): array
    {
        $rows = BatchStepLotConsumption::query()
            ->whereHas('batchStep.batch', fn ($q) => $q->where('work_order_id', $workOrder->id)
                ->where('status', $cancelled ? '=' : '!=', Batch::STATUS_CANCELLED))
            ->where('quantity_consumed', '>', 0)
            ->with('materialLot.material')
            ->get();

        $lines = [];

        foreach ($rows as $row) {
            $lot = $row->materialLot;

            if (! $lot || ! $lot->material) {
                continue;
            }

            $key = $lot->material_id.':'.$lot->id;

            $lines[$key] ??= [
                'material_id' => $lot->material_id,
                'material_lot_id' => $lot->id,
                'lot_number' => $lot->lot_number,
                'unit_of_measure' => $lot->unit_of_measure ?? $lot->material->unit_of_measure,
                'quantity' => 0.0,
            ];

            $lines[$key]['quantity'] += (float) $row->quantity_consumed;
        }

        return array_values($lines);
    }

    /**
     * Flag the lines whose material the shop floor already took off stock. A
     * material allocated to this order's batches moved the lot, the plant-wide
     * quantity and (with locations) the warehouse balance when it was picked and
     * consumed, so posting the release must not move it again. Material nobody
     * allocated still leaves stock only when the release is posted.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  Builder<MaterialAllocation>  $booked
     * @return array<int, array<string, mixed>>
     */
    private function markBookedAtSource(array $lines, Builder $booked): array
    {
        $allocated = $booked
            ->distinct()
            ->pluck('material_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_map(fn (array $line) => [
            ...$line,
            'booked_at_source' => in_array((int) ($line['material_id'] ?? 0), $allocated, true),
        ], $lines);
    }

    /**
     * Allocations of the order whose material the shop floor took off stock:
     * those of cancelled batches, or all the others.
     *
     * @return Builder<MaterialAllocation>
     */
    private function bookedMaterials(WorkOrder $workOrder, bool $cancelled): Builder
    {
        return MaterialAllocation::query()
            ->where(fn ($q) => $q->where('work_order_id', $workOrder->id)
                ->orWhereHas('batch', fn ($b) => $b->where('work_order_id', $workOrder->id)))
            ->whereIn('status', [MaterialAllocation::STATUS_ALLOCATED, MaterialAllocation::STATUS_CONSUMED])
            ->whereHas('batch', fn (Builder $batch) => $batch->where('status', $cancelled ? '=' : '!=', Batch::STATUS_CANCELLED));
    }

    /**
     * What these allocations used and scrapped beyond the lots recorded for
     * their batches, by the system or by people; one line per material.
     *
     * @param  Builder<MaterialAllocation>  $allocations
     * @return array<int, array<string, mixed>>
     */
    private function usedWithoutLots(Builder $allocations): array
    {
        $allocations = $allocations->with('material')->get()
            ->filter(fn (MaterialAllocation $allocation) => $allocation->material !== null);

        $recorded = BatchStepLotConsumption::query()
            ->whereHas('batchStep', fn ($step) => $step->whereIn('batch_id', $allocations->pluck('batch_id')))
            ->with(['batchStep:id,batch_id', 'materialLot:id,material_id'])
            ->get()
            ->groupBy(fn (BatchStepLotConsumption $row) => $row->batchStep->batch_id.':'.$row->materialLot?->material_id)
            ->map(fn ($rows) => (float) $rows->sum('quantity_consumed'));

        return $allocations->groupBy('material_id')
            ->map(fn ($rows) => [
                'material_id' => $rows->first()->material_id,
                'unit_of_measure' => $rows->first()->material->unit_of_measure,
                'quantity' => round($rows->sum(fn (MaterialAllocation $allocation) => max(
                    0,
                    (float) $allocation->consumed_qty + (float) $allocation->scrap_qty
                        - ($recorded[$allocation->batch_id.':'.$allocation->material_id] ?? 0),
                )), 4),
                'booked_at_source' => true,
            ])
            ->filter(fn (array $line) => $line['quantity'] > 0)
            ->values()->all();
    }

    /**
     * Leave out materials that were allocated and then recorded as not used at
     * all: the BOM stands in for what nobody recorded, not for that.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function withoutUnused(WorkOrder $workOrder, array $lines): array
    {
        $unused = $this->bookedMaterials($workOrder, cancelled: false)->get()
            ->groupBy('material_id')
            ->filter(fn ($rows) => $rows->every(fn (MaterialAllocation $allocation) => $allocation->consumption_recorded
                && (float) $allocation->consumed_qty <= 0 && (float) $allocation->scrap_qty <= 0));

        return array_values(array_filter($lines, fn (array $line) => ! $unused->has($line['material_id'])));
    }

    /**
     * Planned consumption from the order's BOM(s): quantity per unit (plus its
     * scrap allowance) times the quantity produced.
     *
     * @return array<int, array<string, mixed>>
     */
    private function bomLines(WorkOrder $workOrder, float $quantity): array
    {
        if ($quantity <= 0) {
            return [];
        }

        try {
            $templates = $workOrder->bomTemplates()->with('bomItems.material')->get();

            if ($templates->isEmpty()) {
                $active = $workOrder->productType?->processTemplates()
                    ->where('is_active', true)
                    ->orderByDesc('version')
                    ->with('bomItems.material')
                    ->first();

                $templates = collect(array_filter([$active]));
            }
        } catch (\Throwable $e) {
            Log::warning('Could not resolve BOM for stock document', [
                'work_order_id' => $workOrder->id,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $lines = [];

        foreach ($templates as $template) {
            foreach ($template->bomItems as $item) {
                if (! $item->material) {
                    continue;
                }

                // Several linked BOMs may list the same component — merge.
                $lines[$item->material_id] ??= [
                    'material_id' => $item->material_id,
                    'unit_of_measure' => $item->material->unit_of_measure,
                    'quantity' => 0.0,
                ];

                $lines[$item->material_id]['quantity'] += $item->calculateRequiredQuantity($quantity);
            }
        }

        return array_values($lines);
    }
}
