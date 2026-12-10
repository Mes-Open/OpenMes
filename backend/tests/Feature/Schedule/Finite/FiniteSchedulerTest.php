<?php

namespace Tests\Feature\Schedule\Finite;

use App\Enums\ScheduledOperationStatus;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\MaintenanceEvent;
use App\Models\Material;
use App\Models\ScheduledOperation;
use App\Models\WorkOrder;
use App\Models\WorkstationType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The deterministic finite-capacity scheduler: calendars, maintenance,
 * efficiency, committed load, precedence, equipment-class pools, material,
 * workforce and qualification constraints, lateness and repeatability.
 */
class FiniteSchedulerTest extends TestCase
{
    use RefreshDatabase;
    use SchedulesFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSchedule();
    }

    public function test_sequential_routing_is_placed_back_to_back(): void
    {
        $line = $this->line();
        $order = $this->order($line, [
            ['estimated_duration_minutes' => 60],
            ['estimated_duration_minutes' => 120],
            ['estimated_duration_minutes' => 60],
        ]);

        $ops = $this->opsFor($this->schedule(), $order);

        $this->assertCount(3, $ops);
        $this->assertEquals($this->at('2026-10-12 06:00'), $ops[0]['planned_start_at']);
        $this->assertEquals($this->at('2026-10-12 07:00'), $ops[1]['planned_start_at']);
        $this->assertEquals($this->at('2026-10-12 09:00'), $ops[2]['planned_start_at']);
        $this->assertEquals($this->at('2026-10-12 10:00'), $ops[2]['planned_end_at']);
        foreach ($ops as $op) {
            $this->assertSame(ScheduledOperationStatus::Scheduled, $op['status']);
            $this->assertSame(ScheduledOperation::SOURCE_LINE, $op['resource_source']);
        }
    }

    public function test_standard_times_drive_duration(): void
    {
        $line = $this->line();
        // 15 min setup + 10 units × 4.5 min = 60 min
        $order = $this->order($line, [['setup_time_minutes' => 15, 'run_time_per_unit_minutes' => 4.5, 'estimated_duration_minutes' => 999]]);

        $op = $this->opsFor($this->schedule(), $order)[0];

        $this->assertSame(60, $op['duration_minutes']);
        $this->assertSame(15, $op['setup_minutes']);
    }

    public function test_an_operation_pauses_across_non_working_time(): void
    {
        $line = $this->line();
        $order = $this->order($line, [['estimated_duration_minutes' => 600]]);

        $op = $this->opsFor($this->schedule(), $order)[0];

        // 8 h on Monday, the remaining 2 h on Tuesday morning.
        $this->assertEquals($this->at('2026-10-12 06:00'), $op['planned_start_at']);
        $this->assertEquals($this->at('2026-10-13 08:00'), $op['planned_end_at']);
    }

    public function test_maintenance_removes_capacity(): void
    {
        $line = $this->line();
        MaintenanceEvent::create([
            'title' => 'PM', 'event_type' => MaintenanceEvent::TYPE_PLANNED, 'status' => MaintenanceEvent::STATUS_PENDING,
            'line_id' => $line->id, 'scheduled_at' => $this->at('2026-10-12 06:00'), 'scheduled_end_at' => $this->at('2026-10-12 08:00'),
        ]);
        $order = $this->order($line, [['estimated_duration_minutes' => 60]]);

        $op = $this->opsFor($this->schedule(), $order)[0];

        $this->assertEquals($this->at('2026-10-12 08:00'), $op['planned_start_at']);
    }

    public function test_planning_efficiency_stretches_duration(): void
    {
        $line = $this->line(['planning_efficiency_pct' => 50]);
        $order = $this->order($line, [['estimated_duration_minutes' => 60]]);

        $op = $this->opsFor($this->schedule(), $order)[0];

        $this->assertSame(120, $op['duration_minutes']);
        $this->assertEquals($this->at('2026-10-12 08:00'), $op['planned_end_at']);
    }

    public function test_committed_minute_plans_are_worked_around(): void
    {
        $line = $this->line();
        $this->order($line, [['estimated_duration_minutes' => 240]], [
            'planned_start_at' => $this->at('2026-10-12 06:00'),
            'planned_end_at' => $this->at('2026-10-12 10:00'),
        ]);
        $order = $this->order($line, [['estimated_duration_minutes' => 60]]);

        $op = $this->opsFor($this->schedule(), $order)[0];

        $this->assertEquals($this->at('2026-10-12 10:00'), $op['planned_start_at']);
    }

    public function test_fixed_workstation_is_respected(): void
    {
        $line = $this->line();
        $type = WorkstationType::factory()->create();
        $free = $this->station($line, $type);
        $fixed = $this->station($line, $type);
        $order = $this->order($line, [['estimated_duration_minutes' => 60, 'workstation_id' => $fixed->id, 'workstation_type_id' => $type->id]]);

        $op = $this->opsFor($this->schedule(), $order)[0];

        $this->assertSame($fixed->id, $op['workstation_id']);
        $this->assertSame(ScheduledOperation::SOURCE_FIXED, $op['resource_source']);
        $this->assertNotSame($free->id, $op['workstation_id']);
    }

    public function test_equipment_class_pool_picks_the_free_eligible_station(): void
    {
        $line = $this->line();
        $cnc = WorkstationType::factory()->create();
        $other = WorkstationType::factory()->create();
        $cnc1 = $this->station($line, $cnc);
        $cnc2 = $this->station($line, $cnc);
        $this->station($line, $other); // free but incompatible

        $first = $this->order($line, [['estimated_duration_minutes' => 240, 'workstation_type_id' => $cnc->id]], ['priority' => 10]);
        $second = $this->order($line, [['estimated_duration_minutes' => 60, 'workstation_type_id' => $cnc->id]]);

        $result = $this->schedule();
        $a = $this->opsFor($result, $first)[0];
        $b = $this->opsFor($result, $second)[0];

        $this->assertSame($cnc1->id, $a['workstation_id']);
        $this->assertSame($cnc2->id, $b['workstation_id']);
        $this->assertSame(ScheduledOperation::SOURCE_AUTO, $b['resource_source']);
        $this->assertEquals($this->at('2026-10-12 06:00'), $b['planned_start_at']);
    }

    public function test_a_single_station_serializes_work(): void
    {
        $line = $this->line();
        $type = WorkstationType::factory()->create();
        $this->station($line, $type);
        $first = $this->order($line, [['estimated_duration_minutes' => 120, 'workstation_type_id' => $type->id]], ['priority' => 5]);
        $second = $this->order($line, [['estimated_duration_minutes' => 60, 'workstation_type_id' => $type->id]]);

        $result = $this->schedule();

        $this->assertEquals($this->at('2026-10-12 08:00'), $this->opsFor($result, $second)[0]['planned_start_at']);
        $this->assertEquals($this->at('2026-10-12 06:00'), $this->opsFor($result, $first)[0]['planned_start_at']);
    }

    public function test_missing_equipment_blocks_the_step_and_its_successors(): void
    {
        $line = $this->line();
        $type = WorkstationType::factory()->create(); // no stations
        $order = $this->order($line, [
            ['estimated_duration_minutes' => 60, 'workstation_type_id' => $type->id],
            ['estimated_duration_minutes' => 60],
        ]);

        $ops = $this->opsFor($this->schedule(), $order);

        $this->assertSame(ScheduledOperationStatus::InfeasibleNoEligibleWorkstation, $ops[0]['status']);
        $this->assertSame('no_eligible_workstation', $ops[0]['reasons'][0]['code']);
        $this->assertSame(ScheduledOperationStatus::InfeasiblePredecessor, $ops[1]['status']);
        $this->assertNull($ops[1]['planned_start_at']);
    }

    public function test_unestimated_step_is_reported_not_guessed(): void
    {
        $line = $this->line();
        $order = $this->order($line, [['estimated_duration_minutes' => null]]);

        $op = $this->opsFor($this->schedule(), $order)[0];

        $this->assertSame(ScheduledOperationStatus::InfeasibleUnestimated, $op['status']);
    }

    public function test_capacity_beyond_the_horizon_is_infeasible(): void
    {
        $line = $this->line();
        $order = $this->order($line, [['estimated_duration_minutes' => 60 * 8 * 3]]);

        $op = $this->opsFor($this->schedule(['end' => $this->monday->copy()->addDays(1)]), $order)[0];

        $this->assertSame(ScheduledOperationStatus::InfeasibleResourceCapacity, $op['status']);
        $this->assertSame('resource_capacity', $op['reasons'][0]['code']);
    }

    public function test_material_shortage_makes_the_order_infeasible_without_inventing_a_date(): void
    {
        $line = $this->line();
        $material = Material::factory()->create(['stock_quantity' => 0]);
        $order = $this->order($line, [['estimated_duration_minutes' => 60]]);
        $order->update(['process_snapshot' => array_merge($order->process_snapshot, ['bom' => [[
            'material_id' => $material->id, 'material_code' => $material->code, 'quantity_per_unit' => 1, 'scrap_percentage' => 0,
        ]]])]);

        $op = $this->opsFor($this->schedule(), $order)[0];

        $this->assertSame(ScheduledOperationStatus::InfeasibleMaterial, $op['status']);
        $this->assertSame('material', $op['reasons'][0]['code']);
        $this->assertArrayHasKey('material_ready_at', $op['reasons'][0]);
        $this->assertNull($op['reasons'][0]['material_ready_at']);
        $this->assertNull($op['planned_start_at']);

        $ignored = $this->opsFor($this->schedule(['respectMaterial' => false]), $order)[0];
        $this->assertSame(ScheduledOperationStatus::Scheduled, $ignored['status']);
    }

    public function test_stock_is_netted_across_orders_in_scheduling_order(): void
    {
        $line = $this->line();
        $material = Material::factory()->create(['stock_quantity' => 15]);
        $bom = [['material_id' => $material->id, 'material_code' => $material->code, 'quantity_per_unit' => 1, 'scrap_percentage' => 0]];
        $first = $this->order($line, [['estimated_duration_minutes' => 60]], ['priority' => 9]);
        $second = $this->order($line, [['estimated_duration_minutes' => 60]], ['priority' => 1]);
        foreach ([$first, $second] as $order) {
            $order->update(['process_snapshot' => array_merge($order->process_snapshot, ['bom' => $bom])]);
        }

        $result = $this->schedule();

        // 15 in stock covers one order of 10, not both.
        $this->assertSame(ScheduledOperationStatus::Scheduled, $this->opsFor($result, $first)[0]['status']);
        $second = $this->opsFor($result, $second)[0];
        $this->assertSame(ScheduledOperationStatus::InfeasibleMaterial, $second['status']);
        $this->assertEquals(5, $second['reasons'][0]['shortages'][0]['missing_qty']);

        // Each order on its own is still covered — the question asked when one starts.
        $this->assertSame([], app(\App\Services\Material\MaterialAllocationService::class)
            ->shortagesForWorkOrders(\App\Models\WorkOrder::whereKey([$first->id])->get()));
    }

    public function test_material_of_orders_planned_outside_the_run_is_left_to_them(): void
    {
        $line = $this->line();
        $material = Material::factory()->create(['stock_quantity' => 15, 'reserved_quantity' => 0]);
        $bom = [['material_id' => $material->id, 'material_code' => $material->code, 'quantity_per_unit' => 1, 'scrap_percentage' => 0]];
        $other = $this->order($line, [['estimated_duration_minutes' => 60]]);
        $order = $this->order($line, [['estimated_duration_minutes' => 60]]);
        foreach ([$other, $order] as $o) {
            $o->update(['process_snapshot' => array_merge($o->process_snapshot, ['bom' => $bom])]);
        }

        // A due date alone is a deadline: it takes nothing from the run.
        $other->update(['due_date' => $this->monday->copy()->addDays(2)]);
        $this->assertSame(ScheduledOperationStatus::Scheduled, $this->opsFor($this->schedule(['workOrderIds' => [$order->id]]), $order)[0]['status']);

        $other->update(['planned_start_at' => $this->monday->copy()->addDays(2)]);
        $op = $this->opsFor($this->schedule(['workOrderIds' => [$order->id]]), $order)[0];

        $this->assertSame(ScheduledOperationStatus::InfeasibleMaterial, $op['status']);
        $this->assertEquals(5, $op['reasons'][0]['shortages'][0]['missing_qty']);
        $this->assertEquals(10, $op['reasons'][0]['shortages'][0]['claimed_qty']);

        // In the run itself it claims nothing twice.
        $both = $this->schedule(['scope' => \App\Services\Schedule\Finite\SchedulingRequest::SCOPE_ALL, 'workOrderIds' => [$order->id, $other->id]]);
        $this->assertCount(1, array_filter(
            [$this->opsFor($both, $order)[0], $this->opsFor($both, $other)[0]],
            fn ($result) => $result['status'] === ScheduledOperationStatus::InfeasibleMaterial,
        ));
    }

    /** Two orders for 10 pieces each, one kilogram a piece. @return array{0: \App\Models\WorkOrder, 1: \App\Models\WorkOrder} */
    private function twoOrdersOfOneMaterial(float $stock): array
    {
        $line = $this->line();
        $material = Material::factory()->create(['stock_quantity' => $stock, 'reserved_quantity' => 0]);

        return array_map(function () use ($line, $material) {
            $order = $this->order($line, [['estimated_duration_minutes' => 60]]);
            $order->update(['process_snapshot' => array_merge($order->process_snapshot, [
                'bom' => [['material_id' => $material->id, 'material_code' => $material->code, 'quantity_per_unit' => 1, 'scrap_percentage' => 0]],
            ])]);

            return $order;
        }, [0, 1]);
    }

    public function test_a_running_order_in_the_run_takes_its_material_before_one_planned_later(): void
    {
        [$running, $later] = $this->twoOrdersOfOneMaterial(15);
        $running->update(['status' => \App\Models\WorkOrder::STATUS_IN_PROGRESS]);
        $later->update(['planned_start_at' => $this->monday->copy()->addWeeks(3)]);

        $this->assertSame(ScheduledOperationStatus::Scheduled, $this->opsFor($this->schedule(), $running)[0]['status']);
    }

    public function test_a_running_step_keeps_its_workstation_when_its_order_is_short(): void
    {
        [$short] = $this->twoOrdersOfOneMaterial(5);
        $short->update(['status' => \App\Models\WorkOrder::STATUS_IN_PROGRESS]);
        $station = $this->station($short->line);
        $short->update(['process_snapshot' => array_merge($short->process_snapshot, ['steps' => [
            ['step_number' => 10, 'name' => 'Cut', 'estimated_duration_minutes' => 60, 'required_operators' => 1, 'workstation_id' => $station->id],
            ['step_number' => 20, 'name' => 'Weld', 'estimated_duration_minutes' => 60, 'required_operators' => 1, 'workstation_id' => $station->id],
        ]])]);
        $batch = \App\Models\Batch::factory()->create(['work_order_id' => $short->id, 'target_qty' => 10, 'status' => \App\Models\Batch::STATUS_IN_PROGRESS]);
        foreach ([[10, 'IN_PROGRESS'], [20, 'PENDING']] as [$number, $status]) {
            \App\Models\BatchStep::factory()->create([
                'batch_id' => $batch->id, 'step_number' => $number, 'status' => $status, 'workstation_id' => $station->id,
                'started_at' => $status === 'IN_PROGRESS' ? now() : null,
            ]);
        }

        $statuses = array_column($this->opsFor($this->schedule(['workOrderIds' => [$short->id]]), $short), 'status');

        $this->assertSame([ScheduledOperationStatus::Scheduled, ScheduledOperationStatus::InfeasibleMaterial], $statuses);
    }

    /** @return array<string, bool> */
    public static function shortOrNot(): array
    {
        return ['covered' => [false], 'short of material' => [true]];
    }

    #[DataProvider('shortOrNot')]
    public function test_a_running_step_holds_its_station_before_waiting_work_of_a_higher_priority(bool $short): void
    {
        $line = $this->line();
        $station = $this->station($line);
        $running = $this->order($line, [['estimated_duration_minutes' => 120, 'workstation_id' => $station->id]], ['status' => WorkOrder::STATUS_IN_PROGRESS, 'priority' => 1]);
        $waiting = $this->order($line, [['estimated_duration_minutes' => 60, 'workstation_id' => $station->id]], ['priority' => 9]);
        if ($short) {
            $material = Material::factory()->create(['stock_quantity' => 0, 'reserved_quantity' => 0]);
            $running->update(['process_snapshot' => array_merge($running->process_snapshot, [
                'bom' => [['material_id' => $material->id, 'material_code' => $material->code, 'quantity_per_unit' => 1, 'scrap_percentage' => 0]],
            ])]);
        }
        $batch = Batch::create(['work_order_id' => $running->id, 'batch_number' => 1, 'target_qty' => 10, 'status' => Batch::STATUS_IN_PROGRESS]);
        BatchStep::create(['batch_id' => $batch->id, 'step_number' => 10, 'name' => 'Step 1', 'status' => BatchStep::STATUS_IN_PROGRESS, 'started_at' => $this->at('2026-10-12 05:00'), 'workstation_id' => $station->id]);

        $result = $this->schedule();

        // 120 minutes, 60 of them gone: the running step holds the station until 07:00.
        $held = $this->opsFor($result, $running)[0];
        $this->assertSame(ScheduledOperationStatus::Scheduled, $held['status']);
        $this->assertEquals($this->at('2026-10-12 07:00'), $held['planned_end_at']);
        $this->assertEquals($this->at('2026-10-12 07:00'), $this->opsFor($result, $waiting)[0]['planned_start_at']);
    }

    public function test_a_draft_is_stale_once_what_it_placed_is_short(): void
    {
        [$order, $other] = $this->twoOrdersOfOneMaterial(15);
        $material = Material::sole();
        $service = app(\App\Services\Schedule\Finite\ScheduleSimulationService::class);
        $generate = fn (bool $respect = true) => $service->generate(
            $this->request(['workOrderIds' => [$order->id], 'respectMaterial' => $respect]),
            \App\Models\User::factory()->create(),
        );
        // Past the draft's horizon, so nothing else it reads changes.
        $plan = fn (array $attributes) => \App\Models\WorkOrder::whereKey($other->id)->update($attributes);
        $later = $this->monday->copy()->addWeeks(6);
        $draft = $generate();
        $code = function () use ($service, &$draft) {
            return $service->staleReason($draft->fresh())['code'] ?? null;
        };
        $this->assertNull($code());

        // Planned, the other order takes 10 of the 15.
        $plan(['planned_start_at' => $later]);
        $this->assertSame('material', $code());
        $this->assertStringContainsString($order->order_no, $service->staleReason($draft->fresh())['message']);
        $this->assertStringNotContainsString($other->order_no, $service->staleReason($draft->fresh())['message']);

        // Short itself it takes nothing, until it starts and keeps what there is.
        $plan(['planned_qty' => 20]);
        $this->assertNull($code());
        $plan(['status' => \App\Models\WorkOrder::STATUS_IN_PROGRESS]);
        $this->assertSame('material', $code());
        $plan(['status' => \App\Models\WorkOrder::STATUS_DONE]);
        $this->assertNull($code());

        // Stock matters only when it no longer covers what was placed.
        $material->update(['stock_quantity' => 11]);
        $this->assertNull($code());
        $material->update(['stock_quantity' => 9]);
        $this->assertSame('material', $code());

        // An order the draft left out as short does not make it stale, nor does
        // any when the run ignored material.
        $draft = $generate();
        $this->assertNull($code());
        $draft = $generate(false);
        $this->assertNull($code());
    }

    public function test_a_draft_ignores_a_shortage_of_an_order_it_could_not_place(): void
    {
        [$order] = $this->twoOrdersOfOneMaterial(15);
        $other = Material::factory()->create(['stock_quantity' => 10, 'reserved_quantity' => 0]);
        // It has its material, but no duration to be placed with.
        $unplaced = $this->order($order->line, [['estimated_duration_minutes' => null]]);
        $unplaced->update(['process_snapshot' => array_merge($unplaced->process_snapshot, [
            'bom' => [['material_id' => $other->id, 'material_code' => $other->code, 'quantity_per_unit' => 1, 'scrap_percentage' => 0]],
        ])]);
        $service = app(\App\Services\Schedule\Finite\ScheduleSimulationService::class);
        $draft = $service->generate($this->request(['workOrderIds' => [$order->id, $unplaced->id]]), \App\Models\User::factory()->create());
        $row = collect($draft->summary['work_orders'])->firstWhere('work_order_id', $unplaced->id);
        $this->assertSame([false, null], [$row['material_constrained'], $row['planned_start_at']]);

        $other->update(['stock_quantity' => 5]);

        $this->assertNull($service->staleReason($draft->fresh()));
    }

    public function test_a_draft_notices_an_order_that_becomes_covered_when_another_leaves(): void
    {
        [$order, $first] = $this->twoOrdersOfOneMaterial(100);
        $second = $this->order($order->line, [['estimated_duration_minutes' => 60]]);
        $second->update(['process_snapshot' => $first->process_snapshot]);
        $later = $this->monday->copy()->addWeeks(6);
        $order->update(['planned_qty' => 40]);
        $first->update(['planned_qty' => 60, 'planned_start_at' => $later]);
        $second->update(['planned_qty' => 90, 'planned_start_at' => $later->copy()->addDay()]); // short behind the first
        $service = app(\App\Services\Schedule\Finite\ScheduleSimulationService::class);
        $draft = $service->generate($this->request(['workOrderIds' => [$order->id]]), \App\Models\User::factory()->create());
        $this->assertNull($service->staleReason($draft->fresh()));

        $first->update(['status' => \App\Models\WorkOrder::STATUS_CANCELLED]);

        $this->assertSame('material', $service->staleReason($draft->fresh())['code']);
    }

    public function test_operators_constrain_parallel_work(): void
    {
        $this->fakeWorkforce(operators: 2);
        $line = $this->line();
        $type = WorkstationType::factory()->create();
        $this->station($line, $type);
        $this->station($line, $type);
        $first = $this->order($line, [['estimated_duration_minutes' => 120, 'workstation_type_id' => $type->id, 'required_operators' => 2]], ['priority' => 5]);
        $second = $this->order($line, [['estimated_duration_minutes' => 60, 'workstation_type_id' => $type->id, 'required_operators' => 2]]);

        $result = $this->schedule();

        // A second machine is free, but both operators are on the first job.
        $this->assertEquals($this->at('2026-10-12 08:00'), $this->opsFor($result, $second)[0]['planned_start_at']);
        $this->assertEquals($this->at('2026-10-12 06:00'), $this->opsFor($result, $first)[0]['planned_start_at']);
    }

    public function test_sequential_jobs_do_not_add_up_their_crews(): void
    {
        // 3 operators, 3 stations. A1 and A2 need 2 people each, so they cannot
        // overlap (4 > 3): A1 06–07, A2 07–08. A 2 h one-person job from 06:00
        // overlaps both, but never more than 2 + 1 = 3 people at once — it must
        // not be pushed back as if A1 and A2 needed 4 people simultaneously.
        $this->fakeWorkforce(operators: 3);
        $line = $this->line();
        $type = WorkstationType::factory()->create();
        foreach (range(1, 3) as $i) {
            $this->station($line, $type);
        }
        $step = fn (int $minutes, int $people) => [['estimated_duration_minutes' => $minutes, 'workstation_type_id' => $type->id, 'required_operators' => $people]];
        $a1 = $this->order($line, $step(60, 2), ['priority' => 9]);
        $a2 = $this->order($line, $step(60, 2), ['priority' => 8]);
        $long = $this->order($line, $step(120, 1), ['priority' => 1]);

        $result = $this->schedule();

        $this->assertEquals($this->at('2026-10-12 06:00'), $this->opsFor($result, $a1)[0]['planned_start_at']);
        $this->assertEquals($this->at('2026-10-12 07:00'), $this->opsFor($result, $a2)[0]['planned_start_at']);
        $this->assertEquals($this->at('2026-10-12 06:00'), $this->opsFor($result, $long)[0]['planned_start_at']);
    }

    public function test_too_few_operators_is_a_workforce_infeasibility(): void
    {
        $this->fakeWorkforce(operators: 1);
        $line = $this->line();
        $order = $this->order($line, [['estimated_duration_minutes' => 60, 'required_operators' => 3]]);

        $op = $this->opsFor($this->schedule(['end' => $this->monday->copy()->addDays(2)]), $order)[0];

        $this->assertSame(ScheduledOperationStatus::InfeasibleWorkforceCapacity, $op['status']);
    }

    public function test_untracked_workforce_never_constrains(): void
    {
        $line = $this->line();
        $order = $this->order($line, [['estimated_duration_minutes' => 60, 'required_operators' => 50]]);

        $this->assertSame(ScheduledOperationStatus::Scheduled, $this->opsFor($this->schedule(), $order)[0]['status']);
    }

    public function test_required_skills_constrain_only_when_configured(): void
    {
        $this->fakeWorkforce(operators: 5, qualified: 0);
        $line = $this->line();
        $skilled = $this->order($line, [['estimated_duration_minutes' => 60, 'required_skill_ids' => [7]]]);
        $plain = $this->order($line, [['estimated_duration_minutes' => 60]]);

        $result = $this->schedule(['end' => $this->monday->copy()->addDays(2)]);

        $this->assertSame(ScheduledOperationStatus::InfeasibleQualification, $this->opsFor($result, $skilled)[0]['status']);
        $this->assertSame(ScheduledOperationStatus::Scheduled, $this->opsFor($result, $plain)[0]['status']);
    }

    public function test_higher_priority_goes_first(): void
    {
        $line = $this->line();
        $low = $this->order($line, [['estimated_duration_minutes' => 60]], ['priority' => 1]);
        $high = $this->order($line, [['estimated_duration_minutes' => 60]], ['priority' => 9]);

        $result = $this->schedule();

        $this->assertEquals($this->at('2026-10-12 06:00'), $this->opsFor($result, $high)[0]['planned_start_at']);
        $this->assertEquals($this->at('2026-10-12 07:00'), $this->opsFor($result, $low)[0]['planned_start_at']);
    }

    public function test_finishing_after_the_due_date_is_flagged_late(): void
    {
        $line = $this->line();
        $order = $this->order($line, [['estimated_duration_minutes' => 600]], ['due_date' => $this->at('2026-10-12')]);

        $result = $this->schedule();
        $op = $this->opsFor($result, $order)[0];

        $this->assertSame(ScheduledOperationStatus::ScheduledLate, $op['status']);
        $this->assertContains('late', array_column($op['reasons'], 'code'));
        $this->assertTrue(collect($result['work_orders'])->firstWhere('work_order_id', $order->id)['late']);
    }

    public function test_finished_steps_drop_out_and_running_steps_are_pinned(): void
    {
        $line = $this->line();
        $order = $this->order($line, [
            ['estimated_duration_minutes' => 60],
            ['estimated_duration_minutes' => 120],
            ['estimated_duration_minutes' => 60],
        ], ['status' => WorkOrder::STATUS_IN_PROGRESS]);
        $batch = Batch::create(['work_order_id' => $order->id, 'batch_number' => 1, 'target_qty' => 10, 'status' => Batch::STATUS_IN_PROGRESS]);
        BatchStep::create(['batch_id' => $batch->id, 'step_number' => 10, 'name' => 'Step 1', 'status' => BatchStep::STATUS_DONE]);
        BatchStep::create(['batch_id' => $batch->id, 'step_number' => 20, 'name' => 'Step 2', 'status' => BatchStep::STATUS_IN_PROGRESS, 'started_at' => $this->at('2026-10-12 05:00')]);
        BatchStep::create(['batch_id' => $batch->id, 'step_number' => 30, 'name' => 'Step 3', 'status' => BatchStep::STATUS_PENDING]);

        $ops = $this->opsFor($this->schedule(), $order);

        $this->assertSame([20, 30], array_column($ops, 'step_number'));
        // 120 min estimate, 60 already elapsed → holds the line 06:00–07:00.
        $this->assertEquals($this->at('2026-10-12 07:00'), $ops[0]['planned_end_at']);
        $this->assertEquals($this->at('2026-10-12 07:00'), $ops[1]['planned_start_at']);
    }

    public function test_the_same_data_always_yields_the_same_plan(): void
    {
        $line = $this->line();
        $type = WorkstationType::factory()->create();
        $this->station($line, $type);
        $this->station($line, $type);
        foreach (range(1, 6) as $i) {
            $this->order($line, [
                ['estimated_duration_minutes' => 30 * $i, 'workstation_type_id' => $type->id],
                ['estimated_duration_minutes' => 45],
            ], ['priority' => $i % 3]);
        }

        $strip = fn ($r) => array_map(fn ($op) => [$op['work_order_id'], $op['step_number'], $op['workstation_id'], (string) $op['planned_start_at']], $r['operations']);

        $this->assertSame($strip($this->schedule()), $strip($this->schedule()));
    }
}
