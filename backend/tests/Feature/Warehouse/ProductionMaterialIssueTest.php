<?php

namespace Tests\Feature\Warehouse;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\BatchStepLotConsumption;
use App\Models\BomItem;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Services\Material\MaterialAllocationService;
use App\Services\Warehouse\StockDocumentService;
use App\Services\Warehouse\WorkOrderStockDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The material release generated when a work order is completed must not take
 * off stock a second time what the shop floor already consumed.
 *
 * Allocation moves the plant-wide quantity and the lot, consumption moves the
 * location balance. Posting the release used to apply every line again, so a
 * lot emptied by production went negative and the warehouse total dropped by
 * the order's consumption twice.
 */
class ProductionMaterialIssueTest extends TestCase
{
    use RefreshDatabase;

    private Warehouse $raw;

    protected function setUp(): void
    {
        parent::setUp();

        $this->raw = Warehouse::factory()->rawMaterial()->isDefault()->create(['code' => 'RAW']);
    }

    /** A work order for 100 pieces, all produced, with one BOM line per material (1 per unit). */
    private function workOrderUsing(Material ...$materials): WorkOrder
    {
        $product = ProductType::factory()->create(['unit_of_measure' => 'pcs']);
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'is_active' => true]);

        foreach ($materials as $material) {
            BomItem::create([
                'process_template_id' => $template->id,
                'material_id' => $material->id,
                'quantity_per_unit' => 1,
                'scrap_percentage' => 0,
            ]);
        }

        return WorkOrder::factory()->create([
            'line_id' => Line::factory()->create(['warehouse_id' => $this->raw->id]),
            'product_type_id' => $product->id,
            'planned_qty' => 100,
            'produced_qty' => 100,
            'status' => WorkOrder::STATUS_IN_PROGRESS,
        ]);
    }

    private function materialWithStock(float $qty): Material
    {
        $material = Material::factory()->create(['stock_quantity' => $qty, 'unit_of_measure' => 'pcs']);

        WarehouseStock::factory()->create([
            'warehouse_id' => $this->raw->id,
            'material_id' => $material->id,
            'material_lot_id' => null,
            'quantity' => $qty,
        ]);

        return $material;
    }

    /** The shop floor allocates and consumes the material for the order's batch. */
    private function consumeOnTheShopFloor(WorkOrder $workOrder, Material $material, float $qty): void
    {
        $allocation = MaterialAllocation::factory()->create([
            'material_id' => $material->id,
            'work_order_id' => $workOrder->id,
            'batch_id' => Batch::factory()->create(['work_order_id' => $workOrder->id])->id,
            'allocated_qty' => $qty,
        ]);

        app(MaterialAllocationService::class)->recordConsumption($allocation, $qty);
    }

    private function balance(Material $material): float
    {
        return (float) WarehouseStock::where([
            'warehouse_id' => $this->raw->id,
            'material_id' => $material->id,
            'material_lot_id' => null,
        ])->value('quantity');
    }

    private function release(WorkOrder $workOrder): StockDocument
    {
        return app(WorkOrderStockDocumentService::class)->generateMaterialIssue($workOrder)->load('lines');
    }

    public function test_the_release_also_lists_what_a_cancelled_batch_used(): void
    {
        $steel = $this->materialWithStock(500);
        $order = $this->workOrderUsing($steel);
        $this->consumeOnTheShopFloor($order, $steel, 100);

        // Another batch used 30 and spoiled 5 of its 40 before it was cancelled.
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $allocation = MaterialAllocation::factory()->create([
            'material_id' => $steel->id, 'work_order_id' => $order->id, 'batch_id' => $batch->id, 'allocated_qty' => 40,
        ]);
        app(MaterialAllocationService::class)->recordConsumption($allocation, 30, 5);
        app(MaterialAllocationService::class)->returnForBatch($batch);
        $batch->update(['status' => Batch::STATUS_CANCELLED]);
        $this->assertEquals(365.0, $this->balance($steel));

        $document = $this->release($order);

        $this->assertSame([100.0, 35.0], $document->lines->map(fn ($line) => (float) $line->quantity)->all());
        $this->assertTrue($document->lines->every(fn ($line) => $line->booked_at_source));
        app(StockDocumentService::class)->post($document);
        $this->assertEquals(365.0, $this->balance($steel));
    }

    public function test_a_cancelled_batch_does_not_mark_what_was_produced_as_taken(): void
    {
        $steel = $this->materialWithStock(500);
        $order = $this->workOrderUsing($steel);

        // The only batch was cancelled; the pieces were reported on the order itself.
        $this->consumeOnTheShopFloor($order, $steel, 20);
        $batch = $order->batches()->sole();
        app(MaterialAllocationService::class)->returnForBatch($batch);
        $batch->update(['status' => Batch::STATUS_CANCELLED]);

        $document = $this->release($order);

        $this->assertSame([[100.0, false], [20.0, true]], $document->lines->map(fn ($line) => [(float) $line->quantity, $line->booked_at_source])->all());
        app(StockDocumentService::class)->post($document);
        $this->assertEquals(380.0, $this->balance($steel));
    }

    /** A batch that used this much, from a picked lot or not, and was cancelled. */
    private function cancelledBatch(WorkOrder $order, Material $material, float $used, ?MaterialLot $lot = null): void
    {
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $allocation = MaterialAllocation::factory()->create([
            'material_id' => $material->id, 'work_order_id' => $order->id, 'batch_id' => $batch->id, 'allocated_qty' => 40,
            'batch_step_id' => BatchStep::factory()->create(['batch_id' => $batch->id])->id,
        ]);
        $lot && $allocation->lotPicks()->create(['material_lot_id' => $lot->id, 'picked_qty' => 40, 'picking_strategy' => 'fefo']);
        app(MaterialAllocationService::class)->recordConsumption($allocation, $used);
        app(MaterialAllocationService::class)->returnForBatch($batch);
        $batch->update(['status' => Batch::STATUS_CANCELLED]);
    }

    /** @return list<array{0: float, 1: int|null, 2: bool}> quantity, lot, already booked */
    private function linesOf(StockDocument $document): array
    {
        return $document->lines->map(fn ($line) => [(float) $line->quantity, $line->material_lot_id, $line->booked_at_source])->all();
    }

    public function test_lots_of_a_cancelled_batch_do_not_stand_in_for_what_was_produced(): void
    {
        $steel = $this->materialWithStock(500);
        $order = $this->workOrderUsing($steel);
        $lot = MaterialLot::factory()->create(['material_id' => $steel->id, 'warehouse_id' => $this->raw->id, 'quantity_available' => 460]);
        $this->cancelledBatch($order, $steel, 20, $lot);

        // The pieces were reported on the order itself.
        $this->assertSame([[100.0, null, false], [20.0, $lot->id, true]], $this->linesOf($this->release($order)));
    }

    public function test_what_a_cancelled_batch_used_without_lots_is_listed_beside_the_lots_of_others(): void
    {
        $steel = $this->materialWithStock(500);
        $order = $this->workOrderUsing($steel);
        $this->cancelledBatch($order, $steel, 30);
        $lot = MaterialLot::factory()->create(['material_id' => $steel->id, 'warehouse_id' => $this->raw->id]);
        $this->consumeOnTheShopFloor($order, $steel, 100);
        BatchStepLotConsumption::create([
            'batch_step_id' => BatchStep::factory()->create(['batch_id' => $order->batches()->max('id')])->id,
            'material_lot_id' => $lot->id, 'quantity_consumed' => 100, 'consumed_at' => now(),
        ]);

        $this->assertSame([[100.0, $lot->id, true], [30.0, null, true]], $this->linesOf($this->release($order)));

        // Lots people recorded for the cancelled batch are part of those 30.
        BatchStepLotConsumption::create([
            'batch_step_id' => BatchStep::where('batch_id', $order->batches()->min('id'))->sole()->id,
            'material_lot_id' => $lot->id, 'quantity_consumed' => 10, 'consumed_at' => now(),
        ]);
        $this->assertSame([[100.0, $lot->id, true], [10.0, $lot->id, true], [20.0, null, true]], $this->linesOf($this->release($order)));
    }

    public function test_an_order_whose_only_batch_was_cancelled_releases_only_what_that_batch_used(): void
    {
        $steel = $this->materialWithStock(500);
        $order = $this->workOrderUsing($steel);
        $order->update(['produced_qty' => 0]);
        $lot = MaterialLot::factory()->create(['material_id' => $steel->id, 'warehouse_id' => $this->raw->id, 'quantity_available' => 460]);
        $this->cancelledBatch($order, $steel, 20, $lot);

        // The plan of 100 stands in for an order that never counted, not for this one.
        $this->assertSame([[20.0, $lot->id, true]], $this->linesOf($this->release($order)));
    }

    private function documentMovements(StockDocument $document): int
    {
        return StockMovement::where('source_type', StockMovement::SOURCE_STOCK_DOCUMENT)
            ->where('source_id', $document->id)
            ->count();
    }

    public function test_posting_the_release_of_consumed_material_does_not_take_it_off_stock_again(): void
    {
        $bags = $this->materialWithStock(500);
        $workOrder = $this->workOrderUsing($bags);
        $this->consumeOnTheShopFloor($workOrder, $bags, 100);

        $afterProduction = $this->balance($bags);
        $globalAfterProduction = (float) $bags->fresh()->stock_quantity;
        $this->assertEquals(400.0, $afterProduction);

        $release = $this->release($workOrder);
        $this->assertTrue($release->lines->first()->booked_at_source);

        $posted = app(StockDocumentService::class)->post($release);

        $this->assertTrue($posted->isPosted());
        $this->assertEquals($afterProduction, $this->balance($bags));
        $this->assertEquals($globalAfterProduction, (float) $bags->fresh()->stock_quantity);
        $this->assertSame(0, $this->documentMovements($release));
    }

    public function test_a_release_for_material_nobody_allocated_still_moves_stock_when_posted(): void
    {
        $flour = $this->materialWithStock(500);
        $workOrder = $this->workOrderUsing($flour);

        $release = $this->release($workOrder);
        $this->assertFalse($release->lines->first()->booked_at_source);

        app(StockDocumentService::class)->post($release);

        $this->assertEquals(400.0, $this->balance($flour));
        $this->assertSame(1, $this->documentMovements($release));
    }

    public function test_only_the_lines_the_shop_floor_consumed_are_left_alone(): void
    {
        $bags = $this->materialWithStock(500);
        $film = $this->materialWithStock(500);
        $workOrder = $this->workOrderUsing($bags, $film);
        $this->consumeOnTheShopFloor($workOrder, $bags, 100);

        $release = $this->release($workOrder);
        $flags = $release->lines->mapWithKeys(fn ($line) => [$line->material_id => $line->booked_at_source]);
        $this->assertTrue($flags[$bags->id]);
        $this->assertFalse($flags[$film->id]);

        app(StockDocumentService::class)->post($release);

        $this->assertEquals(400.0, $this->balance($bags));
        $this->assertEquals(400.0, $this->balance($film));
    }

    public function test_cancelling_a_posted_release_of_consumed_material_gives_nothing_back(): void
    {
        $bags = $this->materialWithStock(500);
        $workOrder = $this->workOrderUsing($bags);
        $this->consumeOnTheShopFloor($workOrder, $bags, 100);

        $documents = app(StockDocumentService::class);
        $release = $documents->post($this->release($workOrder));
        $documents->cancel($release, null, 'test');

        // Giving material back is a consumption correction on the shop floor.
        $this->assertEquals(400.0, $this->balance($bags));
    }

    public function test_a_manual_issue_cannot_be_flagged_as_booked_at_source_by_mistake(): void
    {
        $bags = $this->materialWithStock(500);

        $issue = app(StockDocumentService::class)->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'lines' => [['material_id' => $bags->id, 'quantity' => 10]],
        ]);

        $this->assertFalse($issue->lines->first()->booked_at_source);
    }
}
