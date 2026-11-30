<?php

namespace App\Services\Erp;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\Erp\Concerns\NormalizesUnits;
use App\Services\Erp\Concerns\ReportsImportRows;
use App\Services\Material\OpenOrderUsage;
use App\Services\Warehouse\MaterialStockReconciler;
use App\Services\Warehouse\WarehouseStockService;
use App\Support\Units\UnitNormalizer;
use Illuminate\Support\Facades\DB;

/**
 * ERP → OpenMES material lot + available-quantity import (#212).
 *
 * An ERP that tracks lots (Pantheon's free-serial-number view is the motivating
 * case) is authoritative about what physically exists, so an imported quantity
 * REPLACES the lot's available quantity rather than adding to it — re-running the
 * sync converges instead of inflating stock.
 *
 * When rows name a warehouse, the per-warehouse lot balance is written too, the
 * material's warehouse total is recomputed from its lots, and the global
 * materials.stock_quantity is re-derived from those totals (MaterialStockReconciler)
 * — otherwise the two views of the same stock drift apart and a later issue drives
 * the global figure negative while the warehouse still shows stock. That makes the
 * ERP lot list authoritative for the (warehouse, material) pairs it touches; bulk
 * stock for materials that are not lot-tracked belongs to the stock import
 * endpoint instead (StockImportService).
 *
 * The ERP's figure still includes what open orders have picked from the lot, so
 * that is left out: offered again, the same material could be picked twice
 * ({@see OpenOrderUsage}).
 *
 * A lot's unit must be its material's unit (after unit aliases) — a mismatch
 * fails the row rather than storing a quantity in the wrong unit.
 */
class MaterialLotImportService
{
    use NormalizesUnits;
    use ReportsImportRows;

