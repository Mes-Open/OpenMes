<?php

namespace Tests\Feature\Extension;

use App\Events\Resource\ResourceChanged;
use App\Extension\FilterRegistry;
use App\Extension\HookRegistry;
use App\Models\CustomFieldDefinition;
use App\Models\Line;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderShiftEntry;
use App\Support\ShiftWindow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A module may set a shift with no line for a group of lines — one plant's
 * shifts in a multi-site installation — through the `shifts.coverage` filter,
 * and add its own fields to the shift form. Core's own answers stay: a line's
 * shift runs on that line, a shift with no line on every line.
 */
class ShiftCoverageTest extends TestCase
{
    use RefreshDatabase;

    private Line $north;

    private Line $south;

    protected function setUp(): void
    {
        parent::setUp();
        $this->north = Line::factory()->create(['name' => 'North 1']);
        $this->south = Line::factory()->create(['name' => 'South 1']);
    }

    /** Shifts whose code starts with "N-" run on the north line only. */
    private function northShiftsOnNorthLine(): void
    {
        app(FilterRegistry::class)->addFilter('shifts.coverage', fn (array $coverage, array $ctx) => $ctx['shift']->line_id === null && str_starts_with((string) $ctx['shift']->code, 'N-')
            ? ['key' => 'group:north', 'line_ids' => [$this->north->id]]
            : $coverage);
    }

    private function shift(string $code, string $start, string $end, array $extra = []): Shift
    {
        return Shift::create($extra + ['name' => $code, 'code' => $code, 'start_time' => $start, 'end_time' => $end, 'days_of_week' => [1, 2, 3, 4, 5, 6, 7], 'is_active' => true]);
    }

    public function test_without_a_module_a_shift_runs_on_its_line_or_on_every_line(): void
    {
        $global = $this->shift('G', '06:00', '14:00');
        $own = $this->shift('L', '14:00', '22:00', ['line_id' => $this->north->id]);

        $this->assertSame(['key' => 'all', 'line_ids' => null], $global->coverage());
        $this->assertSame(['key' => 'line:'.$this->north->id, 'line_ids' => [$this->north->id]], $own->coverage());
        $this->assertTrue($global->runsOnLine($this->south->id));
        $this->assertFalse($global->runsOnLine($this->south->id, plantWide: false));
        $this->assertFalse($own->runsOnLine($this->south->id));
        $this->assertTrue($own->runsOnLine(null));
    }

    public function test_a_module_narrows_a_shift_to_a_group_of_lines(): void
    {
        $this->northShiftsOnNorthLine();
        $this->shift('N-MORNING', '06:00', '14:00');
        $this->shift('ALL-NIGHT', '22:00', '06:00');

        $morning = Carbon::parse('2026-11-23 09:00');
        $this->assertSame('N-MORNING', ShiftWindow::at($this->north->id, $morning)?->shift->code);
        $this->assertNull(ShiftWindow::at($this->south->id, $morning), 'the north plant\'s morning does not run on the south line');
        $this->assertSame('ALL-NIGHT', ShiftWindow::at($this->south->id, Carbon::parse('2026-11-23 23:00'))?->shift->code);

        $this->travelTo($morning);
        $this->assertSame('N-MORNING', Shift::current($this->north->id)?->code);
        $this->assertNull(Shift::current($this->south->id));
    }

    public function test_the_api_lists_the_shifts_set_for_a_line_including_its_group(): void
    {
        $this->northShiftsOnNorthLine();
        $this->shift('N-AM', '06:00', '14:00');
        $this->shift('OWN', '14:00', '22:00', ['line_id' => $this->north->id]);
        $this->shift('ALL', '22:00', '06:00');

        $codes = fn (Line $line) => collect($this->actingAs($this->admin(), 'sanctum')->getJson("/api/v1/shifts?line_id={$line->id}")
            ->assertOk()->json('data'))->pluck('code')->sort()->values()->all();

        // As before: a line's own shifts, not those every line runs — plus its group's.
        $this->assertSame(['N-AM', 'OWN'], $codes($this->north));
        $this->assertSame([], $codes($this->south));
    }

