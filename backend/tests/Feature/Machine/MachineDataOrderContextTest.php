<?php

namespace Tests\Feature\Machine;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Line;
use App\Models\MachineConnection;
use App\Models\MachineCounter;
use App\Models\MachineEvent;
use App\Models\MachineTag;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Machine\MachineCounterService;
use App\Services\Machine\MachineSignalIngestor;
use App\Services\Machine\ProductionContextResolver;
use App\Support\ProductionFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Machine data is tied to the work order, batch and step that were running on
 * the machine's workstation when it was reported: telemetry, alarms and state
 * changes get the context stamped on them, and a production counter can follow
 * the step in progress instead of being pinned to one.
 */
class MachineDataOrderContextTest extends TestCase
{
    use RefreshDatabase;

    private Line $line;

    private Workstation $ws;

    private MachineConnection $conn;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->line = Line::factory()->create();
        $this->ws = Workstation::factory()->create(['line_id' => $this->line->id]);
        $this->conn = MachineConnection::create(['name' => 'Press PLC', 'protocol' => 'modbus', 'line_id' => $this->line->id, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function order(array $attrs = []): WorkOrder
    {
        return WorkOrder::factory()->create(array_merge([
            'line_id' => $this->line->id, 'status' => WorkOrder::STATUS_IN_PROGRESS, 'planned_qty' => 100, 'produced_qty' => 0,
        ], $attrs));
    }

    private function step(WorkOrder $order, ?string $startedAt, ?string $completedAt = null, array $attrs = []): BatchStep
    {
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 50]);

        return BatchStep::factory()->create(array_merge([
            'batch_id' => $batch->id,
            'workstation_id' => $this->ws->id,
            'step_number' => 1,
            'passed_qty' => 0,
            'status' => $completedAt ? BatchStep::STATUS_DONE : ($startedAt ? BatchStep::STATUS_IN_PROGRESS : BatchStep::STATUS_PENDING),
            'started_at' => $startedAt,
            'completed_at' => $completedAt,
        ], $attrs));
    }

    private function tag(string $signal, string $name): MachineTag
    {
        return MachineTag::create([
            'machine_connection_id' => $this->conn->id, 'workstation_id' => $this->ws->id,
            'name' => $name, 'address' => '1', 'signal_type' => $signal, 'data_type' => 'int16', 'is_active' => true,
        ]);
    }

    // ── Events get the order context ─────────────────────────────

    public function test_telemetry_gets_the_order_batch_and_step_running_on_the_workstation(): void
    {
        $order = $this->order();
        $step = $this->step($order, '2026-12-13 09:00:00');

        app(MachineSignalIngestor::class)->ingest($this->tag('telemetry', 'Temperature'), 182.5);

        $event = MachineEvent::where('event_type', MachineEvent::TYPE_TELEMETRY)->sole();
        $this->assertSame($order->id, $event->work_order_id);
        $this->assertSame($step->batch_id, $event->batch_id);
        $this->assertSame($step->id, $event->batch_step_id);
        $this->assertTrue($event->workOrder->is($order));
    }

    public function test_alarm_and_state_change_get_the_order_context(): void
    {
        $step = $this->step($this->order(), '2026-12-13 09:00:00');
        $ingestor = app(MachineSignalIngestor::class);

        $ingestor->ingest($this->tag('alarm', 'Overheat'), 1);
        $ingestor->ingest($this->tag('state', 'State'), 'RUNNING');

        $this->assertSame(2, MachineEvent::where('batch_step_id', $step->id)->count());
    }

    public function test_reading_while_nothing_runs_keeps_only_the_workstation(): void
    {
        $this->step($this->order(), null);
        $this->step($this->order(), '2026-12-13 07:00:00', '2026-12-13 08:00:00');

        app(MachineSignalIngestor::class)->ingest($this->tag('telemetry', 'Temperature'), 20);

        $event = MachineEvent::sole();
        $this->assertSame($this->ws->id, $event->workstation_id);
        $this->assertNull($event->work_order_id);
        $this->assertNull($event->batch_step_id);
    }

