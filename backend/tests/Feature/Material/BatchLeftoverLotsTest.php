<?php

namespace Tests\Feature\Material;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\BatchStepLotConsumption;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Models\MaterialType;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Services\Erp\MaterialLotImportService;
use App\Services\Material\MaterialAllocationService;
use App\Services\Warehouse\WorkOrderStockDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What a finished batch did not use goes back to its lots as well as to stock,
 * and only what it used is traced and released.
 */
class BatchLeftoverLotsTest extends TestCase
{
    use RefreshDatabase;

    private MaterialAllocationService $allocations;

    private Material $steel;

    private WorkOrder $order;

    private Batch $batch;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('system_settings')->updateOrInsert(['key' => 'lot_tracking_enabled'], ['value' => 'true']);
        $this->allocations = app(MaterialAllocationService::class);
        $this->steel = Material::factory()->create([
            'code' => 'STEEL', 'material_type_id' => MaterialType::factory()->create()->id,
            'stock_quantity' => 10, 'reserved_quantity' => 0,
        ]);
        // A batch of four takes 4 of the 10 kg: all of lot A and 3 of lot B.
        $this->order = WorkOrder::factory()->create([
            'planned_qty' => 4, 'produced_qty' => 4, 'status' => WorkOrder::STATUS_IN_PROGRESS, 'planned_start_at' => null,
            'process_snapshot' => ['bom' => [['material_id' => $this->steel->id, 'quantity_per_unit' => 1, 'scrap_percentage' => 0]]],
        ]);
        $this->batch = Batch::factory()->create(['work_order_id' => $this->order->id, 'target_qty' => 4, 'status' => Batch::STATUS_IN_PROGRESS]);
    }

    /** Both lots, each in a warehouse of its own when these are kept. */
    private function allocate(bool $warehouses = false): MaterialAllocation
    {
        foreach (['A' => [1, '2027-01-01'], 'B' => [9, '2027-06-01']] as $number => [$quantity, $expires]) {
            $lot = MaterialLot::factory()->create([
                'material_id' => $this->steel->id, 'lot_number' => $number, 'status' => MaterialLot::STATUS_RELEASED,
                'quantity_received' => $quantity, 'quantity_available' => $quantity, 'expiry_date' => $expires,
            ]);
            if ($warehouses) {
                $store = Warehouse::create(['code' => "W-{$number}", 'name' => $number, 'kind' => Warehouse::KIND_RAW_MATERIAL, 'is_active' => true, 'is_default' => $number === 'A']);
                $lot->update(['warehouse_id' => $store->id]);
                foreach ([null, $lot->id] as $lotId) {
                    WarehouseStock::create(['warehouse_id' => $store->id, 'material_id' => $this->steel->id, 'material_lot_id' => $lotId, 'quantity' => $quantity]);
                }
            }
        }
        $step = BatchStep::factory()->create(['batch_id' => $this->batch->id, 'step_number' => 1, 'workstation_id' => null]);
        $this->allocations->allocateForBatch($this->batch, User::factory()->create(), attributeStepId: $step->id);
        $this->assertSame(['A' => 0.0, 'B' => 6.0], $this->lots());

        return MaterialAllocation::sole();
    }

    private function finish(): void
    {
        $this->allocations->consumeForBatch($this->batch);
        $this->batch->update(['status' => Batch::STATUS_DONE]);
    }

    /** @return array<string, float> what is left in each lot */
    private function lots(): array
    {
        return MaterialLot::orderBy('lot_number')->pluck('quantity_available', 'lot_number')->map(fn ($qty) => (float) $qty)->all();
    }

    /** @return array<string, float> what each lot is traced as used */
    private function traced(): array
    {
        return BatchStepLotConsumption::with('materialLot')->get()->sortBy('materialLot.lot_number')
            ->mapWithKeys(fn ($row) => [$row->materialLot->lot_number => (float) $row->quantity_consumed])->all();
    }

    public function test_what_was_not_used_goes_back_to_its_lots_and_is_not_traced(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 1, 1);

        $this->finish();

        $this->assertEqualsWithDelta(8, (float) $this->steel->fresh()->stock_quantity, 0.0001);
        $this->assertSame(['A' => 0.5, 'B' => 7.5], $this->lots());
        $this->assertSame(['A' => 0.5, 'B' => 1.5], $this->traced());
        // It had run out, and can be picked again.
        $this->assertSame(MaterialLot::STATUS_RELEASED, MaterialLot::firstWhere('lot_number', 'A')->status);
    }

    public function test_without_a_record_all_of_it_was_used(): void
    {
        $this->allocate();

        $this->finish();

        $this->assertSame(['A' => 0.0, 'B' => 6.0], $this->lots());
        $this->assertSame(['A' => 1.0, 'B' => 3.0], $this->traced());
        $this->assertSame(MaterialLot::STATUS_CONSUMED, MaterialLot::firstWhere('lot_number', 'A')->status);
    }

    public function test_using_more_than_was_picked_returns_nothing(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 5);

        $this->finish();

        $this->assertSame(['A' => 0.0, 'B' => 6.0], $this->lots());
        $this->assertSame(['A' => 1.0, 'B' => 3.0], $this->traced());
    }

    public function test_when_none_was_used_all_of_it_goes_back_and_no_lot_is_traced(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 0);

        $this->finish();

        $this->assertSame(['A' => 1.0, 'B' => 9.0], $this->lots());
        $this->assertSame([], $this->traced());
        $this->assertSame(MaterialAllocation::STATUS_CONSUMED, MaterialAllocation::sole()->status);
    }

    public function test_a_lot_blocked_meanwhile_gets_its_material_back_but_stays_blocked(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 0);
        MaterialLot::where('lot_number', 'A')->update(['status' => MaterialLot::STATUS_QUARANTINE]);

        $this->finish();

        $this->assertSame(['A' => 1.0, 'B' => 9.0], $this->lots());
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, MaterialLot::firstWhere('lot_number', 'A')->status);
    }

    public function test_lots_and_their_warehouse_balances_agree(): void
    {
        $this->allocations->recordConsumption($this->allocate(warehouses: true), 2);

        $this->finish();

        foreach (MaterialLot::all() as $lot) {
            $this->assertEqualsWithDelta((float) $lot->quantity_available, (float) WarehouseStock::where('material_lot_id', $lot->id)->sole()->quantity, 0.001, $lot->lot_number);
        }
        $this->assertEqualsWithDelta(8, (float) WarehouseStock::whereNull('material_lot_id')->sum('quantity'), 0.001);
        $this->assertEqualsWithDelta(8, (float) $this->steel->fresh()->stock_quantity, 0.0001);
    }

    public function test_the_release_lists_only_what_was_used_from_each_lot(): void
    {
        $this->allocations->recordConsumption($this->allocate(warehouses: true), 2);
        $this->finish();

        $lines = app(WorkOrderStockDocumentService::class)->generateMaterialIssue($this->order)->lines;

        $this->assertSame(['A' => 0.5, 'B' => 1.5], $lines->sortBy('lot_number')->mapWithKeys(fn ($line) => [$line->lot_number => (float) $line->quantity])->all());
        $this->assertTrue($lines->every(fn ($line) => $line->booked_at_source));
    }

    public function test_a_lot_list_from_the_erp_ends_at_the_same_quantities(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 2);
        $this->finish();
        $expected = $this->lots();

        $report = app(MaterialLotImportService::class)->import([
            ['lot_number' => 'A', 'material_code' => 'STEEL', 'quantity_available' => 1],
            ['lot_number' => 'B', 'material_code' => 'STEEL', 'quantity_available' => 9],
        ]);

        $this->assertSame([], $report['errors']);
        $this->assertSame($expected, $this->lots());
    }
}
