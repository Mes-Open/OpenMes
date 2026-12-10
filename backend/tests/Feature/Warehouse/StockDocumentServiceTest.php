<?php

namespace Tests\Feature\Warehouse;

use App\Http\Requests\Web\Admin\StoreStockDocumentRequest;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\ProductType;
use App\Models\StockDocument;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Services\Warehouse\StockDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Posting and cancelling warehouse documents (#212) — the only path that moves
 * stock, so its arithmetic and its guards are asserted directly.
 */
class StockDocumentServiceTest extends TestCase
{
    use RefreshDatabase;

    private StockDocumentService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(StockDocumentService::class);
    }

    private function rawWarehouse(): Warehouse
    {
        return Warehouse::factory()->rawMaterial()->isDefault()->create(['code' => 'RAW-1']);
    }

    public function test_posting_a_material_issue_reduces_balances_and_writes_the_ledger(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create(['code' => 'FLOUR-01', 'stock_quantity' => 500]);

        WarehouseStock::factory()->create([
            'warehouse_id' => $warehouse->id,
            'material_id' => $material->id,
            'quantity' => 500,
        ]);

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 120.5, 'unit_of_measure' => 'kg']],
        ]);

        $this->assertTrue($document->isDraft());
        // A draft has not moved anything yet.
        $this->assertEquals(500, (float) $material->fresh()->stock_quantity);

        $this->service->post($document);

        $this->assertTrue($document->fresh()->isPosted());
        $this->assertEquals(379.5, (float) WarehouseStock::where('warehouse_id', $warehouse->id)
            ->where('material_id', $material->id)
            ->value('quantity'));
        // The global material balance follows, with an audit trail.
        $this->assertEquals(379.5, (float) $material->fresh()->stock_quantity);
        $this->assertDatabaseHas('stock_movements', [
            'material_id' => $material->id,
            'warehouse_id' => $warehouse->id,
            'movement_type' => StockMovement::TYPE_CONSUME,
            'source_type' => StockMovement::SOURCE_STOCK_DOCUMENT,
            'source_id' => $document->id,
        ]);
    }

    public function test_posting_a_product_receipt_increases_the_finished_goods_balance(): void
    {
        $warehouse = Warehouse::factory()->finishedGoods()->create(['code' => 'FG-1']);
        $product = ProductType::factory()->create(['code' => 'BREAD-01']);

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_PRODUCT_RECEIPT,
            'warehouse_id' => $warehouse->id,
            'lines' => [['product_type_id' => $product->id, 'quantity' => 240]],
        ]);

        $this->service->post($document);

        $this->assertEquals(240, (float) WarehouseStock::where('warehouse_id', $warehouse->id)
            ->where('product_type_id', $product->id)
            ->value('quantity'));
    }

    public function test_posting_a_lot_line_keeps_the_lot_and_the_warehouse_total_in_step(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create(['stock_quantity' => 100]);
        $lot = MaterialLot::factory()->create([
            'material_id' => $material->id,
            'quantity_available' => 100,
            'status' => MaterialLot::STATUS_RELEASED,
        ]);

        WarehouseStock::factory()->create([
            'warehouse_id' => $warehouse->id,
            'material_id' => $material->id,
            'material_lot_id' => $lot->id,
            'quantity' => 100,
        ]);
        WarehouseStock::factory()->create([
            'warehouse_id' => $warehouse->id,
            'material_id' => $material->id,
            'quantity' => 100,
        ]);

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'material_lot_id' => $lot->id, 'quantity' => 100]],
        ]);

        $this->service->post($document);

        // Both the lot row and the warehouse total drop; the drained lot is consumed.
        $this->assertEquals(0, (float) WarehouseStock::where('material_lot_id', $lot->id)->value('quantity'));
        $this->assertEquals(0, (float) WarehouseStock::where('warehouse_id', $warehouse->id)
            ->where('material_id', $material->id)
            ->whereNull('material_lot_id')
            ->value('quantity'));
        $this->assertEquals(0, (float) $lot->fresh()->quantity_available);
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->fresh()->status);
    }

    public function test_cancelling_a_posted_document_reverses_every_effect(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create(['stock_quantity' => 500]);

        WarehouseStock::factory()->create([
            'warehouse_id' => $warehouse->id,
            'material_id' => $material->id,
            'quantity' => 500,
        ]);

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 200]],
        ]);

        $this->service->post($document);
        $this->service->cancel($document->fresh());

        $this->assertSame(StockDocument::STATUS_CANCELLED, $document->fresh()->status);
        $this->assertEquals(500, (float) WarehouseStock::where('warehouse_id', $warehouse->id)
            ->where('material_id', $material->id)
            ->value('quantity'));
        $this->assertEquals(500, (float) $material->fresh()->stock_quantity);
        // Reversal is booked, not erased: two movements, netting to zero.
        $this->assertSame(2, StockMovement::where('source_id', $document->id)->count());
        $this->assertEquals(0, (float) StockMovement::where('source_id', $document->id)->sum('quantity'));
    }

    public function test_cancelling_a_draft_does_not_touch_stock(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create(['stock_quantity' => 50]);

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 10]],
        ]);

        $this->service->cancel($document);

        $this->assertEquals(50, (float) $material->fresh()->stock_quantity);
        $this->assertSame(0, StockMovement::count());
    }

    public function test_posting_twice_does_not_double_count(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create(['stock_quantity' => 100]);

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 30]],
        ]);

        $this->service->post($document);
        $this->service->post($document->fresh());

        $this->assertEquals(70, (float) $material->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::count());
    }

    public function test_a_cancelled_document_cannot_be_posted(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create();

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 5]],
        ]);

        $this->service->cancel($document);

        $this->expectException(ValidationException::class);
        $this->service->post($document->fresh());
    }

    public function test_a_document_cannot_be_posted_to_a_warehouse_of_the_wrong_kind(): void
    {
        $finishedGoods = Warehouse::factory()->finishedGoods()->create();
        $material = Material::factory()->create();

        $this->expectException(ValidationException::class);

        $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $finishedGoods->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 1]],
        ]);
    }

    public function test_creating_a_draft_without_lines_is_rejected(): void
    {
        $this->rawWarehouse();

        $this->expectException(ValidationException::class);

        $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'lines' => [],
        ]);
    }

    public function test_a_draft_falls_back_to_the_default_warehouse_for_its_kind(): void
    {
        $raw = $this->rawWarehouse();
        Warehouse::factory()->finishedGoods()->isDefault()->create();
        $material = Material::factory()->create();

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'lines' => [['material_id' => $material->id, 'quantity' => 1]],
        ]);

        $this->assertSame($raw->id, $document->warehouse_id);
    }

    public function test_posting_respects_the_block_negative_stock_setting(): void
    {
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'block_negative_stock'],
            ['value' => json_encode(true)],
        );

        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create(['code' => 'FLOUR-01', 'stock_quantity' => 10]);

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 50]],
        ]);

        try {
            $this->service->post($document);
            $this->fail('Posting below zero should have been blocked.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('FLOUR-01', collect($e->errors())->flatten()->implode(' '));
        }

        // The whole posting rolled back — no partial balance, still a draft.
        $this->assertEquals(10, (float) $material->fresh()->stock_quantity);
        $this->assertTrue($document->fresh()->isDraft());
    }

    /**
     * The plant can hold plenty of a material while the store this document issues
     * from holds none of it — either view being short has to stop the posting.
     */
    public function test_posting_is_blocked_when_the_warehouse_is_short_but_the_plant_is_not(): void
    {
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'block_negative_stock'],
            ['value' => json_encode(true)],
        );

        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create(['code' => 'FLOUR-02', 'stock_quantity' => 1000]);

        // Plenty in the plant, 5 in this store.
        \App\Models\WarehouseStock::factory()->create([
            'warehouse_id' => $warehouse->id,
            'material_id' => $material->id,
            'quantity' => 5,
        ]);

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 50]],
        ]);

        try {
            $this->service->post($document);
            $this->fail('Posting below the warehouse balance should have been blocked.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('FLOUR-02', collect($e->errors())->flatten()->implode(' '));
        }

        // Nothing moved: not the location balance, not the plant-wide quantity.
        $this->assertEquals(5.0, (float) \App\Models\WarehouseStock::where([
            'warehouse_id' => $warehouse->id,
            'material_id' => $material->id,
            'material_lot_id' => null,
        ])->value('quantity'));
        $this->assertEquals(1000.0, (float) $material->fresh()->stock_quantity);
        $this->assertTrue($document->fresh()->isDraft());
    }

    public function test_document_numbers_are_sequential_per_type_and_year(): void
    {
        $this->rawWarehouse();
        $material = Material::factory()->create();

        $first = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'lines' => [['material_id' => $material->id, 'quantity' => 1]],
        ]);
        $second = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'lines' => [['material_id' => $material->id, 'quantity' => 1]],
        ]);

        $year = now()->year;
        $this->assertSame("MI/{$year}/0001", $first->document_no);
        $this->assertSame("MI/{$year}/0002", $second->document_no);
    }

    public function test_a_product_line_on_a_material_document_is_dropped(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create();
        $product = ProductType::factory()->create();

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [[
                'material_id' => $material->id,
                // Smuggled in from a hand-built payload — must not reach the row.
                'product_type_id' => $product->id,
                'quantity' => 5,
            ]],
        ]);

        $this->assertNull($document->lines->first()->product_type_id);
        $this->assertSame($material->id, $document->lines->first()->material_id);
    }

    public function test_soft_deleting_a_document_cascades_to_its_lines(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create();

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 5]],
        ]);
        $lineId = $document->lines->first()->id;

        $document->delete();

        $this->assertSoftDeleted('stock_documents', ['id' => $document->id]);
        $this->assertSoftDeleted('stock_document_lines', ['id' => $lineId]);

        $document->restore();

        $this->assertDatabaseHas('stock_document_lines', ['id' => $lineId, 'deleted_at' => null]);
    }

    public function test_a_lot_belonging_to_another_material_is_left_alone(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create(['stock_quantity' => 100]);
        $otherMaterial = Material::factory()->create();
        $foreignLot = MaterialLot::factory()->create([
            'material_id' => $otherMaterial->id,
            'quantity_available' => 500,
            'status' => MaterialLot::STATUS_RELEASED,
        ]);

        // The form request rejects this pairing; a payload assembled elsewhere must
        // not be able to draw down an unrelated lot either.
        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [[
                'material_id' => $material->id,
                'material_lot_id' => $foreignLot->id,
                'quantity' => 40,
            ]],
        ]);

        $this->service->post($document);

        $this->assertEquals(500, (float) $foreignLot->fresh()->quantity_available);
        // The material's own stock still moved — only the foreign lot was spared.
        $this->assertEquals(60, (float) $material->fresh()->stock_quantity);
    }

    public function test_document_numbers_survive_a_collision(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create();

        // Squat on the number the next create would generate.
        $year = now()->year;
        StockDocument::factory()->create([
            'document_no' => "MI/{$year}/0001",
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
        ]);

        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'quantity' => 1]],
        ]);

        $this->assertSame("MI/{$year}/0002", $document->document_no);
    }

    public function test_a_balance_row_must_name_exactly_one_item(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create();
        $product = ProductType::factory()->create();

        // Both set: one view would count it, another would miss it.
        $this->expectException(\InvalidArgumentException::class);

        WarehouseStock::create([
            'warehouse_id' => $warehouse->id,
            'material_id' => $material->id,
            'product_type_id' => $product->id,
            'quantity' => 1,
        ]);
    }

    public function test_a_balance_row_must_name_at_least_one_item(): void
    {
        $warehouse = $this->rawWarehouse();

        $this->expectException(\InvalidArgumentException::class);

        WarehouseStock::create(['warehouse_id' => $warehouse->id, 'quantity' => 1]);
    }

    public function test_a_lot_balance_row_must_carry_its_material(): void
    {
        $warehouse = $this->rawWarehouse();
        $lot = MaterialLot::factory()->create();

        $this->expectException(\InvalidArgumentException::class);

        WarehouseStock::create([
            'warehouse_id' => $warehouse->id,
            'material_lot_id' => $lot->id,
            'quantity' => 1,
        ]);
    }

    // ── Lots named only by their number (the document form sends a typed lot number) ──

    private function trackLots(bool $on = true): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'lot_tracking_enabled'], ['value' => json_encode($on)]);
    }

    private function lotTrackedMaterial(string $code = 'VALVE-01'): Material
    {
        $this->trackLots();

        return Material::factory()->create(['code' => $code, 'tracking_type' => 'batch', 'unit_of_measure' => 'kpl', 'stock_quantity' => 0]);
    }

    private function receiptOf(Material $material, string $lotNumber, float $quantity, Warehouse $warehouse): StockDocument
    {
        return $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'lot_number' => $lotNumber, 'quantity' => $quantity]],
        ]);
    }

    public function test_a_receipt_with_a_new_lot_number_creates_that_lot(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = $this->lotTrackedMaterial();

        $document = $this->receiptOf($material, 'VALVE-D1', 2, $warehouse);
        $this->assertSame(0, MaterialLot::where('lot_number', 'VALVE-D1')->count(), 'a draft creates no lot');

        $this->service->post($document);

        // Before the fix the plant stock rose by 2 while no lot existed, so the
        // operator had nothing to pick and the stock no longer matched its lots.
        $lot = MaterialLot::where('lot_number', 'VALVE-D1')->sole();
        $this->assertSame($material->id, $lot->material_id);
        $this->assertSame($warehouse->id, $lot->warehouse_id);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $lot->status);
        $this->assertEquals(2, (float) $lot->quantity_received);
        $this->assertEquals(2, (float) $lot->quantity_available);
        $this->assertEquals(2, (float) $material->fresh()->stock_quantity);
        $this->assertEquals(2, (float) WarehouseStock::where('material_lot_id', $lot->id)->value('quantity'));
        $this->assertSame($lot->id, $document->lines()->sole()->material_lot_id);
    }

    public function test_a_receipt_with_an_existing_lot_number_fills_that_lot(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = $this->lotTrackedMaterial();
        // Registered by hand first: the lot form adds a lot without adding stock.
        $lot = MaterialLot::factory()->create([
            'material_id' => $material->id, 'lot_number' => 'VALVE-D2',
            'quantity_received' => 1, 'quantity_available' => 0, 'status' => MaterialLot::STATUS_RELEASED,
        ]);

        $this->service->post($this->receiptOf($material, 'VALVE-D2', 1, $warehouse));

        $this->assertSame(1, MaterialLot::where('lot_number', 'VALVE-D2')->count());
        $this->assertEquals(1, (float) $lot->fresh()->quantity_available);
        // Registered with this delivery already counted: the receipt does not count it twice.
        $this->assertEquals(1, (float) $lot->fresh()->quantity_received);
        $this->assertEquals(1, (float) WarehouseStock::where('material_lot_id', $lot->id)->value('quantity'));
    }

    public function test_cancelling_a_receipt_takes_the_quantity_back_off_the_lot_it_created(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = $this->lotTrackedMaterial();
        $document = $this->receiptOf($material, 'VALVE-D3', 3, $warehouse);
        $this->service->post($document);

        $this->service->cancel($document->fresh());

        $lot = MaterialLot::where('lot_number', 'VALVE-D3')->sole();
        $this->assertEquals(0, (float) $lot->quantity_available);
        $this->assertEquals(0, (float) $material->fresh()->stock_quantity);
        $this->assertEquals(0, (float) WarehouseStock::where('material_lot_id', $lot->id)->value('quantity'));
    }

    public function test_a_lot_number_of_another_material_is_refused(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = $this->lotTrackedMaterial();
        $other = $this->lotTrackedMaterial('GASKET-01');
        MaterialLot::factory()->create(['material_id' => $other->id, 'lot_number' => 'SHARED-1', 'quantity_available' => 5]);
        $document = $this->receiptOf($material, 'SHARED-1', 2, $warehouse);

        try {
            $this->service->post($document);
            $this->fail('Posting a lot number that belongs to another material must be refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('SHARED-1', $e->getMessage());
        }

        $this->assertTrue($document->fresh()->isDraft());
        $this->assertEquals(0, (float) $material->fresh()->stock_quantity);
        $this->assertEquals(5, (float) MaterialLot::where('lot_number', 'SHARED-1')->value('quantity_available'));
    }

    public function test_an_issue_naming_a_lot_that_does_not_exist_is_refused(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = $this->lotTrackedMaterial();
        $material->update(['stock_quantity' => 10]);
        WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'quantity' => 10]);
        $document = $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'lot_number' => 'NO-SUCH-LOT', 'quantity' => 2]],
        ]);

        $this->expectException(ValidationException::class);
        try {
            $this->service->post($document);
        } finally {
            $this->assertEquals(10, (float) $material->fresh()->stock_quantity);
            $this->assertSame(0, MaterialLot::where('lot_number', 'NO-SUCH-LOT')->count());
        }
    }

    public function test_a_lot_number_on_a_material_without_lots_stays_a_note(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = Material::factory()->create(['tracking_type' => 'none', 'stock_quantity' => 0]);

        $document = $this->receiptOf($material, 'SUPPLIER-REF-7', 4, $warehouse);
        $this->service->post($document);

        $this->assertSame(0, MaterialLot::where('lot_number', 'SUPPLIER-REF-7')->count());
        $this->assertNull($document->lines()->sole()->material_lot_id);
        $this->assertEquals(4, (float) $material->fresh()->stock_quantity);
    }

    /** The form request the warehouse document form posts through. */
    private function validateForm(array $data): array
    {
        $request = StoreStockDocumentRequest::create('/', 'POST', $data);
        $request->setContainer(app())->setRedirector(app('redirect'));

        try {
            $request->validateResolved();

            return [];
        } catch (ValidationException $e) {
            return $e->errors();
        }
    }

    public function test_the_form_refuses_a_lot_number_of_another_material_before_a_draft_exists(): void
    {
        $this->rawWarehouse();
        $material = $this->lotTrackedMaterial();
        $other = $this->lotTrackedMaterial('GASKET-01');
        MaterialLot::factory()->create(['material_id' => $other->id, 'lot_number' => 'SHARED-1']);

        $errors = $this->validateForm([
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
            'lines' => [['material_id' => $material->id, 'lot_number' => 'SHARED-1', 'quantity' => 1]],
        ]);

        $this->assertArrayHasKey('lines.0.lot_number', $errors);
    }

    public function test_the_form_refuses_an_issue_of_an_unknown_lot_of_a_lot_tracked_material(): void
    {
        $this->rawWarehouse();
        $material = $this->lotTrackedMaterial();

        $issue = $this->validateForm([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'lines' => [['material_id' => $material->id, 'lot_number' => 'NO-SUCH-LOT', 'quantity' => 1]],
        ]);
        $receipt = $this->validateForm([
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
            'lines' => [['material_id' => $material->id, 'lot_number' => 'NEW-LOT', 'quantity' => 1]],
        ]);

        $this->assertArrayHasKey('lines.0.lot_number', $issue);
        $this->assertSame([], $receipt, 'a receipt may bring a new lot');
    }

    public function test_with_lot_tracking_off_a_lot_number_stays_a_note(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = $this->lotTrackedMaterial();
        $this->trackLots(false);

        $document = $this->receiptOf($material, 'VALVE-OFF', 2, $warehouse);
        $this->service->post($document);

        $this->assertSame(0, MaterialLot::where('lot_number', 'VALVE-OFF')->count());
        $this->assertNull($document->lines()->sole()->material_lot_id);
        $this->assertEquals(2, (float) $material->fresh()->stock_quantity);
    }

    public function test_a_material_without_lots_keeps_a_number_another_material_uses_for_a_lot(): void
    {
        $warehouse = $this->rawWarehouse();
        $tracked = $this->lotTrackedMaterial();
        MaterialLot::factory()->create(['material_id' => $tracked->id, 'lot_number' => 'ABC']);
        $plain = Material::factory()->create(['tracking_type' => 'none', 'stock_quantity' => 0]);

        $errors = $this->validateForm([
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
            'lines' => [['material_id' => $plain->id, 'lot_number' => 'ABC', 'quantity' => 1]],
        ]);
        $document = $this->receiptOf($plain, 'ABC', 1, $warehouse);
        $this->service->post($document);

        $this->assertSame([], $errors);
        $this->assertNull($document->lines()->sole()->material_lot_id);
        $this->assertEquals(1, (float) $plain->fresh()->stock_quantity);
    }

    /** A lot-tracked material holding $quantity in one released lot at the warehouse. */
    private function stockedLot(Warehouse $warehouse, float $quantity, array $lot = []): array
    {
        $material = $this->lotTrackedMaterial();
        $material->update(['stock_quantity' => $quantity]);
        $lot = MaterialLot::factory()->create([
            'material_id' => $material->id, 'lot_number' => 'VALVE-S1', 'warehouse_id' => $warehouse->id,
            'quantity_received' => $quantity, 'quantity_available' => $quantity, 'status' => MaterialLot::STATUS_RELEASED,
            ...$lot,
        ]);
        WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'material_lot_id' => $lot->id, 'quantity' => $quantity]);
        WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'quantity' => $quantity]);

        return [$material, $lot];
    }

    private function issueOf(Material $material, string $lotNumber, float $quantity, Warehouse $warehouse): StockDocument
    {
        return $this->service->createDraft([
            'type' => StockDocument::TYPE_MATERIAL_ISSUE,
            'warehouse_id' => $warehouse->id,
            'lines' => [['material_id' => $material->id, 'lot_number' => $lotNumber, 'quantity' => $quantity]],
        ]);
    }

    public function test_an_issue_naming_a_released_lot_draws_that_lot_down(): void
    {
        $warehouse = $this->rawWarehouse();
        [$material, $lot] = $this->stockedLot($warehouse, 5);

        $this->service->post($this->issueOf($material, 'VALVE-S1', 2, $warehouse));

        $this->assertEquals(3, (float) $lot->fresh()->quantity_available);
        $this->assertEquals(3, (float) WarehouseStock::where('material_lot_id', $lot->id)->value('quantity'));
        $this->assertEquals(3, (float) $material->fresh()->stock_quantity);
    }

    private function assertIssueRefused(Material $material, MaterialLot $lot, float $quantity, Warehouse $warehouse, string $message): void
    {
        $document = $this->issueOf($material, $lot->lot_number, $quantity, $warehouse);
        $before = (float) $lot->fresh()->quantity_available;

        try {
            $this->service->post($document);
            $this->fail('The issue should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertTrue($document->fresh()->isDraft());
        $this->assertEquals($before, (float) $lot->fresh()->quantity_available);
    }

    public function test_an_issue_of_a_lot_in_quarantine_is_refused(): void
    {
        $warehouse = $this->rawWarehouse();
        [$material, $lot] = $this->stockedLot($warehouse, 5, ['status' => MaterialLot::STATUS_QUARANTINE]);

        $this->assertIssueRefused($material, $lot, 1, $warehouse, 'is not released');
    }

    public function test_an_issue_of_more_than_the_lot_holds_is_refused(): void
    {
        $warehouse = $this->rawWarehouse();
        [$material, $lot] = $this->stockedLot($warehouse, 5);
        // The plant holds more of the material than this one lot does.
        $material->update(['stock_quantity' => 100]);
        WarehouseStock::where('material_id', $material->id)->whereNull('material_lot_id')->update(['quantity' => 100]);

        $this->assertIssueRefused($material, $lot, 50, $warehouse, 'holds only 5');
    }

    public function test_an_issue_of_a_lot_stored_in_another_warehouse_is_refused(): void
    {
        $here = $this->rawWarehouse();
        $there = Warehouse::factory()->rawMaterial()->create(['code' => 'RAW-2']);
        [$material, $lot] = $this->stockedLot($there, 5);
        WarehouseStock::factory()->create(['warehouse_id' => $here->id, 'material_id' => $material->id, 'quantity' => 5]);

        $this->assertIssueRefused($material, $lot, 1, $here, 'another warehouse');
    }

    public function test_the_form_refuses_one_new_lot_number_for_two_materials(): void
    {
        $this->rawWarehouse();
        $first = $this->lotTrackedMaterial();
        $second = $this->lotTrackedMaterial('GASKET-01');

        $errors = $this->validateForm([
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
            'lines' => [
                ['material_id' => $first->id, 'lot_number' => 'NEW-1', 'quantity' => 1],
                ['material_id' => $second->id, 'lot_number' => 'NEW-1', 'quantity' => 1],
            ],
        ]);

        $this->assertArrayHasKey('lines.1.lot_number', $errors);
        $this->assertArrayNotHasKey('lines.0.lot_number', $errors);
    }

    public function test_a_second_delivery_into_a_lot_raises_what_the_lot_received(): void
    {
        $warehouse = $this->rawWarehouse();
        [$material, $lot] = $this->stockedLot($warehouse, 5);

        $this->service->post($this->receiptOf($material, 'VALVE-S1', 2, $warehouse));

        // It held all 5 it was received with; 2 more arrived under the same number.
        // Left at 5, the lot would hold more than it ever received, which reads as
        // consumption to the lot page and to deletion.
        $this->assertEquals(7, (float) $lot->fresh()->quantity_available);
        $this->assertEquals(7, (float) $lot->fresh()->quantity_received);
    }

    public function test_an_issue_of_more_than_the_lot_holds_in_this_warehouse_is_refused(): void
    {
        $here = $this->rawWarehouse();
        $there = Warehouse::factory()->rawMaterial()->create(['code' => 'RAW-2']);
        // 3 of the lot here and 2 in the other warehouse: 5 in the plant.
        [$material, $lot] = $this->stockedLot($here, 3, ['quantity_received' => 5, 'quantity_available' => 5]);
        $material->update(['stock_quantity' => 5]);
        WarehouseStock::factory()->create(['warehouse_id' => $there->id, 'material_id' => $material->id, 'material_lot_id' => $lot->id, 'quantity' => 2]);
        WarehouseStock::factory()->create(['warehouse_id' => $there->id, 'material_id' => $material->id, 'quantity' => 2]);
        // This warehouse holds enough of the material, in other lots.
        WarehouseStock::where('warehouse_id', $here->id)->where('material_id', $material->id)
            ->whereNull('material_lot_id')->update(['quantity' => 10]);

        $this->assertIssueRefused($material, $lot, 4, $here, 'holds only 3 at RAW-1');

        $this->service->post($this->issueOf($material, 'VALVE-S1', 3, $here));
        $this->assertEquals(0, (float) WarehouseStock::where('warehouse_id', $here->id)->where('material_lot_id', $lot->id)->value('quantity'));
        $this->assertEquals(2, (float) $lot->fresh()->quantity_available);
    }

    public function test_an_issue_of_a_lot_with_no_warehouse_balance_follows_the_lot_warehouse(): void
    {
        // A lot from before per-warehouse lot stock: no balance row names it.
        $warehouse = $this->rawWarehouse();
        $material = $this->lotTrackedMaterial();
        $material->update(['stock_quantity' => 5]);
        WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'quantity' => 5]);
        $lot = MaterialLot::factory()->create([
            'material_id' => $material->id, 'lot_number' => 'OLD-1', 'warehouse_id' => null,
            'quantity_received' => 5, 'quantity_available' => 5, 'status' => MaterialLot::STATUS_RELEASED,
        ]);

        $this->service->post($this->issueOf($material, 'OLD-1', 2, $warehouse));
        // The first issue leaves a negative lot row behind; the rest of the lot is
        // still unaccounted for by any warehouse, and still issuable here.
        $this->service->post($this->issueOf($material, 'OLD-1', 3, $warehouse));

        $this->assertEquals(0, (float) $lot->fresh()->quantity_available);
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->fresh()->status);
    }

    public function test_a_failed_lot_creation_says_so(): void
    {
        $warehouse = $this->rawWarehouse();
        $material = $this->lotTrackedMaterial();
        $document = $this->receiptOf($material, 'VALVE-RACE', 2, $warehouse);
        // A concurrent posting won the insert, and its lot cannot be read back.
        MaterialLot::creating(fn () => throw new \Illuminate\Database\UniqueConstraintViolationException(
            'sqlite', 'insert into material_lots', [], new \PDOException('duplicate'),
        ));

        try {
            $this->service->post($document);
            $this->fail('The posting should have been refused.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Could not create lot VALVE-RACE', $e->getMessage());
        }

        $this->assertTrue($document->fresh()->isDraft());
    }

    public function test_the_form_reports_a_lot_number_that_is_not_text(): void
    {
        $this->rawWarehouse();
        $material = $this->lotTrackedMaterial();

        $errors = $this->validateForm([
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
            'lines' => [
                ['material_id' => $material->id, 'lot_number' => ['A', 'B'], 'quantity' => 1],
                'not-a-line',
                ['material_id' => [$material->id], 'material_lot_id' => [1], 'quantity' => 1],
            ],
        ]);

        $this->assertArrayHasKey('lines.0.lot_number', $errors);
        $this->assertArrayHasKey('lines.1.quantity', $errors);
        $this->assertArrayHasKey('lines.2.material_id', $errors);
        $this->assertArrayHasKey('lines.2.material_lot_id', $errors);
    }

    public function test_unplaced_lot_stock_once_issued_cannot_be_issued_again_elsewhere(): void
    {
        // A lot from before per-warehouse lot stock (3, placed nowhere) that later got
        // a receipt of 5 at the first warehouse.
        $first = $this->rawWarehouse();
        $second = Warehouse::factory()->rawMaterial()->create(['code' => 'RAW-2']);
        $third = Warehouse::factory()->rawMaterial()->create(['code' => 'RAW-3']);
        $material = $this->lotTrackedMaterial();
        $material->update(['stock_quantity' => 8]);
        $lot = MaterialLot::factory()->create([
            'material_id' => $material->id, 'lot_number' => 'OLD-2', 'warehouse_id' => null,
            'quantity_received' => 3, 'quantity_available' => 3, 'status' => MaterialLot::STATUS_RELEASED,
        ]);
        foreach ([$second, $third] as $warehouse) {
            WarehouseStock::factory()->create(['warehouse_id' => $warehouse->id, 'material_id' => $material->id, 'quantity' => 3]);
        }
        $this->service->post($this->receiptOf($material, 'OLD-2', 5, $first));

        // The 3 placed nowhere may come out of the second warehouse …
        $this->service->post($this->issueOf($material, 'OLD-2', 3, $second));
        $this->assertEquals(5, (float) $lot->fresh()->quantity_available);

        // … but what is left sits in the first one, not in the third.
        $this->assertIssueRefused($material, $lot, 3, $third, 'another warehouse');
        $this->assertIssueRefused($material, $lot, 1, $second, 'another warehouse');
    }
}