    public function test_two_orders_running_at_once_on_one_workstation_are_not_guessed(): void
    {
        $this->step($this->order(), '2026-12-13 09:00:00');
        $this->step($this->order(), '2026-12-13 09:30:00');

        app(MachineSignalIngestor::class)->ingest($this->tag('telemetry', 'Temperature'), 20);

        $this->assertNull(MachineEvent::sole()->work_order_id);
    }

    public function test_a_buffered_reading_lands_on_the_step_running_when_it_was_taken(): void
    {
        $earlier = $this->step($this->order(), '2026-12-13 08:00:00', '2026-12-13 09:00:00');
        $current = $this->step($this->order(), '2026-12-13 09:00:00');
        $ingestor = app(MachineSignalIngestor::class);
        $tag = $this->tag('telemetry', 'Pressure');

        $ingestor->ingest($tag, 4.2, Carbon::parse('2026-12-13 08:30:00'));
        $ingestor->ingest($tag, 4.4, Carbon::parse('2026-12-13 09:00:00'));

        $events = MachineEvent::orderBy('event_timestamp')->get();
        $this->assertSame($earlier->id, $events[0]->batch_step_id);
        // The moment one step ends and the next starts belongs to the next one.
        $this->assertSame($current->id, $events[1]->batch_step_id);
    }

