<?php

namespace Tests\Feature\Schedule;

use App\Models\Line;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A line's `max_parallel_orders`: how many work orders it can run at the same
 * time before the planner calls an overlap a conflict (HTTP 409). The default
 * of 1 keeps the old rule — any overlap on the line is a conflict.
 */
class LineParallelCapacityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Admin', 'web');
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
    }

    private function at(string $time): Carbon
    {
        return now()->addWeek()->startOfWeek()->setTimeFromTimeString($time);
    }

    private function order(Line $line, ?string $from = null, ?string $to = null, array $attrs = []): WorkOrder
    {
        return WorkOrder::factory()->create(array_merge([
            'line_id' => $line->id,
            'status' => WorkOrder::STATUS_PENDING,
            'planned_qty' => 10,
            'planned_start_at' => $from ? $this->at($from) : null,
            'planned_end_at' => $to ? $this->at($to) : null,
        ], $attrs));
    }

    private function place(WorkOrder $order, Line $line, string $from, string $to)
    {
        return $this->actingAs($this->admin)->putJson("/admin/schedule/{$order->id}", [
            'line_id' => $line->id,
            'planned_start_at' => $this->at($from)->toDateTimeString(),
            'planned_end_at' => $this->at($to)->toDateTimeString(),
        ]);
    }

    // ── conflict rule ────────────────────────────────────────────────────────

    public function test_new_lines_run_one_order_at_a_time(): void
    {
        $line = Line::factory()->create(['is_active' => true]);
        $this->assertSame(1, $line->fresh()->max_parallel_orders);

        $this->order($line, '08:00', '10:00');

        $this->place($this->order($line), $line, '09:00', '11:00')
            ->assertStatus(409)
            ->assertJson(['conflict' => true, 'message' => __('This time slot overlaps another work order on the same line.')]);
    }

    public function test_a_line_with_room_accepts_an_overlapping_order(): void
    {
        $line = Line::factory()->create(['is_active' => true, 'max_parallel_orders' => 2]);
        $this->order($line, '08:00', '10:00');
        $candidate = $this->order($line);

        $this->place($candidate, $line, '09:00', '11:00')->assertOk()->assertJson(['success' => true]);

        $this->assertSame($this->at('09:00')->toDateTimeString(), $candidate->fresh()->planned_start_at->toDateTimeString());
    }

    public function test_one_order_past_the_limit_is_a_conflict(): void
    {
        $line = Line::factory()->create(['is_active' => true, 'max_parallel_orders' => 2]);
        $this->order($line, '08:00', '12:00');
        $this->order($line, '09:00', '11:00');
        $candidate = $this->order($line);

        $this->place($candidate, $line, '10:00', '13:00')
            ->assertStatus(409)
            ->assertJson([
                'conflict' => true,
                'message' => __('This time slot would put more than :count work orders on this line at the same time.', ['count' => 2]),
            ]);

        $this->assertNull($candidate->fresh()->planned_start_at);
    }

    public function test_orders_that_never_run_together_do_not_add_up(): void
    {
        // 08–10 and 10–12 touch but never overlap, so 09–11 meets one at a time.
        $line = Line::factory()->create(['is_active' => true, 'max_parallel_orders' => 2]);
        $this->order($line, '08:00', '10:00');
        $this->order($line, '10:00', '12:00');

        $this->place($this->order($line), $line, '09:00', '11:00')->assertOk();
    }

    public function test_finished_and_cancelled_orders_take_no_room(): void
    {
        $line = Line::factory()->create(['is_active' => true, 'max_parallel_orders' => 2]);
        $this->order($line, '08:00', '12:00');
        $this->order($line, '08:00', '12:00', ['status' => WorkOrder::STATUS_CANCELLED]);
        $this->order($line, '08:00', '12:00', ['status' => WorkOrder::STATUS_DONE]);

        $this->place($this->order($line), $line, '09:00', '11:00')->assertOk();
    }

    public function test_other_lines_do_not_count(): void
    {
        $line = Line::factory()->create(['is_active' => true, 'max_parallel_orders' => 2]);
        $other = Line::factory()->create(['is_active' => true]);
        $this->order($line, '08:00', '12:00');
        $this->order($other, '08:00', '12:00');
        $this->order($other, '08:00', '12:00');

        $this->place($this->order($line), $line, '09:00', '11:00')->assertOk();
    }

    public function test_resize_honours_the_limit(): void
    {
        $line = Line::factory()->create(['is_active' => true, 'max_parallel_orders' => 2]);
        $this->order($line, '08:00', '12:00');
        $candidate = $this->order($line, '12:00', '13:00');

        $this->actingAs($this->admin)->putJson("/admin/schedule/{$candidate->id}/resize", [
            'planned_start_at' => $this->at('10:00')->toDateTimeString(),
            'planned_end_at' => $this->at('13:00')->toDateTimeString(),
        ])->assertOk();

        $this->order($line, '09:00', '11:00');
        $this->actingAs($this->admin)->putJson("/admin/schedule/{$candidate->id}/resize", [
            'planned_start_at' => $this->at('09:30')->toDateTimeString(),
            'planned_end_at' => $this->at('13:00')->toDateTimeString(),
        ])->assertStatus(409)->assertJson(['conflict' => true]);

        $this->assertSame($this->at('10:00')->toDateTimeString(), $candidate->fresh()->planned_start_at->toDateTimeString());
    }

    public function test_force_still_overrides_the_limit(): void
    {
        $line = Line::factory()->create(['is_active' => true, 'max_parallel_orders' => 2]);
        $this->order($line, '08:00', '12:00');
        $this->order($line, '08:00', '12:00');

        $this->actingAs($this->admin)->putJson("/admin/schedule/{$this->order($line)->id}", [
            'line_id' => $line->id,
            'planned_start_at' => $this->at('09:00')->toDateTimeString(),
            'planned_end_at' => $this->at('11:00')->toDateTimeString(),
            'force_conflict' => true,
        ])->assertOk();
    }

    public function test_board_lines_carry_the_limit(): void
    {
        $line = Line::factory()->create(['is_active' => true, 'max_parallel_orders' => 4]);

        $board = app(\App\Services\Schedule\SchedulePlannerService::class)->board(['view_mode' => 'daily']);

        $row = collect($board['lines'])->firstWhere('id', $line->id);
        $this->assertSame(4, $row['max_parallel_orders']);
    }

    // ── line form ────────────────────────────────────────────────────────────

    public function test_admin_sets_the_limit_on_a_line(): void
    {
        $line = Line::factory()->create();

        $this->actingAs($this->admin)
            ->put("/admin/lines/{$line->id}", ['code' => $line->code, 'name' => $line->name, 'is_active' => true, 'max_parallel_orders' => 4])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(4, $line->fresh()->max_parallel_orders);
    }

    public function test_admin_creates_a_line_with_a_limit(): void
    {
        $this->actingAs($this->admin)
            ->post('/admin/lines', ['code' => 'PAR-1', 'name' => 'Parallel', 'is_active' => true, 'max_parallel_orders' => 3])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(3, Line::where('code', 'PAR-1')->value('max_parallel_orders'));
    }

    public function test_a_cleared_limit_means_one_order_at_a_time(): void
    {
        $line = Line::factory()->create(['max_parallel_orders' => 5]);

        $this->actingAs($this->admin)
            ->put("/admin/lines/{$line->id}", ['code' => $line->code, 'name' => $line->name, 'is_active' => true, 'max_parallel_orders' => ''])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $line->fresh()->max_parallel_orders);
    }

    public function test_a_limit_outside_the_range_is_rejected(): void
    {
        $line = Line::factory()->create(['max_parallel_orders' => 2]);

        foreach ([0, -1, 101, 1.5, 'abc'] as $bad) {
            $this->actingAs($this->admin)
                ->put("/admin/lines/{$line->id}", ['code' => $line->code, 'name' => $line->name, 'max_parallel_orders' => $bad])
                ->assertSessionHasErrors('max_parallel_orders');
        }

        $this->assertSame(2, $line->fresh()->max_parallel_orders);
    }

    public function test_edit_page_carries_the_limit_and_the_station_count(): void
    {
        $line = Line::factory()->create(['max_parallel_orders' => 3, 'planning_efficiency_pct' => 85]);
        Workstation::factory()->count(2)->create(['line_id' => $line->id]);

        $this->actingAs($this->admin)->get("/admin/lines/{$line->id}/edit")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('admin/lines/Edit')
                ->where('line.max_parallel_orders', 3)
                ->where('line.planning_efficiency_pct', 85)
                ->where('line.workstations_count', 2));
    }

    public function test_operator_cannot_change_the_limit(): void
    {
        Role::findOrCreate('Operator', 'web');
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $line = Line::factory()->create();

        $this->actingAs($operator)
            ->put("/admin/lines/{$line->id}", ['code' => $line->code, 'name' => $line->name, 'max_parallel_orders' => 9])
            ->assertForbidden();

        $this->assertSame(1, $line->fresh()->max_parallel_orders);
    }

    public function test_guest_is_sent_to_login(): void
    {
        $line = Line::factory()->create();

        $this->put("/admin/lines/{$line->id}", ['code' => $line->code, 'name' => $line->name, 'max_parallel_orders' => 9])
            ->assertRedirect('/login');

        $this->assertSame(1, $line->fresh()->max_parallel_orders);
    }

    // ── API ──────────────────────────────────────────────────────────────────

    public function test_api_sets_and_validates_the_limit(): void
    {
        $line = Line::factory()->create();
        $token = $this->admin->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/v1/lines/{$line->id}", ['max_parallel_orders' => 6])
            ->assertOk();
        $this->assertSame(6, $line->fresh()->max_parallel_orders);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/v1/lines/{$line->id}", ['max_parallel_orders' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('max_parallel_orders');
        $this->assertSame(6, $line->fresh()->max_parallel_orders);
    }

    public function test_api_clearing_the_limit_means_one_order_at_a_time(): void
    {
        $line = Line::factory()->create(['max_parallel_orders' => 5]);
        $token = $this->admin->createToken('test')->plainTextToken;

        foreach ([null, ''] as $blank) {
            Line::whereKey($line->id)->update(['max_parallel_orders' => 5]);
            $this->withHeader('Authorization', "Bearer {$token}")
                ->patchJson("/api/v1/lines/{$line->id}", ['max_parallel_orders' => $blank])
                ->assertOk();
            $this->assertSame(1, $line->fresh()->max_parallel_orders);
        }

        // Leaving the field out of the request keeps the line's limit.
        Line::whereKey($line->id)->update(['max_parallel_orders' => 5]);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/v1/lines/{$line->id}", ['name' => 'Renamed'])
            ->assertOk();
        $this->assertSame(5, $line->fresh()->max_parallel_orders);
    }

    public function test_the_first_order_on_an_empty_line_never_conflicts(): void
    {
        // The target line is locked even when nothing else runs on it.
        $line = Line::factory()->create(['is_active' => true]);

        $this->place($this->order($line), $line, '09:00', '11:00')->assertOk();
    }
}
