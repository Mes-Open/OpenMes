<?php

namespace Tests\Feature\Schedule;

use App\Import\Importers\WorkOrderImporter;
use App\Models\CsvImport;
use App\Models\Line;
use App\Models\Material;
use App\Models\ScheduleChangeLog;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Schedule\CapacityService;
use App\Services\Schedule\PlannedMaterialService;
use App\Services\Schedule\SchedulePlannerService;
use App\Support\IsoWeek;
use Carbon\Carbon;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * An order planned for a week keeps the ISO year that week belongs to, so it
 * means the same week whenever and wherever it is read.
 */
class WorkOrderWeekYearTest extends TestCase
{
    use RefreshDatabase;

    private Line $line;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
        $this->line = Line::factory()->create(['is_active' => true]);
    }

    private function order(array $attributes = []): WorkOrder
    {
        return WorkOrder::factory()->create($attributes + [
            'line_id' => $this->line->id,
            'status' => WorkOrder::STATUS_PENDING,
            'due_date' => null,
        ]);
    }

    private function period(string $period): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'production_period'], ['value' => json_encode($period)]);
    }

    /** @return list<int> the orders the board draws in the month (and the two after it) */
    private function onBoard(string $from, string $mode = 'monthly'): array
    {
        $data = app(SchedulePlannerService::class)->board(['view_mode' => $mode, 'start_date' => $from]);

        return array_column($data['workOrders'], 'id');
    }

    public static function imports(): array
    {
        return [
            // today, week, year chosen, year saved
            'week 1, in December' => ['2026-12-28', 1, null, 2027],
            'week 1, in November' => ['2026-11-25', 1, null, 2027],
            'week 2, in December' => ['2026-12-28', 2, null, 2027],
            'week 52, on 1 January' => ['2022-01-01', 52, null, 2021],
            'week 53, on 1 January' => ['2027-01-01', 53, null, 2026],
            'week 53, in a later spring' => ['2027-03-01', 53, null, 2026],
            'week 1, when it has begun in December' => ['2025-12-30', 1, null, 2026],
            'any other week' => ['2026-06-10', 30, null, 2026],
            'the year that was chosen' => ['2026-12-28', 1, 2026, 2026],
            'a chosen year far ahead' => ['2026-12-28', 40, 2028, 2028],
        ];
    }

    #[DataProvider('imports')]
    public function test_an_import_saves_the_year_its_week_belongs_to(string $today, int $week, ?int $chosen, int $saved): void
    {
        Carbon::setTestNow("{$today} 08:00:00");
        $moved = $this->order(['week_number' => 20, 'production_year' => 2020]);

        app(WorkOrderImporter::class)->import(
            [['order_no' => 'WEEK-1', 'quantity' => 5.0], ['order_no' => $moved->order_no, 'quantity' => 5.0]],
            array_filter(['import_week' => $week, 'production_year' => $chosen]),
        );

        foreach ([WorkOrder::firstWhere('order_no', 'WEEK-1'), $moved->fresh()] as $order) {
            $this->assertSame([$week, $saved], [(int) $order->week_number, (int) $order->production_year]);
        }
    }

    public function test_the_import_form_fills_in_a_year_for_months_only(): void
    {
        $year = fn () => collect(app(WorkOrderImporter::class)->options())->firstWhere('key', 'production_year');

        $this->period('weekly');
        $this->assertNull($year()['default'] ?? null);
        $this->assertTrue($year()['nullable']);
        $this->assertNotEmpty($year()['help']);

        $this->period('monthly');
        $this->assertSame(now()->year, $year()['default']);
    }

    public function test_an_import_refuses_a_week_its_year_does_not_have(): void
    {
        Storage::fake('local');
        $upload = fn (array $options) => $this->actingAs($this->admin)->postJson('/admin/import/work-orders/upload', [
            'file' => UploadedFile::fake()->createWithContent('orders.csv', "order_no,quantity\nA,1\n"),
            'delimiter' => 'comma',
            'encoding' => 'utf-8',
            'options' => $options,
        ]);

        Carbon::setTestNow('2027-02-01 08:00:00');
        $upload(['import_week' => 53, 'production_year' => 2027])
            ->assertJsonValidationErrors(['options.import_week' => 'There is no week 53 in 2027.']);
        $upload(['import_week' => 53, 'production_year' => 2026])->assertSuccessful()->assertJsonMissingValidationErrors('options.import_week');
        $upload(['import_week' => 53])->assertSuccessful()->assertJsonMissingValidationErrors('options.import_week');
        foreach (['soon', 20266, 1e30] as $typo) {
            $upload(['import_week' => 40, 'production_year' => $typo])->assertStatus(422)->assertJsonValidationErrors('options.production_year');
        }
        $upload(['import_week' => 'x'])->assertStatus(422)->assertJsonValidationErrors('options.import_week');

        Carbon::setTestNow('2029-02-01 08:00:00');
        $upload(['import_week' => 53])
            ->assertJsonValidationErrors(['options.import_week' => 'There is no week 53 around today. Enter its year.']);
    }

    public function test_only_an_import_that_sets_the_week_changes_its_year(): void
    {
        $order = $this->order(['week_number' => 2, 'production_year' => 2027]);
        $import = fn (array $options) => app(WorkOrderImporter::class)->import([['order_no' => $order->order_no, 'quantity' => 5.0]], $options);

        // A monthly import fills the year in, also when no month is chosen.
        $import(['production_year' => 2026]);
        $this->assertSame([2, 2027], [$order->fresh()->week_number, $order->fresh()->production_year]);

        $import(['import_month' => 12]);
        $this->assertSame([2, 2027], [$order->fresh()->week_number, $order->fresh()->production_year]);

        // A month keeps an order planned for a week in that week, on the board.
        Carbon::setTestNow('2027-01-06 08:00:00');
        $import(['import_month' => 12, 'production_year' => 2026]);
        $order->refresh();
        $this->assertSame([2, null, 2027], [$order->week_number, $order->month_number, $order->production_year]);
        $this->assertFalse(WorkOrder::plannerBacklog()->whereKey($order->id)->exists());
        $this->assertSame([$order->id], $this->onBoard('2027-01-11', 'weekly'));

        // An order without a week takes the month and its year, also when the
        // year is left out: then it is this one, as the form fills it in.
        $monthly = $this->order(['production_year' => 2020]);
        app(WorkOrderImporter::class)->import([['order_no' => $monthly->order_no, 'quantity' => 5.0], ['order_no' => 'MONTH-1', 'quantity' => 5.0]], ['import_month' => 3]);
        foreach ([$monthly->fresh(), WorkOrder::firstWhere('order_no', 'MONTH-1')] as $saved) {
            $this->assertSame([null, 3, 2027], [$saved->week_number, $saved->month_number, $saved->production_year]);
        }
    }

    public function test_a_week_without_a_year_gets_its_year_when_the_upload_is_accepted(): void
    {
        Storage::fake('local');
        $order = $this->order(['week_number' => 10, 'production_year' => 2027]);

        // Sunday 2 January 2028 is still in week 52 of 2027, and week 53 of 2026 is near.
        Carbon::setTestNow('2028-01-02 20:00:00');
        $token = $this->actingAs($this->admin)->postJson('/admin/import/work-orders/upload', [
            'file' => UploadedFile::fake()->createWithContent('orders.csv', 'order_no,quantity
A,1
'),
            'delimiter' => 'comma',
            'encoding' => 'utf-8',
            'options' => ['import_week' => 53],
        ])->assertSuccessful()->json('token');
        $options = session("import.uploads.{$token}")['options'];
        $this->assertSame(2026, $options['production_year']);

        // On Monday no year around today has a week 53, yet the run keeps the year it was given.
        Carbon::setTestNow('2028-01-03 08:00:00');
        app(WorkOrderImporter::class)->import([['order_no' => $order->order_no, 'quantity' => 5.0]], $options);
        $this->assertSame([53, 2026], [$order->fresh()->week_number, $order->fresh()->production_year]);
    }

    public function test_an_import_never_saves_a_week_its_year_does_not_have(): void
    {
        Carbon::setTestNow('2028-01-03 08:00:00');
        $order = $this->order(['week_number' => 10, 'production_year' => 2027]);

        foreach ([['import_week' => 53], ['import_week' => 53, 'production_year' => 2027]] as $options) {
            $result = app(WorkOrderImporter::class)->import([['order_no' => $order->order_no, 'quantity' => 5.0], ['order_no' => 'NEW-1', 'quantity' => 5.0]], $options);

            $this->assertCount(2, $result['errors']);
            $this->assertSame([10, 2027], [$order->fresh()->week_number, $order->fresh()->production_year]);
            $this->assertNull(WorkOrder::firstWhere('order_no', 'NEW-1'));
        }
    }

    public function test_an_overdue_week_stays_in_its_own_year(): void
    {
        $overdue = $this->order(['week_number' => 1, 'production_year' => 2026]);
        $coming = $this->order(['week_number' => 1, 'production_year' => 2027]);

        foreach (['2026-03-02', '2026-11-30', '2027-01-05'] as $today) {
            Carbon::setTestNow("{$today} 08:00:00");
            $this->assertSame('2025-12-29', $overdue->weekStart()->toDateString());
            $this->assertSame([$coming->id], $this->onBoard('2027-01-04', 'weekly'));
            $this->assertSame([$overdue->id], $this->onBoard('2025-12-29', 'weekly'));
        }
    }

    public function test_the_board_shows_a_week_without_a_year_once(): void
    {
        Carbon::setTestNow('2026-12-21 08:00:00');
        $order = $this->order(['week_number' => 2, 'production_year' => null]);

        $this->assertSame([$order->id], $this->onBoard('2027-01-11', 'weekly'));
        $this->assertSame([], $this->onBoard('2026-01-05', 'weekly'));
        $this->assertSame('2027-01-11', app(SchedulePlannerService::class)->flattenOrder($order)['week_start']);
    }

    public function test_the_month_view_includes_its_last_week(): void
    {
        Carbon::setTestNow('2026-09-01 08:00:00');
        // The view ends on Monday 30 November. 1 September is a Tuesday.
        $order = $this->order(['week_number' => 49, 'production_year' => 2026]);

        $this->assertSame([$order->id], $this->onBoard('2026-09-01'));
    }

    public function test_line_load_counts_a_week_without_a_year_in_the_nearest_one(): void
    {
        Carbon::setTestNow('2026-12-28 08:00:00');
        $bucket = new \ReflectionMethod(CapacityService::class, 'bucketKeyForOrder');
        $buckets = fn (string $monday) => [['key' => $monday, 'start' => Carbon::parse($monday), 'end' => Carbon::parse($monday)->endOfWeek()]];
        $order = $this->order(['week_number' => 1, 'production_year' => null]);

        $service = app(CapacityService::class);
        $this->assertSame('2027-01-04', $bucket->invoke($service, $order, $buckets('2027-01-04')));
        $this->assertNull($bucket->invoke($service, $order, $buckets('2025-12-29')));
    }

    public static function edits(): array
    {
        return [
            // today, old week and year, new week, year saved
            'to the next year' => ['2026-12-01', 50, 2026, 2, 2027],
            'back to this year' => ['2026-12-01', 2, 2027, 50, 2026],
            'overdue since January' => ['2026-11-30', 2, 2026, 3, 2027],
            'planned far ahead' => ['2026-10-01', 30, 2027, 31, 2027],
            'the same week' => ['2026-11-30', 1, 2026, 1, 2026],
            'no week' => ['2026-11-30', 1, 2026, null, 2026],
            'a first week' => ['2026-12-28', null, null, 1, 2027],
        ];
    }

    #[DataProvider('edits')]
    public function test_changing_the_week_saves_its_year_and_undoing_it_restores_both(string $today, ?int $week, ?int $year, ?int $newWeek, int $saved): void
    {
        Carbon::setTestNow("{$today} 08:00:00");
        $order = $this->order(['week_number' => $week, 'production_year' => $year]);

        $this->actingAs($this->admin)->putJson("/admin/schedule/{$order->id}", ['week_number' => $newWeek, 'shift_number' => 1])->assertOk();

        $order->refresh();
        $this->assertSame([$newWeek, $saved], [$order->week_number, $order->production_year]);

        $log = ScheduleChangeLog::where('work_order_id', $order->id)->sole();
        $this->postJson("/admin/schedule/changes/{$log->id}/undo")->assertOk();

        $order->refresh();
        $this->assertSame([$week, $year], [$order->week_number, $order->production_year]);
    }

    public function test_the_planner_takes_a_year_and_refuses_a_week_it_does_not_have(): void
    {
        Carbon::setTestNow('2026-12-01 08:00:00');
        $order = $this->order(['week_number' => 30, 'production_year' => 2027]);
        $edit = fn (array $input) => $this->actingAs($this->admin)->putJson("/admin/schedule/{$order->id}", $input);

        // Without a year, this would be the closer week 3 of 2028.
        $edit(['week_number' => 3, 'production_year' => 2027])->assertOk();
        $this->assertSame([3, 2027], [$order->fresh()->week_number, $order->fresh()->production_year]);
        $edit(['production_year' => 2028])->assertOk();
        $this->assertSame([3, 2028], [$order->fresh()->week_number, $order->fresh()->production_year]);

        $edit(['week_number' => 53, 'production_year' => 2027])->assertJsonValidationErrors(['week_number' => 'There is no week 53 in 2027.']);
        $edit(['week_number' => 53])->assertJsonValidationErrors(['week_number' => 'There is no week 53 around today. Enter its year.']);
        $this->assertSame([3, 2028], [$order->fresh()->week_number, $order->fresh()->production_year]);

        // A due date in that week says which year it is, also for the week it has.
        $edit(['week_number' => 53, 'due_date' => '2032-12-29'])->assertOk();
        $this->assertSame([53, 2032], [$order->fresh()->week_number, $order->fresh()->production_year]);
        $edit(['week_number' => 53, 'due_date' => '2027-01-02'])->assertOk();
        $this->assertSame([53, 2026], [$order->fresh()->week_number, $order->fresh()->production_year]);
        $edit(['week_number' => 53, 'due_date' => '2027-06-01'])->assertOk();
        $this->assertSame([53, 2026], [$order->fresh()->week_number, $order->fresh()->production_year]);

        // Sending back the week it has is fine whatever it is.
        $order->update(['week_number' => 53, 'production_year' => 2026]);
        Carbon::setTestNow('2029-06-01 08:00:00');
        $edit(['week_number' => 53, 'shift_number' => 1])->assertOk();
        $this->assertSame([53, 2026], [$order->fresh()->week_number, $order->fresh()->production_year]);
    }

    public static function clearedWeeks(): array
    {
        return [
            // day of the change, week and year it was cleared with, ISO year
            'far ahead' => ['2026-12-01', 30, 2027, 2027],
            'overdue' => ['2026-04-01', 2, 2026, 2026],
            'the calendar year of an import in December' => ['2026-12-28', 1, 2026, 2027],
            'the calendar year of an import on 1 January' => ['2027-01-01', 53, 2027, 2026],
        ];
    }

    #[DataProvider('clearedWeeks')]
    public function test_undoing_a_change_logged_without_a_year_keeps_the_year_of_the_cleared_week(string $changed, int $week, int $year, int $isoYear): void
    {
        Carbon::setTestNow("{$changed} 08:00:00");
        // Dropped on a day before the upgrade: that cleared the week only.
        $order = $this->order(['week_number' => null, 'production_year' => $year, 'due_date' => '2027-07-28']);
        $after = collect(app(SchedulePlannerService::class)->placementSnapshot($order))->except('production_year')->all();
        $log = ScheduleChangeLog::create([
            'work_order_id' => $order->id, 'action' => 'reschedule',
            'before' => ['week_number' => $week, 'due_date' => null] + $after, 'after' => $after,
        ]);

        Carbon::setTestNow('2027-08-02 08:00:00'); // When it is undone makes no difference.
        $this->actingAs($this->admin)->postJson("/admin/schedule/changes/{$log->id}/undo")->assertOk();

        $this->assertSame([$week, $isoYear], [$order->fresh()->week_number, $order->fresh()->production_year]);
    }

    public static function movedWeeks(): array
    {
        return [
            // week and year it was moved to, week it was moved from, ISO year of that
            'across New Year' => [2, 2027, 52, 2026],
            'far ahead' => [40, 2027, 39, 2027],
            'overdue' => [9, 2026, 8, 2027],
        ];
    }

    #[DataProvider('movedWeeks')]
    public function test_undoing_a_change_logged_without_a_year_finds_it(int $week, int $year, int $from, int $isoYear): void
    {
        Carbon::setTestNow('2026-12-28 08:00:00');
        $order = $this->order(['week_number' => $week, 'production_year' => $year]);
        $before = collect(app(SchedulePlannerService::class)->placementSnapshot($order))->except('production_year')->all();
        $log = ScheduleChangeLog::create([
            'work_order_id' => $order->id, 'action' => 'reschedule',
            'before' => ['week_number' => $from] + $before, 'after' => $before,
        ]);

        $this->actingAs($this->admin)->postJson("/admin/schedule/changes/{$log->id}/undo")->assertOk();

        $this->assertSame([$from, $isoYear], [$order->fresh()->week_number, $order->fresh()->production_year]);
    }

    public static function savedBefore(): array
    {
        return [
            // week, year, created, ISO year
            // A week and year that exist are never changed: the year may have been typed in.
            'week 1, entered in December' => [1, 2026, '2026-12-28', 2026],
            'week 1, entered when it had begun in December' => [1, 2025, '2025-12-30', 2025],
            'week 2, entered in December' => [2, 2026, '2026-12-28', 2026],
            'week 1, overdue since January' => [1, 2026, '2025-12-15', 2026],
            'week 1, overdue and entered late' => [1, 2026, '2026-03-02', 2026],
            'week 2, planned months back' => [2, 2026, '2026-09-01', 2026],
            'week 1 of next year, as it should be' => [1, 2027, '2026-12-28', 2027],
            'week 52, entered on 1 January' => [52, 2022, '2022-01-01', 2022],
            // Only a week the year does not have moves, to the year next to it that has it.
            'week 53, entered on 1 January' => [53, 2027, '2027-01-01', 2026],
            'a week 53 the year does not have' => [53, 2027, '2026-10-01', 2026],
            'a week 53 no year around it has' => [53, 2029, '2029-01-10', 2029],
            'a week 53 a year early' => [53, 2025, '2025-12-01', 2026],
            'a week 53 the year has' => [53, 2026, '2026-01-02', 2026],
            'a year plan entered in the first days' => [52, 2026, '2026-01-02', 2026],
            'a year plan entered before its year' => [52, 2026, '2025-12-01', 2026],
            'no year' => [2, null, '2026-12-28', 2027],
            'no year, in that week' => [2, null, '2027-01-17', 2027],
            'no year, and that week was over' => [2, null, '2026-03-02', null],
            'no year has that week' => [53, null, '2029-06-01', null],
        ];
    }

    #[DataProvider('savedBefore')]
    public function test_the_migration_only_corrects_a_year_that_cannot_be_right(int $week, ?int $year, string $created, ?int $isoYear): void
    {
        Carbon::setTestNow('2027-06-01 08:00:00'); // When it runs makes no difference.
        $order = $this->order(['week_number' => $week, 'production_year' => $year]);
        $month = $this->order(['month_number' => 1, 'production_year' => 2020]);
        DB::table('work_orders')->update(['created_at' => "{$created} 07:00:00", 'updated_at' => '2027-01-20 12:00:00']);

        $this->migrate();

        $saved = DB::table('work_orders')->find($order->id);
        $this->assertSame($isoYear, $saved->production_year);
        $this->assertSame('2027-01-20 12:00:00', $saved->updated_at);
        $this->assertSame(2020, $month->fresh()->production_year);

        $this->migrate(); // Running it again changes nothing.
        $this->assertSame($isoYear, $order->fresh()->production_year);
    }

    public function test_the_migration_leaves_an_overdue_order_alone_whatever_else_was_imported_or_undone(): void
    {
        Carbon::setTestNow('2026-12-20 08:00:00');
        $order = $this->order(['week_number' => 1, 'production_year' => 2026]);
        DB::table('work_orders')->update(['created_at' => '2026-03-02 07:00:00']);

        // Other orders go to week 1 with the same year filled in, while this
        // one is edited, dragged to a day and back.
        CsvImport::create([
            'user_id' => $this->admin->id, 'entity' => 'work_orders', 'filename' => 'orders.csv',
            'import_strategy' => 'update_or_create', 'updated_rows' => 1, 'status' => CsvImport::STATUS_COMPLETED,
            'options' => ['options' => ['import_week' => '1', 'production_year' => '2026']],
        ]);
        $order->update(['planned_qty' => 7]);
        $this->actingAs($this->admin)->putJson("/admin/schedule/{$order->id}", ['week_number' => '', 'due_date' => '2026-12-22'])->assertOk();
        $this->postJson('/admin/schedule/changes/'.ScheduleChangeLog::sole()->id.'/undo')->assertOk();

        $this->migrate();

        $this->assertSame([1, 2026], [$order->fresh()->week_number, $order->fresh()->production_year]);
    }

    public function test_a_number_that_is_no_week_is_read_as_none(): void
    {
        foreach ([0, 54] as $number) {
            $order = $this->order(['week_number' => $number, 'production_year' => 2026]);
            $this->assertNull($order->weekStart());
            $this->assertTrue(WorkOrder::plannerBacklog()->whereKey($order->id)->exists());
            $this->assertFalse(WorkOrder::whereNot(fn ($week) => $week->withoutWeek())->whereKey($order->id)->exists());
        }
    }

    private function migrate(): void
    {
        (require database_path('migrations/2026_12_01_100000_save_the_iso_year_of_work_order_weeks.php'))->up();
    }

    public static function lastWeeks(): array
    {
        return [
            // today, year, Monday of its week 53
            'a year that has it' => ['2029-06-01', 2026, '2026-12-28'],
            'a year that does not' => ['2026-06-01', 2027, null],
            'no year, and one nearby has it' => ['2027-06-01', null, '2026-12-28'],
            'no year, and none nearby has it' => ['2029-06-01', null, null],
        ];
    }

    #[DataProvider('lastWeeks')]
    public function test_a_week_that_does_not_exist_is_in_the_backlog_and_not_on_the_board(string $today, ?int $year, ?string $monday): void
    {
        Carbon::setTestNow("{$today} 08:00:00");
        $order = $this->order(['week_number' => 53, 'production_year' => $year, 'process_snapshot' => ['bom' => [
            ['material_id' => Material::factory()->create(['stock_quantity' => 1000])->id, 'quantity_per_unit' => 1],
        ]]]);
        $planner = app(SchedulePlannerService::class);

        $this->assertSame($monday, $order->weekStart()?->toDateString());
        $this->assertSame($monday, $planner->flattenOrder($order)['week_start']);
        $this->assertSame($monday === null, WorkOrder::plannerBacklog()->whereKey($order->id)->exists());
        $this->assertSame($monday === null, WorkOrder::withoutWeek()->whereKey($order->id)->exists());
        $this->assertSame($monday !== null, WorkOrder::whereNot(fn ($week) => $week->withoutWeek())->whereKey($order->id)->exists());
        // Only a planned order takes material.
        $this->assertCount($monday === null ? 0 : 1, app(PlannedMaterialService::class)->claims());
        // Where an unchecked date would land: the first week of the next year.
        foreach (array_filter([$monday, '2027-12-27', '2028-01-03', '2029-12-31', '2030-01-07']) as $week) {
            $this->assertSame($week === $monday ? [$order->id] : [], $this->onBoard($week, 'weekly'));
        }

        // A date places it, running keeps its material, and neither needs the week.
        $order->update(['due_date' => $today]);
        $this->assertFalse(WorkOrder::plannerBacklog()->whereKey($order->id)->exists());
        $order->update(['due_date' => null, 'status' => WorkOrder::STATUS_IN_PROGRESS]);
        $this->assertCount(1, app(PlannedMaterialService::class)->claims());
    }

    public function test_which_years_have_a_week_53(): void
    {
        $this->assertTrue(IsoWeek::exists(2026, 53));
        $this->assertFalse(IsoWeek::exists(2027, 53));
        $this->assertNull(IsoWeek::nearestYear(53, Carbon::parse('2029-06-01')));
    }
}
