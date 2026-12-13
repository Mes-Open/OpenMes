<?php

namespace Tests\Feature\Material;

use App\Models\AllocationLotPick;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\BatchStepLotConsumption;
use App\Models\Line;
use App\Models\MachineConnection;
use App\Models\MachineTopic;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Models\MaterialType;
use App\Models\TopicMapping;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseStock;
use App\Models\WorkOrder;
use App\Services\Connectivity\ActionExecutor;
use App\Services\Machine\LegacyMachineCounting;
use App\Services\Material\MaterialAllocationService;
use App\Services\Material\OpenOrderUsage;
use App\Services\WorkOrder\BatchService;
use App\Services\WorkOrder\WorkOrderService;
use App\Support\ModuleRegistry;
use App\Support\ProductionFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Calling off an order, or cancelling one of its batches, puts back what has not
 * been used. Reopening the order takes exactly that again.
 */
class CalledOffOrderMaterialTest extends TestCase
{
    use RefreshDatabase;

    private MaterialAllocationService $allocations;

    private User $admin;

    private Material $steel;

    private WorkOrder $order;

    private Batch $batch;

    private BatchStep $step;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->allocations = app(MaterialAllocationService::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
        $this->steel = Material::factory()->create([
            'material_type_id' => MaterialType::factory()->create()->id,
            'stock_quantity' => 10, 'reserved_quantity' => 0, 'unit_price' => 5,
        ]);
        // One kilogram a piece: the batch of four takes 4 of the 10 kg.
        $this->order = WorkOrder::factory()->create([
            'planned_qty' => 4, 'status' => WorkOrder::STATUS_IN_PROGRESS, 'planned_start_at' => null,
            'process_snapshot' => ['bom' => [[
                'material_id' => $this->steel->id, 'quantity_per_unit' => 1, 'scrap_percentage' => 0, 'consumed_at' => 'start',
            ]]],
        ]);
        $this->batch = Batch::factory()->create([
            'work_order_id' => $this->order->id, 'target_qty' => 4, 'produced_qty' => 0, 'status' => Batch::STATUS_IN_PROGRESS,
        ]);
        $this->step = BatchStep::factory()->create([
            'batch_id' => $this->batch->id, 'step_number' => 1, 'status' => BatchStep::STATUS_IN_PROGRESS,
            'workstation_id' => null, 'started_at' => now(), 'passed_qty' => 0, 'scrap_qty' => 0,
        ]);
    }

