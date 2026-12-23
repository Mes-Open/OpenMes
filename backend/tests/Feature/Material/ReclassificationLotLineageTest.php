<?php

namespace Tests\Feature\Material;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\BatchStepLotConsumption;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialReclassification;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Traceability\TraceabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A quantity reclassified out of a lot (#99) lands in a lot of the target
 * material that keeps the source lot's origin, instead of becoming stock no lot
 * accounts for, and recall / backward traces follow it.
 */
class ReclassificationLotLineageTest extends TestCase
{
    use RefreshDatabase;

    private Material $source;

    private Material $target;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->setLotTracking(true);

        $this->source = Material::factory()->create([
            'code' => 'ONION-A', 'name' => 'Onion grade A', 'unit_of_measure' => 'kg',
            'tracking_type' => 'batch', 'stock_quantity' => 500,
        ]);
        $this->target = Material::factory()->create([
            'code' => 'ONION-B', 'name' => 'Onion grade B', 'unit_of_measure' => 'kg',
            'tracking_type' => 'batch', 'stock_quantity' => 0,
        ]);

        $this->supervisor = tap(User::factory()->create(), fn ($u) => $u->assignRole('Supervisor'));
    }

    private function setLotTracking(bool $on): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'lot_tracking_enabled'], ['value' => json_encode($on)]);
    }

    private function sourceLot(array $attributes = []): MaterialLot
    {
        return MaterialLot::factory()->create([
            'lot_number' => 'L-100',
            'material_id' => $this->source->id,
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_received' => 100,
            'quantity_available' => 100,
            'unit_of_measure' => 'kg',
            'supplier_lot_no' => 'SUP-77',
            'supplier_reference' => 'Farm Nord',
            'source_container_no' => 'CONT-3',
            'manufacturing_date' => '2026-12-01',
            'expiry_date' => '2027-01-15',
            'received_at' => now()->subDays(5),
            ...$attributes,
        ]);
    }

    private function reclassify(array $body)
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->supervisor->createToken('t')->plainTextToken)
            ->postJson('/api/v1/material-reclassifications/class', [
                'source_material_id' => $this->source->id,
                'target_material_id' => $this->target->id,
                ...$body,
            ]);
    }

    public function test_quantity_from_a_lot_lands_in_a_target_lot_that_keeps_its_origin(): void
    {
        $warehouse = Warehouse::factory()->create();
        $lot = $this->sourceLot(['warehouse_id' => $warehouse->id]);

        $this->reclassify(['qty' => 40, 'source_lot_id' => $lot->id])->assertOk();

        $record = MaterialReclassification::firstWhere('type', MaterialReclassification::TYPE_CLASS);
        $targetLot = MaterialLot::where('material_id', $this->target->id)->sole();

        $this->assertSame($targetLot->id, $record->target_lot_id);
        $this->assertSame($lot->id, $targetLot->reclassified_from_lot_id);
        $this->assertSame('L-100-R'.$record->id, $targetLot->lot_number);
        $this->assertEqualsWithDelta(40.0, (float) $targetLot->quantity_received, 0.0001);
        $this->assertEqualsWithDelta(40.0, (float) $targetLot->quantity_available, 0.0001);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $targetLot->status);
        $this->assertSame($warehouse->id, $targetLot->warehouse_id);
        $this->assertSame('SUP-77', $targetLot->supplier_lot_no);
        $this->assertSame('Farm Nord', $targetLot->supplier_reference);
        $this->assertSame('CONT-3', $targetLot->source_container_no);
        $this->assertSame('2027-01-15', $targetLot->expiry_date->format('Y-m-d'));
        $this->assertSame($lot->received_at->toDateTimeString(), $targetLot->received_at->toDateTimeString());
        $this->assertNull($targetLot->source_batch_id);

        $this->assertEqualsWithDelta(60.0, (float) $lot->fresh()->quantity_available, 0.0001);
        $this->assertEqualsWithDelta(40.0, (float) $this->target->fresh()->stock_quantity, 0.0001);
    }

    public function test_a_lot_on_hold_stays_on_hold_after_regrading(): void
    {
        $lot = $this->sourceLot([
            'status' => MaterialLot::STATUS_QUARANTINE,
            'hold_reason' => 'Moisture above limit',
            'held_at' => now()->subDay(),
        ]);

        $this->reclassify(['qty' => 25, 'source_lot_id' => $lot->id])->assertOk();

        $targetLot = MaterialLot::where('material_id', $this->target->id)->sole();
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $targetLot->status);
        $this->assertSame('Moisture above limit', $targetLot->hold_reason);
        $this->assertNotNull($targetLot->held_at);
    }

    public function test_regrading_a_whole_lot_gives_a_released_target_lot(): void
    {
        $lot = $this->sourceLot();

        $this->reclassify(['qty' => 100, 'source_lot_id' => $lot->id])->assertOk();

        $this->assertSame(MaterialLot::STATUS_CONSUMED, $lot->fresh()->status);
        $targetLot = MaterialLot::where('material_id', $this->target->id)->sole();
        $this->assertSame(MaterialLot::STATUS_RELEASED, $targetLot->status);
        $this->assertEqualsWithDelta(100.0, (float) $targetLot->quantity_available, 0.0001);
    }

    public function test_target_not_tracked_by_lot_gets_plain_stock(): void
    {
        $this->target->update(['tracking_type' => 'none']);
        $lot = $this->sourceLot();

        $this->reclassify(['qty' => 40, 'source_lot_id' => $lot->id])->assertOk();

        $this->assertSame(0, MaterialLot::where('material_id', $this->target->id)->count());
        $this->assertNull(MaterialReclassification::sole()->target_lot_id);
        $this->assertEqualsWithDelta(40.0, (float) $this->target->fresh()->stock_quantity, 0.0001);
    }

    public function test_plant_without_lot_tracking_gets_plain_stock(): void
    {
        $this->setLotTracking(false);
        $lot = $this->sourceLot();

        $this->reclassify(['qty' => 40, 'source_lot_id' => $lot->id])->assertOk();

        $this->assertSame(0, MaterialLot::where('material_id', $this->target->id)->count());
    }

    public function test_reclassification_without_a_source_lot_creates_no_lot(): void
    {
        $this->reclassify(['qty' => 40])->assertOk();

        $this->assertSame(0, MaterialLot::where('material_id', $this->target->id)->count());
        $this->assertEqualsWithDelta(460.0, (float) $this->source->fresh()->stock_quantity, 0.0001);
    }

    public function test_a_taken_lot_number_gets_a_counter(): void
    {
        $lot = $this->sourceLot();
        $nextId = (int) MaterialReclassification::max('id') + 1;
        MaterialLot::factory()->create(['lot_number' => 'L-100-R'.$nextId, 'material_id' => $this->target->id]);

        $this->reclassify(['qty' => 10, 'source_lot_id' => $lot->id])->assertOk();

        $created = MaterialLot::where('reclassified_from_lot_id', $lot->id)->sole();
        $this->assertSame('L-100-R'.$nextId.'-2', $created->lot_number);
    }

    public function test_more_than_the_lot_holds_is_refused_without_a_target_lot(): void
    {
        $lot = $this->sourceLot(['quantity_available' => 30]);

        $this->reclassify(['qty' => 40, 'source_lot_id' => $lot->id])->assertStatus(422);

        $this->assertSame(0, MaterialLot::where('material_id', $this->target->id)->count());
        $this->assertSame(0, MaterialReclassification::count());
        $this->assertEqualsWithDelta(30.0, (float) $lot->fresh()->quantity_available, 0.0001);
    }

    public function test_operator_cannot_reclassify_a_lot(): void
    {
        $lot = $this->sourceLot();
        $operator = tap(User::factory()->create(), fn ($u) => $u->assignRole('Operator'));

        $this->withHeader('Authorization', 'Bearer '.$operator->createToken('t')->plainTextToken)
            ->postJson('/api/v1/material-reclassifications/class', [
                'source_material_id' => $this->source->id,
                'target_material_id' => $this->target->id,
                'qty' => 10,
                'source_lot_id' => $lot->id,
            ])->assertForbidden();

        $this->assertSame(0, MaterialLot::where('material_id', $this->target->id)->count());
        $this->assertEqualsWithDelta(100.0, (float) $lot->fresh()->quantity_available, 0.0001);
    }

    public function test_guest_cannot_reclassify_a_lot(): void
    {
        $lot = $this->sourceLot();

        $this->postJson('/api/v1/material-reclassifications/class', [
            'source_material_id' => $this->source->id,
            'target_material_id' => $this->target->id,
            'qty' => 10,
            'source_lot_id' => $lot->id,
        ])->assertUnauthorized();

        $this->assertSame(0, MaterialLot::where('material_id', $this->target->id)->count());
    }

    public function test_recall_of_the_source_lot_reaches_what_used_the_regraded_lot(): void
    {
        $lot = $this->sourceLot();
        $this->reclassify(['qty' => 40, 'source_lot_id' => $lot->id])->assertOk();
        $targetLot = MaterialLot::where('material_id', $this->target->id)->sole();

        $wo = WorkOrder::factory()->create(['order_no' => 'WO-REGRADE-1']);
        $batch = Batch::factory()->create(['work_order_id' => $wo->id]);
        $step = BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => 1]);
        BatchStepLotConsumption::create([
            'batch_step_id' => $step->id,
            'material_lot_id' => $targetLot->id,
            'quantity_consumed' => 15,
            'consumed_at' => now(),
            'recorded_by_id' => $this->supervisor->id,
        ]);

        $recall = app(TraceabilityService::class)->recallImpact(collect([$lot->fresh()]));

        $this->assertSame(['WO-REGRADE-1'], array_column($recall['work_orders'], 'order_no'));
        $this->assertCount(1, $recall['reclassified_lots']);
        $this->assertSame($targetLot->lot_number, $recall['reclassified_lots'][0]['lot_number']);
        $this->assertSame('Onion grade B', $recall['reclassified_lots'][0]['material']);
    }

    public function test_recall_lists_regraded_stock_nobody_has_used_yet(): void
    {
        $lot = $this->sourceLot();
        $this->reclassify(['qty' => 40, 'source_lot_id' => $lot->id])->assertOk();

        $recall = app(TraceabilityService::class)->recallImpact(collect([$lot->fresh()]));

        $this->assertSame([], $recall['work_orders']);
        $this->assertCount(1, $recall['reclassified_lots']);
        $this->assertEqualsWithDelta(40.0, $recall['reclassified_lots'][0]['quantity_available'], 0.0001);
    }

    public function test_backward_trace_of_the_regraded_lot_leads_to_the_source_lot(): void
    {
        $lot = $this->sourceLot();
        $this->reclassify(['qty' => 40, 'source_lot_id' => $lot->id])->assertOk();
        $targetLot = MaterialLot::where('material_id', $this->target->id)->sole();

        $node = app(TraceabilityService::class)->backwardTraceLot($targetLot);

        $this->assertSame('L-100', $node['reclassified_from']['lot_number']);
        $this->assertSame('Onion grade A', $node['reclassified_from']['material']);
        $this->assertCount(1, $node['ingredients']);
        $this->assertSame('L-100', $node['ingredients'][0]['lot']['lot_number']);
        $this->assertSame('SUP-77', $node['ingredients'][0]['supplier_lot_no']);
    }

    /**
     * Builds a chain of lots, each regraded out of the one before, and returns
     * them in order (the source lot first).
     *
     * @return array<int, MaterialLot>
     */
    private function regradeChain(int $links): array
    {
        $chain = [$this->sourceLot()];
        for ($i = 1; $i <= $links; $i++) {
            $chain[] = MaterialLot::factory()->create([
                'lot_number' => 'L-100-R'.$i,
                'material_id' => $this->target->id,
                'status' => MaterialLot::STATUS_RELEASED,
                'quantity_received' => 10,
                'quantity_available' => 10,
                'unit_of_measure' => 'kg',
                'reclassified_from_lot_id' => $chain[$i - 1]->id,
            ]);
        }

        return $chain;
    }

    public function test_recall_through_a_chain_longer_than_the_walk_says_it_is_incomplete(): void
    {
        $chain = $this->regradeChain(12);

        $recall = app(TraceabilityService::class)->recallImpact(collect([$chain[0]->fresh()]));

        $this->assertTrue($recall['truncated']);
        $this->assertLessThan(12, count($recall['reclassified_lots']));
    }

    public function test_recall_through_a_chain_that_fits_the_walk_is_complete(): void
    {
        $chain = $this->regradeChain(10);

        $wo = WorkOrder::factory()->create(['order_no' => 'WO-CHAIN-END']);
        $batch = Batch::factory()->create(['work_order_id' => $wo->id]);
        $step = BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => 1]);
        BatchStepLotConsumption::create([
            'batch_step_id' => $step->id,
            'material_lot_id' => end($chain)->id,
            'quantity_consumed' => 5,
            'consumed_at' => now(),
            'recorded_by_id' => $this->supervisor->id,
        ]);

        $recall = app(TraceabilityService::class)->recallImpact(collect([$chain[0]->fresh()]));

        $this->assertFalse($recall['truncated']);
        $this->assertCount(10, $recall['reclassified_lots']);
        $this->assertSame(['WO-CHAIN-END'], array_column($recall['work_orders'], 'order_no'));
    }
}
