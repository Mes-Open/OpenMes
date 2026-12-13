<?php

namespace Tests\Feature\Material;

use App\Exceptions\InsufficientStockException;
use App\Models\Batch;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Models\MaterialType;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Services\Erp\MaterialImportService;
use App\Services\Erp\MaterialLotImportService;
use App\Services\Erp\StockImportService;
use App\Services\Material\MaterialAllocationService;
use App\Services\Material\MaterialSyncService;
use App\Services\Warehouse\MaterialStockReconciler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Material a running batch has taken counts once: it is off the available
 * stock, and it stays off when a balance from outside is read in.
 */
class AvailableStockTest extends TestCase
{
    use RefreshDatabase;

    private MaterialAllocationService $allocations;

    private User $user;

    private Material $part;

    protected function setUp(): void
    {
        parent::setUp();
        $this->allocations = app(MaterialAllocationService::class);
        $this->user = User::factory()->create();
        $this->part = Material::factory()->create([
            'code' => 'PART', 'external_code' => 'EXT-PART', 'external_system' => 'erp',
            'material_type_id' => MaterialType::factory()->create()->id,
            'stock_quantity' => 6, 'reserved_quantity' => 0,
        ]);
    }

    /** An order for one piece that takes three parts. */
    private function order(): WorkOrder
    {
        return WorkOrder::factory()->create(['planned_qty' => 1, 'process_snapshot' => ['bom' => [[
            'material_id' => $this->part->id, 'quantity_per_unit' => 3, 'scrap_percentage' => 0, 'consumed_at' => 'start',
        ]]]]);
    }

    private function take(?WorkOrder $order = null): Batch
    {
        $batch = Batch::factory()->create(['work_order_id' => ($order ?? $this->order())->id, 'target_qty' => 1, 'status' => Batch::STATUS_IN_PROGRESS]);
        $this->allocations->allocateForBatch($batch, $this->user);

        return $batch;
    }

    private function assertStock(float $available, float $onHand): void
    {
        $part = $this->part->fresh();
        $this->assertEqualsWithDelta($available, $part->available_quantity, 0.0001);
        $this->assertEqualsWithDelta($onHand, $part->on_hand_quantity, 0.0001);
    }

    private function warehouse(float $quantity): WarehouseStock
    {
        $warehouse = Warehouse::create(['code' => 'RAW', 'name' => 'Raw', 'kind' => Warehouse::KIND_RAW_MATERIAL, 'is_default' => true, 'is_active' => true]);

        return WarehouseStock::create(['warehouse_id' => $warehouse->id, 'material_id' => $this->part->id, 'quantity' => $quantity]);
    }