    private function setting(string $key, mixed $value): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => $key], ['value' => json_encode($value)]);
    }

    private function allocate(array $picks = []): MaterialAllocation
    {
        $this->allocations->allocateForBatch($this->batch, $this->admin, $picks, $this->step->id);

        return $this->allocation();
    }

    private function allocation(): MaterialAllocation
    {
        return MaterialAllocation::where('batch_id', $this->batch->id)->sole();
    }

    private function send(string $action, int $status = 200): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/work-orders/{$this->order->id}/{$action}")->assertStatus($status);
    }

    private function assertStock(float $available, float $reserved): void
    {
        $steel = $this->steel->fresh();
        $this->assertEqualsWithDelta($available, (float) $steel->stock_quantity, 0.0001, 'available');
        $this->assertEqualsWithDelta($reserved, (float) $steel->reserved_quantity, 0.0001, 'reserved');
    }

    private function lot(string $number, float $quantity, string $expires): MaterialLot
    {
        return MaterialLot::factory()->create([
            'material_id' => $this->steel->id, 'lot_number' => $number, 'status' => MaterialLot::STATUS_RELEASED,
            'quantity_received' => $quantity, 'quantity_available' => $quantity, 'expiry_date' => $expires,
        ]);
    }

    /** @return array<string, float> what is left in each lot */
    private function lots(): array
    {
        return MaterialLot::orderBy('lot_number')->get()->mapWithKeys(fn ($l) => [$l->lot_number => (float) $l->quantity_available])->all();
    }

    /** @return array<string, float> what the allocation has picked from each lot */
    private function picks(): array
    {
        return AllocationLotPick::with('lot')->get()->sortBy('lot.lot_number')
            ->mapWithKeys(fn ($p) => [$p->lot->lot_number => (float) $p->picked_qty])->all();
    }

    public function test_cancelling_through_the_api_puts_back_only_what_was_not_used(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 2, 1);
        $this->assertStock(available: 6, reserved: 4);

        $this->send('cancel');

        $this->assertStock(available: 7, reserved: 0);
        $allocation = $this->allocation();
        $this->assertSame(MaterialAllocation::STATUS_CONSUMED, $allocation->status);
        $this->assertEqualsWithDelta(2, (float) $allocation->consumed_qty, 0.0001);
        $this->assertEqualsWithDelta(1, (float) $allocation->scrap_qty, 0.0001);
        $this->assertEqualsWithDelta(1, (float) $allocation->returned_qty, 0.0001);
        $this->assertEqualsWithDelta(5, (float) $allocation->unit_price_snapshot, 0.0001);

        // Settled: nothing more can be recorded, also from a screen opened before.
        $this->expectException(\DomainException::class);
        $this->allocations->recordConsumption($allocation->setAttribute('status', MaterialAllocation::STATUS_ALLOCATED), 4);
    }

    public function test_everything_goes_back_when_nothing_was_used(): void
    {
        $this->allocate();
        $this->send('cancel');

        $this->assertStock(available: 10, reserved: 0);
        $allocation = $this->allocation();
        $this->assertSame(MaterialAllocation::STATUS_RETURNED, $allocation->status);
        $this->assertEqualsWithDelta(4, (float) $allocation->returned_qty, 0.0001);
        $this->assertNull($allocation->consumed_at);
        // The batch stays as it was: the order can be reopened.
        $this->assertSame(Batch::STATUS_IN_PROGRESS, $this->batch->fresh()->status);
    }

    public static function waysToCallOff(): array
    {
        return [
            'admin panel' => [fn (self $t) => $t->actingAs($t->admin)->post(route('admin.work-orders.cancel', $t->order))->assertSessionHas('success')],
            'supervisor panel' => [function (self $t) {
                $supervisor = User::factory()->create(['force_password_change' => false]);
                $supervisor->assignRole('Supervisor');
                $supervisor->lines()->attach($t->order->line_id);
                $t->actingAs($supervisor)->post(route('supervisor.work-orders.cancel', $t->order))->assertSessionHas('success');
            }],
            'bulk action' => [fn (self $t) => WorkOrderService::applyBulkTransition([$t->order->id], 'cancel')],
            'shared transition, also used for ERP and change requests' => [fn (self $t) => $t->assertTrue(WorkOrderService::applyTransition($t->order, 'cancel')['ok'])],
            'machine message rejecting it' => [fn (self $t) => (new \ReflectionMethod(ActionExecutor::class, 'setWorkOrderStatus'))
                ->invoke(app(ActionExecutor::class), ['order_id' => $t->order->id, 'status' => 'REJECTED'], [], null)],
        ];
    }

    #[DataProvider('waysToCallOff')]
    public function test_every_way_of_calling_an_order_off_puts_its_material_back(\Closure $callOff): void
    {
        $this->allocations->recordConsumption($this->allocate(), 3);
        $callOff($this);

        $this->assertContains($this->order->fresh()->status, WorkOrder::CALLED_OFF_STATUSES);
        $this->assertStock(available: 7, reserved: 0);
    }

    public function test_without_a_record_the_pieces_its_step_has_dealt_with_count_as_used(): void
    {
        $this->allocate();
        $this->step->update(['passed_qty' => 2, 'scrap_qty' => 1]);

        $this->send('cancel');

        $this->assertStock(available: 7, reserved: 0);
        $this->assertEqualsWithDelta(3, (float) $this->allocation()->consumed_qty, 0.0001);

        // Only worked out, not recorded: the batch starts over with it when reopened.
        $this->send('reopen');
        $this->assertStock(available: 6, reserved: 4);
        $this->assertEqualsWithDelta(0, (float) $this->allocation()->consumed_qty, 0.0001);
        $this->assertNull($this->allocation()->unit_price_snapshot);
    }

    public function test_material_already_handed_back_does_not_count_as_used(): void
    {
        $this->allocations->returnQuantity($this->allocate(), 2, $this->admin);
        $this->step->update(['passed_qty' => 2]);

        $this->send('cancel');

        // Two pieces used 2 kg, and the other 2 kg had gone back before.
        $this->assertStock(available: 8, reserved: 0);
        $this->assertEqualsWithDelta(2, (float) $this->allocation()->consumed_qty, 0.0001);
        $this->assertEqualsWithDelta(2, (float) $this->allocation()->returned_qty, 0.0001);
    }

    public function test_finished_and_cancelled_batches_are_left_alone(): void
    {
        $this->allocate();
        $this->allocations->consumeForBatch($this->batch);
        $this->batch->update(['status' => Batch::STATUS_DONE]);

        $this->send('cancel');
        $this->assertStock(available: 6, reserved: 0);
        $this->assertNull($this->allocation()->released_qty);

        $this->send('reopen');
        $this->assertStock(available: 6, reserved: 0);
        $this->assertSame(MaterialAllocation::STATUS_CONSUMED, $this->allocation()->status);
    }

    public function test_reopening_takes_the_same_material_again_and_the_batch_uses_it_once(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 3);

        // As often as it happens.
        foreach ([1, 2] as $time) {
            $this->send('cancel');
            $this->assertStock(available: 7, reserved: 0);

            $this->send('reopen');
            $this->assertStock(available: 6, reserved: 4);
        }

        $allocation = $this->allocation();
        $this->assertSame(MaterialAllocation::STATUS_ALLOCATED, $allocation->status);
        $this->assertEqualsWithDelta(3, (float) $allocation->consumed_qty, 0.0001);
        $this->assertEqualsWithDelta(0, (float) $allocation->returned_qty, 0.0001);
        $this->assertNull($allocation->released_qty);
        $this->assertNull($allocation->consumed_at);

        $this->allocations->consumeForBatch($this->batch);
        $this->assertStock(available: 7, reserved: 0);
        $this->assertEqualsWithDelta(3, (float) $this->allocation()->consumed_qty, 0.0001);
    }

    public function test_reopening_is_refused_when_the_material_has_gone_and_negative_stock_is_blocked(): void
    {
        $this->allocate();
        $this->send('cancel');
        $this->steel->update(['stock_quantity' => 3]);
        $this->setting('block_negative_stock', true);

        $this->assertStringContainsString($this->steel->name, $this->send('reopen', 422)->json('message'));

        $this->assertSame(WorkOrder::STATUS_CANCELLED, $this->order->fresh()->status);
        $this->assertSame(MaterialAllocation::STATUS_RETURNED, $this->allocation()->status);
        $this->assertStock(available: 3, reserved: 0);

        // Not blocked: stock goes below zero, as it does when a batch starts.
        $this->setting('block_negative_stock', false);
        $this->send('reopen');
        $this->assertStock(available: -1, reserved: 4);
    }

    public function test_a_bulk_reopen_goes_on_past_an_order_whose_material_has_gone(): void
    {
        $this->allocate();
        $this->send('cancel');
        $this->steel->update(['stock_quantity' => 3]);
        $this->setting('block_negative_stock', true);
        $other = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_CANCELLED, 'planned_start_at' => null]);
        // Saving the status sends webhooks, so it must not happen for the refused one.
        $saved = [];
        WorkOrder::updated(function (WorkOrder $order) use (&$saved) {
            $saved[] = $order->id;
        });

        $message = WorkOrderService::applyBulkTransition([$this->order->id, $other->id], 'reopen');

        $this->assertSame(WorkOrder::STATUS_CANCELLED, $this->order->fresh()->status);
        $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $other->fresh()->status);
        $this->assertSame([$other->id], $saved);
        $this->assertStringContainsString('1 work order(s) reopened.', $message);
        $this->assertStringContainsString($this->order->order_no.': ', $message);
        $this->assertStringNotContainsString('skipped', $message);
        $this->assertStock(available: 3, reserved: 0);
    }

    public function test_the_location_balance_matches_what_was_used(): void
    {
        $store = Warehouse::create(['code' => 'RAW', 'name' => 'Raw', 'kind' => Warehouse::KIND_RAW_MATERIAL, 'is_default' => true, 'is_active' => true]);
        $balance = WarehouseStock::create(['warehouse_id' => $store->id, 'material_id' => $this->steel->id, 'quantity' => 10]);
        $this->allocate();
        $this->step->update(['passed_qty' => 3]);

        $this->send('cancel');
        $this->assertEqualsWithDelta(7, (float) $balance->fresh()->quantity, 0.001);
        $this->assertStock(available: 7, reserved: 0);

        $this->send('reopen');
        $this->allocations->consumeForBatch($this->batch);
        $this->assertEqualsWithDelta(6, (float) $balance->fresh()->quantity, 0.001);
        $this->assertStock(available: 6, reserved: 0);
    }

    public function test_each_lot_keeps_its_share_of_what_was_used_and_stays_traceable(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $this->lot('A', 1, '2027-01-01');
        $this->lot('B', 9, '2027-06-01');
        $this->allocate();
        $this->assertSame(['A' => 1.0, 'B' => 3.0], $this->picks());
        $this->allocations->recordConsumption($this->allocation(), 2);

        $this->send('cancel');

        $this->assertSame(['A' => 0.5, 'B' => 1.5], $this->picks());
        $this->assertSame(['A' => 0.5, 'B' => 7.5], $this->lots());
        $this->assertSame(MaterialLot::STATUS_RELEASED, MaterialLot::firstWhere('lot_number', 'A')->status);
        $this->assertEqualsWithDelta(2, (float) BatchStepLotConsumption::sum('quantity_consumed'), 0.0001);

        $this->send('reopen');
        $this->assertSame(['A' => 1.0, 'B' => 3.0], $this->picks());
        $this->assertSame(['A' => 0.0, 'B' => 6.0], $this->lots());
        $this->assertSame(0, BatchStepLotConsumption::count());

        // Written once, when the batch ends.
        $this->allocations->consumeForBatch($this->batch);
        $this->assertSame(2, BatchStepLotConsumption::count());
    }

    public function test_reopening_prefers_the_lots_the_operator_chose_and_tops_up_from_others(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $this->lot('A', 5, '2027-01-01');
        $chosen = $this->lot('B', 5, '2027-06-01');
        $this->allocate([$this->steel->id => [['material_lot_id' => $chosen->id, 'picked_qty' => 4]]]);

        $this->send('cancel');
        $this->assertSame([], $this->picks());
        $this->assertSame(['A' => 5.0, 'B' => 5.0], $this->lots());

        // A expires first, but the operator had picked B.
        $this->send('reopen');
        $this->assertSame(['B' => 4.0], $this->picks());
        $this->assertSame(AllocationLotPick::STRATEGY_MANUAL, AllocationLotPick::sole()->picking_strategy);

        // Meanwhile another batch used most of B.
        $this->send('cancel');
        $chosen->update(['quantity_available' => 1]);
        $this->send('reopen');
        $this->assertSame(['A' => 3.0, 'B' => 1.0], $this->picks());
        $this->assertSame(['A' => 2.0, 'B' => 0.0], $this->lots());

        // And now no lots are left to cover it, so nothing changes.
        $this->send('cancel');
        MaterialLot::query()->update(['status' => MaterialLot::STATUS_QUARANTINE]);
        $this->send('reopen', 422);
        $this->assertSame(WorkOrder::STATUS_CANCELLED, $this->order->fresh()->status);
        $this->assertStock(available: 10, reserved: 0);
        $this->assertSame([], $this->picks());
    }

    public function test_genealogy_people_recorded_stays_when_the_order_is_reopened(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $lot = $this->lot('A', 10, '2027-01-01');
        $this->allocations->recordConsumption($this->allocate(), 2);
        $own = BatchStepLotConsumption::create([
            'batch_step_id' => $this->step->id, 'material_lot_id' => $lot->id,
            'quantity_consumed' => 1, 'consumed_at' => now(), 'recorded_by_id' => $this->admin->id,
        ]);

        $this->send('cancel');
        $this->assertSame(2, BatchStepLotConsumption::count());

        $this->send('reopen');
        $this->assertSame([$own->id], BatchStepLotConsumption::pluck('id')->all());
    }

    public function test_no_step_runs_on_a_called_off_order_until_it_is_reopened(): void
    {
        $this->allocate();
        $next = BatchStep::factory()->create(['batch_id' => $this->batch->id, 'step_number' => 2, 'status' => BatchStep::STATUS_PENDING, 'workstation_id' => null, 'is_optional' => true]);
        $steps = app(BatchService::class);

        foreach (WorkOrder::CALLED_OFF_STATUSES as $status) {
            $this->order->update(['status' => $status]);

            foreach ([
                fn () => $steps->completeStep($this->step, $this->admin),
                fn () => $steps->startStep($next, $this->admin),
                fn () => $steps->skipStep($next, $this->admin),
                fn () => $steps->chooseVariant($next, $this->admin),
            ] as $attempt) {
                try {
                    $attempt();
                    $this->fail('A step changed on a called-off order.');
                } catch (\DomainException $e) {
                    $this->assertSame(__('Production is stopped for this work order.'), $e->getMessage());
                }
            }
            $this->assertSame($status, $this->order->fresh()->status);
        }

        $this->send('reopen');
        $steps->completeStep($this->step, $this->admin);
        $this->assertSame(BatchStep::STATUS_DONE, $this->step->fresh()->status);
    }

    public function test_a_cancelled_batch_stands_still_while_its_order_goes_on(): void
    {
        $this->batch->update(['status' => Batch::STATUS_CANCELLED]);

        $this->expectExceptionMessage(__('Production is stopped for this work order.'));
        app(BatchService::class)->completeStep($this->step, $this->admin);
    }

    /** A store holding this much of a lot. */
    private function storeWithLot(string $code, MaterialLot $lot): Warehouse
    {
        $store = Warehouse::create(['code' => $code, 'name' => $code, 'kind' => Warehouse::KIND_RAW_MATERIAL, 'is_active' => true]);
        $lot->update(['warehouse_id' => $store->id]);
        foreach ([null, $lot->id] as $lotId) {
            WarehouseStock::create(['warehouse_id' => $store->id, 'material_id' => $this->steel->id, 'material_lot_id' => $lotId, 'quantity' => $lot->quantity_available]);
        }

        return $store;
    }

    private function lotBalance(MaterialLot $lot): float
    {
        return (float) WarehouseStock::where('material_lot_id', $lot->id)->sole()->quantity;
    }

    public function test_lots_taken_on_reopening_are_charged_only_for_what_they_gave(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $this->setting('block_negative_stock', true);
        $first = $this->lot('A', 4, '2027-01-01');
        $second = $this->lot('B', 4, '2027-06-01');
        $this->storeWithLot('WH1', $first);
        $this->storeWithLot('WH2', $second);
        $this->allocations->recordConsumption($this->allocate(), 2);

        $this->send('cancel');
        $this->assertSame(['A' => 2.0, 'B' => 4.0], $this->lots());

        // Another order uses up the rest of A, so the batch carries on with B.
        $first->update(['quantity_available' => 0, 'status' => MaterialLot::STATUS_CONSUMED]);
        WarehouseStock::where('warehouse_id', $first->warehouse_id)->update(['quantity' => 0]);
        $this->send('reopen');
        $this->assertSame(['A' => 2.0, 'B' => 2.0], $this->picks());
        $this->assertEqualsWithDelta(2, app(OpenOrderUsage::class)->bookedFromLotAt($first->id, $first->warehouse_id), 0.0001);
        $this->assertEqualsWithDelta(0, app(OpenOrderUsage::class)->bookedFromLotAt($second->id, $second->warehouse_id), 0.0001);

        $this->allocations->recordConsumption($this->allocation(), 4);
        $this->assertEqualsWithDelta(0, $this->lotBalance($first), 0.0001);
        $this->assertEqualsWithDelta(2, $this->lotBalance($second), 0.0001);

        // A correction gives back to each what it was charged.
        $this->allocations->recordConsumption($this->allocation(), 0);
        $this->assertEqualsWithDelta(2, $this->lotBalance($first), 0.0001);
        $this->assertEqualsWithDelta(4, $this->lotBalance($second), 0.0001);
    }

    public function test_a_lot_that_moved_is_charged_where_each_part_was_taken(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $this->setting('block_negative_stock', true);
        $lot = $this->lot('A', 4, '2027-01-01');
        $old = $this->storeWithLot('WH1', $lot);
        $this->allocations->recordConsumption($this->allocate(), 1);
        $this->send('cancel');

        // The rest of the lot moves to another store.
        WarehouseStock::where('warehouse_id', $old->id)->update(['quantity' => 0]);
        $new = $this->storeWithLot('WH2', $lot->fresh());
        $this->send('reopen');
        $this->assertSame(0.0, (float) $lot->fresh()->quantity_available);
        $this->assertEqualsWithDelta(4, (float) AllocationLotPick::sum('picked_qty'), 0.0001);

        $left = fn () => WarehouseStock::where('material_lot_id', $lot->id)->orderBy('warehouse_id')->pluck('quantity')->map(fn ($q) => (float) $q)->all();
        $this->allocations->recordConsumption($this->allocation(), 4);
        $this->assertSame([0.0, 0.0], $left());
        $usage = app(OpenOrderUsage::class);
        $this->assertEqualsWithDelta(1, $usage->bookedFromLotAt($lot->id, $old->id), 0.0001);
        $this->assertEqualsWithDelta(3, $usage->bookedFromLotAt($lot->id, $new->id), 0.0001);
        $this->assertEqualsWithDelta(4, $usage->takenFromLot($lot->id), 0.0001);

        // It is still one lot to anyone who looks at the order.
        $this->assertEquals([['lot_id' => $lot->id, 'lot_number' => 'A', 'picked_qty' => 4.0]], $this->allocation()->pickedLots()->all());

        // A correction gives back to each store what it was charged.
        $this->allocations->recordConsumption($this->allocation(), 0);
        $this->assertSame([1.0, 3.0], $left());

        // More than was picked comes from where the lot is now.
        WarehouseStock::where('warehouse_id', $new->id)->update(['quantity' => 4]);
        $this->allocations->recordConsumption($this->allocation(), 5);
        $this->assertSame([0.0, 0.0], $left());
        // And goes back there first.
        $this->allocations->recordConsumption($this->allocation(), 4);
        $this->assertSame([0.0, 1.0], $left());
        $this->allocations->recordConsumption($this->allocation(), 5);

        $this->send('cancel');
        $this->assertEqualsWithDelta(5, (float) BatchStepLotConsumption::where('material_lot_id', $lot->id)->sole()->quantity_consumed, 0.0001);
    }

    public function test_more_than_was_picked_is_charged_where_a_lot_is_now_after_it_left_both_stores(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $this->setting('block_negative_stock', true);
        $lot = $this->lot('A', 4, '2027-01-01');
        $first = $this->storeWithLot('WH1', $lot);
        $this->allocations->recordConsumption($this->allocate(), 1);
        $this->send('cancel');
        WarehouseStock::where('warehouse_id', $first->id)->update(['quantity' => 0]);
        $second = $this->storeWithLot('WH2', $lot->fresh());
        $this->send('reopen');
        $this->allocations->recordConsumption($this->allocation(), 4); // 1 at WH1, 3 at WH2

        // What is left of the lot moves on to a third store.
        $third = $this->storeWithLot('WH3', $lot->fresh());
        WarehouseStock::where('warehouse_id', $third->id)->update(['quantity' => 4]);
        $left = fn () => WarehouseStock::where('material_lot_id', $lot->id)->orderBy('warehouse_id')->pluck('quantity')->map(fn ($q) => (float) $q)->all();
        $this->assertSame([0.0, 0.0, 4.0], $left());

        $this->allocations->recordConsumption($this->allocation(), 5);
        $this->assertSame([0.0, 0.0, 3.0], $left());

        // A correction gives it back there first, and then to the others.
        $this->allocations->recordConsumption($this->allocation(), 4);
        $this->assertSame([0.0, 0.0, 4.0], $left());
        $this->allocations->recordConsumption($this->allocation(), 0);
        $this->assertSame([1.0, 3.0, 4.0], $left());
        $this->assertEquals([['lot_id' => $lot->id, 'lot_number' => 'A', 'picked_qty' => 4.0]], $this->allocation()->pickedLots()->all());
    }

    public function test_calling_off_books_every_location_before_it_moves_any_material(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $this->storeWithLot('WH1', $this->lot('A', 4, '2027-01-01'));
        $this->storeWithLot('WH2', $this->lot('B', 4, '2027-06-01'));
        $this->allocate();
        $second = $this->secondBatch();
        // Each batch has made two pieces, which nobody booked.
        $this->step->update(['passed_qty' => 2]);
        $second->steps()->update(['passed_qty' => 2]);

        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^(update|insert into) "(warehouse_stocks|materials)"/', $query->sql, $match)) {
                $writes[] = $match[2];
            }
        });
        $this->send('cancel');

        // A booking locks a balance before its material, so a call-off may not
        // wait for a balance while it holds the material.
        $firstMaterial = array_search('materials', $writes, true);
        $this->assertNotFalse($firstMaterial);
        $this->assertNotContains('warehouse_stocks', array_slice($writes, $firstMaterial));
        $this->assertSame([2.0, 2.0], WarehouseStock::whereNotNull('material_lot_id')->orderBy('warehouse_id')->pluck('quantity')->map(fn ($q) => (float) $q)->all());
    }

    public function test_no_empty_pick_is_left_for_a_lot_that_gets_none_of_the_usage_beyond_the_picks(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $first = $this->lot('A', 2, '2027-01-01');
        $second = $this->lot('B', 2, '2027-06-01');
        $this->storeWithLot('WH1', $first);
        $this->storeWithLot('WH2', $second);
        $this->allocations->recordConsumption($this->allocate(), 4); // 2 at each
        // A was handed back after it was charged, and has moved on since.
        AllocationLotPick::where('material_lot_id', $first->id)->update(['picked_qty' => 0]);
        WarehouseStock::where('warehouse_id', $this->storeWithLot('WH3', $first->fresh())->id)->update(['quantity' => 5]);
        WarehouseStock::where('warehouse_id', $second->warehouse_id)->update(['quantity' => 1]);

        $this->allocations->recordConsumption($this->allocation(), 5);

        // B, still picked, takes it all, and A gets no pick of its own for nothing.
        $this->assertSame(2, AllocationLotPick::count());
        $this->assertEqualsWithDelta(3, (float) AllocationLotPick::where('material_lot_id', $second->id)->sole()->location_deducted_qty, 0.0001);
    }

    public function test_a_step_finished_before_the_credit_was_kept_counts_none_beyond_what_reached_it(): void
    {
        $this->order->update(['line_id' => Line::factory()->create()->id]);
        $this->step->update(['status' => BatchStep::STATUS_DONE, 'passed_qty' => 4, 'finish_credit_qty' => null]);

        app(LegacyMachineCounting::class)->countStep(new TopicMapping, ['line_id' => $this->order->line_id, 'step_number' => 1], [], null);

        $this->assertEquals(4, (float) $this->step->fresh()->passed_qty);

        // Also when the machine reports it finished again.
        $this->machineFinishes($this->step);
        app(LegacyMachineCounting::class)->countStep(new TopicMapping, ['line_id' => $this->order->line_id, 'step_number' => 1], [], null);
        $this->assertEquals(4, (float) $this->step->fresh()->passed_qty);
    }

    public function test_a_step_reported_finished_again_keeps_what_is_left_to_count(): void
    {
        $this->order->update(['line_id' => Line::factory()->create()->id]);
        $this->step->update(['passed_qty' => 1]);
        $this->machineFinishes($this->step); // passes on the other 3
        $this->machineFinishes($this->step);

        foreach ([1, 2, 3] as $piece) {
            app(LegacyMachineCounting::class)->countStep(new TopicMapping, ['line_id' => $this->order->line_id, 'step_number' => 1], [], null);
        }

        $this->assertEquals(4, (float) $this->step->fresh()->passed_qty);
    }

    public function test_what_an_order_has_taken_from_each_lot_follows_what_each_was_charged(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $first = $this->lot('A', 2, '2027-01-01');
        $second = $this->lot('B', 2, '2027-06-01');
        $allocation = $this->allocate();
        // Used 4: 3 booked off A, which has 1 left picked, and 1 off B, none left picked.
        $allocation->update(['consumed_qty' => 4, 'consumption_recorded' => true]);
        AllocationLotPick::where('material_lot_id', $first->id)->update(['picked_qty' => 1, 'location_deducted_qty' => 3]);
        AllocationLotPick::where('material_lot_id', $second->id)->update(['picked_qty' => 0, 'location_deducted_qty' => 1]);
        $usage = app(OpenOrderUsage::class);

        $this->assertEqualsWithDelta(3, $usage->takenFromLot($first->id), 0.0001);
        $this->assertEqualsWithDelta(1, $usage->takenFromLot($second->id), 0.0001);

        // Charged less than it took: the rest comes from what is picked and not charged.
        AllocationLotPick::where('material_lot_id', $first->id)->update(['picked_qty' => 3, 'location_deducted_qty' => 1]);
        AllocationLotPick::where('material_lot_id', $second->id)->update(['picked_qty' => 1, 'location_deducted_qty' => 1]);
        $this->assertEqualsWithDelta(3, $usage->takenFromLot($first->id), 0.0001);
        $this->assertEqualsWithDelta(1, $usage->takenFromLot($second->id), 0.0001);

        // Charged more than it took, after a correction down that booked nothing.
        $allocation->update(['consumed_qty' => 2]);
        AllocationLotPick::query()->update(['picked_qty' => 2, 'location_deducted_qty' => 0]);
        AllocationLotPick::where('material_lot_id', $first->id)->update(['location_deducted_qty' => 3]);
        AllocationLotPick::where('material_lot_id', $second->id)->update(['location_deducted_qty' => 1]);
        $allocation->update(['allocated_qty' => 0]);
        $this->assertEqualsWithDelta(1.5, $usage->takenFromLot($first->id), 0.0001);
        $this->assertEqualsWithDelta(0.5, $usage->takenFromLot($second->id), 0.0001);
    }

    public function test_undoing_the_migration_puts_the_picks_of_a_lot_together(): void
    {
        $migration = require database_path('migrations/2026_12_01_100000_allow_several_picks_of_a_lot_per_allocation.php');
        $this->setting('lot_tracking_enabled', true);
        $lot = $this->lot('A', 4, '2027-01-01');
        $pick = AllocationLotPick::where('material_allocation_id', $this->allocate()->id)->sole();
        $pick->update(['picked_qty' => 1, 'location_deducted_qty' => 1]);
        AllocationLotPick::create([...$pick->only('material_allocation_id', 'material_lot_id', 'picking_strategy'), 'picked_qty' => 3]);

        $migration->down();

        $this->assertSame(['A' => 4.0], $this->picks());
        $this->assertEqualsWithDelta(1, (float) $pick->fresh()->location_deducted_qty, 0.0001);
        $migration->up();
        $this->assertSame($lot->id, AllocationLotPick::sole()->material_lot_id);
    }

    public function test_undoing_the_migration_keeps_the_warehouse_a_lot_was_charged_in(): void
    {
        $migration = require database_path('migrations/2026_12_01_100000_allow_several_picks_of_a_lot_per_allocation.php');
        $this->setting('lot_tracking_enabled', true);
        $lot = $this->lot('A', 4, '2027-01-01');
        $old = $this->storeWithLot('WH1', $lot);
        $new = $this->storeWithLot('WH2', $lot);
        $pick = AllocationLotPick::where('material_allocation_id', $this->allocate()->id)->sole();
        $pick->update(['picked_qty' => 1, 'consumption_warehouse_id' => $old->id]);
        $second = AllocationLotPick::create([...$pick->only('material_allocation_id', 'material_lot_id', 'picking_strategy'), 'picked_qty' => 3, 'consumption_warehouse_id' => $new->id]);

        // Charged only in the second warehouse: one pick can still say so.
        $second->update(['location_deducted_qty' => 3]);
        $migration->down();
        $this->assertSame(['A' => 4.0], $this->picks());
        $this->assertSame([$new->id, 3.0], [AllocationLotPick::sole()->consumption_warehouse_id, (float) AllocationLotPick::sole()->location_deducted_qty]);
        $migration->up();

        // Charged in both, it cannot: nothing is changed.
        AllocationLotPick::sole()->update(['picked_qty' => 1, 'location_deducted_qty' => 1, 'consumption_warehouse_id' => $old->id]);
        AllocationLotPick::create([...$pick->only('material_allocation_id', 'material_lot_id', 'picking_strategy'), 'picked_qty' => 3, 'location_deducted_qty' => 3, 'consumption_warehouse_id' => $new->id]);
        try {
            $migration->down();
            $this->fail('Undoing the migration merged what two warehouses were charged.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('No rows or schema were changed', $e->getMessage());
        }
        $this->assertSame([[$old->id, 1.0], [$new->id, 3.0]], AllocationLotPick::orderBy('id')->get()
            ->map(fn ($pick) => [$pick->consumption_warehouse_id, (float) $pick->location_deducted_qty])->all());
    }

    public function test_returning_part_of_an_allocation_keeps_the_lots_that_were_used(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $first = $this->lot('A', 2, '2027-01-01');
        $second = $this->lot('B', 2, '2027-06-01');
        $this->storeWithLot('WH1', $first);
        $this->storeWithLot('WH2', $second);
        $this->allocations->recordConsumption($this->allocate(), 2); // 1 from each

        $this->allocations->returnQuantity($this->allocation(), 2, $this->admin);

        $this->assertSame(['A' => 1.0, 'B' => 1.0], $this->picks());
        foreach ([$first, $second] as $lot) {
            $this->assertEqualsWithDelta(1, $lot->fresh()->quantity_available, 0.0001);
            $this->assertEqualsWithDelta(1, app(OpenOrderUsage::class)->bookedFromLotAt($lot->id, $lot->warehouse_id), 0.0001);
        }
    }

    public function test_returning_more_than_is_unused_does_not_hand_back_a_used_lot(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $bom = $this->order->process_snapshot['bom'];
        $this->order->update(['process_snapshot' => ['bom' => [['quantity_per_unit' => 0.8334] + $bom[0]]]]);
        $this->batch = $this->batch->fresh();
        $lots = [$this->lot('A', 1.6668, '2027-01-01'), $this->lot('B', 1.6668, '2027-06-01')];
        foreach ($lots as $i => $lot) {
            $this->storeWithLot('WH'.$i, $lot);
        }
        // Charged to four decimals, as picked: 1.6666 of the 1.6668 taken.
        $this->allocations->recordConsumption($this->allocate(), 1.6666);
        $charged = fn () => (float) AllocationLotPick::sum('location_deducted_qty');
        $this->assertEqualsWithDelta(1.6666, $charged(), 0.00001);

        // Asked to give back more than the 0.0002 not used.
        $this->allocations->returnQuantity($this->allocation(), 1.6670, $this->admin);

        $this->assertEqualsWithDelta(1.6666, array_sum($this->picks()), 0.0001);
        $this->assertEqualsWithDelta(1.6666, $charged(), 0.00001);
        foreach ($this->picks() as $left) {
            $this->assertEqualsWithDelta(0.8333, $left, 0.001);
        }

        // All of it can still be given back to the stores it came from.
        $this->allocations->recordConsumption($this->allocation(), 0);
        foreach ($lots as $lot) {
            $this->assertEqualsWithDelta(1.6668, $this->lotBalance($lot), 0.00001);
        }
    }

    /** Picked from two lots and charged almost all of it: what was not used, however little, goes back. */
    public function test_a_ten_thousandth_not_used_is_not_kept_back(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $bom = $this->order->process_snapshot['bom'];
        $this->order->update(['process_snapshot' => ['bom' => [['quantity_per_unit' => 0.2501] + $bom[0]]]]);
        $this->batch = $this->batch->fresh();
        $this->storeWithLot('WH1', $this->lot('A', 1, '2027-01-01'));
        $this->storeWithLot('WH2', $this->lot('B', 0.0004, '2027-06-01'));
        $this->allocations->recordConsumption($this->allocate(), 0.9996);

        $this->send('cancel');

        $this->assertEqualsWithDelta(0.0008, array_sum($this->lots()), 0.00001);
        $this->assertEqualsWithDelta(0.9996, array_sum($this->picks()), 0.00001);
    }

    public function test_a_lot_whose_charge_could_not_be_corrected_goes_back_too(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $this->storeWithLot('WH1', $this->lot('A', 2, '2027-01-01'));
        $this->storeWithLot('WH2', $this->lot('B', 2, '2027-06-01'));
        $allocation = $this->allocate();
        $this->allocations->recordConsumption($allocation, 2);
        // All of it off the first lot.
        foreach (AllocationLotPick::with('lot')->get() as $pick) {
            $pick->update(['location_deducted_qty' => $pick->lot->lot_number === 'A' ? 2 : 0]);
        }
        ModuleRegistry::save([]);
        $this->allocations->recordConsumption($allocation, 0);

        $this->send('cancel');

        $this->assertSame(['A' => 2.0, 'B' => 2.0], $this->lots());
        $this->assertSame(0, BatchStepLotConsumption::count());

        // What was charged is still known once the order is reopened.
        ModuleRegistry::save(['warehouse']);
        $this->send('reopen');
        $this->assertSame(['A' => 2.0, 'B' => 2.0], $this->picks());
        $this->assertSame(['A' => 2.0, 'B' => 0.0], AllocationLotPick::with('lot')->get()->sortBy('lot.lot_number')
            ->mapWithKeys(fn ($pick) => [$pick->lot->lot_number => (float) $pick->location_deducted_qty])->all());
    }

    public function test_what_was_booked_before_the_update_is_shared_between_the_picks(): void
    {
        $migration = require database_path('migrations/2026_11_30_110000_add_location_deducted_qty_to_allocation_lot_picks.php');
        $this->setting('lot_tracking_enabled', true);
        $this->storeWithLot('WH1', $this->lot('A', 1, '2027-01-01'));
        $this->storeWithLot('WH2', $this->lot('B', 9, '2027-06-01'));
        $this->allocations->recordConsumption($this->allocate(), 2);
        $booked = fn () => AllocationLotPick::orderBy('id')->pluck('location_deducted_qty')->map(fn ($qty) => (float) $qty)->all();
        $this->assertSame([0.5, 1.5], $booked());

        $migration->down();
        $migration->up();

        $this->assertSame([0.5, 1.5], $booked());
    }

    public function test_start_material_counts_on_the_step_worked_on_when_its_own_was_skipped(): void
    {
        $this->allocate();
        $this->step->update(['status' => BatchStep::STATUS_SKIPPED]);
        BatchStep::factory()->create(['batch_id' => $this->batch->id, 'step_number' => 2, 'status' => BatchStep::STATUS_DONE, 'workstation_id' => null, 'passed_qty' => 3, 'scrap_qty' => 1]);
        BatchStep::factory()->create(['batch_id' => $this->batch->id, 'step_number' => 3, 'status' => BatchStep::STATUS_READY, 'workstation_id' => null]);

        $this->send('cancel');

        $this->assertStock(available: 6, reserved: 0);
        $this->assertEqualsWithDelta(4, (float) $this->allocation()->consumed_qty, 0.0001);
    }

    public function test_material_for_a_skipped_step_was_not_used(): void
    {
        $bom = $this->order->process_snapshot['bom'];
        $this->order->update(['process_snapshot' => ['bom' => [['consumed_at' => 'during', 'step_number' => 1] + $bom[0]]]]);
        $this->allocations->allocateForStep($this->step->fresh(), $this->admin);
        $this->assertStock(available: 6, reserved: 4);
        $this->step->update(['status' => BatchStep::STATUS_SKIPPED]);
        BatchStep::factory()->create(['batch_id' => $this->batch->id, 'step_number' => 2, 'status' => BatchStep::STATUS_DONE, 'workstation_id' => null, 'passed_qty' => 4]);

        $this->send('cancel');

        $this->assertStock(available: 10, reserved: 0);
    }

    public function test_reopening_needs_no_stock_when_there_is_nothing_to_take(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 4);
        $this->send('cancel');
        $this->steel->update(['stock_quantity' => -5]);
        $this->setting('block_negative_stock', true);

        $this->send('reopen');
        $this->assertStock(available: -5, reserved: 4);
    }

    public function test_rounding_does_not_stop_an_order_from_taking_its_own_material_again(): void
    {
        $bom = $this->order->process_snapshot['bom'];
        $this->order->update(['process_snapshot' => ['bom' => [['quantity_per_unit' => 10 / 3] + $bom[0]]]]);
        $this->batch = $this->batch->fresh();
        $this->batch->update(['target_qty' => 3]);
        $this->allocate();
        $this->step->update(['passed_qty' => 2]);
        $this->setting('block_negative_stock', true);

        $this->send('cancel');
        // Stock keeps four decimals, as what was released does, so all of it comes back.
        $this->assertEqualsWithDelta(3.3333, (float) $this->allocation()->released_qty, 0.00001);
        $this->assertSame('3.3333', $this->steel->fresh()->stock_quantity);

        $this->send('reopen');
        $this->assertStock(available: 0, reserved: 10);
    }

    public function test_a_called_off_order_cannot_be_finished_without_being_reopened(): void
    {
        $this->allocate();
        $this->send('cancel');
        $this->setting('workflow_mode', 'board_status');
        $done = \App\Models\LineStatus::create(['name' => 'Done', 'is_done_status' => true, 'sort_order' => 1, 'color' => '#000000']);
        $operator = User::factory()->create(['force_password_change' => false]);
        $operator->assignRole('Operator');
        $operator->lines()->attach($this->order->line_id);

        $this->actingAs($operator, 'web')->withSession(['selected_line_id' => $this->order->line_id])
            ->post(route('operator.work-order.line-status', $this->order), ['line_status_id' => $done->id])
            ->assertSessionHas('error', __('Production is stopped for this work order.'));
        $this->assertFalse(WorkOrderService::complete($this->order, 4));
        $this->assertSame(WorkOrder::STATUS_CANCELLED, $this->order->fresh()->status);

        // Should one get finished anyway, reopening still takes its material.
        WorkOrder::whereKey($this->order->id)->update(['status' => WorkOrder::STATUS_DONE]);
        $this->send('reopen');
        $this->assertStock(available: 6, reserved: 4);
    }

    /** @return array{0: User, 1: string} who edits it, and where */
    private function editor(string $section): array
    {
        if ($section === 'admin') {
            return [$this->admin, route('admin.work-orders.update', $this->order)];
        }
        $supervisor = User::factory()->create(['force_password_change' => false]);
        $supervisor->assignRole('Supervisor');
        $supervisor->lines()->attach($this->order->line_id);

        return [$supervisor, route('supervisor.work-orders.update', $this->order)];
    }

    #[DataProvider('sections')]
    public function test_the_status_in_the_edit_form_takes_the_material_with_it(string $section): void
    {
        [$editor, $url] = $this->editor($section);
        $save = fn (string $status, array $changes = []) => $this->actingAs($editor, 'web')->put($url, $changes + [
            ...$this->order->fresh()->only('order_no', 'line_id', 'product_type_id', 'planned_qty', 'priority'), 'status' => $status,
        ]);
        $this->allocations->recordConsumption($this->allocate(), 3);

        $save('CANCELLED', ['description' => 'Not needed'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('Not needed', $this->order->fresh()->description);
        $this->assertStock(available: 7, reserved: 0);

        // It has to be reopened before it can be finished.
        $this->order->update(['produced_qty' => 1]);
        $save('DONE')->assertSessionHas('error', __('Production is stopped for this work order.'));
        $this->assertSame(WorkOrder::STATUS_CANCELLED, $this->order->fresh()->status);

        $save('IN_PROGRESS')->assertSessionHas('success');
        $this->assertStock(available: 6, reserved: 4);

        $save('CANCELLED');
        $this->steel->update(['stock_quantity' => 0]);
        $this->setting('block_negative_stock', true);
        $this->assertStringContainsString($this->steel->name, $save('IN_PROGRESS')->getSession()->get('error'));
        $this->assertSame(WorkOrder::STATUS_CANCELLED, $this->order->fresh()->status);
    }

    public static function sections(): array
    {
        return [['admin'], ['supervisor']];
    }

    public function test_editing_an_order_cancelled_before_moves_nothing(): void
    {
        $this->allocate();
        WorkOrder::whereKey($this->order->id)->update(['status' => WorkOrder::STATUS_CANCELLED]);

        DB::transaction(fn () => WorkOrderService::changeStatus($this->order->fresh(), WorkOrder::STATUS_CANCELLED, ['description' => 'Old']));

        $this->assertSame('Old', $this->order->fresh()->description);
        $this->assertStock(available: 6, reserved: 4);
    }

    private function machineFinishes(BatchStep $step): void
    {
        (new \ReflectionMethod(ActionExecutor::class, 'updateBatchStep'))
            ->invoke(app(ActionExecutor::class), ['step_id_path' => '$.step'], ['step' => $step->id], null);
    }

    public function test_a_step_finished_by_a_machine_has_used_its_material(): void
    {
        $this->allocate();
        $next = BatchStep::factory()->create(['batch_id' => $this->batch->id, 'step_number' => 2, 'status' => BatchStep::STATUS_READY, 'workstation_id' => null, 'passed_qty' => 0]);

        $this->machineFinishes($this->step);

        $this->assertEqualsWithDelta(4, (float) $this->step->fresh()->passed_qty, 0.0001);
        $this->assertEqualsWithDelta(4, $next->fresh()->incomingQty(), 0.0001);

        // Also one finished before that was recorded.
        $this->step->update(['passed_qty' => 0, 'completed_by_id' => null]);
        $this->send('cancel');
        $this->assertStock(available: 6, reserved: 0);

        // And none is finished while the order is called off.
        try {
            $this->machineFinishes($next);
            $this->fail('A machine finished a step of a cancelled order.');
        } catch (\DomainException $e) {
            $this->assertSame(BatchStep::STATUS_READY, $next->fresh()->status);
        }
    }

    public function test_the_last_piece_is_not_counted_twice_when_the_machine_finishes_the_step_first(): void
    {
        $this->order->update(['line_id' => Line::factory()->create()->id, 'counting_source' => 'machine']);
        $connection = MachineConnection::create(['name' => 'Sensor', 'protocol' => 'mqtt', 'line_id' => $this->order->line_id, 'is_active' => true]);
        $mapping = TopicMapping::create([
            'machine_topic_id' => MachineTopic::create(['machine_connection_id' => $connection->id, 'topic_pattern' => 'count', 'is_active' => true])->id,
            'action_type' => TopicMapping::ACTION_COUNT_STEP, 'field_path' => '$.count', 'is_active' => true,
            'action_params' => ['line_id' => $this->order->line_id, 'step_number' => 1, 'also_count_work_order' => true],
        ]);
        $pulse = function () use ($mapping) {
            $result = app(ActionExecutor::class)->executeSingle($mapping, []);
            $this->assertSame('ok', $result['status'], $result['message']);
        };

        foreach ([1, 2, 3] as $piece) {
            $pulse();
        }
        $this->machineFinishes($this->step);
        $this->assertEquals(4, (float) $this->step->fresh()->passed_qty);
        $this->assertEquals(3, (float) $this->order->fresh()->produced_qty);

        $pulse();
        $this->assertEquals(4, (float) $this->step->fresh()->passed_qty);
        // The order counts only pulses, so the last one is new to it.
        $this->assertEquals(4, (float) $this->order->fresh()->produced_qty);
    }

    public function test_fractions_do_not_let_a_piece_be_counted_after_its_step_was_finished(): void
    {
        $this->batch->update(['target_qty' => 3.3]);
        $this->step->update(['scrap_qty' => 1.1]);
        $this->order->update(['line_id' => Line::factory()->create()->id]);
        $this->machineFinishes($this->step);

        app(LegacyMachineCounting::class)->countStep(new TopicMapping, ['line_id' => $this->order->line_id, 'step_number' => 1], [], null);

        $this->assertEqualsWithDelta(2.2, (float) $this->step->fresh()->passed_qty, 0.0001);
    }

    #[\PHPUnit\Framework\Attributes\TestWith([0])]
    #[\PHPUnit\Framework\Attributes\TestWith([2])]
    public function test_a_finished_step_still_counts_when_the_one_before_it_has_too_few_pieces(int $before): void
    {
        $this->step->update(['passed_qty' => $before]);
        $second = BatchStep::factory()->create(['batch_id' => $this->batch->id, 'step_number' => 2, 'status' => BatchStep::STATUS_IN_PROGRESS, 'workstation_id' => null, 'passed_qty' => 3, 'scrap_qty' => 0]);
        $this->order->update(['line_id' => Line::factory()->create()->id]);
        $this->machineFinishes($second);
        $this->assertEquals(3, (float) $second->fresh()->passed_qty);

        app(LegacyMachineCounting::class)->countStep(new TopicMapping, ['line_id' => $this->order->line_id, 'step_number' => 2], [], null);

        $this->assertEquals(4, (float) $second->fresh()->passed_qty);

        // Also once the step before has caught up: finishing passed nothing on.
        $this->step->update(['passed_qty' => 4]);
        app(LegacyMachineCounting::class)->countStep(new TopicMapping, ['line_id' => $this->order->line_id, 'step_number' => 2], [], null);

        $this->assertEquals(5, (float) $second->fresh()->passed_qty);
    }

    public function test_pulses_after_a_step_was_finished_count_once_those_it_passed_on_are_in(): void
    {
        $this->step->update(['passed_qty' => 4]);
        $second = BatchStep::factory()->create(['batch_id' => $this->batch->id, 'step_number' => 2, 'status' => BatchStep::STATUS_IN_PROGRESS, 'workstation_id' => null, 'passed_qty' => 1, 'scrap_qty' => 0]);
        $this->order->update(['line_id' => Line::factory()->create()->id]);
        $this->machineFinishes($second); // passes on the other 3
        $this->assertEquals(4, (float) $second->fresh()->passed_qty);
        $pulse = fn () => app(LegacyMachineCounting::class)->countStep(new TopicMapping, ['line_id' => $this->order->line_id, 'step_number' => 2], [], null);

        // One more piece reaches it after that.
        $this->step->update(['passed_qty' => 5]);
        foreach ([1, 2, 3] as $piece) {
            $pulse();
        }
        $this->assertEquals(4, (float) $second->fresh()->passed_qty);

        $pulse();
        $this->assertEquals(5, (float) $second->fresh()->passed_qty);
    }

    public function test_pieces_reported_on_the_order_have_used_their_material(): void
    {
        Batch::factory()->create(['work_order_id' => $this->order->id, 'batch_number' => 2, 'target_qty' => 2, 'produced_qty' => 2, 'status' => Batch::STATUS_DONE]);
        $this->allocate();
        // Two by the finished batch, three more on the order itself.
        $this->order->update(['planned_qty' => 10, 'produced_qty' => 5]);

        $this->send('cancel');

        $this->assertStock(available: 7, reserved: 0);
        $this->assertEqualsWithDelta(3, (float) $this->allocation()->consumed_qty, 0.0001);
    }

    /** Another batch of four that took its 4 kg, running unless said otherwise. */
    private function secondBatch(string $status = Batch::STATUS_IN_PROGRESS): Batch
    {
        $batch = Batch::factory()->create(['work_order_id' => $this->order->id, 'batch_number' => 2, 'target_qty' => 4, 'produced_qty' => 0, 'status' => $status]);
        if ($status === Batch::STATUS_IN_PROGRESS) {
            $step = BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => 1, 'status' => BatchStep::STATUS_IN_PROGRESS, 'workstation_id' => null, 'passed_qty' => 0, 'scrap_qty' => 0]);
            $this->allocations->allocateForBatch($batch, $this->admin, [], $step->id);
        }

        return $batch;
    }

    /** Used by all of the order's batches together. */
    private function used(): float
    {
        return (float) MaterialAllocation::sum('consumed_qty');
    }

    public function test_pieces_reported_on_the_order_are_not_shared_with_a_batch_that_took_nothing(): void
    {
        $this->allocate();
        $this->secondBatch(Batch::STATUS_PENDING);
        $this->order->update(['planned_qty' => 8, 'produced_qty' => 4]);

        $this->send('cancel');

        $this->assertEqualsWithDelta(4, $this->used(), 0.0001);
    }

    public function test_pieces_reported_on_the_order_are_those_on_the_steps_first(): void
    {
        $this->allocate();
        $this->step->update(['passed_qty' => 3]);
        $this->secondBatch();
        // Three of the four are already on the first batch's step.
        $this->order->update(['planned_qty' => 8, 'produced_qty' => 4]);

        $this->send('cancel');

        $this->assertEqualsWithDelta(4, $this->used(), 0.0001);
        $this->assertStock(available: 6, reserved: 0);
    }

    public function test_pieces_reported_on_the_order_are_charged_once_when_batches_are_cancelled_one_by_one(): void
    {
        $this->allocate();
        $second = $this->secondBatch();
        $this->order->update(['planned_qty' => 8, 'produced_qty' => 4]);

        $this->cancelBatch();
        $this->assertEqualsWithDelta(2, $this->used(), 0.0001);
        $this->batch = $second;
        $this->cancelBatch();
        $this->assertEqualsWithDelta(4, $this->used(), 0.0001);
    }

    public function test_more_pieces_than_the_batches_can_make_use_all_their_material(): void
    {
        $this->allocate();
        $this->secondBatch();
        $this->order->update(['planned_qty' => 20, 'produced_qty' => 12]);

        $this->send('cancel');

        $this->assertStock(available: 2, reserved: 0);
    }

    public function test_waste_in_a_cancelled_batch_does_not_stand_for_pieces_of_another(): void
    {
        $this->steel->update(['stock_quantity' => 20]);
        $this->allocations->recordConsumption($this->allocate(), 7, 1);
        $second = $this->secondBatch();
        $this->order->update(['planned_qty' => 8, 'produced_qty' => 8]);

        $this->cancelBatch(); // made 4 at most
        $this->batch = $second;
        $this->cancelBatch();

        $this->assertEqualsWithDelta(4, (float) $this->allocation()->consumed_qty, 0.0001);
    }

    public function test_scrap_in_one_batch_does_not_stand_for_good_pieces_of_another(): void
    {
        $this->allocate();
        $this->step->update(['scrap_qty' => 4]);
        $this->secondBatch();
        $this->order->update(['planned_qty' => 8, 'produced_qty' => 4]);

        $this->send('cancel');

        $this->assertEqualsWithDelta(8, $this->used(), 0.0001);
    }

    public function test_scrap_counts_the_same_whichever_batch_is_cancelled_first(): void
    {
        $this->steel->update(['stock_quantity' => 100]);

        foreach ([[4, 4, 8], [1, 4, 5]] as [$scrap, $good, $used]) {
            foreach (['scrap first' => false, 'scrap last' => true] as $case => $reverse) {
                MaterialAllocation::query()->delete();
                $this->order = WorkOrder::factory()->create([
                    'planned_qty' => 8, 'produced_qty' => $good, 'status' => WorkOrder::STATUS_IN_PROGRESS,
                    'planned_start_at' => null, 'process_snapshot' => $this->order->process_snapshot,
                ]);
                $this->batch = Batch::factory()->create(['work_order_id' => $this->order->id, 'target_qty' => 4, 'produced_qty' => 0, 'status' => Batch::STATUS_IN_PROGRESS]);
                $this->step = BatchStep::factory()->create([
                    'batch_id' => $this->batch->id, 'step_number' => 1, 'status' => BatchStep::STATUS_IN_PROGRESS,
                    'workstation_id' => null, 'passed_qty' => 0, 'scrap_qty' => $scrap,
                ]);
                $this->allocate();
                $batches = [$this->batch, $this->secondBatch()];

                foreach ($reverse ? array_reverse($batches) : $batches as $batch) {
                    $this->batch = $batch;
                    $this->cancelBatch();
                }

                $this->assertEqualsWithDelta($used, $this->used(), 0.001, "{$scrap} scrapped, {$case}");
            }
        }
    }

    /** Counted pieces can exceed what the batch was to make. */
    public function test_scrap_does_not_hide_good_pieces_of_a_cancelled_batch(): void
    {
        $this->allocate();
        $this->step->update(['passed_qty' => 4, 'scrap_qty' => 1]);
        $second = $this->secondBatch();
        $this->order->update(['planned_qty' => 8, 'produced_qty' => 4]);

        $this->cancelBatch(); // made all four
        $this->batch = $second;
        $this->cancelBatch();

        $this->assertEqualsWithDelta(0, (float) $this->allocation()->consumed_qty, 0.0001);
    }

    /** Its scrap may be recorded with the material, not only as pieces. */
    public function test_recorded_scrap_is_not_taken_off_the_good_pieces_as_well(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 3, 1);
        $this->step->update(['scrap_qty' => 1]);
        $second = $this->secondBatch();
        $this->order->update(['planned_qty' => 8, 'produced_qty' => 3]);

        $this->cancelBatch(); // made the three good ones
        $this->batch = $second;
        $this->cancelBatch();

        $this->assertEqualsWithDelta(0, (float) $this->allocation()->consumed_qty, 0.0001);
    }

    public function test_steps_after_one_a_machine_finished_without_pieces_have_used_their_material(): void
    {
        $bom = $this->order->process_snapshot['bom'];
        $this->order->update(['process_snapshot' => ['bom' => [['consumed_at' => 'during', 'step_number' => 2] + $bom[0]]]]);
        $this->step->update(['status' => BatchStep::STATUS_DONE, 'completed_by_id' => null]);
        $second = BatchStep::factory()->create(['batch_id' => $this->batch->id, 'step_number' => 2, 'status' => BatchStep::STATUS_IN_PROGRESS, 'workstation_id' => null, 'passed_qty' => 0]);
        $this->allocations->allocateForStep($second->fresh(), $this->admin);
        $this->assertStock(available: 6, reserved: 4);
        $second->update(['status' => BatchStep::STATUS_DONE, 'completed_by_id' => $this->admin->id]);

        $this->send('cancel');

        $this->assertStock(available: 6, reserved: 0);
    }

    public function test_a_charge_that_could_not_be_corrected_is_not_traced(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $this->storeWithLot('WH1', $this->lot('A', 4, '2027-01-01'));
        $this->allocations->recordConsumption($this->allocate(), 4);
        ModuleRegistry::save([]);
        $this->allocations->recordConsumption($this->allocation(), 2);

        $this->cancelBatch();

        $this->assertEqualsWithDelta(2, (float) BatchStepLotConsumption::sole()->quantity_consumed, 0.0001);
    }

    public function test_a_step_someone_finished_with_no_pieces_used_nothing(): void
    {
        $this->allocate();
        $this->step->update(['status' => BatchStep::STATUS_DONE, 'completed_by_id' => $this->admin->id]);

        $this->send('cancel');

        $this->assertStock(available: 10, reserved: 0);
    }

    public function test_pieces_held_for_rework_have_used_their_material(): void
    {
        $this->allocate();
        $this->step->update(['passed_qty' => 2, 'rework_held_qty' => 1]);

        $this->send('cancel');

        $this->assertStock(available: 7, reserved: 0);
    }

    public function test_a_step_nobody_worked_on_does_not_stand_in_for_a_skipped_one(): void
    {
        $this->step->update(['step_number' => 2]);
        $this->allocate();
        $this->step->update(['status' => BatchStep::STATUS_SKIPPED]);
        BatchStep::factory()->create(['batch_id' => $this->batch->id, 'step_number' => 1, 'status' => BatchStep::STATUS_READY, 'workstation_id' => null, 'passed_qty' => 0]);
        BatchStep::factory()->create(['batch_id' => $this->batch->id, 'step_number' => 3, 'status' => BatchStep::STATUS_DONE, 'workstation_id' => null, 'passed_qty' => 4]);

        $this->send('cancel');

        $this->assertStock(available: 6, reserved: 0);
    }

    /** Charged 2 by a cancel, then reopened, returned in full, and recorded again. */
    private function lotReturnedInFullAndUsed(): MaterialLot
    {
        $this->setting('lot_tracking_enabled', true);
        $lot = $this->lot('A', 4, '2027-01-01');
        $store = $this->storeWithLot('WH1', $lot);
        $this->allocate();
        $this->step->update(['passed_qty' => 2]);
        $this->send('cancel');
        $this->send('reopen');
        $this->allocations->returnQuantity($this->allocation(), 4, $this->admin);
        $this->assertSame(['A' => 0.0], $this->picks());

        $this->allocations->recordConsumption($this->allocation(), 3);
        $this->assertEqualsWithDelta(1, (float) WarehouseStock::where('warehouse_id', $store->id)->whereNull('material_lot_id')->sole()->quantity, 0.0001);
        $this->assertEqualsWithDelta(1, $this->lotBalance($lot), 0.0001);

        return $lot;
    }

    public function test_usage_after_a_lot_was_returned_in_full_is_booked_and_traced(): void
    {
        $this->lotReturnedInFullAndUsed();

        $this->allocations->consumeForBatch($this->batch);

        $this->assertEqualsWithDelta(3, (float) BatchStepLotConsumption::sole()->quantity_consumed, 0.0001);
    }

    public function test_a_lot_returned_in_full_and_corrected_to_unused_is_not_traced(): void
    {
        $lot = $this->lotReturnedInFullAndUsed();

        $this->allocations->recordConsumption($this->allocation(), 0);
        $this->allocations->consumeForBatch($this->batch);

        $this->assertEqualsWithDelta(4, $this->lotBalance($lot), 0.0001);
        $this->assertSame(0, BatchStepLotConsumption::count());
    }

    public function test_an_order_is_not_reopened_without_material_that_was_deleted(): void
    {
        $this->allocate();
        $this->send('cancel');
        $this->steel->delete();

        $this->assertStringContainsString($this->steel->name, $this->send('reopen', 422)->json('message'));
        $this->assertNotNull($this->allocation()->released_qty);

        $this->steel->restore();
        $this->send('reopen');
        $this->assertStock(available: 6, reserved: 4);
    }

    public function test_reopening_leaves_out_what_batches_cancelled_meanwhile_made(): void
    {
        $this->setting('production_flow_mode', 'transfer');
        ProductionFlow::forget();
        $this->batch->update(['produced_qty' => 2]);
        $this->order->update(['produced_qty' => 2]);
        $this->send('cancel');
        $this->cancelBatch();
        $this->assertEquals(2, (float) $this->order->fresh()->produced_qty);

        $this->send('reopen');
        $this->assertEquals(0, (float) $this->order->fresh()->produced_qty);
    }

    public function test_an_order_is_finished_when_the_batch_it_waited_for_is_cancelled(): void
    {
        $this->setting('production_flow_mode', 'transfer');
        ProductionFlow::forget();
        Batch::factory()->create(['work_order_id' => $this->order->id, 'batch_number' => 2, 'target_qty' => 4, 'produced_qty' => 4, 'status' => Batch::STATUS_DONE]);
        $this->order->update(['produced_qty' => 4]);
        $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $this->order->fresh()->status);

        $this->cancelBatch();

        $this->assertSame(WorkOrder::STATUS_DONE, $this->order->fresh()->status);
    }

    public function test_a_reopened_order_goes_on_when_a_batch_it_does_not_wait_for_is_cancelled(): void
    {
        foreach (['whole_batch' => Batch::STATUS_IN_PROGRESS, 'transfer' => Batch::STATUS_PENDING] as $flow => $status) {
            $this->setting('production_flow_mode', $flow);
            ProductionFlow::forget();
            $order = WorkOrder::factory()->create(['planned_qty' => 4, 'produced_qty' => 4, 'status' => WorkOrder::STATUS_IN_PROGRESS, 'planned_start_at' => null, 'completed_at' => now()]);
            $batch = fn (int $number, string $status, float $produced = 0) => Batch::factory()->create([
                'work_order_id' => $order->id, 'batch_number' => $number, 'target_qty' => 4, 'produced_qty' => $produced, 'status' => $status,
            ]);
            $batch(1, Batch::STATUS_DONE, 4);
            $batch(2, Batch::STATUS_PENDING);
            $this->batch = $batch(3, $status);

            $this->cancelBatch();

            $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $order->fresh()->status, $flow);
        }

        // Nor is it finished with the last one, as it was reopened to make more.
        $this->batch = $order->batches()->where('status', Batch::STATUS_PENDING)->sole();
        $this->cancelBatch();
        $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $order->fresh()->status);
    }

    /** Ending the third batch would have finished the order, also with nothing made, had it not waited. */
    #[\PHPUnit\Framework\Attributes\TestWith([8, 4])]
    #[\PHPUnit\Framework\Attributes\TestWith([4, 0])]
    public function test_a_reopened_order_is_finished_when_the_batch_it_waited_for_is_cancelled(int $planned, int $more): void
    {
        $this->setting('production_flow_mode', 'transfer');
        ProductionFlow::forget();
        $finished = now()->subDay();
        $done = fn (int $number, int $produced, $at) => Batch::factory()->create([
            'work_order_id' => $this->order->id, 'batch_number' => $number, 'target_qty' => 4, 'produced_qty' => $produced, 'status' => Batch::STATUS_DONE, 'completed_at' => $at,
        ]);
        $done(2, 4, $finished);
        $this->order->update(['planned_qty' => $planned, 'produced_qty' => 4 + $more, 'completed_at' => $finished]);
        $done(3, $more, now()->subHour());

        $this->cancelBatch();

        $order = $this->order->fresh();
        $this->assertSame(WorkOrder::STATUS_DONE, $order->status);
        $this->assertTrue($order->completed_at->isAfter($finished->addHour()));
    }

    public function test_an_order_is_finished_whichever_of_its_last_batches_is_cancelled_first(): void
    {
        $this->setting('production_flow_mode', 'transfer');
        ProductionFlow::forget();
        Batch::factory()->create(['work_order_id' => $this->order->id, 'batch_number' => 2, 'target_qty' => 4, 'produced_qty' => 4, 'status' => Batch::STATUS_DONE]);
        $pending = Batch::factory()->create(['work_order_id' => $this->order->id, 'batch_number' => 3, 'target_qty' => 4, 'produced_qty' => 0, 'status' => Batch::STATUS_PENDING]);
        $this->order->update(['produced_qty' => 4]);

        $this->cancelBatch();
        $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $this->order->fresh()->status);

        $this->batch = $pending;
        $this->cancelBatch();
        $this->assertSame(WorkOrder::STATUS_DONE, $this->order->fresh()->status);
    }

    public function test_cancelling_the_only_batch_leaves_its_order_in_progress(): void
    {
        $this->cancelBatch();
        $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $this->order->fresh()->status);
    }

    public function test_in_transfer_flow_a_cancelled_batch_no_longer_counts_as_produced(): void
    {
        $this->setting('production_flow_mode', 'transfer');
        ProductionFlow::forget();
        Batch::factory()->create(['work_order_id' => $this->order->id, 'batch_number' => 2, 'target_qty' => 75, 'produced_qty' => 75, 'status' => Batch::STATUS_DONE]);
        $this->batch->update(['produced_qty' => 25]);
        $this->order->update(['produced_qty' => 100]);

        $this->cancelBatch();

        $this->assertEquals(75, (float) $this->order->fresh()->produced_qty);
    }

    public function test_a_finished_order_keeps_its_quantity_when_a_left_over_batch_is_cancelled(): void
    {
        $this->setting('production_flow_mode', 'transfer');
        ProductionFlow::forget();
        $this->batch->update(['produced_qty' => 1]);
        $this->assertTrue(WorkOrderService::complete($this->order, 4));

        $this->cancelBatch();

        $this->assertEquals(4, (float) $this->order->fresh()->produced_qty);
    }

    private function cancelBatch(int $status = 200): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/batches/{$this->batch->id}/cancel")->assertStatus($status);
    }

    public function test_cancelling_a_batch_puts_back_only_what_was_not_used(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 2, 1);

        $this->cancelBatch();

        $this->assertStock(available: 7, reserved: 0);
        $this->assertSame(Batch::STATUS_CANCELLED, $this->batch->fresh()->status);
        $allocation = $this->allocation();
        $this->assertSame(MaterialAllocation::STATUS_CONSUMED, $allocation->status);
        $this->assertEqualsWithDelta(2, (float) $allocation->consumed_qty, 0.0001);
        $this->assertEqualsWithDelta(1, (float) $allocation->returned_qty, 0.0001);

        // Once, and for good: the order being cancelled and reopened changes nothing.
        $this->cancelBatch(422);
        $this->send('cancel');
        $this->send('reopen');
        $this->assertStock(available: 7, reserved: 0);
        $this->assertSame(MaterialAllocation::STATUS_CONSUMED, $this->allocation()->status);
    }

    public function test_cancelling_a_batch_without_a_record_counts_the_pieces_dealt_with(): void
    {
        $this->setting('lot_tracking_enabled', true);
        $this->lot('A', 1, '2027-01-01');
        $this->lot('B', 9, '2027-06-01');
        $this->allocate();
        $this->step->update(['passed_qty' => 1, 'scrap_qty' => 1]);

        $this->cancelBatch();

        $this->assertStock(available: 8, reserved: 0);
        $this->assertSame(['A' => 0.5, 'B' => 7.5], $this->lots());
        $this->assertEqualsWithDelta(2, (float) BatchStepLotConsumption::sum('quantity_consumed'), 0.0001);
    }

    public function test_cancelling_the_batch_of_a_called_off_order_returns_nothing_twice(): void
    {
        $this->allocations->recordConsumption($this->allocate(), 3);
        $this->send('cancel');
        $this->cancelBatch();
        $this->assertStock(available: 7, reserved: 0);

        // Reopened, the cancelled batch takes nothing again.
        $this->send('reopen');
        $this->assertStock(available: 7, reserved: 0);
    }

    public function test_a_batch_stays_when_its_location_cannot_cover_what_it_used(): void
    {
        $store = Warehouse::create(['code' => 'RAW', 'name' => 'Raw', 'kind' => Warehouse::KIND_RAW_MATERIAL, 'is_default' => true, 'is_active' => true]);
        WarehouseStock::create(['warehouse_id' => $store->id, 'material_id' => $this->steel->id, 'quantity' => 1]);
        $this->allocate();
        $this->step->update(['passed_qty' => 3]);
        $this->setting('block_negative_stock', true);

        foreach ([fn () => $this->cancelBatch(422), fn () => $this->send('cancel', 422)] as $cancel) {
            $this->assertStringContainsString('RAW', $cancel()->json('message'));
            $this->assertStock(available: 6, reserved: 4);
            $this->assertSame(Batch::STATUS_IN_PROGRESS, $this->batch->fresh()->status);
            $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $this->order->fresh()->status);
        }
    }

    public function test_only_people_who_may_change_the_order_can_cancel_its_batch(): void
    {
        $this->allocate();
        $this->postJson("/api/v1/batches/{$this->batch->id}/cancel")->assertUnauthorized();

        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $this->actingAs($operator, 'sanctum')->postJson("/api/v1/batches/{$this->batch->id}/cancel")->assertForbidden();

        $this->assertStock(available: 6, reserved: 4);
    }

    public function test_only_people_who_may_change_the_order_can_cancel_it(): void
    {
        $this->allocate();
        $this->postJson("/api/v1/work-orders/{$this->order->id}/cancel")->assertUnauthorized();

        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $this->actingAs($operator, 'sanctum')->postJson("/api/v1/work-orders/{$this->order->id}/cancel")->assertForbidden();

        $this->assertStock(available: 6, reserved: 4);
        $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $this->order->fresh()->status);
    }
}
