<?php

namespace Tests\Feature\Material;

use App\Exceptions\InsufficientStockException;
use App\Models\Batch;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialType;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Services\Erp\MaterialImportService;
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

    public function test_consumption_already_booked_is_not_left_out_twice(): void
    {
        $balance = $this->warehouse(6);
        $batch = $this->take();
        $this->allocations->recordConsumption(MaterialAllocation::where('batch_id', $batch->id)->sole(), 2);
        $this->assertEqualsWithDelta(4, (float) $balance->fresh()->quantity, 0.001);

        app(MaterialStockReconciler::class)->reconcile($this->part->id);

        $this->assertEqualsWithDelta(3, $this->part->fresh()->available_quantity, 0.0001);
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

        // With nothing running, the figure is taken as it is.
        app(MaterialImportService::class)->import([['code' => 'PART', 'stock_quantity' => 8]]);
        $this->assertStock(available: 8, onHand: 8);
    }
}