    public function test_the_rest_of_the_stock_covers_another_order(): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'block_negative_stock'], ['value' => 'true']);
        $second = $this->order();

        $this->take();

        $this->assertStock(available: 3, onHand: 6);
        $this->assertSame([], $this->allocations->shortagesForWorkOrders(collect([$second])));

        $this->take($second);
        $this->assertStock(available: 0, onHand: 6);

        // Nothing is left for a third.
        $this->expectException(InsufficientStockException::class);
        $this->take();
    }

    public function test_finishing_a_batch_does_not_change_what_is_available(): void
    {
        $batch = $this->take();
        $this->allocations->consumeForBatch($batch);

        $this->assertStock(available: 3, onHand: 3);
    }

    public function test_cancelling_a_batch_makes_its_material_available_again(): void
    {
        $batch = $this->take();
        $this->allocations->returnForBatch($batch);

        $this->assertStock(available: 6, onHand: 6);
    }

    public function test_a_stock_sync_during_a_batch_does_not_bring_its_material_back(): void
    {
        $balance = $this->warehouse(6);
        $batch = $this->take();

        // The store still shows 6: it goes down when consumption is booked.
        app(MaterialStockReconciler::class)->reconcile($this->part->id);
        $this->assertStock(available: 3, onHand: 6);

        $this->allocations->consumeForBatch($batch);
        $this->assertEqualsWithDelta(3, (float) $balance->fresh()->quantity, 0.001);
        $this->assertStock(available: 3, onHand: 3);

        app(MaterialStockReconciler::class)->reconcile($this->part->id);
        $this->assertStock(available: 3, onHand: 3);
    }

    public function test_a_recipe_with_four_decimals_uses_the_stock_up_exactly(): void
    {
        // 0.3126 a piece, as a recipe with a scrap allowance gives. Kept to three
        // decimals, each batch was off by up to half a thousandth, and the last one
        // was refused as more than the store held.
        DB::table('system_settings')->updateOrInsert(['key' => 'block_negative_stock'], ['value' => 'true']);
        $this->part->update(['stock_quantity' => 0.9378]);
        $balance = $this->warehouse(0.9378);

        for ($i = 1; $i <= 3; $i++) {
            $order = WorkOrder::factory()->create(['planned_qty' => 1, 'process_snapshot' => ['bom' => [[
                'material_id' => $this->part->id, 'quantity_per_unit' => 0.3126, 'scrap_percentage' => 0, 'consumed_at' => 'start',
            ]]]]);
            $this->allocations->consumeForBatch($this->take($order));
            app(MaterialStockReconciler::class)->reconcile($this->part->id);
        }

        $this->assertSame('0.0000', $this->part->fresh()->stock_quantity);
        $this->assertStock(available: 0, onHand: 0);
        $this->assertEqualsWithDelta(0, (float) $balance->fresh()->quantity, 0.00001);
    }

    public function test_stock_keeps_four_decimals(): void
    {
        $this->part->update(['stock_quantity' => 1.2345, 'reserved_quantity' => 0.0005]);
        $balance = $this->warehouse(1.2345);

        $this->assertSame('1.2345', $this->part->fresh()->stock_quantity);
        $this->assertSame('0.0005', $this->part->fresh()->reserved_quantity);
        $this->assertSame('1.2345', $balance->fresh()->quantity);

        // A difference in the fourth decimal between the plant-wide figure and the
        // store's is a real one, and is put right.
        $balance->update(['quantity' => 1.2341]);
        app(MaterialStockReconciler::class)->reconcile($this->part->id);
        $this->assertSame('1.2341', $this->part->fresh()->stock_quantity);
    }

    public function test_consumption_already_booked_is_not_left_out_twice(): void
    {
        $balance = $this->warehouse(6);
        $batch = $this->take();
        $this->allocations->recordConsumption(MaterialAllocation::where('batch_id', $batch->id)->sole(), 2);
        $this->assertEqualsWithDelta(4, (float) $balance->fresh()->quantity, 0.001);

        app(MaterialStockReconciler::class)->reconcile($this->part->id);

        $this->assertEqualsWithDelta(3, $this->part->fresh()->available_quantity, 0.0001);
    }

    public function test_using_more_than_was_taken_is_left_out_once(): void
    {
        $balance = $this->warehouse(6);
        $batch = $this->take();
        $this->allocations->recordConsumption(MaterialAllocation::where('batch_id', $batch->id)->sole(), 5);
        $this->assertEqualsWithDelta(1, (float) $balance->fresh()->quantity, 0.001);

        app(MaterialStockReconciler::class)->reconcile($this->part->id);
        $this->assertEqualsWithDelta(1, $this->part->fresh()->available_quantity, 0.0001);

        $this->allocations->consumeForBatch($batch);
        $this->assertEqualsWithDelta(1, (float) $balance->fresh()->quantity, 0.001);
        $this->assertStock(available: 1, onHand: 1);
    }

    public function test_consumption_booked_while_a_sync_adds_up_the_stock_does_not_raise_it(): void
    {
        $balance = $this->warehouse(6);
        $this->take();

        // As if another request booked 2 right after the balance was read.
        $booked = false;
        DB::listen(function ($query) use (&$booked, $balance) {
            if (! $booked && str_contains($query->sql, 'warehouse_stocks')) {
                $booked = true;
                WarehouseStock::query()->toBase()->where('id', $balance->id)->update(['quantity' => 4]);
                MaterialAllocation::query()->toBase()->update(['location_deducted_qty' => 2]);
            }
        });
        app(MaterialStockReconciler::class)->reconcile($this->part->id);

        $this->assertTrue($booked);
        $this->assertEqualsWithDelta(3, $this->part->fresh()->available_quantity, 0.0001);
    }

    /** The other system does not know yet what a running batch has used. */
    public function test_an_imported_figure_leaves_out_everything_a_batch_has_taken(): void
    {
        $this->warehouse(10);
        $batch = $this->take();
        $this->allocations->recordConsumption(MaterialAllocation::where('batch_id', $batch->id)->sole(), 2);

        app(MaterialImportService::class)->import([['code' => 'PART', 'stock_quantity' => 10]]);
        $this->assertStock(available: 7, onHand: 10);

        app(MaterialSyncService::class)->importFromExternalSystem('erp', [
            ['external_code' => 'EXT-PART', 'name' => 'Part', 'stock_quantity' => 12],
        ]);
        $this->assertStock(available: 9, onHand: 12);
    }

    /** Cancelling an order leaves its batches and their allocations as they were. */
    public function test_a_closed_order_holds_no_material(): void
    {
        $this->warehouse(6);
        $order = $this->order();
        $this->take($order);
        $order->update(['status' => WorkOrder::STATUS_CANCELLED]);

        app(MaterialStockReconciler::class)->reconcile($this->part->id);
        $this->assertEqualsWithDelta(6, $this->part->fresh()->available_quantity, 0.0001);

        app(MaterialImportService::class)->import([['code' => 'PART', 'stock_quantity' => 8]]);
        $this->assertEqualsWithDelta(8, $this->part->fresh()->available_quantity, 0.0001);
    }

    public function test_a_material_import_works_on_the_material_as_it_is_once_locked(): void
    {
        $this->cancelABatchDuring(fn () => app(MaterialImportService::class)->import([['code' => 'PART', 'stock_quantity' => 3]]));

        $this->assertStock(available: 3, onHand: 3);
    }

    public function test_a_material_sync_works_on_the_material_as_it_is_once_locked(): void
    {
        $this->cancelABatchDuring(fn () => app(MaterialSyncService::class)->importFromExternalSystem('erp', [
            ['external_code' => 'EXT-PART', 'name' => 'Part', 'stock_quantity' => 3],
        ]));

        $this->assertStock(available: 3, onHand: 3);
    }

    /** Cancel a batch right after $import found the material, as another request could. */
    private function cancelABatchDuring(\Closure $import): void
    {
        $batch = $this->take();
        $cancelled = false;
        Material::retrieved(function () use (&$cancelled, $batch) {
            if (! $cancelled) {
                $cancelled = true;
                $this->allocations->returnForBatch($batch);
            }
        });

        $import();

        $this->assertTrue($cancelled);
    }

    public function test_stock_imported_with_the_material_leaves_out_what_batches_have_taken(): void
    {
        $batch = $this->take();

        app(MaterialSyncService::class)->importFromExternalSystem('erp', [
            ['external_code' => 'EXT-PART', 'name' => 'Part', 'stock_quantity' => 10],
        ]);
        $this->assertStock(available: 7, onHand: 10);

        app(MaterialImportService::class)->import([['code' => 'PART', 'stock_quantity' => 8]]);
        $this->assertStock(available: 5, onHand: 8);

        $this->allocations->consumeForBatch($batch);
        $this->assertStock(available: 5, onHand: 5);

        // The other system learns what was used only once the order is finished.
        app(MaterialImportService::class)->import([['code' => 'PART', 'stock_quantity' => 8]]);
        $this->assertStock(available: 5, onHand: 5);

        $batch->workOrder->update(['status' => WorkOrder::STATUS_DONE]);
        app(MaterialImportService::class)->import([['code' => 'PART', 'stock_quantity' => 5]]);
        $this->assertStock(available: 5, onHand: 5);
    }

    // ── A figure from the ERP, which hears of nothing an open order has used ──

    private function erpBalance(float $quantity, string $warehouse = 'RAW'): void
    {
        $report = app(StockImportService::class)->import([['warehouse_code' => $warehouse, 'material_code' => 'PART', 'quantity' => $quantity]]);
        $this->assertSame([], $report['errors']);
    }

    private function erpLot(float $quantity, string $lot = 'LOT-1', ?string $warehouse = 'RAW'): void
    {
        $report = app(MaterialLotImportService::class)->import([array_filter([
            'lot_number' => $lot, 'material_code' => 'PART', 'quantity_available' => $quantity, 'warehouse_code' => $warehouse,
        ], fn ($value) => $value !== null)]);
        $this->assertSame([], $report['errors']);
    }

    public function test_an_erp_balance_does_not_put_back_what_a_running_batch_has_booked(): void
    {
        $balance = $this->warehouse(6);
        $batch = $this->take();
        $this->allocations->recordConsumption(MaterialAllocation::where('batch_id', $batch->id)->sole(), 2);
        $this->assertEqualsWithDelta(4, $balance->fresh()->quantity, 0.0001);

        // Nothing has changed in the ERP, so nothing may change here; again neither.
        foreach ([1, 2] as $sync) {
            $this->erpBalance(6);
            $this->assertEqualsWithDelta(4, $balance->fresh()->quantity, 0.0001);
            $this->assertStock(available: 3, onHand: 6);
        }

        // A correction down is a movement back.
        $this->allocations->recordConsumption(MaterialAllocation::where('batch_id', $batch->id)->sole(), 1);
        $this->erpBalance(6);
        $this->assertEqualsWithDelta(5, $balance->fresh()->quantity, 0.0001);

        // A cancelled batch keeps the 1 it used, which the ERP has not heard of either.
        $this->allocations->returnForBatch($batch);
        $batch->update(['status' => Batch::STATUS_CANCELLED]);
        foreach ([1, 2] as $sync) {
            $this->erpBalance(6);
            $this->assertEqualsWithDelta(5, $balance->fresh()->quantity, 0.0001);
            $this->assertStock(available: 5, onHand: 5);
        }

        $batch->workOrder->update(['status' => WorkOrder::STATUS_DONE]);
        $this->erpBalance(5);
        $this->assertEqualsWithDelta(5, $balance->fresh()->quantity, 0.0001);
        $this->assertStock(available: 5, onHand: 5);
    }

    public function test_imports_leave_out_what_a_cancelled_batch_of_an_open_order_used(): void
    {
        $lot = $this->lot();
        $batch = $this->take();
        $this->allocations->recordConsumption(MaterialAllocation::where('batch_id', $batch->id)->sole(), 2);
        $this->allocations->returnForBatch($batch);
        $batch->update(['status' => Batch::STATUS_CANCELLED]);

        $this->erpLot(6);
        $this->assertEqualsWithDelta(4, $lot->fresh()->quantity_available, 0.0001);
        $this->assertEqualsWithDelta(4, $this->lotBalance($lot), 0.0001);
        $this->assertStock(available: 4, onHand: 4);

        app(MaterialImportService::class)->import([['code' => 'PART', 'stock_quantity' => 6]]);
        $this->assertStock(available: 4, onHand: 4);
    }

    public function test_an_erp_balance_leaves_out_finished_batches_until_their_order_is_finished(): void
    {
        $balance = $this->warehouse(6);
        $order = $this->order();
        $batch = $this->take($order);
        $this->allocations->consumeForBatch($batch);
        $batch->update(['status' => Batch::STATUS_DONE]);

        $this->erpBalance(6);
        $this->assertEqualsWithDelta(3, $balance->fresh()->quantity, 0.0001);
        $this->assertStock(available: 3, onHand: 3);

        // The release document has reached the ERP.
        $order->update(['status' => WorkOrder::STATUS_DONE]);
        $this->erpBalance(3);
        $this->assertEqualsWithDelta(3, $balance->fresh()->quantity, 0.0001);
        $this->assertStock(available: 3, onHand: 3);
    }

    public function test_an_erp_balance_leaves_out_only_what_was_booked_at_its_warehouse(): void
    {
        $this->warehouse(6);
        Warehouse::create(['code' => 'OTHER', 'name' => 'Other', 'kind' => Warehouse::KIND_RAW_MATERIAL, 'is_default' => false, 'is_active' => true]);
        $batch = $this->take();
        $this->allocations->recordConsumption(MaterialAllocation::where('batch_id', $batch->id)->sole(), 2);

        $this->erpBalance(6);
        $this->erpBalance(10, 'OTHER');

        $balances = WarehouseStock::with('warehouse')->get()->pluck('quantity', 'warehouse.code')->map(fn ($quantity) => (float) $quantity)->all();
        $this->assertEquals(['RAW' => 4, 'OTHER' => 10], $balances);
        $this->assertStock(available: 13, onHand: 16);
    }

    /** Lot tracking on, with one lot of 6 in the warehouse, and what the plant holds in step with it. */
    private function lot(): MaterialLot
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'lot_tracking_enabled'], ['value' => 'true']);
        $this->warehouse(6);
        $this->erpLot(6);

        return MaterialLot::where('lot_number', 'LOT-1')->sole();
    }

    private function lotBalance(MaterialLot $lot): float
    {
        return (float) WarehouseStock::where('material_lot_id', $lot->id)->sole()->quantity;
    }

    public function test_an_erp_lot_list_does_not_offer_picked_material_again(): void
    {
        $lot = $this->lot();
        $batch = $this->take();
        $this->assertEqualsWithDelta(3, $lot->fresh()->quantity_available, 0.0001);

        foreach ([1, 2] as $sync) {
            $this->erpLot(6);
            $this->assertEqualsWithDelta(3, $lot->fresh()->quantity_available, 0.0001);
            $this->assertEqualsWithDelta(6, $this->lotBalance($lot), 0.0001);
            $this->assertStock(available: 3, onHand: 6);
        }

        // Without a warehouse as well, and what is given back ends at the ERP's figure.
        $this->erpLot(6, warehouse: null);
        $this->allocations->returnForBatch($batch);
        $this->assertEqualsWithDelta(6, $lot->fresh()->quantity_available, 0.0001);
    }

    public function test_an_erp_lot_list_leaves_out_what_open_orders_have_booked_and_used(): void
    {
        $lot = $this->lot();
        $order = $this->order();
        $batch = $this->take($order);
        $this->allocations->recordConsumption(MaterialAllocation::where('batch_id', $batch->id)->sole(), 2);

        $this->erpLot(6);
        $this->assertEqualsWithDelta(3, $lot->fresh()->quantity_available, 0.0001);
        $this->assertEqualsWithDelta(4, $this->lotBalance($lot), 0.0001);
        $this->assertStock(available: 3, onHand: 6);

        // Only 2 of the 3 were used; the rest is back.
        $this->allocations->consumeForBatch($batch);
        $batch->update(['status' => Batch::STATUS_DONE]);
        $this->erpLot(6);
        $this->assertEqualsWithDelta(4, $lot->fresh()->quantity_available, 0.0001);
        $this->assertEqualsWithDelta(4, $this->lotBalance($lot), 0.0001);
        $this->assertStock(available: 4, onHand: 4);

        $order->update(['status' => WorkOrder::STATUS_DONE]);
        $this->erpLot(4);
        $this->assertEqualsWithDelta(4, $lot->fresh()->quantity_available, 0.0001);
        $this->assertEqualsWithDelta(4, $this->lotBalance($lot), 0.0001);
    }

    public function test_an_erp_lot_list_shares_an_allocation_between_its_lots(): void
    {
        $first = $this->lot();
        $this->erpLot(1);
        $this->erpLot(5, 'LOT-2');
        $second = MaterialLot::where('lot_number', 'LOT-2')->sole();
        $batch = $this->take();
        $left = fn () => [(float) $first->fresh()->quantity_available, (float) $second->fresh()->quantity_available];
        $before = $left();
        $this->assertEqualsWithDelta(3, array_sum($before), 0.0001);

        $this->allocations->recordConsumption(MaterialAllocation::where('batch_id', $batch->id)->sole(), 3);
        $this->erpLot(1);
        $this->erpLot(5, 'LOT-2');

        $this->assertEqualsWithDelta($before[0], $left()[0], 0.0001);
        $this->assertEqualsWithDelta($before[1], $left()[1], 0.0001);
        $this->assertEqualsWithDelta(3, $this->lotBalance($first) + $this->lotBalance($second), 0.0001);
        $this->assertStock(available: 3, onHand: 6);
    }

    public function test_the_erp_knows_what_a_reopened_order_used_before(): void
    {
        $lot = $this->lot();
        $order = $this->order();
        $batch = $this->take($order);
        $this->allocations->consumeForBatch($batch);
        $batch->update(['status' => Batch::STATUS_DONE]);
        $this->travel(1)->minutes();
        // Not every way of finishing an order passes the time along.
        $order->update(['status' => WorkOrder::STATUS_DONE]);
        $this->assertNotNull($order->fresh()->completed_at);
        $this->travel(1)->minutes();
        $order->update(['status' => WorkOrder::STATUS_IN_PROGRESS]);

        // The release reached the ERP: 3 are left there as well.
        $this->erpLot(3);
        $this->assertEqualsWithDelta(3, $lot->fresh()->quantity_available, 0.0001);
        $this->assertEqualsWithDelta(3, $this->lotBalance($lot), 0.0001);
        $this->assertStock(available: 3, onHand: 3);
        $this->erpBalance(3);
        $this->assertStock(available: 3, onHand: 3);
        app(MaterialImportService::class)->import([['code' => 'PART', 'stock_quantity' => 3]]);
        $this->assertStock(available: 3, onHand: 3);

        // What it uses from now on is news to the ERP again.
        $second = $this->take($order);
        $this->allocations->consumeForBatch($second);
        $second->update(['status' => Batch::STATUS_DONE]);
        $this->erpBalance(3);
        $this->assertStock(available: 0, onHand: 0);
        $this->erpLot(3);
        $this->assertEqualsWithDelta(0, $lot->fresh()->quantity_available, 0.0001);
        $this->assertStock(available: 0, onHand: 0);
    }

    public function test_a_batch_that_ends_after_its_order_is_news_once_that_is_reopened(): void
    {
        $this->warehouse(6);
        $order = $this->order();
        $late = $this->take($order);
        Batch::factory()->create(['work_order_id' => $order->id, 'batch_number' => 2, 'status' => Batch::STATUS_DONE, 'produced_qty' => 1]);
        $order->update(['status' => WorkOrder::STATUS_DONE, 'produced_qty' => 1]);
        $finished = $order->fresh()->completed_at;

        // Every step that starts or ends looks at the order's status again.
        $this->travel(1)->hours();
        $this->allocations->consumeForBatch($late);
        $late->update(['status' => Batch::STATUS_DONE]);
        app(\App\Services\WorkOrder\WorkOrderService::class)->updateWorkOrderStatus($order->fresh());
        $this->assertEquals($finished, $order->fresh()->completed_at);

        $order->fresh()->update(['status' => WorkOrder::STATUS_IN_PROGRESS]);
        $this->erpBalance(6);
        $this->assertStock(available: 3, onHand: 3);
    }

    public function test_the_release_tells_what_the_erp_knows_when_the_finish_was_not_recorded(): void
    {
        $this->warehouse(6);
        $order = $this->order();
        $batch = $this->take($order);
        $this->allocations->consumeForBatch($batch);
        $batch->update(['status' => Batch::STATUS_DONE]);
        $this->travel(1)->minutes();
        $release = \App\Models\StockDocument::factory()->create([
            'type' => \App\Models\StockDocument::TYPE_MATERIAL_ISSUE, 'work_order_id' => $order->id,
            'status' => \App\Models\StockDocument::STATUS_DRAFT, 'warehouse_id' => Warehouse::sole()->id,
            'created_by_id' => $this->user->id,
        ]);
        $this->assertNull($order->fresh()->completed_at);

        // Made by hand, or for another material, it says nothing about this usage.
        $release->lines()->create(['material_id' => $this->part->id, 'quantity' => 1, 'booked_at_source' => false]);
        $release->lines()->create(['material_id' => Material::factory()->create()->id, 'quantity' => 1, 'booked_at_source' => true]);
        $this->erpBalance(6);
        $this->assertStock(available: 3, onHand: 3);

        // An automatic one does, also from before it marked what was used.
        $release->update(['created_by_id' => null]);
        $this->erpBalance(3);
        $this->assertStock(available: 3, onHand: 3);

        // Finished through the API before the update, and reopened.
        $release->update(['created_by_id' => $this->user->id]);
        $release->lines()->create(['material_id' => $this->part->id, 'quantity' => 3, 'booked_at_source' => true]);

        $this->erpBalance(3);
        $this->assertStock(available: 3, onHand: 3);

        // A cancelled release told it nothing.
        $release->update(['status' => \App\Models\StockDocument::STATUS_CANCELLED]);
        $this->erpBalance(6);
        $this->assertStock(available: 3, onHand: 3);
    }

    public function test_usage_of_finished_batches_counts_without_a_warehouse_to_book_it_at(): void
    {
        $balance = $this->warehouse(6);
        \App\Support\ModuleRegistry::save([]);
        $order = $this->order();
        $batch = $this->take($order);

        $this->erpBalance(6);
        $this->assertStock(available: 3, onHand: 6);

        $this->allocations->consumeForBatch($batch);
        $batch->update(['status' => Batch::STATUS_DONE]);
        $this->assertEqualsWithDelta(6, $balance->fresh()->quantity, 0.0001);
        $this->erpBalance(6);
        $this->assertStock(available: 3, onHand: 3);

        $order->update(['status' => WorkOrder::STATUS_DONE]);
        $this->erpBalance(3);
        $this->assertStock(available: 3, onHand: 3);
    }

    public function test_using_more_than_was_taken_counts_without_a_warehouse_to_book_it_at(): void
    {
        $this->warehouse(6);
        \App\Support\ModuleRegistry::save([]);
        $batch = $this->take();
        $this->allocations->recordConsumption(MaterialAllocation::where('batch_id', $batch->id)->sole(), 4, 1);

        $this->erpBalance(6);
        $this->assertEqualsWithDelta(1, $this->part->fresh()->available_quantity, 0.0001);

        // Finishing the batch changes nothing about what it used.
        $this->allocations->consumeForBatch($batch);
        $batch->update(['status' => Batch::STATUS_DONE]);
        $this->erpBalance(6);
        $this->assertStock(available: 1, onHand: 1);
    }

    public function test_a_lot_list_leaves_out_what_was_booked_without_picking_lots(): void
    {
        $lot = $this->lot();
        DB::table('system_settings')->where('key', 'lot_tracking_enabled')->update(['value' => 'false']);
        $batch = $this->take();
        $this->allocations->recordConsumption(MaterialAllocation::where('batch_id', $batch->id)->sole(), 2);
        $total = WarehouseStock::whereNull('material_lot_id')->where('material_id', $this->part->id)->sole();
        $this->assertEqualsWithDelta(4, $total->quantity, 0.0001);

        foreach ([1, 2] as $sync) {
            $this->erpLot(6);
            $this->assertEqualsWithDelta(4, $total->fresh()->quantity, 0.0001);
            $this->assertStock(available: 3, onHand: 6);
        }
    }

    public function test_a_lot_that_ran_out_can_be_picked_again_once_it_has_stock(): void
    {
        $lot = $this->lot();
        $lot->update(['status' => MaterialLot::STATUS_CONSUMED, 'quantity_available' => 0]);

        // Reclassified or used directly: the ERP may not know yet that it is gone.
        $this->erpLot(6);
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->fresh()->status);

        // More of it has come in.
        $this->erpLot(8);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $lot->fresh()->status);

        // An open order's pick explains only part of it.
        $lot->update(['quantity_available' => 3]);
        $this->take();
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->fresh()->status);
        $this->erpLot(8);
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->fresh()->status);

        // Blocked for another reason, it stays blocked.
        $lot->update(['status' => MaterialLot::STATUS_QUARANTINE]);
        $this->erpLot(6);
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $lot->fresh()->status);
    }

    public function test_a_lot_is_never_left_below_zero_when_the_erp_already_reports_less(): void
    {
        $lot = $this->lot();
        $this->take();

        $this->erpLot(2);

        $this->assertEqualsWithDelta(0, $lot->fresh()->quantity_available, 0.0001);
    }
}