    public function test_a_step_without_its_own_workstation_runs_on_its_batch_workstation(): void
    {
        $order = $this->order();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'workstation_id' => $this->ws->id]);
        $step = BatchStep::factory()->inProgress()->create(['batch_id' => $batch->id, 'workstation_id' => null, 'started_at' => '2026-12-13 09:00:00']);

        $this->assertSame(
            ['work_order_id' => $order->id, 'batch_id' => $batch->id, 'batch_step_id' => $step->id],
            app(ProductionContextResolver::class)->at($this->ws->id, now()),
        );
    }

    public function test_a_step_on_another_workstation_or_soft_deleted_is_ignored(): void
    {
        $other = Workstation::factory()->create(['line_id' => $this->line->id]);
        $this->step($this->order(), '2026-12-13 09:00:00', null, ['workstation_id' => $other->id]);
        $this->step($this->order(), '2026-12-13 09:00:00')->delete();

        $this->assertNull(app(ProductionContextResolver::class)->at($this->ws->id, now()));
    }

    public function test_an_event_without_a_workstation_or_with_context_given_is_left_alone(): void
    {
        $this->step($this->order(), '2026-12-13 09:00:00');
        $given = $this->step($this->order(), '2026-12-13 07:00:00', '2026-12-13 08:00:00');

        $loose = MachineEvent::create(['event_type' => 'telemetry', 'event_timestamp' => now(), 'payload' => []]);
        $explicit = MachineEvent::create(['workstation_id' => $this->ws->id, 'event_type' => 'telemetry', 'event_timestamp' => now(),
            'payload' => [], 'work_order_id' => $given->batch->work_order_id, 'batch_id' => $given->batch_id, 'batch_step_id' => $given->id]);

        $this->assertNull($loose->work_order_id);
        $this->assertSame($given->id, $explicit->fresh()->batch_step_id);
    }

    // ── Counter that follows the step in progress ────────────────

    private function followingCounter(): MachineCounter
    {
        ProductionFlow::set(ProductionFlow::TRANSFER);
        Role::findOrCreate('Admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $service = app(MachineCounterService::class);
        $counter = $service->forSource($this->tag('good_count', 'Good'));
        $service->configure($counter, ['workstation_id' => $this->ws->id, 'follows_active_step' => true, 'batch_step_id' => null,
            'mode' => 'cumulative', 'kind' => 'good', 'note' => 'Follow the press'], $admin->id);

        return $counter->fresh();
    }

    public function test_following_counter_counts_on_each_order_as_it_runs(): void
    {
        $first = $this->step($this->order(['counting_source' => 'machine']), '2026-12-13 09:00:00');
        $counter = $this->followingCounter();
        $service = app(MachineCounterService::class);
        $this->assertTrue($counter->follows_active_step);
        $this->assertNull($counter->batch_step_id);

        $this->assertSame('baseline', $service->ingest($counter, 100, now())->status);
        Carbon::setTestNow('2026-12-13 10:01:00');
        $reading = $service->ingest($counter, 104, now());
        $this->assertSame('applied', $reading->status);
        $this->assertSame($first->id, $reading->batch_step_id);

        // The first order's step ends, the next order starts on the same press.
        $first->update(['status' => BatchStep::STATUS_DONE, 'completed_at' => '2026-12-13 10:02:00']);
        $second = $this->step($this->order(['counting_source' => 'machine']), '2026-12-13 10:02:00');
        Carbon::setTestNow('2026-12-13 10:03:00');
        $reading = $service->ingest($counter, 107, now());

        $this->assertSame('applied', $reading->status);
        $this->assertSame($second->id, $reading->batch_step_id);
        $this->assertEquals(4, $first->fresh()->passed_qty);
        $this->assertEquals(3, $second->fresh()->passed_qty);
        $this->assertSame($second->batch->work_order_id, MachineEvent::where('event_type', 'counter')->latest('id')->first()->work_order_id);
    }

    public function test_following_counter_with_nothing_running_leaves_the_reading_for_review(): void
    {
        $counter = $this->followingCounter();
        $service = app(MachineCounterService::class);

        $service->ingest($counter, 10, now());
        Carbon::setTestNow('2026-12-13 10:01:00');

        $this->assertSame('unassigned', $service->ingest($counter, 12, now())->status);
    }

    public function test_following_counter_leaves_a_step_with_its_own_pinned_channel_alone(): void
    {
        $step = $this->step($this->order(['counting_source' => 'machine']), '2026-12-13 09:00:00');
        $counter = $this->followingCounter();
        MachineCounter::create(['machine_connection_id' => $this->conn->id, 'workstation_id' => $this->ws->id,
            'batch_step_id' => $step->id, 'kind' => 'good', 'mode' => 'cumulative']);
        $service = app(MachineCounterService::class);

        $service->ingest($counter, 10, now());
        Carbon::setTestNow('2026-12-13 10:01:00');

        $this->assertSame('unassigned', $service->ingest($counter, 15, now())->status);
        $this->assertEquals(0, $step->fresh()->passed_qty);
    }

    public function test_only_one_following_good_counter_per_workstation(): void
    {
        $this->followingCounter();
        $service = app(MachineCounterService::class);
        $second = $service->forSource($this->tag('good_count', 'Good 2'));

        $this->expectException(ValidationException::class);
        $service->configure($second, ['workstation_id' => $this->ws->id, 'follows_active_step' => true, 'batch_step_id' => null,
            'mode' => 'cumulative', 'kind' => 'good', 'note' => 'Second'], User::first()->id);
    }

    // ── HTTP: validation and authorization ───────────────────────

    public function test_configure_endpoint_saves_follow_mode_and_rejects_a_pinned_step_with_it(): void
    {
        Role::findOrCreate('Admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $counter = app(MachineCounterService::class)->forSource($this->tag('good_count', 'Good'));
        $step = $this->step($this->order(['counting_source' => 'machine']), '2026-12-13 09:00:00');
        $url = "/admin/connectivity/counters/{$counter->id}";
        $payload = ['mode' => 'cumulative', 'kind' => 'good', 'workstation_id' => $this->ws->id, 'note' => 'Follow'];

        $this->actingAs($admin)->put($url, $payload + ['follows_active_step' => true, 'batch_step_id' => $step->id])
            ->assertSessionHasErrors('batch_step_id');
        $this->actingAs($admin)->put($url, $payload + ['follows_active_step' => 'maybe'])
            ->assertSessionHasErrors('follows_active_step');

        $this->actingAs($admin)->put($url, $payload + ['follows_active_step' => true])->assertSessionHasNoErrors();
        $this->assertTrue($counter->fresh()->follows_active_step);
    }

    public function test_configure_endpoint_rejects_guests_and_users_without_access(): void
    {
        $counter = app(MachineCounterService::class)->forSource($this->tag('good_count', 'Good'));
        $url = "/admin/connectivity/counters/{$counter->id}";
        $payload = ['mode' => 'cumulative', 'kind' => 'good', 'workstation_id' => $this->ws->id, 'note' => 'x', 'follows_active_step' => true];

        $this->put($url, $payload)->assertRedirect();
        Role::findOrCreate('Operator', 'web');
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $this->actingAs($operator)->put($url, $payload)->assertForbidden();
        $this->assertFalse($counter->fresh()->follows_active_step);
    }
}
