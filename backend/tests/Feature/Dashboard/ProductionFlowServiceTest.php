<?php

namespace Tests\Feature\Dashboard;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\DashboardWidget;
use App\Models\DowntimeReason;
use App\Models\Line;
use App\Models\ProductionDowntime;
use App\Models\ProductType;
use App\Models\ScrapEntry;
use App\Models\ScrapReason;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Dashboard\ProductionFlowService;
use App\Services\Dashboard\ShiftPlanService;
use App\Services\Scrap\ScrapReportService;
use App\Support\ShiftWindow;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Production flow" dashboard widget (#343): WIP by stage, quality yield per
 * line and product, output per shift and downtime over the 30-day window.
 */
class ProductionFlowServiceTest extends TestCase
{
    use RefreshDatabase;

    private Line $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->line = Line::factory()->create(['name' => 'L1']);

        // A day shift and a night shift running past midnight, every day.
        Shift::create([
            'name' => 'Day', 'code' => 'D',
            'start_time' => '06:00:00', 'end_time' => '14:00:00',
            'line_id' => null, 'is_active' => true, 'days_of_week' => [1, 2, 3, 4, 5, 6, 7],
        ]);
        Shift::create([
            'name' => 'Night', 'code' => 'N',
            'start_time' => '22:00:00', 'end_time' => '06:00:00',
            'line_id' => null, 'is_active' => true, 'days_of_week' => [1, 2, 3, 4, 5, 6, 7],
        ]);

