<?php

namespace Tests\Feature\Extension;

use App\Extension\FilterRegistry;
use App\Models\BatchStep;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Production\StepTimeService;
use App\Services\WorkOrder\WorkOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A module can show the operators it clocks on itself through the `operator.step_time` filter. */
class OperatorStepTimeFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private WorkOrder $workOrder;

    private BatchStep $step;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->workOrder = WorkOrder::factory()->create();
        $this->operator = User::factory()->create();
        $this->operator->assignRole('Operator');
        $this->operator->lines()->attach($this->workOrder->line_id);

        $this->step = app(WorkOrderService::class)->createBatch($this->workOrder, 10)->steps()->orderBy('step_number')->first();
        $this->step->update(['status' => BatchStep::STATUS_IN_PROGRESS, 'started_at' => now(), 'started_by_id' => $this->operator->id]);
    }

    private function addFilter(callable $fn): void
    {
        app(FilterRegistry::class)->addFilter('operator.step_time', $fn);
    }

    /** @return array<string, mixed> */
    private function panelTime(): array
    {
        $panel = $this->actingAs($this->operator)
            ->withSession(['selected_line_id' => $this->workOrder->line_id])
            ->getJson("/operator/work-order/{$this->workOrder->id}/panel")
            ->assertOk();

        return collect($panel->json('steps'))->firstWhere('id', $this->step->id)['time'];
    }

    public function test_a_module_adds_the_operators_it_clocked_on(): void
    {
        $seen = null;
        $this->addFilter(function (array $time, array $context) use (&$seen) {
            if ((int) $context['step']->id !== (int) $this->step->id) {
                return null;
            }
            $seen = $context;

            return [
                'labor_minutes' => $time['labor_minutes'] + 20,
                'operators_on' => $time['operators_on'] + 2,
                'clocked_on' => true,
                'labor_note' => 'Shared between 3 orders',
                'labor_link' => ['label' => 'Open group', 'url' => '/operator/groups/7'],
            ] + $time;
        });

        $this->assertEquals([
            'labor_minutes' => 20, 'machine_minutes' => 0, 'clocked_on' => true, 'operators_on' => 2, 'machine_running' => false,
            'labor_note' => 'Shared between 3 orders', 'labor_link' => ['label' => 'Open group', 'url' => '/operator/groups/7'],
        ], $this->panelTime());
        $this->assertTrue($this->operator->is($seen['user']));
    }

    public function test_the_listener_gets_cores_own_clock_ons(): void
    {
        app(StepTimeService::class)->startLabor($this->step, $this->operator);
        $this->addFilter(fn (array $time) => ['operators_on' => $time['operators_on'] + 1] + $time);

        $time = $this->panelTime();

        $this->assertSame(2, $time['operators_on']);
        $this->assertTrue($time['clocked_on']);
    }

    public function test_cores_clock_off_stays_while_core_has_the_operator_clocked_on(): void
    {
        app(StepTimeService::class)->startLabor($this->step, $this->operator);
        $this->addFilter(fn (array $time) => [
            'clocked_on' => true, 'labor_note' => 'Shared', 'labor_link' => ['label' => 'Open group', 'url' => '/operator/groups/7'],
        ] + $time);

        $time = $this->panelTime();

        $this->assertTrue($time['clocked_on']);
        $this->assertSame('Shared', $time['labor_note']);
        $this->assertArrayNotHasKey('labor_link', $time);
    }

    public function test_clocked_on_without_a_way_off_is_not_shown(): void
    {
        $link = null;
        $this->addFilter(function (array $time) use (&$link) {
            return ['clocked_on' => true, 'labor_link' => $link] + $time;
        });

        foreach ([null, ['label' => '', 'url' => '/operator/groups/7'], ['label' => 'Open group', 'url' => 'operator/groups/7'], 'x'] as $link) {
            $time = $this->panelTime();
            $this->assertFalse($time['clocked_on']);
            $this->assertArrayNotHasKey('labor_link', $time);
        }
    }

    public function test_what_the_panel_cannot_draw_is_left_out(): void
    {
        $this->addFilter(fn (array $time) => [
            'labor_minutes' => 'a lot', 'operators_on' => -3, 'clocked_on' => 'yes', 'machine_running' => true, 'machine_minutes' => 99,
            'labor_note' => ['x'], 'labor_link' => ['label' => 'Open', 'url' => 'javascript:alert(1)'], 'other' => 1,
        ]);

        $this->assertSame(
            ['labor_minutes' => 0, 'machine_minutes' => 0, 'clocked_on' => false, 'operators_on' => 0, 'machine_running' => false],
            $this->panelTime(),
        );
    }

    public function test_a_failing_listener_leaves_the_panel_with_cores_time(): void
    {
        $this->addFilter(fn () => throw new \RuntimeException('module broken'));

        $this->assertSame(
            ['labor_minutes' => 0, 'machine_minutes' => 0, 'clocked_on' => false, 'operators_on' => 0, 'machine_running' => false],
            $this->panelTime(),
        );
    }
}