    public function __construct(
        private MaterialStockReconciler $reconciler,
        private WarehouseStockService $warehouseStock,
        private OpenOrderUsage $usage,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{imported: int, updated: int, skipped: int, errors: array<int, array<string, mixed>>, warnings: array<int, array<string, mixed>>}
     */
    public function import(array $rows, string $strategy = 'update_or_create', ?string $defaultWarehouseCode = null): array
    {
        /** @var array<string, array{0: int, 1: int}> touched (warehouse, material) pairs to reconcile */
        $touched = [];
        $units = UnitNormalizer::forCurrentTenant();

        $report = $this->processRows($rows, function (array $row) use ($strategy, $defaultWarehouseCode, &$touched, $units) {
            $lotNumber = trim((string) ($row['lot_number'] ?? ''));

            if ($lotNumber === '') {
                return $this->error('lot_number', __('Lot number is required'));
            }

            $material = Material::where('code', trim((string) ($row['material_code'] ?? '')))->first();

            if (! $material) {
                return $this->error('material_code', __("Material ':code' not found", [
                    'code' => (string) ($row['material_code'] ?? ''),
                ]));
            }

            $warehouseCode = $row['warehouse_code'] ?? $defaultWarehouseCode;
            $warehouse = null;

            if ($warehouseCode !== null && trim((string) $warehouseCode) !== '') {
                $warehouse = $this->resolveWarehouse((string) $warehouseCode);

                if (! $warehouse) {
                    return $this->error('warehouse_code', __("Warehouse ':code' not found", ['code' => $warehouseCode]));
                }
            }

            $quantity = round((float) ($row['quantity_available'] ?? 0), 4);

            if ($quantity < 0) {
                return $this->error('quantity_available', __('Available quantity cannot be negative'));
            }

            $status = $row['status'] ?? null;

            if ($status !== null && ! in_array($status, MaterialLot::STATUSES, true)) {
                return $this->error('status', __('Unknown lot status :status', ['status' => $status]));
            }

            $unit = $this->quantityUnit($units, $row['unit_of_measure'] ?? null, $material->unit_of_measure, $material->code);

            if ($unit['error']) {
                return $unit['error'];
            }

            $existing = MaterialLot::where('lot_number', $lotNumber)->first();

            // material_lots is unique on (lot_number, tenant), so the same number
            // cannot be reused across materials. Say that plainly rather than
            // letting the insert fail with a database constraint message.
            if ($existing && $existing->material_id !== $material->id) {
                return $this->error('lot_number', __("Lot ':lot' already belongs to material ':code'", [
                    'lot' => $lotNumber,
                    'code' => $existing->material?->code ?? (string) $existing->material_id,
                ]));
            }

            if ($existing && $strategy === 'skip_existing') {
                return $this->skipped();
            }

            if ($existing && $strategy === 'error_on_duplicate') {
                return $this->error('lot_number', __("Lot ':lot' already exists", ['lot' => $lotNumber]));
            }

            $attributes = [
                'quantity_available' => $quantity,
                'unit_of_measure' => $unit['unit'] ?? (string) $material->unit_of_measure,
                'supplier_lot_no' => $row['supplier_lot_no'] ?? null,
                'supplier_reference' => $row['supplier_reference'] ?? null,
                'manufacturing_date' => $row['manufacturing_date'] ?? null,
                'expiry_date' => $row['expiry_date'] ?? null,
                'warehouse_id' => $warehouse?->id,
            ];

            if ($status !== null) {
                $attributes['status'] = $status;
            }

            if ($warehouse) {
                $touched[$warehouse->id.':'.$material->id] = [$warehouse->id, $material->id];
            }

            // The lot row and its warehouse balance are one fact — writing them in
            // separate statements is how the balance drift this class exists to
            // prevent would creep back in.
            if ($existing) {
                DB::transaction(function () use ($existing, $attributes, $quantity, $warehouse) {
                    // The balance first, then the lot, as giving material back
                    // and posting a document lock them.
                    $this->syncLotBalance($existing, $warehouse, $quantity, $attributes['unit_of_measure']);

                    // Picking locks the lot as well: a pick made meanwhile is
                    // either left out here or taken off after this. Read again
                    // under the lock, or an unchanged-looking figure is not saved.
                    $lot = MaterialLot::whereKey($existing->getKey())->lockForUpdate()->firstOrFail();
                    $taken = $this->usage->takenFromLot($lot->id);
                    $attributes['quantity_available'] = max(0, round($quantity - $taken, 4));
                    // Never shrink quantity_received below what is available — the ERP
                    // may only report the free remainder of a larger receipt.
                    $attributes['quantity_received'] = max((float) $lot->quantity_received, $quantity);
                    // A lot that had run out can be picked again if open orders'
                    // picks explain why it did, or more of it has been received.
                    // Otherwise the ERP may only not know yet that it is gone.
                    if (! isset($attributes['status']) && $lot->status === MaterialLot::STATUS_CONSUMED
                        && $attributes['quantity_available'] > 0
                        && ($taken > 0 || $quantity > (float) $lot->quantity_received)) {
                        $attributes['status'] = MaterialLot::STATUS_RELEASED;
                    }
                    $lot->update($attributes);
                });

                return $this->updated();
            }

            DB::transaction(function () use ($row, $material, $lotNumber, $status, $attributes, $quantity, $warehouse) {
                $lot = MaterialLot::create([
                    'lot_number' => $lotNumber,
                    'material_id' => $material->id,
                    'quantity_received' => (float) ($row['quantity_received'] ?? $quantity),
                    'received_at' => $row['received_at'] ?? now(),
                    // An ERP-reported free quantity is stock the ERP already cleared
                    // for use, so it lands released rather than awaiting inspection.
                    'status' => $status ?? MaterialLot::STATUS_RELEASED,
                    ...$attributes,
                ]);

                $this->syncLotBalance($lot, $warehouse, $quantity, $attributes['unit_of_measure']);
            });

            return $this->created();
        });

        $this->reconcileWarehouseTotals($touched);

        // Warehouse totals moved, so the global per-material quantity must follow.
        $this->reconciler->reconcileMany(array_unique(array_map(fn (array $pair) => $pair[1], $touched)));

        return $report;
    }

    /** The lot's per-warehouse balance: the ERP's figure less what open orders have booked. */
    private function syncLotBalance(MaterialLot $lot, ?Warehouse $warehouse, float $quantity, string $unit): void
    {
        if (! $warehouse) {
            return;
        }

        // Locked before the bookings are read, as booking locks it too.
        $this->warehouseStock->lockOrCreate([
            'warehouse_id' => $warehouse->id,
            'material_id' => $lot->material_id,
            'material_lot_id' => $lot->id,
        ], $unit)->update([
            'quantity' => round($quantity - $this->usage->bookedFromLotAt($lot->id, $warehouse->id), 3),
            'unit_of_measure' => $unit,
            'erp_synced_at' => now(),
        ]);
    }

    /**
     * Re-derive each touched material's warehouse total from its lot rows, so the
     * bulk row keeps meaning "everything of this material in this warehouse".
     * Open orders that use material without picking lots book it off this total
     * only, so that comes off here.
     *
     * The totals are locked before the rest is read, as booking locks them first
     * too: one made meanwhile is either read here or applied after this. In one
     * order, so two imports cannot wait for each other.
     *
     * One grouped SUM for the whole batch instead of a query and a transaction per
     * pair: a 5000-row lot sync can touch hundreds of pairs, and paying a round
     * trip plus a transaction for each is what turns an import into a timeout.
     *
     * @param  array<string, array{0: int, 1: int}>  $pairs
     */
    private function reconcileWarehouseTotals(array $pairs): void
    {
        if ($pairs === []) {
            return;
        }

        $warehouseIds = array_unique(array_map(fn (array $pair) => $pair[0], $pairs));
        $materialIds = array_unique(array_map(fn (array $pair) => $pair[1], $pairs));

        uasort($pairs, fn (array $a, array $b) => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

        DB::transaction(function () use ($pairs, $warehouseIds, $materialIds) {
            $rows = array_map(fn (array $pair) => $this->warehouseStock->lockOrCreate([
                'warehouse_id' => $pair[0],
                'material_id' => $pair[1],
            ]), $pairs);

            $totals = WarehouseStock::query()
                ->selectRaw('warehouse_id, material_id, sum(quantity) as total')
                ->whereIn('warehouse_id', $warehouseIds)
                ->whereIn('material_id', $materialIds)
                ->whereNotNull('material_lot_id')
                ->groupBy('warehouse_id', 'material_id')
                ->get()
                ->keyBy(fn ($row) => $row->warehouse_id.':'.$row->material_id);
            $booked = $this->usage->bookedWithoutLots($warehouseIds, $materialIds);

            foreach ($rows as $key => $row) {
                $row->update([
                    'quantity' => round((float) ($totals[$key]->total ?? 0) - ($booked[$key] ?? 0), 3),
                    'erp_synced_at' => now(),
                ]);
            }
        });
    }

    private function resolveWarehouse(string $code): ?Warehouse
    {
        return Warehouse::where('code', $code)->orWhere('erp_code', $code)->first();
    }
}