        // A Tuesday, mid-morning, inside the day shift.
        $this->travelTo($this->at('10:30'));
    }

    private function at(string $time, string $date = '2026-10-20'): Carbon
    {
        return Carbon::parse("{$date} {$time}");
    }

    private function flow(): array
    {
        return app(ProductionFlowService::class)->summary();
    }

    private function order(array $overrides = []): WorkOrder
    {
        return WorkOrder::factory()->create(array_merge([
            'line_id' => $this->line->id,
            'status' => WorkOrder::STATUS_IN_PROGRESS,
        ], $overrides));
    }

    /** A batch with its steps given as [name => status], in order. */
    private function batch(WorkOrder $order, string $status, array $steps, float $target = 10): Batch
    {
        $batch = Batch::factory()->create([
            'work_order_id' => $order->id,
            'status' => $status,
            'target_qty' => $target,
        ]);
        $n = 1;
        foreach ($steps as $name => $stepStatus) {
            BatchStep::factory()->create([
                'batch_id' => $batch->id,
                'step_number' => $n++,
                'name' => $name,
                'status' => $stepStatus,
            ]);
        }

        return $batch;
    }

    /** Set produced_qty as it was at the given moment, which writes the output ledger. */
    private function produceAt(WorkOrder $order, Carbon $at, float $total): void
    {
        $this->travelTo($at);
        $order->refresh()->update(['produced_qty' => $total]);
        $this->travelTo($this->at('10:30'));
    }

    // ── WIP ──────────────────────────────────────────────────────────────

    public function test_wip_places_each_batch_at_its_stage(): void
    {
        $order = $this->order();
        $this->batch($order, Batch::STATUS_IN_PROGRESS, ['Cut' => BatchStep::STATUS_DONE, 'Weld' => BatchStep::STATUS_IN_PROGRESS, 'Paint' => BatchStep::STATUS_PENDING], 10);
        $this->batch($order, Batch::STATUS_IN_PROGRESS, ['Cut' => BatchStep::STATUS_DONE, 'Weld' => BatchStep::STATUS_IN_PROGRESS], 5);
        $this->batch($order, Batch::STATUS_IN_PROGRESS, ['Cut' => BatchStep::STATUS_DONE, 'Weld' => BatchStep::STATUS_SKIPPED, 'Paint' => BatchStep::STATUS_READY], 4);
        $this->batch($order, Batch::STATUS_IN_PROGRESS, ['Cut' => BatchStep::STATUS_DONE], 3);
        // Not work in progress: not started, finished.
        $this->batch($order, Batch::STATUS_PENDING, ['Cut' => BatchStep::STATUS_PENDING]);
        $this->batch($order, Batch::STATUS_DONE, ['Cut' => BatchStep::STATUS_DONE]);

        $stages = collect($this->flow()['wip']['stages'])->keyBy(fn ($s) => ($s['waiting'] ? 'waiting:' : '').($s['stage'] ?? 'done'));

        $this->assertCount(3, $stages);
        $this->assertSame(2, $stages['Weld']['batches']);
        $this->assertEquals(15, $stages['Weld']['units']);
        $this->assertSame(1, $stages['waiting:Paint']['batches']);
        $this->assertSame(1, $stages['done']['batches']);
        $this->assertSame($this->line->id, $stages['Weld']['line_id']);
    }

    public function test_wip_counts_orders_underway_by_status(): void
    {
        $this->order();
        $this->order(['status' => WorkOrder::STATUS_BLOCKED, 'status_before_block' => WorkOrder::STATUS_IN_PROGRESS]);
        $this->order(['status' => WorkOrder::STATUS_PENDING]);
        $this->order(['status' => WorkOrder::STATUS_DONE]);

        $orders = collect($this->flow()['wip']['orders'])->pluck('orders', 'status');

        $this->assertSame(1, $orders[WorkOrder::STATUS_IN_PROGRESS]);
        $this->assertSame(1, $orders[WorkOrder::STATUS_BLOCKED]);
        $this->assertArrayNotHasKey(WorkOrder::STATUS_PENDING, $orders->all());
        $this->assertArrayNotHasKey(WorkOrder::STATUS_DONE, $orders->all());
    }

    // ── Yield ────────────────────────────────────────────────────────────

    private function scrap(WorkOrder $order, float $qty, Carbon $at): void
    {
        $reason = ScrapReason::firstOrCreate(['code' => 'DEF'], [
            'name' => 'Defect', 'category' => ScrapReason::CATEGORY_MATERIAL, 'is_active' => true,
        ]);
        ScrapEntry::create([
            'work_order_id' => $order->id,
            'scrap_reason_id' => $reason->id,
            'quantity' => $qty,
            'reported_at' => $at,
        ]);
    }

    private function completed(WorkOrder $order, float $produced, Carbon $at): void
    {
        Batch::factory()->create([
            'work_order_id' => $order->id,
            'status' => Batch::STATUS_DONE,
            'target_qty' => $produced,
            'produced_qty' => $produced,
            'completed_at' => $at,
        ]);
    }

    public function test_yield_splits_the_scrap_reports_figures_by_product(): void
    {
        $bolt = ProductType::factory()->create(['name' => 'Bolt']);
        $nut = ProductType::factory()->create(['name' => 'Nut']);
        $bolts = $this->order(['product_type_id' => $bolt->id]);
        $nuts = $this->order(['product_type_id' => $nut->id]);

        $this->completed($bolts, 100, $this->at('09:00'));
        $this->scrap($bolts, 5, $this->at('09:30'));
        $this->completed($nuts, 50, $this->at('09:00', '2026-10-01'));
        $this->scrap($nuts, 10, $this->at('09:00', '2026-10-01'));
        // Outside the 30-day window.
        $this->completed($nuts, 999, $this->at('09:00', '2026-09-01'));
        $this->scrap($nuts, 999, $this->at('09:00', '2026-09-01'));

        $yield = $this->flow()['yield'];
        $rows = collect($yield['rows'])->keyBy('product_type_id');

        $this->assertEquals(100, $rows[$bolt->id]['produced_qty']);
        $this->assertEquals(5, $rows[$bolt->id]['scrap_qty']);
        $this->assertEquals(50, $rows[$nut->id]['produced_qty']);
        $this->assertEquals(10, $rows[$nut->id]['scrap_qty']);
        $this->assertSame('Bolt', $yield['products'][$bolt->id]);

        // Rows of a line add up to the Scrap Reports figures for it, so yield
        // and the scrap rate always sum to 100 %.
        $report = collect(app(ScrapReportService::class)->ratePerLine(
            now()->subDays(29)->startOfDay(), now(),
        ))->firstWhere('line_id', $this->line->id);
        $this->assertEquals($report['produced_qty'], $rows->sum('produced_qty'));
        $this->assertEquals($report['scrap_qty'], $rows->sum('scrap_qty'));
    }

    // ── Throughput ───────────────────────────────────────────────────────

    public function test_a_night_shift_belongs_to_the_day_it_started(): void
    {
        $order = $this->order();
        $this->produceAt($order, $this->at('23:00', '2026-10-19'), 40);
        $this->produceAt($order, $this->at('03:00'), 70);

        $throughput = $this->flow()['throughput'];
        $i = collect($throughput['shifts'])->search(fn ($s) => $s['date'] === '2026-10-19' && $s['name'] === 'N');
        $line = collect($throughput['lines'])->firstWhere('line_id', $this->line->id);

        $this->assertNotFalse($i);
        $this->assertEquals(70, $line['per_shift'][$i]);
        $this->assertEquals(8, $throughput['shifts'][$i]['hours']);
    }

    public function test_the_running_shift_agrees_with_output_per_hour(): void
    {
        $order = $this->order();
        $this->produceAt($order, $this->at('07:15'), 30);
        $this->produceAt($order, $this->at('09:45'), 55);

        $throughput = $this->flow()['throughput'];
        $last = array_key_last($throughput['shifts']);
        $line = collect($throughput['lines'])->firstWhere('line_id', $this->line->id);
        $plan = app(ShiftPlanService::class)->forShift(ShiftWindow::current());

        $this->assertTrue($throughput['shifts'][$last]['current']);
        $this->assertSame('2026-10-20', $throughput['shifts'][$last]['date']);
        $this->assertEquals(4.5, $throughput['shifts'][$last]['hours']);
        $this->assertEquals($plan['totals']['actual'], $line['per_shift'][$last]);
    }

    public function test_shifts_cover_the_window_without_the_ones_not_started(): void
    {
        $shifts = $this->flow()['throughput']['shifts'];

        // 30 day shifts (today's running) and 29 nights (tonight's not started).
        $this->assertCount(59, $shifts);
        $this->assertSame('2026-09-21', $shifts[0]['date']);
        $this->assertSame(1, collect($shifts)->where('current', true)->count());
    }

    public function test_a_day_the_shift_is_not_scheduled_has_no_bar(): void
    {
        Shift::where('code', 'N')->delete();
        Shift::where('code', 'D')->update(['days_of_week' => json_encode([1, 2, 3, 4, 5])]);

        $dates = collect($this->flow()['throughput']['shifts'])->pluck('date');

        // 2026-10-17/18 are a Saturday and a Sunday.
        $this->assertNotContains('2026-10-17', $dates);
        $this->assertNotContains('2026-10-18', $dates);
        $this->assertContains('2026-10-16', $dates);
    }

    public function test_output_while_no_shift_runs_is_reported_apart(): void
    {
        $order = $this->order();
        $this->produceAt($order, $this->at('16:00', '2026-10-19'), 12);

        $line = collect($this->flow()['throughput']['lines'])->firstWhere('line_id', $this->line->id);

        $this->assertEquals(0, array_sum($line['per_shift']));
        $this->assertEquals(12, $line['outside_shifts']);
    }

    public function test_output_before_the_first_shift_of_the_window_is_not_dropped(): void
    {
        // The window opens 2026-09-21 00:00; its first bar is that day's 06:00.
        $order = $this->order();
        $this->produceAt($order, $this->at('03:00', '2026-09-21'), 9);

        // The night of the 20th still runs at 03:00: its output, not "outside".
        $line = collect($this->flow()['throughput']['lines'])->firstWhere('line_id', $this->line->id);
        $this->assertEquals(0, array_sum($line['per_shift']));
        $this->assertEquals(0, $line['outside_shifts']);

        // Without a night shift nothing covers 03:00: reported apart, not lost.
        Shift::where('code', 'N')->delete();
        $line = collect($this->flow()['throughput']['lines'])->firstWhere('line_id', $this->line->id);
        $this->assertEquals(9, $line['outside_shifts']);
    }

    public function test_overlapping_shifts_each_keep_their_whole_occurrence(): void
    {
        // The line's own 12:00–20:00 over the plant-wide 06:00–14:00.
        Shift::create([
            'name' => 'Late', 'code' => 'L',
            'start_time' => '12:00:00', 'end_time' => '20:00:00',
            'line_id' => $this->line->id, 'is_active' => true, 'days_of_week' => [1, 2, 3, 4, 5, 6, 7],
        ]);
        $order = $this->order();
        $this->produceAt($order, $this->at('13:00'), 10);
        $this->produceAt($order, $this->at('14:30'), 30);
        $this->travelTo($this->at('15:00'));

        $throughput = $this->flow()['throughput'];
        $today = collect($throughput['shifts'])->filter(fn ($s) => $s['date'] === '2026-10-20');
        $line = collect($throughput['lines'])->firstWhere('line_id', $this->line->id);
        $day = $today->search(fn ($s) => $s['name'] === 'D');
        $late = $today->search(fn ($s) => $s['name'] === 'L');
        $plan = app(ShiftPlanService::class)->forShift(ShiftWindow::current());

        $this->assertNotFalse($late);
        $this->assertTrue($throughput['shifts'][$late]['current']);
        $this->assertEquals(10, $line['per_shift'][$day]);
        // The running shift is the one Output per hour reads, overlap included.
        $this->assertEquals(30, $line['per_shift'][$late]);
        $this->assertEquals($plan['totals']['actual'], $line['per_shift'][$late]);
        $this->assertEquals(0, $line['outside_shifts']);
    }

    public function test_without_shifts_the_fixed_twelve_hour_split_is_used(): void
    {
        Shift::query()->delete();

        $shifts = $this->flow()['throughput']['shifts'];

        // 06:00 and 18:00 each day; today's 18:00 has not started.
        $this->assertCount(59, $shifts);
        $this->assertNull($shifts[0]['name']);
        $this->assertStringContainsString('T06:00:00', $shifts[0]['start']);
    }

    // ── Downtime ─────────────────────────────────────────────────────────

    public function test_downtime_counts_line_time_once_and_leaves_planned_stops_out(): void
    {
        $a = Workstation::factory()->create(['line_id' => $this->line->id]);
        $b = Workstation::factory()->create(['line_id' => $this->line->id]);
        $breakdown = DowntimeReason::factory()->unplanned()->create(['name' => 'Breakdown']);
        $break = DowntimeReason::factory()->planned()->create(['name' => 'Break']);

        $stop = fn (?Workstation $ws, DowntimeReason $r, Carbon $from, ?Carbon $to) => ProductionDowntime::factory()->create([
            'line_id' => $this->line->id,
            'workstation_id' => $ws?->id,
            'downtime_reason_id' => $r->id,
            'started_at' => $from,
            'ended_at' => $to,
        ]);

        // Two stations down at the same time: 60 min of line time, 120 in total.
        $stop($a, $breakdown, $this->at('08:00', '2026-10-15'), $this->at('09:00', '2026-10-15'));
        $stop($b, $breakdown, $this->at('08:00', '2026-10-15'), $this->at('09:00', '2026-10-15'));
        // Planned: in the total, not a loss.
        $stop(null, $break, $this->at('12:00', '2026-10-15'), $this->at('12:30', '2026-10-15'));
        // Open, running to now: 30 min.
        $stop(null, $breakdown, $this->at('10:00'), null);
        // Started before the window: only its part inside counts (00:00–01:00).
        $stop(null, $breakdown, $this->at('23:00', '2026-09-20'), $this->at('01:00', '2026-09-21'));

        $downtime = $this->flow()['downtime'];
        $line = collect($downtime['lines'])->firstWhere('line_id', $this->line->id);
        $reasons = collect($downtime['reasons'])->keyBy('name');

        $this->assertSame(240, $line['total_minutes']);
        $this->assertSame(150, $line['loss_minutes']);
        $this->assertSame(5, $line['stops']);
        $this->assertSame(1, $line['open']);
        $this->assertSame(210, $reasons['Breakdown']['minutes']);
        $this->assertSame('planned', $reasons['Break']['kind']);
    }

    // ── Dashboard ────────────────────────────────────────────────────────

    public function test_widget_is_registered_and_enabled(): void
    {
        $widget = DashboardWidget::firstWhere('widget_id', 'production_flow');

        $this->assertNotNull($widget);
        $this->assertTrue($widget->enabled);
        $this->assertSame('main', $widget->zone);
    }

    public function test_dashboard_sends_the_flow_only_while_the_widget_is_on(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $props = $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->inertiaProps('productionFlow');
        $this->assertSame(['from', 'to', 'wip', 'yield', 'throughput', 'downtime'], array_keys($props));

        DashboardWidget::where('widget_id', 'production_flow')->update(['enabled' => false]);
        $this->assertNull(
            $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()->inertiaProps('productionFlow')
        );
    }

    public function test_guests_and_operators_do_not_get_the_dashboard(): void
    {
        $this->get(route('admin.dashboard'))->assertRedirect();

        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $response = $this->actingAs($operator)->get(route('admin.dashboard'));
        $this->assertContains($response->status(), [302, 403]);
    }

    public function test_rows_of_a_deleted_line_stay_out(): void
    {
        $other = Line::factory()->create();
        $order = WorkOrder::factory()->create(['line_id' => $other->id, 'status' => WorkOrder::STATUS_IN_PROGRESS]);
        $this->batch($order, Batch::STATUS_IN_PROGRESS, ['Cut' => BatchStep::STATUS_IN_PROGRESS]);
        // Only lines Line::active() returns (tenant-scoped, not deleted) are read.
        $other->delete();

        $this->assertSame([], $this->flow()['wip']['stages']);
    }

    public function test_rows_of_an_inactive_line_stay_out(): void
    {
        // The line filter lists active lines only, so the card counts those.
        $other = Line::factory()->create(['is_active' => false]);
        $order = WorkOrder::factory()->create(['line_id' => $other->id, 'status' => WorkOrder::STATUS_IN_PROGRESS]);
        $this->batch($order, Batch::STATUS_IN_PROGRESS, ['Cut' => BatchStep::STATUS_IN_PROGRESS]);
        $this->produceAt($order, $this->at('09:00'), 25);

        $flow = $this->flow();

        $this->assertSame([], $flow['wip']['stages']);
        $this->assertNull(collect($flow['throughput']['lines'])->firstWhere('line_id', $other->id));
    }
}
