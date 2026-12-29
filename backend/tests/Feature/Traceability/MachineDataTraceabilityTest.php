<?php

namespace Tests\Feature\Traceability;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Line;
use App\Models\MachineConnection;
use App\Models\MachineEvent;
use App\Models\MachineTag;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Machine\MachineSignalIngestor;
use App\Services\Traceability\MachineDataTrace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The traceability console shows what the machines recorded while an order
 * or a batch was made: the devices that reported, measured values summarised,
 * alarms, state changes and machine counts - read from the production context
 * stamped on every machine event.
 */
class MachineDataTraceabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Line $line;

    private Workstation $ws;

    private MachineConnection $conn;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-28 10:00:00');
        Role::create(['name' => 'Admin', 'guard_name' => 'web']);
        Role::create(['name' => 'Operator', 'guard_name' => 'web']);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');

        $this->line = Line::factory()->create();
        $this->ws = Workstation::factory()->create(['line_id' => $this->line->id, 'name' => 'Press 1']);
        $this->conn = MachineConnection::create(['name' => 'Press PLC', 'protocol' => 'rest', 'line_id' => $this->line->id, 'is_active' => true, 'status' => 'connected']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(string $orderNo): WorkOrder
    {
        return WorkOrder::factory()->create([
            'order_no' => $orderNo, 'line_id' => $this->line->id, 'status' => WorkOrder::STATUS_IN_PROGRESS,
        ]);
    }

    private function step(WorkOrder $order, string $lot, string $startedAt, ?string $completedAt = null, string $name = 'Pressing'): BatchStep
    {
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'lot_number' => $lot]);

        return BatchStep::factory()->create([
            'batch_id' => $batch->id,
            'workstation_id' => $this->ws->id,
            'step_number' => 1,
            'name' => $name,
            'status' => $completedAt ? BatchStep::STATUS_DONE : BatchStep::STATUS_IN_PROGRESS,
            'started_at' => $startedAt,
            'completed_at' => $completedAt,
        ]);
    }

    private function tag(string $signal, string $name): MachineTag
    {
        return MachineTag::create([
            'machine_connection_id' => $this->conn->id, 'workstation_id' => $this->ws->id,
            'name' => $name, 'address' => '1', 'signal_type' => $signal, 'data_type' => 'int16', 'is_active' => true,
        ]);
    }

    private function ingestAt(MachineTag $tag, mixed $value, string $at): void
    {
        app(MachineSignalIngestor::class)->ingest($tag, $value, Carbon::parse($at));
    }

    public function test_a_work_order_trace_shows_what_its_machines_recorded(): void
    {
        $order = $this->order('WO-MACH-1');
        $step = $this->step($order, 'FG-MACH-1', '2026-12-28 08:00:00');

        $temperature = $this->tag('telemetry', 'Temperature');
        $this->ingestAt($temperature, 180, '2026-12-28 08:10:00');
        $this->ingestAt($temperature, 190, '2026-12-28 08:20:00');
        $this->ingestAt($temperature, 185.5, '2026-12-28 08:30:00');
        $this->ingestAt($this->tag('alarm', 'Overpressure'), 1, '2026-12-28 08:40:00');
        $this->ingestAt($this->tag('state', 'State'), 'RUNNING', '2026-12-28 08:05:00');
        MachineEvent::create([
            'workstation_id' => $this->ws->id, 'machine_connection_id' => $this->conn->id,
            'event_type' => MachineEvent::TYPE_COUNTER, 'event_timestamp' => '2026-12-28 08:50:00',
            'payload' => ['kind' => 'good', 'delta' => 40],
        ]);
        MachineEvent::create([
            'workstation_id' => $this->ws->id, 'machine_connection_id' => $this->conn->id,
            'event_type' => MachineEvent::TYPE_COUNTER, 'event_timestamp' => '2026-12-28 08:55:00',
            'payload' => ['kind' => 'reject', 'delta' => 3],
        ]);

        // Another order's reading and one taken while nothing ran stay out.
        $other = $this->order('WO-OTHER');
        MachineEvent::create([
            'workstation_id' => $this->ws->id, 'machine_connection_id' => $this->conn->id, 'work_order_id' => $other->id,
            'event_type' => MachineEvent::TYPE_TELEMETRY, 'event_timestamp' => '2026-12-28 08:15:00', 'payload' => ['Temperature' => 999],
        ]);
        $this->ingestAt($temperature, -50, '2026-12-28 07:00:00');

        $this->actingAs($this->admin)
            ->get(route('admin.traceability.index', ['q' => 'WO-MACH-1']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('result.type', 'work_order')
                ->where('result.machine_data.events_total', 7)
                ->has('result.machine_data.devices', 1)
                ->where('result.machine_data.devices.0.connection.name', 'Press PLC')
                ->where('result.machine_data.devices.0.connection.status', 'connected')
                ->where('result.machine_data.devices.0.workstation', 'Press 1')
                ->where('result.machine_data.devices.0.good', 40)
                ->where('result.machine_data.devices.0.reject', 3)
                ->where('result.machine_data.devices.0.first_at', '2026-12-28 08:05:00')
                ->where('result.machine_data.devices.0.last_at', '2026-12-28 08:55:00')
                ->has('result.machine_data.telemetry', 1)
                ->where('result.machine_data.telemetry.0.tag', 'Temperature')
                ->where('result.machine_data.telemetry.0.samples', 3)
                ->where('result.machine_data.telemetry.0.min', 180)
                ->where('result.machine_data.telemetry.0.max', 190)
                ->where('result.machine_data.telemetry.0.avg', 185.1667)
                ->where('result.machine_data.telemetry.0.last', 185.5)
                ->where('result.machine_data.alarms_total', 1)
                ->where('result.machine_data.alarms.0.tag', 'Overpressure')
                ->where('result.machine_data.alarms.0.at', '2026-12-28 08:40:00')
                ->where('result.machine_data.alarms.0.step', "#{$step->batch->batch_number} · 1. Pressing")
                ->where('result.machine_data.states.0.to', 'RUNNING')
                ->where('result.machine_data.truncated', false));
    }

    public function test_a_batch_trace_shows_only_that_batchs_machine_data(): void
    {
        $order = $this->order('WO-MACH-2');
        $this->step($order, 'FG-FIRST', '2026-12-28 06:00:00', '2026-12-28 07:00:00', 'First run');
        $this->step($order, 'FG-SECOND', '2026-12-28 08:00:00', null, 'Second run');

        $temperature = $this->tag('telemetry', 'Temperature');
        $this->ingestAt($temperature, 100, '2026-12-28 06:30:00');
        $this->ingestAt($temperature, 200, '2026-12-28 08:30:00');
        $this->ingestAt($temperature, 210, '2026-12-28 08:40:00');

        $this->actingAs($this->admin)
            ->get(route('admin.traceability.index', ['q' => 'FG-SECOND']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('result.type', 'batch')
                ->where('result.machine_data.events_total', 2)
                ->where('result.machine_data.telemetry.0.min', 200)
                ->where('result.machine_data.telemetry.0.max', 210));

        // The order sees both batches.
        $data = app(MachineDataTrace::class)->forWorkOrder($order);
        $this->assertSame(3, $data['events_total']);
        $this->assertEquals(100, $data['telemetry'][0]['min']);
    }

    public function test_the_longest_silence_per_device_is_reported(): void
    {
        $order = $this->order('WO-MACH-3');
        $this->step($order, 'FG-GAP', '2026-12-28 08:00:00');

        $temperature = $this->tag('telemetry', 'Temperature');
        foreach (['08:00:00', '08:01:00', '08:13:30', '08:14:00'] as $t) {
            $this->ingestAt($temperature, 20, "2026-12-28 {$t}");
        }

        $data = app(MachineDataTrace::class)->forWorkOrder($order);
        $this->assertSame(750, $data['devices'][0]['longest_gap_seconds']);
    }

    public function test_the_pause_between_two_batches_is_not_a_silence(): void
    {
        $order = $this->order('WO-MACH-8');
        $this->step($order, 'FG-ONE', '2026-12-28 06:00:00', '2026-12-28 07:00:00');
        $this->step($order, 'FG-TWO', '2026-12-28 09:00:00', '2026-12-28 10:00:00');

        $temperature = $this->tag('telemetry', 'Temperature');
        foreach (['06:10:00', '06:15:00', '09:10:00', '09:12:00'] as $t) {
            $this->ingestAt($temperature, 20, "2026-12-28 {$t}");
        }

        $data = app(MachineDataTrace::class)->forWorkOrder($order);
        $this->assertSame(300, $data['devices'][0]['longest_gap_seconds']);
    }

    public function test_alarm_and_state_lists_keep_the_newest_and_count_all(): void
    {
        $order = $this->order('WO-MACH-4');
        $this->step($order, 'FG-MANY', '2026-12-28 00:00:00');

        $base = Carbon::parse('2026-12-28 01:00:00');
        $total = MachineDataTrace::LIST_LIMIT + 5;
        for ($i = 0; $i < $total; $i++) {
            MachineEvent::create([
                'workstation_id' => $this->ws->id, 'machine_connection_id' => $this->conn->id,
                'event_type' => MachineEvent::TYPE_ALARM, 'event_timestamp' => $base->copy()->addSeconds($i),
                'payload' => ['tag' => "A{$i}", 'value' => 1],
            ]);
        }

        $data = app(MachineDataTrace::class)->forWorkOrder($order);
        $this->assertSame($total, $data['alarms_total']);
        $this->assertCount(MachineDataTrace::LIST_LIMIT, $data['alarms']);
        $this->assertSame('A'.($total - 1), $data['alarms'][0]['tag']);
        $this->assertSame('A5', $data['alarms'][MachineDataTrace::LIST_LIMIT - 1]['tag']);
    }

    public function test_non_numeric_values_are_listed_without_statistics(): void
    {
        $order = $this->order('WO-MACH-5');
        $this->step($order, 'FG-TEXT', '2026-12-28 08:00:00');
        MachineEvent::create([
            'workstation_id' => $this->ws->id, 'machine_connection_id' => $this->conn->id,
            'event_type' => MachineEvent::TYPE_TELEMETRY, 'event_timestamp' => '2026-12-28 08:30:00',
            'payload' => ['Recipe' => 'R-12'],
        ]);

        $row = app(MachineDataTrace::class)->forWorkOrder($order)['telemetry'][0];
        $this->assertSame('Recipe', $row['tag']);
        $this->assertFalse($row['numeric']);
        $this->assertNull($row['min']);
        $this->assertSame('R-12', $row['last']);
    }

    public function test_an_order_without_machine_data_traces_empty(): void
    {
        $this->order('WO-QUIET');

        $this->actingAs($this->admin)
            ->get(route('admin.traceability.index', ['q' => 'WO-QUIET']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('result.machine_data.events_total', 0)
                ->where('result.machine_data.devices', [])
                ->where('result.machine_data.alarms', []));
    }

    public function test_a_switched_off_connection_shows_as_disconnected(): void
    {
        $order = $this->order('WO-MACH-6');
        $this->step($order, 'FG-OFF', '2026-12-28 08:00:00');
        $this->ingestAt($this->tag('telemetry', 'Temperature'), 20, '2026-12-28 08:10:00');
        $this->conn->update(['is_active' => false]);

        $device = app(MachineDataTrace::class)->forWorkOrder($order)['devices'][0];
        $this->assertSame('disconnected', $device['connection']['status']);
        $this->assertSame('slate', $device['connection']['status_color']);
    }

    public function test_only_admins_reach_the_machine_data_trace(): void
    {
        $this->order('WO-MACH-7');
        $operator = User::factory()->create();
        $operator->assignRole('Operator');

        $this->get(route('admin.traceability.index', ['q' => 'WO-MACH-7']))->assertRedirect(route('login'));
        $this->actingAs($operator)->get(route('admin.traceability.index', ['q' => 'WO-MACH-7']))->assertForbidden();
    }
}