    public function test_shifts_only_clash_with_shifts_set_for_the_same_lines(): void
    {
        $this->northShiftsOnNorthLine();
        $admin = $this->admin();
        $this->shift('S-DAY', '06:00', '14:00');

        // Same hours, but the north group's own shift: no clash with the global one.
        $this->actingAs($admin)->post('/admin/shifts', ['code' => 'N-DAY', 'name' => 'North day', 'start_time' => '06:00', 'end_time' => '14:00'])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertDatabaseHas('shifts', ['code' => 'N-DAY']);

        // A second north shift over the first one clashes — and nothing is saved.
        $this->actingAs($admin)->post('/admin/shifts', ['code' => 'N-LATE', 'name' => 'North late', 'start_time' => '10:00', 'end_time' => '18:00'])
            ->assertSessionHas('error');
        $this->assertDatabaseMissing('shifts', ['code' => 'N-LATE']);

        // Core's rule is unchanged: two global shifts over each other clash.
        $this->actingAs($admin)->post('/admin/shifts', ['code' => 'G2', 'name' => 'Global 2', 'start_time' => '12:00', 'end_time' => '20:00'])
            ->assertSessionHas('error');
        $this->assertDatabaseMissing('shifts', ['code' => 'G2']);
    }

    public function test_a_module_adds_a_field_to_the_shift_form_and_stores_it(): void
    {
        $hooks = app(HookRegistry::class);
        $hooks->listen('display.admin.shifts.form.fields', fn (array $ctx) => [
            'name' => 'module_example_group', 'type' => 'select', 'label' => 'Group', 'column' => 'code',
            'value' => $ctx['shift']?->code, 'options' => [['value' => 'a', 'label' => 'A']],
        ]);
        app(FilterRegistry::class)->addFilter('validation.admin.shifts', fn (array $rules) => $rules + ['module_example_group' => ['nullable', 'in:a,b']]);
        $seen = [];
        $hooks->listen('persist.admin.shifts', function (array $ctx) use (&$seen) {
            $seen[] = [$ctx['action'], $ctx['shift']->code, $ctx['input']['module_example_group'] ?? null];
        });

        $admin = $this->admin();
        $this->actingAs($admin)->get('/admin/shifts/create')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('hooks', fn ($hooks) => collect($hooks)->get('display.admin.shifts.form.fields')[0]['name'] === 'module_example_group'));

        $this->actingAs($admin)->post('/admin/shifts', ['code' => 'X', 'name' => 'X', 'start_time' => '06:00', 'end_time' => '14:00', 'module_example_group' => 'zzz'])
            ->assertSessionHasErrors('module_example_group');

        $this->actingAs($admin)->post('/admin/shifts', ['code' => 'X', 'name' => 'X', 'start_time' => '06:00', 'end_time' => '14:00', 'module_example_group' => 'b'])
            ->assertSessionHasNoErrors();
        $shift = Shift::where('code', 'X')->firstOrFail();
        $this->actingAs($admin)->put("/admin/shifts/{$shift->id}", ['code' => 'X', 'name' => 'Renamed', 'start_time' => '06:00', 'end_time' => '14:00', 'module_example_group' => 'a'])
            ->assertSessionHasNoErrors();

