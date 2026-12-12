<?php

namespace Tests\Feature\Schedule;

use App\Models\Batch;
use App\Models\BomItem;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\Pallet;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Material\MaterialAllocationService;
use App\Services\Production\PalletBackflushService;
use App\Services\Schedule\PlannedMaterialService;
use App\Services\Schedule\SchedulePlannerService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Planned orders take material in the order they run, so the same stock never
 * covers two of them — on the board, and in the quantity a new order can have.
 */
class PlannedMaterialTest extends TestCase
{
    use RefreshDatabase;

    private Line $line;

    private Material $steel;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-03-02 08:00:00'); // a Monday
        $this->line = Line::factory()->create(['is_active' => true]);
        $this->steel = Material::factory()->create(['code' => 'STEEL', 'stock_quantity' => 100, 'reserved_quantity' => 0]);
    }

    private function order(float $qty, array $attributes = [], ?Material $material = null): WorkOrder
    {
        $material ??= $this->steel;

        return WorkOrder::factory()->create($attributes + [
            'line_id' => $this->line->id,
            'planned_qty' => $qty,
            'status' => WorkOrder::STATUS_PENDING,
            'priority' => 0,
            'due_date' => null,
            'process_snapshot' => ['bom' => [$this->bomLine($material)]],
        ]);
    }

    private function bomLine(Material $material, float $perUnit = 1): array
    {
        return [
            'material_id' => $material->id,
            'material_code' => $material->code,
            'quantity_per_unit' => $perUnit,
            'scrap_percentage' => 0,
        ];
    }

    private function shortages(WorkOrder ...$unplanned): array
    {
        return app(PlannedMaterialService::class)->shortages(collect($unplanned));
    }

    public function test_the_order_that_starts_first_takes_the_stock_whatever_its_priority(): void
    {
        $friday = $this->order(60, ['due_date' => '2026-03-06', 'priority' => 90]);
        $tuesday = $this->order(60, ['due_date' => '2026-03-03']);

        $short = $this->shortages();

        $this->assertSame([$friday->id], array_keys($short));
        $this->assertEquals(40, $short[$friday->id][0]['available_qty']);
        $this->assertEquals(20, $short[$friday->id][0]['missing_qty']);
        $this->assertEquals(60, $short[$friday->id][0]['claimed_qty']);
        // Still on the shelf: only the plan has spoken for it.
        $this->assertEquals(100, $short[$friday->id][0]['on_hand_qty']);

        // Swapping the two in the plan swaps the shortage.
        $tuesday->update(['due_date' => '2026-03-09']);
        $this->assertSame([$tuesday->id], array_keys($this->shortages()));
    }

    public function test_shift_planned_start_and_week_number_all_place_an_order(): void
    {
        $week = $this->order(60, ['week_number' => 11]); // Monday 9 March
        $start = $this->order(60, ['planned_start_at' => '2026-03-05 10:00:00', 'due_date' => '2026-03-30']);
        $date = $this->order(60, ['due_date' => '2026-03-04']);

        $this->assertEqualsCanonicalizing([$week->id, $start->id], array_keys($this->shortages()));

        $date->update(['due_date' => '2026-03-06']);
        $this->assertEqualsCanonicalizing([$week->id, $date->id], array_keys($this->shortages()));

        $start->update(['planned_start_at' => '2026-03-20 10:00:00']);
        $date->update(['due_date' => '2026-03-19']);
        $this->assertEqualsCanonicalizing([$start->id, $date->id], array_keys($this->shortages()));
    }

    public function test_a_week_number_means_the_nearest_such_week_across_new_year(): void
    {
        Carbon::setTestNow('2026-12-21 08:00:00');
        $january = $this->order(60, ['week_number' => 2]);
        $december = $this->order(60, ['due_date' => '2026-12-28']);

        $this->assertSame([$january->id], array_keys($this->shortages()));
        $this->assertNotContains($december->id, array_keys($this->shortages()));
    }

    public function test_a_week_number_with_its_year_means_that_week(): void
    {
        Carbon::setTestNow('2026-11-30 08:00:00');
        $nextYear = $this->order(60, ['week_number' => 40, 'production_year' => 2027]);
        $this->order(60, ['due_date' => '2026-12-10']);

        $this->assertSame([$nextYear->id], array_keys($this->shortages()));
    }

    public function test_a_changed_shift_counts_over_the_start_left_by_the_drop_but_not_over_a_minute_plan(): void
    {
        foreach ([['06:00', '14:00'], ['14:00', '22:00'], ['22:00', '06:00']] as $i => [$start, $end]) {
            Shift::create(['name' => "S$i", 'code' => "S$i", 'start_time' => $start, 'end_time' => $end, 'sort_order' => $i, 'is_active' => true]);
        }
        // Dropped on the first shift, then moved to the third in the edit sheet.
        $moved = $this->order(60, ['planned_start_at' => '2026-03-03 06:00:00', 'planned_end_at' => '2026-03-04 00:00:00', 'shift_number' => 3]);
        $second = $this->order(60, ['due_date' => '2026-03-03', 'shift_number' => 2]);
        $this->assertSame([$moved->id], array_keys($this->shortages()));

        $moved->update(['planned_end_at' => '2026-03-03 08:00:00']);
        $this->assertSame([$second->id], array_keys($this->shortages()));
    }

    public function test_shifts_keep_their_order_when_none_are_defined(): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'schedule_shifts_per_day'], ['value' => '3']);
        $this->order(60, ['due_date' => '2026-03-03', 'shift_number' => 1]);
        $third = $this->order(60, ['due_date' => '2026-03-03', 'shift_number' => 3, 'priority' => 90]);

        $this->assertSame([$third->id], array_keys($this->shortages()));
    }

    public function test_a_segment_on_an_inactive_line_does_not_place_an_order(): void
    {
        $late = $this->order(60, ['due_date' => '2026-03-03', 'line_id' => Line::factory()->create(['is_active' => false])->id]);
        $late->extraPlacements()->create(['line_id' => $this->line->id, 'due_date' => '2026-03-20', 'shift_number' => 1]);
        $this->order(60, ['due_date' => '2026-03-10']);

        $this->assertSame([$late->id], array_keys($this->shortages()));
    }

    public function test_a_week_is_placed_by_its_iso_year_whatever_the_date_is(): void
    {
        $overdue = $this->order(60, ['week_number' => 1, 'production_year' => 2026]); // Monday 29 December 2025
        $other = $this->order(60, ['due_date' => '2025-12-30']);

        foreach (['2026-03-02', '2026-11-30', '2026-12-28'] as $today) {
            Carbon::setTestNow("{$today} 08:00:00");
            $this->assertSame([$other->id], array_keys($this->shortages()));
        }

        $overdue->update(['production_year' => 2027]);
        $this->assertSame([$overdue->id], array_keys($this->shortages()));
    }

    public function test_an_extra_segment_without_a_shift_is_in_the_orders_own(): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'schedule_shifts_per_day'], ['value' => '3']);
        $order = $this->order(60, ['due_date' => '2026-03-06', 'shift_number' => 3]);
        $order->extraPlacements()->create(['line_id' => $this->line->id, 'due_date' => '2026-03-03', 'shift_number' => null]);
        $this->order(60, ['due_date' => '2026-03-03', 'shift_number' => 2]);

        $this->assertSame([$order->id], array_keys($this->shortages()));
    }

    public function test_an_extra_segment_that_runs_earlier_places_the_order_earlier(): void
    {
        $late = $this->order(60, ['due_date' => '2026-03-20']);
        $other = $this->order(60, ['due_date' => '2026-03-10']);
        $this->assertSame([$late->id], array_keys($this->shortages()));

        $late->extraPlacements()->create(['line_id' => $this->line->id, 'due_date' => '2026-03-05', 'shift_number' => 1]);

        $this->assertSame([$other->id], array_keys($this->shortages()));
    }

    public function test_a_running_order_comes_first_even_without_a_date(): void
    {
        $planned = $this->order(60, ['due_date' => '2026-03-03']);
        $running = $this->order(60, ['status' => WorkOrder::STATUS_IN_PROGRESS]);

        $this->assertSame([$planned->id], array_keys($this->shortages($running)));
    }

    public function test_a_short_order_does_not_hold_up_the_ones_behind_it(): void
    {
        $blocked = $this->order(150, ['due_date' => '2026-03-03']);
        $this->order(100, ['due_date' => '2026-03-04']);

        $this->assertSame([$blocked->id], array_keys($this->shortages()));
    }

    public function test_a_running_order_that_is_short_keeps_what_there_is(): void
    {
        $paint = Material::factory()->create(['code' => 'PAINT', 'stock_quantity' => 9, 'reserved_quantity' => 0]);
        $both = ['process_snapshot' => ['bom' => [$this->bomLine($this->steel, 0.8), $this->bomLine($paint, 0.1)]]];
        $running = $this->order(100, ['status' => WorkOrder::STATUS_IN_PROGRESS] + $both);
        $next = $this->order(30, ['due_date' => '2026-03-03']);

        $short = $this->shortages();

        $this->assertSame(['PAINT'], array_column($short[$running->id], 'material_code'));
        // It still uses 80 of the 100 steel, and all the paint there is.
        $this->assertEquals(10, $short[$next->id][0]['missing_qty']);
        $this->assertEquals([$this->steel->id => 80, $paint->id => 9], app(PlannedMaterialService::class)->claims());
    }

    public function test_exactly_enough_is_enough(): void
    {
        $this->steel->update(['stock_quantity' => 1.2]);
        $this->order(1, ['due_date' => '2026-03-03']);
        $this->order(0.2, ['due_date' => '2026-03-04']); // 1.2 - 1 is 0.19999999999999996

        $this->assertSame([], $this->shortages());
    }

    public function test_material_an_operator_returned_is_needed_again_once(): void
    {
        $order = $this->order(10, ['status' => WorkOrder::STATUS_IN_PROGRESS]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id, 'target_qty' => 10, 'status' => Batch::STATUS_IN_PROGRESS]);
        $materials = app(MaterialAllocationService::class);
        $allocation = $materials->allocateForBatch($batch, User::factory()->create())->sole();

        $materials->returnQuantity($allocation, 3, User::factory()->create());

        $this->assertEquals([$this->steel->id => 3], app(PlannedMaterialService::class)->claims());
    }

    public function test_a_line_for_another_product_takes_no_material_and_limits_nothing(): void
    {
        $sub = ['component_kind' => 'product_type', 'material_id' => null, 'material_code' => 'SUB-A', 'quantity_per_unit' => 1, 'scrap_percentage' => 0];
        $this->order(60, ['due_date' => '2026-03-03', 'process_snapshot' => ['bom' => [$this->bomLine($this->steel), $sub]]]);

        $this->assertSame([], $this->shortages());
        $this->assertEquals([$this->steel->id => 60], app(PlannedMaterialService::class)->claims());
        $this->assertEquals(100, app(MaterialAllocationService::class)->producible([$this->bomLine($this->steel), $sub])['quantity']);
        // But when it names a material, starting a batch takes that one.
        $named = Material::factory()->create(['code' => 'SUB-A', 'stock_quantity' => 30, 'reserved_quantity' => 0]);
        $this->assertSame(['SUB-A'], array_column($this->shortages()[WorkOrder::sole()->id], 'material_code'));
        $this->assertEquals(30, app(MaterialAllocationService::class)->producible([$this->bomLine($this->steel), $sub])['quantity']);
        $named->forceDelete();
        // Nor is it listed as if there were enough of it.
        $this->assertSame(['STEEL'], array_column(app(MaterialAllocationService::class)->previewForWorkOrder(WorkOrder::sole()), 'material_code'));
    }

    public function test_unplanned_orders_are_each_measured_against_what_the_plan_leaves(): void
    {
        $this->order(60, ['due_date' => '2026-03-03']);
        $fits = $this->order(40);
        $fitsToo = $this->order(40);
        $tooBig = $this->order(41);

        $short = $this->shortages($fits, $fitsToo, $tooBig);

        $this->assertSame([$tooBig->id], array_keys($short));
        $this->assertEquals(1, $short[$tooBig->id][0]['missing_qty']);
    }

    public function test_paused_orders_keep_their_material_and_finished_or_unplaceable_ones_do_not(): void
    {
        $last = $this->order(60, ['due_date' => '2026-03-20']);
        $first = $this->order(60, ['due_date' => '2026-03-03', 'status' => WorkOrder::STATUS_PAUSED]);
        $this->assertSame([$last->id], array_keys($this->shortages()));

        foreach ([WorkOrder::STATUS_DONE, WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_REJECTED] as $status) {
            $first->update(['status' => $status]);
            $this->assertSame([], $this->shortages(), $status);
        }

        $first->update(['status' => WorkOrder::STATUS_PENDING, 'line_id' => Line::factory()->create(['is_active' => false])->id]);
        $this->assertSame([], $this->shortages());
    }

    public static function stops(): array
    {
        return [
            'paused with output' => [['status' => WorkOrder::STATUS_PAUSED, 'produced_qty' => 1], true],
            'paused with a batch' => [['status' => WorkOrder::STATUS_PAUSED], true, Batch::STATUS_IN_PROGRESS],
            'paused before it started' => [['status' => WorkOrder::STATUS_PAUSED], false, Batch::STATUS_PENDING],
            'on change hold' => [['status' => WorkOrder::STATUS_CHANGE_HOLD], true],
            'blocked' => [['status' => WorkOrder::STATUS_BLOCKED, 'status_before_block' => WorkOrder::STATUS_IN_PROGRESS], true],
            'blocked by hand' => [['status' => WorkOrder::STATUS_BLOCKED], true, Batch::STATUS_DONE],
            'blocked before it started' => [['status' => WorkOrder::STATUS_BLOCKED, 'status_before_block' => WorkOrder::STATUS_ACCEPTED], false],
        ];
    }

    #[DataProvider('stops')]
    public function test_an_order_in_progress_keeps_its_place_while_it_is_stopped(array $stop, bool $started, ?string $batch = null): void
    {
        $planned = $this->order(60, ['due_date' => '2026-03-03', 'planned_start_at' => '2026-03-03 06:00:00']);
        $stopped = $this->order(60, $stop);
        if ($batch) {
            Batch::factory()->create(['work_order_id' => $stopped->id, 'status' => $batch]);
        }
        $planner = app(PlannedMaterialService::class);

        // Like a running one, it needs no date to have its place.
        $this->assertSame([$started ? $planned->id : $stopped->id], array_keys($this->shortages($stopped)));
        $this->assertSame([$started, $started], [$stopped->fresh()->isUnderway(), WorkOrder::underway()->whereKey($stopped->id)->exists()]);
        $this->assertSame($started ? [$planned->id] : [], array_keys($planner->shortagesOfRun(collect([$planned]))));

        // It also keeps what there is when that is not enough.
        $stopped->update(['planned_qty' => 150]);
        $this->assertEquals([$this->steel->id => $started ? 100 : 60], $planner->claims());
    }

    public function test_material_booked_by_packing_on_a_pallet_is_not_needed_again(): void
    {
        $running = $this->order(100, ['status' => WorkOrder::STATUS_IN_PROGRESS]);
        $batch = Batch::factory()->create(['work_order_id' => $running->id, 'target_qty' => 90, 'status' => Batch::STATUS_IN_PROGRESS]);
        $pallet = Pallet::factory()->create(['work_order_id' => $running->id, 'batch_id' => $batch->id]);
        app(PalletBackflushService::class)->backflush($pallet, 90);
        $this->steel->refresh()->update(['stock_quantity' => 60]);
        $next = $this->order(50, ['due_date' => '2026-03-03']);

        $this->assertSame([], $this->shortages());
        $this->assertEquals([$this->steel->id => 60], app(PlannedMaterialService::class)->claims());

        // It stays booked without the pallet, and when the same batch also
        // took material, only the larger of the two counts.
        $pallet->delete();
        $this->allocate($running, $batch, 80);
        $this->assertSame([], $this->shortages($next));
        $this->assertEquals([$this->steel->id => 60], app(PlannedMaterialService::class)->claims());

        // What another batch took adds up with it.
        $other = Batch::factory()->create(['work_order_id' => $running->id, 'target_qty' => 6, 'status' => Batch::STATUS_IN_PROGRESS]);
        $this->allocate($running, $other, 6);
        $this->assertEquals([$this->steel->id => 54], app(PlannedMaterialService::class)->claims());
    }

    public function test_a_pallet_without_a_batch_adds_up_with_what_batches_took(): void
    {
        $running = $this->order(20, ['status' => WorkOrder::STATUS_IN_PROGRESS]);
        app(PalletBackflushService::class)->backflush(Pallet::factory()->create(['work_order_id' => $running->id]), 4);
        $this->allocate($running, Batch::factory()->create(['work_order_id' => $running->id, 'target_qty' => 6, 'status' => Batch::STATUS_IN_PROGRESS]), 6);

        $this->assertEquals([$this->steel->id => 10], app(PlannedMaterialService::class)->claims());
    }

    public function test_a_finished_batch_counts_what_it_used_and_scrapped_not_what_it_took(): void
    {
        $order = $this->order(20, ['status' => WorkOrder::STATUS_IN_PROGRESS]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id, 'target_qty' => 10, 'status' => Batch::STATUS_IN_PROGRESS]);
        $materials = app(MaterialAllocationService::class);
        $allocation = $materials->allocateForBatch($batch, User::factory()->create())->sole();
        $this->assertEquals([$this->steel->id => 10], app(PlannedMaterialService::class)->claims());

        // 10 taken, 6 used and 1 scrapped: 3 go back to stock and are needed again.
        $allocation->update(['consumed_qty' => 6, 'scrap_qty' => 1, 'consumption_recorded' => true]);
        $materials->consumeForBatch($batch);
        $batch->update(['status' => Batch::STATUS_DONE]);

        $this->assertEquals(93, $this->steel->fresh()->available_quantity);
        $this->assertEquals([$this->steel->id => 13], app(PlannedMaterialService::class)->claims());

        // Using more than it took came off no stock, so it covers no more than that.
        $allocation->update(['consumed_qty' => 12]);
        $this->assertEquals([$this->steel->id => 10], app(PlannedMaterialService::class)->claims());
    }

    private function allocate(WorkOrder $order, Batch $batch, float $qty): void
    {
        MaterialAllocation::create([
            'work_order_id' => $order->id, 'batch_id' => $batch->id, 'material_id' => $this->steel->id,
            'allocated_qty' => $qty, 'status' => MaterialAllocation::STATUS_ALLOCATED, 'allocated_at' => now(),
        ]);
    }

    public function test_what_a_cancelled_batch_packed_is_needed_again(): void
    {
        $order = $this->order(40, ['due_date' => '2026-03-03']);
        $batch = Batch::factory()->create(['work_order_id' => $order->id, 'target_qty' => 40, 'status' => Batch::STATUS_IN_PROGRESS]);
        app(PalletBackflushService::class)->backflush(Pallet::factory()->create(['work_order_id' => $order->id, 'batch_id' => $batch->id]), 40);
        $this->assertSame([], app(PlannedMaterialService::class)->claims());

        $batch->update(['status' => Batch::STATUS_CANCELLED]);
        $this->assertEquals([$this->steel->id => 40], app(PlannedMaterialService::class)->claims());
    }

    public function test_the_board_counts_orders_outside_the_week_and_line_on_screen(): void
    {
        $otherLine = Line::factory()->create(['is_active' => true]);
        $this->order(60, ['line_id' => $otherLine->id, 'due_date' => '2026-03-03']);
        $nextWeek = $this->order(60, ['due_date' => '2026-03-11']);
        $waiting = $this->order(50, ['line_id' => null]);

        $board = app(SchedulePlannerService::class)->board([
            'view_mode' => 'weekly', 'start_date' => '2026-03-09', 'line_id' => $this->line->id,
        ]);

        $this->assertSame([$nextWeek->id], array_column($board['workOrders'], 'id'));
        $this->assertTrue($board['workOrders'][0]['has_material_shortage']);
        $this->assertEquals(60, $board['workOrders'][0]['material_shortages'][0]['claimed_qty']);

        $this->assertSame([$waiting->id], array_column($board['backlogOrders'], 'id'));
        $this->assertTrue($board['backlogOrders'][0]['has_material_shortage']);
        $this->assertEquals(10, $board['backlogOrders'][0]['material_shortages'][0]['missing_qty']);
    }

    // ── How much a new order can have ─────────────────────────────────────────

    private function user(string $role, bool $mayCreate = true): User
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create(['force_password_change' => false]);
        $user->assignRole($role);
        if ($mayCreate) {
            $user->givePermissionTo(Permission::findOrCreate('create work orders', 'web'));
        }

        return $user;
    }

    /** @param  array<int, array{0: Material, 1: float, 2?: float}>  $lines  material, per unit, scrap % */
    private function product(array $lines, string $unit = 'pcs'): ProductType
    {
        $product = ProductType::factory()->create(['unit_of_measure' => $unit]);
        $this->bom($product, $lines);

        return $product;
    }

    private function bom(ProductType $product, array $lines, bool $active = true, int $version = 1): ProcessTemplate
    {
        $template = ProcessTemplate::factory()->create([
            'product_type_id' => $product->id, 'is_active' => $active, 'version' => $version,
        ]);
        foreach ($lines as $line) {
            BomItem::factory()->create([
                'process_template_id' => $template->id,
                'material_id' => $line[0]->id,
                'quantity_per_unit' => $line[1],
                'scrap_percentage' => $line[2] ?? 0,
            ]);
        }

        return $template;
    }

    private function ask(ProductType $product, array $params = [], string $section = 'admin')
    {
        return $this->getJson("/{$section}/work-orders/producible?".http_build_query(['product_type_id' => $product->id] + $params));
    }

    public function test_it_answers_with_the_quantity_the_scarcest_component_allows(): void
    {
        $paint = Material::factory()->create(['code' => 'PAINT', 'stock_quantity' => 5, 'reserved_quantity' => 0]);
        $product = $this->product([[$this->steel, 2], [$paint, 0.2, 10]]);
        $this->order(60, ['due_date' => '2026-03-03']);

        $this->actingAs($this->user('Admin'));

        // Steel: (100 − 60) / 2 = 20. Paint: 5 / 0.22 = 22.7.
        $this->ask($product)->assertOk()
            ->assertJsonPath('data.quantity', 20)
            ->assertJsonPath('data.limited_by.material_code', 'STEEL')
            ->assertJsonPath('data.limited_by.available_qty', 40);

        $this->steel->update(['stock_quantity' => 1000]);
        $this->ask($product)->assertOk()
            ->assertJsonPath('data.quantity', 22)
            ->assertJsonPath('data.limited_by.material_code', 'PAINT');
    }

    public function test_whole_pieces_do_not_hide_which_component_runs_out_first(): void
    {
        $paint = Material::factory()->create(['code' => 'PAINT', 'stock_quantity' => 101, 'reserved_quantity' => 0]);
        $this->steel->update(['stock_quantity' => 109]);
        $this->actingAs($this->user('Admin'));

        // 10.9 and 10.1 pieces: ten of either, but the paint runs out first.
        $this->ask($this->product([[$this->steel, 10], [$paint, 10]]))->assertOk()
            ->assertJsonPath('data.quantity', 10)
            ->assertJsonPath('data.limited_by.material_code', 'PAINT');
    }

    public function test_an_order_for_the_answered_quantity_is_covered_and_one_more_is_not(): void
    {
        $product = $this->product([[$this->steel, 0.3, 7]]);
        $this->actingAs($this->user('Admin'));

        $quantity = $this->ask($product)->json('data.quantity');
        $this->assertSame(311, $quantity); // 100 / 0.321 = 311.5

        $snapshot = ['bom' => [['scrap_percentage' => 7] + $this->bomLine($this->steel, 0.3)]];
        $fits = $this->order($quantity, ['process_snapshot' => $snapshot]);
        $tooMany = $this->order($quantity + 1, ['process_snapshot' => $snapshot]);

        $this->assertSame([$tooMany->id], array_keys($this->shortages($fits, $tooMany)));
    }

    public static function roundedLines(): array
    {
        return [
            // stock, lines [per unit, scrap %], decimals, answer
            'rounding lets one more piece fit' => [0.001, [[0.0005, 4]], 0, 2],
            'three lines that each round up' => [0.0002, [[0.0001, 0], [0.0001, 0], [0.0001, 0]], 2, 0.49],
            'a tiny amount with scrap' => [1, [[0.000001, 0.4]], 0, 996065],
        ];
    }

    #[DataProvider('roundedLines')]
    public function test_the_answer_is_what_the_order_check_accepts_line_by_line(float $stock, array $lines, int $decimals, float $answer): void
    {
        $this->steel->update(['stock_quantity' => $stock]);
        $bom = array_map(fn (array $line) => ['scrap_percentage' => $line[1]] + $this->bomLine($this->steel, $line[0]), $lines);

        $quantity = app(MaterialAllocationService::class)->producible($bom, [], $decimals)['quantity'];

        $this->assertEqualsWithDelta($answer, $quantity, 1e-9);
        $fits = $this->order($quantity, ['process_snapshot' => ['bom' => $bom]]);
        $tooMany = $this->order($quantity + 10 ** -$decimals, ['process_snapshot' => ['bom' => $bom]]);
        $materials = app(MaterialAllocationService::class);
        $this->assertSame([], $materials->shortagesForWorkOrders(collect([$fits])));
        $this->assertSame([$tooMany->id], array_keys($materials->shortagesForWorkOrders(collect([$tooMany]))));
    }

    public function test_only_products_not_counted_in_pieces_get_a_fraction_and_exact_divisions_stay_exact(): void
    {
        $this->steel->update(['stock_quantity' => 0.3]);
        $this->actingAs($this->user('Admin'));

        $this->ask($this->product([[$this->steel, 0.1]]))->assertJsonPath('data.quantity', 3);
        $this->ask($this->product([[$this->steel, 0.2]]))->assertJsonPath('data.quantity', 1);
        $this->ask($this->product([[$this->steel, 0.2]], 'kg'))->assertJsonPath('data.quantity', 1.5);
    }

    public function test_it_reads_the_chosen_boms_summed_like_the_order_does(): void
    {
        $product = $this->product([[$this->steel, 1]]);
        $body = $this->bom($product, [[$this->steel, 4]], active: false, version: 2);
        $extra = $this->bom($product, [[$this->steel, 1]], active: false, version: 3);

        $this->actingAs($this->user('Admin'));

        $this->ask($product)->assertJsonPath('data.quantity', 100);
        $this->ask($product, ['bom_template_ids' => [$body->id, $extra->id]])->assertJsonPath('data.quantity', 20);
    }

    public function test_no_stock_means_zero_and_no_bom_means_no_limit(): void
    {
        $this->steel->update(['stock_quantity' => -5]);
        $this->actingAs($this->user('Admin'));

        $this->ask($this->product([[$this->steel, 1]]))
            ->assertJsonPath('data.quantity', 0)
            ->assertJsonPath('data.limited_by.available_qty', 0);

        $this->ask(ProductType::factory()->create())
            ->assertOk()
            ->assertJsonPath('data.quantity', null)
            ->assertJsonPath('data.limited_by', null);
    }

    public function test_it_validates_the_product_and_its_boms(): void
    {
        $product = $this->product([[$this->steel, 1]]);
        $foreign = $this->bom(ProductType::factory()->create(), [[$this->steel, 1]]);
        $this->actingAs($this->user('Admin'));

        $this->getJson('/admin/work-orders/producible')->assertUnprocessable()->assertJsonValidationErrors('product_type_id');
        $this->ask($product, ['bom_template_ids' => [$foreign->id]])->assertUnprocessable()->assertJsonValidationErrors('bom_template_ids.0');
        // PostgreSQL refuses to compare an id with text, so it must not get that far.
        $this->getJson('/admin/work-orders/producible?product_type_id=abc&bom_template_ids[]='.$foreign->id)
            ->assertUnprocessable()->assertJsonValidationErrors(['product_type_id', 'bom_template_ids.0']);
    }

    public function test_it_needs_the_right_to_create_orders(): void
    {
        $product = $this->product([[$this->steel, 1]]);

        $this->ask($product)->assertUnauthorized();

        $this->actingAs($this->user('Supervisor'));
        $this->ask($product, section: 'supervisor')->assertOk()->assertJsonPath('data.quantity', 100);

        $this->actingAs($this->user('Supervisor', mayCreate: false));
        $this->ask($product, section: 'supervisor')->assertForbidden();

        $this->actingAs($this->user('Operator'));
        $this->ask($product)->assertForbidden();
        $this->ask($product, section: 'supervisor')->assertForbidden();
    }
}
