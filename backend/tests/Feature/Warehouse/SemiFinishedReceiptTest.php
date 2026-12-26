<?php

namespace Tests\Feature\Warehouse;

use App\Models\Batch;
use App\Models\BomItem;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialType;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Services\Traceability\SerialTraceService;
use App\Services\Warehouse\StockDocumentService;
use App\Services\Warehouse\WorkOrderStockDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A work order that makes a semi-finished part (a product type whose material
 * other products are made with) books its output as that material, so the next
 * BOM level, MRP and lot genealogy see it. A product for sale keeps the product
 * receipt, whether or not it makes a material to trace its lots.
 */
class SemiFinishedReceiptTest extends TestCase
{
    use RefreshDatabase;

    private WorkOrderStockDocumentService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(WorkOrderStockDocumentService::class);
        Warehouse::factory()->rawMaterial()->isDefault()->create(['code' => 'RAW-1']);
        Warehouse::factory()->finishedGoods()->isDefault()->create(['code' => 'FG-1']);
    }

    private function enableLotTracking(bool $on = true): void
    {
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'lot_tracking_enabled'],
            ['value' => json_encode($on)],
        );
    }

    /** A part: a product type whose template produces a material, and another product made with it. */
    private function semiFinished(string $code = 'PP-1.914'): array
    {
        [$product, $material] = $this->forSale($code);
        $this->usedIn(['material_id' => $material->id]);

        return [$product, $material];
    }

    /** A BOM line of another product. */
    private function usedIn(array $line): ProcessTemplate
    {
        $template = ProcessTemplate::factory()->create(['product_type_id' => ProductType::factory()->create()->id, 'is_active' => true]);
        BomItem::factory()->create($line + ['process_template_id' => $template->id]);

        return $template;
    }

    /** A product type whose template produces a material nothing is made with. */
    private function forSale(string $code = 'FG-MOTOR'): array
    {
        $product = ProductType::factory()->create(['code' => $code, 'unit_of_measure' => 'pcs']);
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'is_active' => true]);
        $material = Material::factory()->manufactured($template->id)->create([
            'code' => $code,
            'unit_of_measure' => 'pcs',
            'stock_quantity' => 0,
        ]);

        return [$product, $material];
    }

    private function workOrder(ProductType $product, float $produced): WorkOrder
    {
        return WorkOrder::factory()->create([
            'line_id' => Line::factory(),
            'product_type_id' => $product->id,
            'planned_qty' => 100,
            'produced_qty' => $produced,
            'status' => WorkOrder::STATUS_IN_PROGRESS,
        ]);
    }

    public function test_semi_finished_output_is_received_as_its_material_not_as_a_product(): void
    {
        [$product, $material] = $this->semiFinished();
        $workOrder = $this->workOrder($product, 80);

        $this->service->generateForCompletion($workOrder);

        $this->assertFalse(StockDocument::where('work_order_id', $workOrder->id)
            ->where('type', StockDocument::TYPE_PRODUCT_RECEIPT)->exists());

        $receipt = StockDocument::where('work_order_id', $workOrder->id)
            ->where('type', StockDocument::TYPE_MATERIAL_RECEIPT)
            ->with('lines')
            ->sole();

        $this->assertTrue($receipt->isDraft());
        $this->assertSame('RAW-1', $receipt->warehouse->code);
        $this->assertSame($material->id, $receipt->lines->sole()->material_id);
        $this->assertEquals(80.0, (float) $receipt->lines->sole()->quantity);
        // A draft moves nothing.
        $this->assertEquals(0.0, (float) $material->fresh()->stock_quantity);
    }

    public function test_posting_the_receipt_raises_the_material_stock(): void
    {
        [$product, $material] = $this->semiFinished();
        $workOrder = $this->workOrder($product, 80);

        $this->service->generateForCompletion($workOrder);
        $receipt = StockDocument::where('type', StockDocument::TYPE_MATERIAL_RECEIPT)->sole();

        app(StockDocumentService::class)->post($receipt);

        $this->assertEquals(80.0, (float) $material->fresh()->stock_quantity);
    }

    public function test_with_lot_tracking_each_batch_becomes_a_released_lot_linked_to_it(): void
    {
        $this->enableLotTracking();
        [$product, $material] = $this->semiFinished();
        $workOrder = $this->workOrder($product, 80);
        $first = Batch::factory()->create([
            'work_order_id' => $workOrder->id, 'batch_number' => 1, 'produced_qty' => 50, 'lot_number' => 'L-0001',
        ]);
        $second = Batch::factory()->create([
            'work_order_id' => $workOrder->id, 'batch_number' => 2, 'produced_qty' => 30, 'lot_number' => null,
        ]);
        // What a cancelled batch made is not in the order's 80 either.
        Batch::factory()->create([
            'work_order_id' => $workOrder->id, 'batch_number' => 3, 'produced_qty' => 25, 'status' => Batch::STATUS_CANCELLED,
        ]);

        $this->service->generateForCompletion($workOrder);
        $receipt = StockDocument::where('type', StockDocument::TYPE_MATERIAL_RECEIPT)->with('lines')->sole();

        $this->assertCount(2, $receipt->lines);

        $lotOfFirst = MaterialLot::where('source_batch_id', $first->id)->sole();
        $this->assertSame('L-0001', $lotOfFirst->lot_number);
        $this->assertSame($material->id, $lotOfFirst->material_id);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $lotOfFirst->status);
        $this->assertEquals(50.0, (float) $lotOfFirst->quantity_received);
        // Nothing is available before the receipt is posted.
        $this->assertEquals(0.0, (float) $lotOfFirst->quantity_available);

        $lotOfSecond = MaterialLot::where('source_batch_id', $second->id)->sole();
        $this->assertSame($workOrder->order_no.'-2', $lotOfSecond->lot_number);

        app(StockDocumentService::class)->post($receipt);

        $this->assertEquals(50.0, (float) $lotOfFirst->fresh()->quantity_available);
        $this->assertEquals(30.0, (float) $lotOfSecond->fresh()->quantity_available);
        $this->assertTrue($lotOfFirst->fresh()->isAvailable());
        $this->assertEquals(80.0, (float) $material->fresh()->stock_quantity);
    }

    public function test_a_batch_lot_number_already_taken_gets_a_unique_suffix(): void
    {
        $this->enableLotTracking();
        [$product, $material] = $this->semiFinished();
        MaterialLot::factory()->create(['lot_number' => 'L-0001']);
        $workOrder = $this->workOrder($product, 10);
        $batch = Batch::factory()->create([
            'work_order_id' => $workOrder->id, 'batch_number' => 1, 'produced_qty' => 10, 'lot_number' => 'L-0001',
        ]);

        $this->service->generateForCompletion($workOrder);

        $lot = MaterialLot::where('source_batch_id', $batch->id)->sole();
        $this->assertSame('L-0001-'.$batch->id, $lot->lot_number);
    }

    public function test_without_lot_tracking_no_lot_is_created(): void
    {
        $this->enableLotTracking(false);
        [$product] = $this->semiFinished();
        $workOrder = $this->workOrder($product, 40);
        Batch::factory()->create(['work_order_id' => $workOrder->id, 'batch_number' => 1, 'produced_qty' => 40]);

        $this->service->generateForCompletion($workOrder);

        $receipt = StockDocument::where('type', StockDocument::TYPE_MATERIAL_RECEIPT)->with('lines')->sole();
        $this->assertNull($receipt->lines->sole()->material_lot_id);
        $this->assertEquals(40.0, (float) $receipt->lines->sole()->quantity);
        $this->assertSame(0, MaterialLot::count());
    }

    public function test_an_order_whose_only_batch_was_cancelled_receives_nothing(): void
    {
        $this->enableLotTracking();
        [$product] = $this->semiFinished();
        $workOrder = $this->workOrder($product, 0);
        Batch::factory()->create(['work_order_id' => $workOrder->id, 'batch_number' => 1, 'produced_qty' => 25, 'status' => Batch::STATUS_CANCELLED]);

        $this->service->generateForCompletion($workOrder);

        // Not its plan of 100: it counted, and made nothing.
        $this->assertFalse(StockDocument::where('work_order_id', $workOrder->id)
            ->whereIn('type', [StockDocument::TYPE_MATERIAL_RECEIPT, StockDocument::TYPE_PRODUCT_RECEIPT])->exists());
        $this->assertSame(0, MaterialLot::count());
    }

    public function test_generation_stays_idempotent_for_semi_finished_orders(): void
    {
        $this->enableLotTracking();
        [$product] = $this->semiFinished();
        $workOrder = $this->workOrder($product, 10);
        Batch::factory()->create(['work_order_id' => $workOrder->id, 'batch_number' => 1, 'produced_qty' => 10]);

        $this->service->generateForCompletion($workOrder);
        $second = $this->service->generateForCompletion($workOrder);

        $this->assertSame([], $second);
        $this->assertSame(1, StockDocument::where('type', StockDocument::TYPE_MATERIAL_RECEIPT)->count());
        $this->assertSame(1, MaterialLot::count());
    }

    public function test_a_product_with_no_material_keeps_the_product_receipt(): void
    {
        $product = ProductType::factory()->create();
        ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'is_active' => true]);
        $workOrder = $this->workOrder($product, 25);

        $this->service->generateForCompletion($workOrder);

        $this->assertTrue(StockDocument::where('type', StockDocument::TYPE_PRODUCT_RECEIPT)->exists());
        $this->assertFalse(StockDocument::where('type', StockDocument::TYPE_MATERIAL_RECEIPT)->exists());
    }

    public function test_two_materials_produced_by_one_product_is_ambiguous_and_keeps_the_product_receipt(): void
    {
        [$product] = $this->semiFinished('PP-1.029');
        $otherTemplate = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'is_active' => true, 'version' => 2]);
        Material::factory()->manufactured($otherTemplate->id)->create(['code' => 'PP-1.029-B']);
        $workOrder = $this->workOrder($product, 25);

        $this->service->generateForCompletion($workOrder);

        $this->assertTrue(StockDocument::where('type', StockDocument::TYPE_PRODUCT_RECEIPT)->exists());
        $this->assertFalse(StockDocument::where('type', StockDocument::TYPE_MATERIAL_RECEIPT)->exists());
    }

    public function test_every_technology_of_the_product_maps_to_the_same_material(): void
    {
        // The material names one technology as its producer; an order made on
        // another technology of the same product is still that material.
        [$product, $material] = $this->semiFinished();
        $otherTechnology = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'is_active' => true, 'version' => 2]);
        $workOrder = $this->workOrder($product, 15);
        $workOrder->bomTemplates()->attach($otherTechnology->id, ['sort_order' => 0]);

        $this->service->generateForCompletion($workOrder);

        $receipt = StockDocument::where('type', StockDocument::TYPE_MATERIAL_RECEIPT)->with('lines')->sole();
        $this->assertSame($material->id, $receipt->lines->sole()->material_id);
    }

    public function test_cancelling_a_posted_receipt_empties_the_lot_again(): void
    {
        $this->enableLotTracking();
        [$product, $material] = $this->semiFinished();
        $workOrder = $this->workOrder($product, 20);
        $batch = Batch::factory()->create(['work_order_id' => $workOrder->id, 'batch_number' => 1, 'produced_qty' => 20]);

        $this->service->generateForCompletion($workOrder);
        $receipt = StockDocument::where('type', StockDocument::TYPE_MATERIAL_RECEIPT)->sole();
        $documents = app(StockDocumentService::class);
        $documents->post($receipt);
        $documents->cancel($receipt->fresh());

        $lot = MaterialLot::where('source_batch_id', $batch->id)->sole();
        $this->assertEquals(0.0, (float) $lot->quantity_available);
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->status);
        $this->assertEquals(0.0, (float) $material->fresh()->stock_quantity);
    }

    public function test_a_semi_finished_order_packed_on_pallets_leaves_the_receipt_to_the_pallets(): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'pallet_stock_documents'], ['value' => json_encode('draft')]);
        [$product] = $this->semiFinished();
        $workOrder = $this->workOrder($product, 20);
        $batch = Batch::factory()->create(['work_order_id' => $workOrder->id, 'batch_number' => 1, 'produced_qty' => 20]);
        \App\Models\BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => 1, 'kind' => \App\Models\TemplateStep::KIND_PACKING]);

        $this->service->generateForCompletion($workOrder);

        $this->assertFalse(StockDocument::where('type', StockDocument::TYPE_MATERIAL_RECEIPT)->exists());
        $this->assertFalse(StockDocument::where('type', StockDocument::TYPE_PRODUCT_RECEIPT)->exists());
    }

    public function test_the_suffixed_lot_number_is_checked_too(): void
    {
        $this->enableLotTracking();
        [$product] = $this->semiFinished();
        $workOrder = $this->workOrder($product, 10);
        $batch = Batch::factory()->create([
            'work_order_id' => $workOrder->id, 'batch_number' => 1, 'produced_qty' => 10, 'lot_number' => 'L-0002',
        ]);
        MaterialLot::factory()->create(['lot_number' => 'L-0002']);
        MaterialLot::factory()->create(['lot_number' => 'L-0002-'.$batch->id]);

        $this->service->generateForCompletion($workOrder);

        $this->assertSame('L-0002-'.$batch->id.'-2', MaterialLot::where('source_batch_id', $batch->id)->sole()->lot_number);
    }

    /** The type of the order's receipt: 'material_receipt' or 'product_receipt'. */
    private function receiptTypeFor(ProductType $product, ?WorkOrder $workOrder = null): string
    {
        $workOrder ??= $this->workOrder($product, 10);
        $this->service->generateForCompletion($workOrder);

        return StockDocument::where('work_order_id', $workOrder->id)
            ->whereIn('type', [StockDocument::TYPE_MATERIAL_RECEIPT, StockDocument::TYPE_PRODUCT_RECEIPT])
            ->sole()->type;
    }

    public function test_a_product_for_sale_goes_to_finished_goods_even_when_it_makes_a_material(): void
    {
        [$product, $material] = $this->forSale();
        $workOrder = $this->workOrder($product, 80);

        $this->service->generateForCompletion($workOrder);

        $receipt = StockDocument::where('work_order_id', $workOrder->id)->with('lines')->sole();
        $this->assertSame(StockDocument::TYPE_PRODUCT_RECEIPT, $receipt->type);
        $this->assertSame('FG-1', $receipt->warehouse->code);
        $this->assertSame($product->id, $receipt->lines->sole()->product_type_id);
        $this->assertEquals(80.0, (float) $receipt->lines->sole()->quantity);

        app(StockDocumentService::class)->post($receipt);
        $this->assertEquals(0.0, (float) $material->fresh()->stock_quantity);
        $this->assertEquals(80.0, (float) WarehouseStock::where('product_type_id', $product->id)->sole()->quantity);
        $this->assertSame(0, WarehouseStock::where('material_id', $material->id)->count());
    }

    public function test_the_lots_of_a_product_for_sale_are_still_traced(): void
    {
        $this->enableLotTracking();
        [$product, $material] = $this->forSale();
        $workOrder = $this->workOrder($product, 80);
        $batch = fn (int $number, float $produced, array $attributes = []) => Batch::factory()->create($attributes + [
            'work_order_id' => $workOrder->id, 'batch_number' => $number, 'produced_qty' => $produced, 'lot_number' => "L-000$number",
        ]);
        $first = $batch(1, 50);
        $second = $batch(2, 30);
        $batch(3, 0);
        $batch(4, 5, ['status' => Batch::STATUS_CANCELLED]);

        $this->service->generateForCompletion($workOrder);
        $this->assertSame([], $this->service->generateForCompletion($workOrder));

        $receipt = StockDocument::where('work_order_id', $workOrder->id)->with('lines')->sole();
        $this->assertEquals(80.0, (float) $receipt->lines->sole()->quantity);
        app(StockDocumentService::class)->post($receipt);

        $this->assertEquals(
            [[$first->id, 'L-0001', 50], [$second->id, 'L-0002', 30]],
            MaterialLot::orderBy('id')->get()->map(fn (MaterialLot $lot) => [$lot->source_batch_id, $lot->lot_number, (float) $lot->quantity_received])->all(),
        );
        // The pieces are in stock as the product, so none can be picked as the material.
        foreach (MaterialLot::all() as $lot) {
            $this->assertSame($material->id, $lot->material_id);
            $this->assertSame(MaterialLot::STATUS_RELEASED, $lot->status);
            $this->assertFalse($lot->isAvailable());
        }
    }

    public function test_a_product_for_sale_is_traced_without_a_finished_goods_warehouse(): void
    {
        $this->enableLotTracking();
        Warehouse::where('code', 'FG-1')->delete();
        [$product] = $this->forSale();
        $workOrder = $this->workOrder($product, 10);
        $batch = Batch::factory()->create(['work_order_id' => $workOrder->id, 'batch_number' => 1, 'produced_qty' => 10]);

        $this->assertSame([], $this->service->generateForCompletion($workOrder));
        $this->assertSame($batch->id, MaterialLot::sole()->source_batch_id);
    }

    public function test_a_part_is_of_the_semi_finished_type_or_used_in_a_bom(): void
    {
        [$product, $material] = $this->forSale();

        // Naming itself or being in a deleted BOM doesn't make it a part.
        BomItem::factory()->create(['process_template_id' => $material->producing_process_template_id, 'material_id' => null, 'product_type_id' => $product->id]);
        $this->usedIn(['material_id' => $material->id])->delete();
        $this->assertSame('product_receipt', $this->receiptTypeFor($product));

        // An inactive BOM does: its open orders may still need it.
        $byMaterial = $this->usedIn(['material_id' => $material->id]);
        $byMaterial->update(['is_active' => false]);
        $this->assertSame('material_receipt', $this->receiptTypeFor($product));
        $byMaterial->delete();
        $this->assertSame('product_receipt', $this->receiptTypeFor($product));

        // So does the BOM of a deleted product: its process still exists.
        $ofDeleted = $this->usedIn(['material_id' => $material->id]);
        $ofDeleted->productType->delete();
        $this->assertSame('material_receipt', $this->receiptTypeFor($product));
        $ofDeleted->delete();

        $byProduct = $this->usedIn(['material_id' => null, 'product_type_id' => $product->id]);
        $this->assertSame('material_receipt', $this->receiptTypeFor($product));
        $byProduct->delete();

        // Another process of the same product can be made with it.
        $second = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'version' => 2]);
        BomItem::factory()->create(['process_template_id' => $second->id, 'material_id' => $material->id]);
        $this->assertSame('material_receipt', $this->receiptTypeFor($product));
        $second->delete();

        foreach ([
            ['finished_good', 'Finished Product', 'product_receipt'],
            ['not_semi_finished', 'Not semi-finished', 'product_receipt'],
            ['semi_finished', 'Anything', 'material_receipt'],
            ['SEMIFINISHED', 'Anything', 'material_receipt'],
            ['SFG', 'Semi-Finished Product', 'material_receipt'],
        ] as [$code, $name, $type]) {
            $material->update(['material_type_id' => MaterialType::create(['code' => $code, 'name' => $name])->id]);
            $this->assertSame($type, $this->receiptTypeFor($product), $code);
        }
    }

    public function test_a_sub_assembly_registered_or_scanned_into_a_unit_is_a_part(): void
    {
        $serials = app(SerialTraceService::class);
        $operator = User::factory()->create();

        // Registered for this order. The API can give a finished unit its
        // material too, which doesn't make it a sub-assembly.
        [$board, $boardMaterial] = $this->forSale('BOARD');
        $order = $this->workOrder($board, 1);
        $serials->registerUnit('SN-0', ['material_id' => $boardMaterial->id, 'work_order_id' => $order->id]);
        $this->assertSame('product_receipt', $this->receiptTypeFor($board, $order));
        $order = $this->workOrder($board, 1);
        $serials->registerSubassembly('SN-1', $boardMaterial, $order, $operator);
        $this->assertSame('material_receipt', $this->receiptTypeFor($board, $order));

        // Its lot in a unit, until it is taken out as a mistake. The material
        // picked on the screen is not what was scanned.
        $unit = $serials->registerUnit('SN-2', []);
        [$cable, $cableMaterial] = $this->forSale('CABLE');
        [$housing, $housingMaterial] = $this->forSale('HOUSING');
        MaterialLot::factory()->create(['lot_number' => 'CABLE-1', 'material_id' => $cableMaterial->id]);
        $this->assertSame('product_receipt', $this->receiptTypeFor($cable));
        $component = $serials->bindComponent($unit, 'CABLE-1', $operator, ['material_id' => $housingMaterial->id]);
        $this->assertSame('material_receipt', $this->receiptTypeFor($cable));
        $this->assertSame('product_receipt', $this->receiptTypeFor($housing));
        $serials->unbindComponent($component, $operator, 'Wrong scan');
        $this->assertSame('product_receipt', $this->receiptTypeFor($cable));

        // A bare number has nothing else to go by.
        $serials->bindComponent($unit, 'H-1', $operator, ['material_id' => $housingMaterial->id]);
        $this->assertSame('material_receipt', $this->receiptTypeFor($housing));
    }

    public function test_an_installed_unit_goes_by_its_material_and_without_one_by_its_order(): void
    {
        $serials = app(SerialTraceService::class);
        $operator = User::factory()->create();
        [$drive] = $this->forSale('DRIVE');
        $order = $this->workOrder($drive, 1);
        $unit = fn (string $number, array $attributes = []) => $serials->registerUnit($number, $attributes);

        $ofOther = fn () => ['work_order_id' => WorkOrder::factory()->create()->id];
        $another = Material::factory()->create();

        // Units made on its order that are of another material, by their own or
        // the picked one, and its units in a unit of the same or no product.
        $serials->bindComponent($unit('SN-1', $ofOther()), $unit('SN-2', ['work_order_id' => $order->id, 'material_id' => $another->id])->serial_no, $operator);
        $serials->bindComponent($unit('SN-1'), $unit('SN-3', ['work_order_id' => $order->id])->serial_no, $operator, ['material_id' => $another->id]);
        $serials->bindComponent($unit('SN-4', ['work_order_id' => $this->workOrder($drive, 1)->id]), $unit('SN-5', ['work_order_id' => $order->id])->serial_no, $operator);
        $serials->bindComponent($unit('SN-6'), $unit('SN-7', ['work_order_id' => $order->id])->serial_no, $operator);
        $this->assertSame('product_receipt', $this->receiptTypeFor($drive));

        $serials->bindComponent($unit('SN-8', $ofOther()), $unit('SN-9', ['work_order_id' => $order->id])->serial_no, $operator);
        $this->assertSame('material_receipt', $this->receiptTypeFor($drive));
        $order->delete();
        $this->assertSame('material_receipt', $this->receiptTypeFor($drive));

        // The unit's own material comes before the picked one, which counts
        // when the unit has neither a material nor an order.
        [$board, $boardMaterial] = $this->forSale('BOARD');
        [$cover, $coverMaterial] = $this->forSale('COVER');
        $serials->bindComponent($unit('SN-6'), $unit('SN-10', ['material_id' => $boardMaterial->id])->serial_no, $operator, ['material_id' => $coverMaterial->id]);
        $this->assertSame('material_receipt', $this->receiptTypeFor($board));
        $this->assertSame('product_receipt', $this->receiptTypeFor($cover));
        $serials->bindComponent($unit('SN-6'), $unit('SN-11')->serial_no, $operator, ['material_id' => $coverMaterial->id]);
        $this->assertSame('material_receipt', $this->receiptTypeFor($cover));
    }

    public function test_the_frozen_bom_of_an_open_order_makes_it_a_part(): void
    {
        [$product, $material] = $this->forSale();
        $order = WorkOrder::factory()->create(['product_type_id' => ProductType::factory(), 'status' => WorkOrder::STATUS_ACCEPTED]);

        foreach ([
            ['material_id' => $material->id],
            ['component_kind' => 'product_type', 'material_id' => null, 'product_type_id' => $product->id],
            ['material_code' => $material->code],
        ] as $line) {
            $order->update(['process_snapshot' => ['bom' => [$line]], 'status' => WorkOrder::STATUS_ACCEPTED]);
            $this->assertSame('material_receipt', $this->receiptTypeFor($product), json_encode($line));

            $order->update(['status' => WorkOrder::STATUS_DONE]);
            $this->assertSame('product_receipt', $this->receiptTypeFor($product), json_encode($line));
        }

        // Other components with the same code, lines that can't be read, no BOM at
        // all, another tenant's order with the same code, and the product naming itself.
        $order->update(['process_snapshot' => ['bom' => [
            ['material_id' => $material->id + 1, 'material_code' => $material->code],
            ['component_kind' => 'product_type', 'material_id' => null, 'product_type_id' => $product->id + 1000, 'material_code' => $material->code],
            'M-1',
            [],
        ]], 'status' => WorkOrder::STATUS_ACCEPTED]);
        WorkOrder::factory()->create(['process_snapshot' => ['steps' => []]]);
        WorkOrder::factory()->create(['process_snapshot' => null]);
        WorkOrder::factory()->create(['process_snapshot' => ['bom' => [['material_code' => $material->code]]], 'tenant_id' => Tenant::factory()->create()->id]);
        $own = $this->workOrder($product, 1);
        $own->update(['process_snapshot' => ['bom' => [['product_type_id' => $product->id]]]]);
        $this->assertSame('product_receipt', $this->receiptTypeFor($product));

        // Its own order can be made with it, on another process.
        $own->update(['process_snapshot' => ['bom' => [['material_id' => $material->id]]]]);
        $this->assertSame('material_receipt', $this->receiptTypeFor($product));
    }

    public function test_an_order_is_not_received_again_when_its_product_stops_being_a_part(): void
    {
        [$product, $material] = $this->forSale();
        $template = $this->usedIn(['material_id' => $material->id]);
        $workOrder = $this->workOrder($product, 10);
        $this->service->generateForCompletion($workOrder);

        $template->delete();
        $this->assertSame([], $this->service->generateForCompletion($workOrder));
        $this->assertSame(StockDocument::TYPE_MATERIAL_RECEIPT, StockDocument::where('work_order_id', $workOrder->id)->sole()->type);

        // Nor when it makes another material now, be it a part or not.
        $material->update(['is_manufactured' => false]);
        $other = Material::factory()->manufactured($material->producing_process_template_id)->create();
        $this->assertSame([], $this->service->generateForCompletion($workOrder));
        $this->usedIn(['material_id' => $other->id]);
        $this->assertSame([], $this->service->generateForCompletion($workOrder));

        // Nor when it makes none any more.
        $other->update(['is_manufactured' => false]);
        $this->assertSame([], $this->service->generateForCompletion($workOrder));
    }

    public function test_material_returned_from_the_floor_is_not_the_orders_output(): void
    {
        $keeper = User::factory()->create();

        foreach ([[$this->forSale(), 'product_receipt'], [$this->semiFinished(), 'material_receipt']] as [[$product], $type]) {
            $workOrder = $this->workOrder($product, 10);
            app(StockDocumentService::class)->createDraft([
                'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
                'work_order_id' => $workOrder->id,
                'lines' => [['material_id' => Material::factory()->create()->id, 'quantity' => 1]],
            ], $keeper);

            $this->assertSame([$type], array_map(fn (StockDocument $document) => $document->type, $this->service->generateForCompletion($workOrder)));
            $this->assertSame([], $this->service->generateForCompletion($workOrder));
        }

        // Someone already received the output by hand, unless they cancelled it.
        [$product, $material] = $this->semiFinished('PP-2');
        $workOrder = $this->workOrder($product, 10);
        app(StockDocumentService::class)->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
            'work_order_id' => $workOrder->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 10]],
        ], $keeper);
        $this->assertSame([], $this->service->generateForCompletion($workOrder));
        app(StockDocumentService::class)->cancel(StockDocument::where('work_order_id', $workOrder->id)->sole());
        $this->assertCount(1, $this->service->generateForCompletion($workOrder));
    }
}