        $this->assertSame([['store', 'X', 'b'], ['update', 'X', 'a']], $seen);
        $this->assertSame('Renamed', $shift->fresh()->name);
    }

    public function test_the_shift_form_still_validates_its_own_fields(): void
    {
        $this->post('/admin/shifts', ['code' => 'Q', 'name' => 'Q', 'start_time' => '06:00', 'end_time' => '14:00'])->assertRedirect('/login');

        $admin = $this->admin();
        $this->shift('TAKEN', '06:00', '14:00');

        $this->actingAs($admin)->post('/admin/shifts', ['code' => 'TAKEN', 'name' => '', 'start_time' => '6am', 'end_time' => '14:00'])
            ->assertSessionHasErrors(['code', 'name', 'start_time']);
    }

    public function test_a_shift_is_deleted_unless_production_was_booked_on_it(): void
    {
        $admin = $this->admin();
        $unused = $this->shift('FREE', '06:00', '14:00');
        $booked = $this->shift('BOOKED', '14:00', '22:00');
        WorkOrderShiftEntry::create(['work_order_id' => WorkOrder::factory()->create()->id, 'shift_id' => $booked->id, 'quantity' => 5, 'production_date' => now()->toDateString()]);

        $this->actingAs($admin)->delete("/admin/shifts/{$unused->id}")->assertRedirect('/admin/shifts')->assertSessionHas('success');
        $this->assertSoftDeleted('shifts', ['id' => $unused->id]);

        $this->actingAs($admin)->delete("/admin/shifts/{$booked->id}")->assertSessionHas('error');
        $this->assertNotSoftDeleted('shifts', ['id' => $booked->id]);
    }

    public function test_a_refused_shift_is_never_announced_to_modules(): void
    {
        $admin = $this->admin();
        $this->shift('DAY', '06:00', '14:00');
        $heard = [];
        Event::listen(ResourceChanged::class, function (ResourceChanged $e) use (&$heard) {
            if ($e->model instanceof Shift) {
                $heard[] = [$e->action, $e->model->code];
            }
        });

        // Saved first, then found to overlap and rolled back: modules hear nothing.
        $this->actingAs($admin)->post('/admin/shifts', ['code' => 'CLASH', 'name' => 'Clash', 'start_time' => '10:00', 'end_time' => '18:00'])
            ->assertSessionHas('error');
        $this->assertSame([], $heard);

        $this->actingAs($admin)->post('/admin/shifts', ['code' => 'LATE', 'name' => 'Late', 'start_time' => '14:00', 'end_time' => '22:00'])
            ->assertSessionHasNoErrors();
        $this->assertSame([['created', 'LATE']], $heard);
    }

    public function test_a_refused_update_keeps_the_stored_file(): void
    {
        Storage::fake();
        CustomFieldDefinition::create(['entity_type' => 'shift', 'key' => 'f_file', 'label' => 'Rota', 'type' => 'file', 'required' => false, 'position' => 0, 'config' => []]);
        $admin = $this->admin();
        $base = ['name' => 'Morning', 'start_time' => '06:00', 'end_time' => '14:00'];

        $this->actingAs($admin)->post('/admin/shifts', $base + ['code' => 'AM', 'custom_field_files' => ['f_file' => UploadedFile::fake()->create('rota.pdf', 20, 'application/pdf')]])
            ->assertSessionHasNoErrors();
        $shift = Shift::where('code', 'AM')->firstOrFail();
        $first = $shift->custom_fields['f_file']['path'];
        $this->shift('PM', '14:00', '22:00');

        // Moved over the afternoon with a new file: refused — the old file stays, the new one is never stored.
        $this->actingAs($admin)->put("/admin/shifts/{$shift->id}", ['code' => 'AM', 'name' => 'Morning', 'start_time' => '12:00', 'end_time' => '20:00',
            'custom_field_files' => ['f_file' => UploadedFile::fake()->create('new.pdf', 20, 'application/pdf')]])->assertSessionHas('error');

        $this->assertSame($first, $shift->fresh()->custom_fields['f_file']['path']);
        Storage::assertExists($first);
        $this->assertCount(1, Storage::allFiles());
    }

    public function test_a_module_hears_each_write_as_it_was_even_after_a_later_save(): void
    {
        $shift = $this->shift('DAY', '06:00', '14:00');
        $heard = [];
        Event::listen(ResourceChanged::class, function (ResourceChanged $e) use (&$heard) {
            if ($e->model instanceof Shift && $e->action === 'updated') {
                $heard[] = [array_keys(array_diff_key($e->model->getChanges(), ['updated_at' => 1])), substr((string) $e->model->getOriginal('start_time'), 0, 5)];
            }
        });

        // Two saves in one transaction: each event still shows its own change.
        \Illuminate\Support\Facades\DB::transaction(function () use ($shift) {
            $shift->update(['start_time' => '07:00']);
            $shift->update(['name' => 'Day shift']);
        });

        $this->assertSame([[['start_time'], '06:00'], [['name'], '07:00']], $heard);
    }

    public function test_the_narrowest_shift_running_on_a_line_is_its_current_shift(): void
    {
        $this->northShiftsOnNorthLine();
        $this->travelTo(Carbon::parse('2026-11-25 10:00'));
        $this->shift('G', '06:00', '14:00', ['sort_order' => 0]);
        $this->shift('N-AM', '06:00', '14:00', ['sort_order' => 5]);

        $this->assertSame('N-AM', Shift::current($this->north->id)?->code);
        $this->assertSame('N-AM', ShiftWindow::at($this->north->id, now())?->shift->code);
        $this->assertSame('N-AM', ShiftWindow::startingOnDate($this->north->id, now()->startOfDay())?->shift->code);
        $this->assertSame('G', Shift::current($this->south->id)?->code);

        $this->shift('S-OWN', '06:00', '14:00', ['line_id' => $this->south->id, 'sort_order' => 9]);
        $this->assertSame('S-OWN', Shift::current($this->south->id)?->code);
    }

    public function test_only_an_admin_may_add_or_change_a_shift(): void
    {
        Role::findOrCreate('Supervisor');
        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');
        $shift = $this->shift('DAY', '06:00', '14:00');
        $payload = ['code' => 'X', 'name' => 'X', 'start_time' => '14:00', 'end_time' => '22:00'];

        $this->actingAs($supervisor)->post('/admin/shifts', $payload)->assertForbidden();
        $this->actingAs($supervisor)->put("/admin/shifts/{$shift->id}", $payload)->assertForbidden();
        $this->actingAs($supervisor)->delete("/admin/shifts/{$shift->id}")->assertForbidden();

        $this->assertDatabaseMissing('shifts', ['code' => 'X']);
        $this->assertNotSoftDeleted('shifts', ['id' => $shift->id, 'code' => 'DAY']);
    }

    public function test_the_operator_station_only_offers_the_shifts_that_run_on_its_line(): void
    {
        $this->northShiftsOnNorthLine();
        $this->shift('G', '06:00', '14:00');
        $this->shift('N-AM', '06:00', '14:00');
        $this->shift('S-OWN', '14:00', '22:00', ['line_id' => $this->south->id]);
        Role::findOrCreate('Operator');
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $operator->lines()->attach($this->south->id);

        $response = $this->actingAs($operator)->withSession(['selected_line_id' => $this->south->id])
            ->get(route('operator.workstation'))->assertOk();

        $codes = collect($response->viewData('page')['props']['shifts'])->pluck('code')->sort()->values()->all();
        $this->assertSame(['G', 'S-OWN'], $codes);
    }

    public function test_the_whole_plant_reads_the_plant_shift_not_a_line_override(): void
    {
        $this->travelTo(Carbon::parse('2026-11-25 07:30'));
        // The override sorts first, so only the plant-wide rule can pick the global shift.
        $this->shift('L5', '07:00', '15:00', ['line_id' => $this->north->id, 'sort_order' => 0]);
        $this->shift('G', '06:00', '14:00', ['sort_order' => 5]);

        $this->assertSame('G', Shift::current()?->code);
        $this->assertSame('G', ShiftWindow::current()->shift?->code);
        $this->assertSame('L5', Shift::current($this->north->id)?->code, 'the line itself still runs its own shift');
    }

    public function test_a_narrower_shift_replaces_a_broader_one_it_overlaps_instead_of_adding_to_it(): void
    {
        $this->northShiftsOnNorthLine();
        $this->shift('G', '06:00', '14:00');
        $this->shift('N-AM', '06:00', '14:00');
        $this->shift('N-PM', '14:00', '22:00');
        $this->shift('OWN', '06:00', '14:00', ['line_id' => $this->north->id]);

        $codes = fn ($shifts) => $shifts->pluck('code')->sort()->values()->all();
        // The line's own morning replaces its plant's, which replaced the global one.
        $this->assertSame(['N-PM', 'OWN'], $codes(Shift::effectiveOn($this->north->id)));
        $this->assertSame(['G'], $codes(Shift::effectiveOn($this->south->id)));

        // OEE plans the morning once, not twice (480 min, not 960 + the afternoon).
        $oee = app(\App\Services\Production\OeeCalculationService::class);
        $planned = (new \ReflectionMethod($oee, 'getPlannedMinutes'))->invoke($oee, $this->north, Carbon::parse('2026-11-25'), null);
        $this->assertSame(960, $planned, 'own 06–14 plus the plant\'s 14–22');
    }

    public function test_capacity_counts_overlapping_shifts_of_a_line_once(): void
    {
        $this->northShiftsOnNorthLine();
        $this->shift('N-AM', '06:00', '14:00');
        $this->shift('OWN', '06:00', '14:00', ['line_id' => $this->north->id]);

        $capacity = app(\App\Services\Schedule\CapacityService::class);
        $index = (new \ReflectionMethod($capacity, 'buildShiftIndex'))->invoke($capacity, Shift::where('is_active', true)->get());
        $minutes = new \ReflectionMethod($capacity, 'shiftMinutesForLine');

        $this->assertSame(480, $minutes->invoke($capacity, $index, $this->north->id, 3));
        $this->assertSame(0, $minutes->invoke($capacity, $index, $this->south->id, 3));
    }

    public function test_a_module_may_hand_back_a_collection_of_lines(): void
    {
        app(FilterRegistry::class)->addFilter('shifts.coverage', fn (array $coverage, array $ctx) => $ctx['shift']->code === 'GRP'
            ? ['key' => 'group:x', 'line_ids' => collect([$this->north->id])]
            : ($ctx['shift']->code === 'BAD' ? ['key' => 'group:y', 'line_ids' => 'nonsense'] : $coverage));

        $group = $this->shift('GRP', '06:00', '14:00');
        $bad = $this->shift('BAD', '14:00', '22:00');

        $this->assertSame([$this->north->id], $group->lineIds());
        $this->assertNull($bad->lineIds(), 'an unusable answer keeps the shift\'s own coverage');
        $this->travelTo(Carbon::parse('2026-11-25 09:00'));
        $this->assertSame('GRP', Shift::current($this->north->id)?->code);
        $this->assertNull(Shift::current($this->south->id));
    }

    public function test_a_shift_widened_by_a_module_ranks_by_its_coverage(): void
    {
        app(FilterRegistry::class)->addFilter('shifts.coverage', fn (array $coverage, array $ctx) => $ctx['shift']->code === 'WIDE'
            ? ['key' => 'group:both', 'line_ids' => [$this->north->id, $this->south->id]]
            : $coverage);

        $wide = $this->shift('WIDE', '06:00', '14:00', ['line_id' => $this->north->id]);
        $own = $this->shift('OWN', '06:00', '14:00', ['line_id' => $this->south->id]);

        $this->assertSame(1, $wide->specificity());
        $this->assertSame(2, $own->specificity());
        $this->travelTo(Carbon::parse('2026-11-25 09:00'));
        $this->assertSame('OWN', Shift::current($this->south->id)?->code);
    }

    public function test_a_new_shift_with_custom_fields_is_one_write(): void
    {
        CustomFieldDefinition::create(['entity_type' => 'shift', 'key' => 'f_crew', 'label' => 'Crew', 'type' => 'text', 'required' => false, 'position' => 0, 'config' => []]);
        $heard = [];
        $seen = null;
        Event::listen(ResourceChanged::class, function (ResourceChanged $e) use (&$heard) {
            if ($e->model instanceof Shift) {
                $heard[] = $e->action;
            }
        });
        app(HookRegistry::class)->listen('persist.admin.shifts', function (array $ctx) use (&$seen) {
            $seen = $ctx['shift']->custom_fields;
        });

        $this->actingAs($this->admin())->post('/admin/shifts', ['code' => 'AM', 'name' => 'Morning', 'start_time' => '06:00', 'end_time' => '14:00', 'custom_fields' => ['f_crew' => 'Blue']])
            ->assertSessionHasNoErrors();

        $this->assertSame(['created'], $heard);
        $this->assertSame(['f_crew' => 'Blue'], $seen, 'the persist hook sees the custom fields');
        $this->assertSame('Blue', Shift::where('code', 'AM')->firstOrFail()->custom_fields['f_crew']);
    }

    public function test_a_refused_new_shift_leaves_no_uploaded_file_behind(): void
    {
        Storage::fake();
        CustomFieldDefinition::create(['entity_type' => 'shift', 'key' => 'f_file', 'label' => 'Rota', 'type' => 'file', 'required' => false, 'position' => 0, 'config' => []]);
        $this->shift('DAY', '06:00', '14:00');

        $this->actingAs($this->admin())->post('/admin/shifts', ['code' => 'CLASH', 'name' => 'Clash', 'start_time' => '10:00', 'end_time' => '18:00',
            'custom_field_files' => ['f_file' => UploadedFile::fake()->create('rota.pdf', 20, 'application/pdf')]])->assertSessionHas('error');

        $this->assertDatabaseMissing('shifts', ['code' => 'CLASH']);
        $this->assertSame([], Storage::allFiles());
    }

    public function test_the_overlap_message_speaks_of_the_same_lines(): void
    {
        $this->shift('DAY', '06:00', '14:00');

        $this->actingAs($this->admin())->post('/admin/shifts', ['code' => 'X', 'name' => 'X', 'start_time' => '10:00', 'end_time' => '18:00'])
            ->assertSessionHas('error', 'This shift overlaps another shift on the same lines. Adjust the times and try again.');
    }

    public function test_the_api_refuses_overlapping_shifts_like_the_admin_form(): void
    {
        $this->shift('DAY', '06:00', '14:00');
        $api = $this->actingAs($this->admin(), 'sanctum');

        $api->postJson('/api/v1/shifts', ['name' => 'Clash', 'start_time' => '10:00', 'end_time' => '18:00'])
            ->assertStatus(422)->assertJsonValidationErrors('start_time');
        $this->assertDatabaseMissing('shifts', ['name' => 'Clash']);

        $late = $api->postJson('/api/v1/shifts', ['name' => 'Late', 'start_time' => '14:00', 'end_time' => '22:00'])->assertCreated()->json('data.id');
        $api->patchJson("/api/v1/shifts/{$late}", ['start_time' => '12:00'])->assertStatus(422);
        $this->assertSame('14:00', substr((string) Shift::find($late)->start_time, 0, 5));
        $api->patchJson("/api/v1/shifts/{$late}", ['name' => 'Evening'])->assertOk()->assertJsonPath('data.name', 'Evening');
    }

    public function test_the_api_hands_module_fields_to_the_module_and_checks_its_coverage(): void
    {
        // The module moves a shift to the north group when asked to over the API.
        app(FilterRegistry::class)->addFilter('validation.admin.shifts', fn (array $rules) => $rules + ['module_example_group' => ['nullable', 'in:north']]);
        app(HookRegistry::class)->listen('persist.admin.shifts', function (array $ctx) {
            if (($ctx['input']['module_example_group'] ?? null) === 'north') {
                $ctx['shift']->forceFill(['code' => 'N-'.$ctx['shift']->id])->save();
            }
        });
        $this->northShiftsOnNorthLine();
        $this->shift('G', '06:00', '14:00');
        $api = $this->actingAs($this->admin(), 'sanctum');

        // Same hours as the global shift, but the north group's: no clash.
        $id = $api->postJson('/api/v1/shifts', ['name' => 'North AM', 'start_time' => '06:00', 'end_time' => '14:00', 'module_example_group' => 'north'])
            ->assertCreated()->json('data.id');
        $this->assertSame([$this->north->id], Shift::find($id)->lineIds());

        $api->postJson('/api/v1/shifts', ['name' => 'X', 'start_time' => '06:00', 'end_time' => '14:00', 'module_example_group' => 'south'])
            ->assertStatus(422)->assertJsonValidationErrors('module_example_group');
    }

    public function test_only_an_admin_may_write_shifts_over_the_api(): void
    {
        Role::findOrCreate('Operator');
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $shift = $this->shift('DAY', '06:00', '14:00');

        // Refused before validation: even an invalid body is a 403.
        $this->actingAs($operator, 'sanctum')->postJson('/api/v1/shifts', ['name' => ''])->assertForbidden();
        $this->actingAs($operator, 'sanctum')->patchJson("/api/v1/shifts/{$shift->id}", ['name' => 'X'])->assertForbidden();
        $this->assertSame('DAY', $shift->fresh()->name);
    }

    /** @return list<string> */
    private function codesOn(Line $line, ?int $isoDow = null): array
    {
        return Shift::effectiveOn($line->id, isoDow: $isoDow)->pluck('code')->sort()->values()->all();
    }

    public function test_a_shift_of_no_length_replaces_nothing(): void
    {
        $this->shift('G', '06:00', '14:00');
        $this->shift('ZERO', '10:00', '10:00', ['line_id' => $this->north->id]);

        $this->assertContains('G', $this->codesOn($this->north, 1));
        $capacity = app(\App\Services\Schedule\CapacityService::class);
        $index = (new \ReflectionMethod($capacity, 'buildShiftIndex'))->invoke($capacity, Shift::where('is_active', true)->get());
        $this->assertSame(480, (new \ReflectionMethod($capacity, 'shiftMinutesForLine'))->invoke($capacity, $index, $this->north->id, 1));
    }

    public function test_only_a_shift_that_stands_replaces_a_broader_one(): void
    {
        $this->northShiftsOnNorthLine();
        $this->shift('G', '06:00', '14:00');
        $this->shift('N-MID', '12:00', '20:00');
        $this->shift('OWN', '18:00', '22:00', ['line_id' => $this->north->id]);

        // OWN replaces N-MID, which therefore no longer replaces G.
        $this->assertSame(['G', 'OWN'], $this->codesOn($this->north, 1));
        $this->assertSame(['G', 'OWN'], $this->codesOn($this->north));
    }

    public function test_a_night_shift_is_compared_with_the_next_morning_not_the_same_one(): void
    {
        $this->shift('NIGHT', '22:00', '06:00');
        $this->shift('OWN', '02:00', '04:00', ['line_id' => $this->north->id, 'days_of_week' => [2]]);

        // Tuesday 02-04 falls in Monday's night, not in Tuesday's.
        $this->assertSame([], $this->codesOn($this->north, 1));
        $this->assertSame(['NIGHT', 'OWN'], $this->codesOn($this->north, 2));

        // Across the end of the week: Monday 02-04 falls in Sunday's night.
        Shift::where('code', 'OWN')->first()->update(['days_of_week' => [1]]);
        $this->assertSame([], $this->codesOn($this->north, 7));
        $this->assertSame(['NIGHT', 'OWN'], $this->codesOn($this->north, 1));

        // The scheduler never gets the same hour twice.
        $from = \App\Services\Schedule\Finite\ResourceCalendar::toMinutes(Carbon::parse('2026-11-22 00:00'));
        $runs = \App\Services\Schedule\Finite\ShiftOccurrences::occurrences(Shift::active()->get(), $this->north->id, $from, $from + 8 * 1440);
        foreach (array_slice($runs, 1) as $i => $run) {
            $this->assertGreaterThanOrEqual($runs[$i]['end'], $run['start']);
        }
    }

    public function test_a_shift_replaced_on_one_day_still_counts_on_the_others(): void
    {
        $this->northShiftsOnNorthLine();
        $this->shift('N-AM', '06:00', '14:00');
        $this->shift('OWN', '06:00', '14:00', ['line_id' => $this->north->id, 'days_of_week' => [1]]);

        $this->assertSame(['OWN'], $this->codesOn($this->north, 1));
        $this->assertSame(['N-AM'], $this->codesOn($this->north, 2));
        $this->assertSame(['N-AM', 'OWN'], $this->codesOn($this->north), 'the station offers both');

        $oee = app(\App\Services\Production\OeeCalculationService::class);
        $codes = fn (string $date) => collect($oee->calculateAll(Carbon::parse($date)))
            ->where('line_id', $this->north->id)->map(fn ($r) => $r->shift?->code)->values()->all();
        $this->assertSame(['OWN'], $codes('2026-11-23')); // Monday
        $this->assertSame(['N-AM'], $codes('2026-11-24')); // Tuesday
    }

    public function test_oee_keeps_a_record_for_a_day_off_so_overtime_counts(): void
    {
        $this->shift('WEEKDAYS', '06:00', '14:00', ['line_id' => $this->north->id, 'days_of_week' => [1, 2, 3, 4, 5]]);

        $records = collect(app(\App\Services\Production\OeeCalculationService::class)->calculateAll(Carbon::parse('2026-11-22'))) // Sunday
            ->where('line_id', $this->north->id)->values();

        $this->assertCount(1, $records);
        $this->assertSame('WEEKDAYS', $records[0]->shift?->code);
    }

    public function test_recalculating_oee_drops_the_records_of_replaced_shifts_only(): void
    {
        $this->northShiftsOnNorthLine();
        $group = $this->shift('N-AM', '06:00', '14:00');
        $retired = $this->shift('OLD', '14:00', '22:00', ['line_id' => $this->north->id, 'is_active' => false]);
        $record = fn (Shift $shift, string $date) => \App\Models\OeeRecord::create([
            'line_id' => $this->north->id, 'shift_id' => $shift->id, 'record_date' => $date,
            'planned_minutes' => 480, 'operating_minutes' => 480, 'downtime_minutes' => 0,
            'total_produced' => 10, 'good_produced' => 10, 'scrap_qty' => 0,
        ]);
        $stale = $record($group, '2026-11-25');
        $history = $record($retired, '2026-11-25');
        $otherDay = $record($group, '2026-11-24');
        $own = $this->shift('OWN', '06:00', '14:00', ['line_id' => $this->north->id]);

        app(\App\Services\Production\OeeCalculationService::class)->calculateAll(Carbon::parse('2026-11-25'));

        $this->assertModelMissing($stale);
        $this->assertModelExists($history);
        $this->assertModelExists($otherDay);
        $this->assertDatabaseHas('oee_records', ['line_id' => $this->north->id, 'shift_id' => $own->id]);
    }

    public function test_an_overlapping_shift_can_be_switched_off_but_not_back_on(): void
    {
        $admin = $this->admin();
        $this->shift('A', '06:00', '14:00');
        $b = $this->shift('B', '10:00', '18:00'); // overlaps A, e.g. from before the check existed

        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/shifts/{$b->id}", ['is_active' => false])->assertOk();
        $this->assertFalse($b->fresh()->is_active);
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/shifts/{$b->id}", ['is_active' => true])->assertStatus(422);
        $this->assertFalse($b->fresh()->is_active);

        $b->update(['is_active' => true]);
        $this->actingAs($admin, 'web')->put("/admin/shifts/{$b->id}", ['code' => 'B', 'name' => 'B', 'start_time' => '10:00', 'end_time' => '18:00', 'is_active' => false])
            ->assertSessionMissing('error');
        $this->assertFalse($b->fresh()->is_active);
    }

    public function test_clearing_the_sort_order_over_the_api_keeps_the_stored_one(): void
    {
        $shift = $this->shift('A', '06:00', '14:00', ['sort_order' => 7]);

        $this->actingAs($this->admin(), 'sanctum')->patchJson("/api/v1/shifts/{$shift->id}", ['sort_order' => null])->assertOk();

        $this->assertSame(7, $shift->fresh()->sort_order);
    }

    public function test_a_failed_upload_deletes_the_new_files_and_keeps_the_old_ones(): void
    {
        Storage::fake();
        foreach (['f_doc' => 'file', 'f_photo' => 'image'] as $key => $type) {
            CustomFieldDefinition::create(['entity_type' => 'shift', 'key' => $key, 'label' => $key, 'type' => $type, 'required' => false, 'position' => $type === 'file' ? 0 : 1, 'config' => []]);
        }
        $dir = 'custom-field-files';
        $existing = [];
        foreach (['f_doc' => 'old.pdf', 'f_photo' => 'old.png'] as $key => $name) {
            Storage::put("{$dir}/{$name}", 'old');
            $existing[$key] = ['path' => "{$dir}/{$name}", 'name' => $name];
        }
        $request = \Illuminate\Http\Request::create('/', 'POST', files: ['custom_field_files' => [
            'f_doc' => UploadedFile::fake()->create('new.pdf', 5, 'application/pdf'),
            'f_photo' => UploadedFile::fake()->createWithContent('broken.png', 'not an image'),
        ]]);

        try {
            app(\App\Services\CustomFieldService::class)->fromRequest($request, 'shift', $existing);
            $this->fail('The broken image should be refused.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('custom_field_files.f_photo', $e->errors());
        }

        $this->assertEqualsCanonicalizing(["{$dir}/old.pdf", "{$dir}/old.png"], Storage::allFiles());
    }

    private function admin(): User
    {
        Role::findOrCreate('Admin');
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        return $admin;
    }
}
