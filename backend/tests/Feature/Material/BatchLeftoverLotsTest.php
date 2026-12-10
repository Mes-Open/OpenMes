<?php

namespace Tests\Feature\Material;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\BatchStepLotConsumption;
use App\Models\BomItem;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Models\MaterialType;
use App\Models\ProcessTemplate;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Services\Erp\MaterialLotImportService;
use App\Services\Material\MaterialAllocationService;
use App\Services\Material\MaterialReclassificationService;
use App\Services\Quality\MaterialHoldService;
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

    public function test_the_release_leaves_out_what_was_recorded_as_not_used_at_all(): void
    {
        $this->allocations->recordConsumption($this->allocate(warehouses: true), 0);
        $paint = Material::factory()->create(['unit_of_measure' => 'l']);
        $template = ProcessTemplate::factory()->create(['product_type_id' => $this->order->product_type_id, 'is_active' => true, 'version' => 99]);
        foreach ([$this->steel, $paint] as $material) {
            BomItem::create(['process_template_id' => $template->id, 'material_id' => $material->id, 'quantity_per_unit' => 1, 'scrap_percentage' => 0]);
        }
        $this->finish();

        // Nobody allocated the paint, so the BOM stands in for it as before.
        $lines = app(WorkOrderStockDocumentService::class)->generateMaterialIssue($this->order)->lines;
        $this->assertSame([[$paint->id, 4.0, false]], $lines->map(fn ($line) => [$line->material_id, (float) $line->quantity, $line->booked_at_source])->all());
    }

    public function test_a_used_up_lot_can_be_held_while_a_batch_may_give_some_back(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 0);
        $lot = MaterialLot::firstWhere('lot_number', 'A');
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->status);
        $holds = app(MaterialHoldService::class);
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $admin = User::factory()->create()->assignRole('Admin');
        $holdable = fn () => collect($this->actingAs($admin)->get(route('admin.material-lots.index'))->viewData('page')['props']['holdable'])->all();
        $this->assertSame([$lot->id], $holdable());

        $holds->hold($lot, 'Contaminated', User::factory()->create());
        $this->assertSame([], $holdable());
        $this->finish();

        $this->assertSame(['A' => 1.0, 'B' => 9.0], $this->lots());
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $lot->fresh()->status);

        // With no batch left to give any back, there is nothing to hold.
        $lot->update(['status' => MaterialLot::STATUS_CONSUMED, 'quantity_available' => 0]);
        $this->expectException(\DomainException::class);
        $holds->hold($lot->fresh(), 'Contaminated', User::factory()->create());
    }

    public function test_a_lot_released_from_hold_is_used_up_again_if_nothing_came_back(): void
    {
        $this->allocate();
        $lot = MaterialLot::firstWhere('lot_number', 'A');
        $holds = app(MaterialHoldService::class);
        $user = User::factory()->create();
        $holds->hold($lot, 'Contaminated', $user);
        $this->finish(); // used all of it

        $this->assertSame(MaterialLot::STATUS_CONSUMED, $holds->release($lot->fresh(), $user)->status);

        // A part's lot waits empty for its receipt, and with some left it can be picked.
        $empty = MaterialLot::factory()->create(['material_id' => $this->steel->id, 'status' => MaterialLot::STATUS_QUARANTINE, 'quantity_available' => 0]);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $holds->release($empty, $user)->status);
        $left = MaterialLot::firstWhere('lot_number', 'B');
        $holds->hold($left, 'Check', $user);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $holds->release($left->fresh(), $user)->status);
    }

    public function test_a_hold_placed_while_a_batch_gives_material_back_stays(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 0);
        $lot = MaterialLot::firstWhere('lot_number', 'A');
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->status);
        // The hold lands after the batch's return has read the used-up lot.
        $this->onceTheLotIsRead($lot, fn () => app(MaterialHoldService::class)->hold($lot->fresh(), 'Contaminated', User::factory()->create()));

        $this->finish();

        $this->assertSame(['A' => 1.0, 'B' => 9.0], $this->lots());
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $lot->fresh()->status);
    }

    public function test_a_lot_released_while_a_batch_gives_material_back_can_be_picked(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 0);
        $lot = MaterialLot::firstWhere('lot_number', 'A');
        $holds = app(MaterialHoldService::class);
        $user = User::factory()->create();
        $holds->hold($lot, 'Check', $user);
        // The release, which finds it empty, lands after the batch's return has read the held lot.
        $this->onceTheLotIsRead($lot, fn () => $holds->release($lot->fresh(), $user));

        $this->finish();

        $this->assertSame(['A' => 1.0, 'B' => 9.0], $this->lots());
        $this->assertSame(MaterialLot::STATUS_RELEASED, $lot->fresh()->status);
    }

    /** Run $change, as another request would, right after the batch's return to its lots has read $lot. */
    private function onceTheLotIsRead(MaterialLot $lot, \Closure $change): void
    {
        $done = false;
        MaterialLot::retrieved(function (MaterialLot $loaded) use ($lot, $change, &$done) {
            $returning = collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))
                ->contains(fn ($frame) => ($frame['function'] ?? null) === 'returnUnusedForAllocation');
            if (! $done && $returning && $loaded->is($lot)) {
                $done = true;
                $change();
            }
        });
    }

    public function test_reclassifying_or_using_a_lot_keeps_what_a_batch_gave_back_meanwhile(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 0);
        $before = MaterialLot::firstWhere('lot_number', 'B'); // 6 left, read before the batch ends
        $this->assertEquals(6, $before->quantity_available);
        $this->finish();

        app(MaterialReclassificationService::class)->reclassifyClass($this->steel, Material::factory()->create(), 1, User::factory()->create(), $before);

        $this->assertEquals(8, $before->fresh()->quantity_available);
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
