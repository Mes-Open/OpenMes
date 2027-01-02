<?php

namespace Tests\Feature\Api\V1;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Line;
use App\Models\MaterialLot;
use App\Models\ScrapReason;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Writes on serial units and lot consumption stay on the lines the caller may
 * see, over the API as on the SN label station.
 */
class UnitAndLotLineScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $operatorA;

    private WorkOrder $orderA;

    private WorkOrder $orderB;

    private BatchStep $stepA;

    private BatchStep $stepB;

    private ScrapReason $reason;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $lineA = Line::factory()->create();
        $lineB = Line::factory()->create();
        $this->operatorA = $this->user('Operator', [$lineA->id]);

        [$this->orderA, $this->stepA] = $this->orderOn($lineA);
        [$this->orderB, $this->stepB] = $this->orderOn($lineB);
        $this->reason = ScrapReason::factory()->create(['is_active' => true]);
    }

    private function user(?string $role, array $lineIds = []): User
    {
        $user = User::factory()->create();
        if ($role) {
            $user->assignRole($role);
        }
        $user->lines()->sync($lineIds);

        return $user;
    }

    /** @return array{0: WorkOrder, 1: BatchStep} */
    private function orderOn(Line $line): array
    {
        $order = WorkOrder::factory()->create(['line_id' => $line->id]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);

        return [$order, BatchStep::factory()->create(['batch_id' => $batch->id])];
    }

    private function unitOf(WorkOrder $order): SerialUnit
    {
        static $n = 0;

        return SerialUnit::create(['serial_no' => 'SN-SCOPE-'.(++$n), 'work_order_id' => $order->id]);
    }

    private function lot(): MaterialLot
    {
        return MaterialLot::factory()->create(['quantity_received' => 100, 'quantity_available' => 100]);
    }

    public function test_an_operator_cannot_act_on_a_unit_of_another_line(): void
    {
        $unit = $this->unitOf($this->orderB);
        $api = $this->actingAs($this->operatorA, 'sanctum');

        $api->postJson("/api/v1/serial-units/{$unit->id}/block", ['scrap_reason_id' => $this->reason->id, 'note' => 'x'])
            ->assertForbidden()->assertJsonPath('message', fn ($m) => str_contains($m, $this->orderB->order_no));
        $api->postJson("/api/v1/serial-units/{$unit->id}/steps", ['result' => 'pass'])->assertForbidden();
        $api->postJson("/api/v1/serial-units/{$unit->id}/components", ['identifier' => 'PART-1'])->assertForbidden();
        $api->postJson('/api/v1/serial-units', ['serial_no' => 'SN-FOREIGN', 'work_order_id' => $this->orderB->id])->assertForbidden();

        $this->assertSame(SerialUnit::STATUS_IN_PRODUCTION, $unit->fresh()->status);
        $this->assertSame(0, $unit->history()->count());
        $this->assertSame(0, $unit->components()->count());
        $this->assertDatabaseMissing('serial_units', ['serial_no' => 'SN-FOREIGN']);
    }

    public function test_an_operator_cannot_point_their_own_unit_at_another_lines_step(): void
    {
        $unit = $this->unitOf($this->orderA);
        $api = $this->actingAs($this->operatorA, 'sanctum');

        $api->postJson("/api/v1/serial-units/{$unit->id}/steps", ['result' => 'pass', 'batch_step_id' => $this->stepB->id])->assertForbidden();
        $api->postJson("/api/v1/serial-units/{$unit->id}/components", ['identifier' => 'PART-2', 'batch_step_id' => $this->stepB->id])->assertForbidden();
    }

    public function test_an_operator_still_works_on_their_own_line(): void
    {
        $api = $this->actingAs($this->operatorA, 'sanctum');

        $unit = $this->unitOf($this->orderA);
        $api->postJson("/api/v1/serial-units/{$unit->id}/steps", ['result' => 'pass', 'batch_step_id' => $this->stepA->id])->assertCreated();
        $api->postJson("/api/v1/serial-units/{$unit->id}/components", ['identifier' => 'PART-3'])->assertCreated();
        $api->postJson("/api/v1/serial-units/{$unit->id}/block", ['scrap_reason_id' => $this->reason->id])->assertOk();
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $unit->fresh()->status);
        $api->postJson('/api/v1/serial-units', ['serial_no' => 'SN-OWN', 'work_order_id' => $this->orderA->id])->assertCreated();

        $lot = $this->lot();
        $api->postJson("/api/v1/material-lots/{$lot->id}/consume", ['batch_step_id' => $this->stepA->id, 'quantity' => 4])->assertCreated();
        $this->assertEquals(96, (float) $lot->fresh()->quantity_available);
    }

    public function test_an_operator_cannot_book_material_onto_another_lines_step(): void
    {
        $lot = $this->lot();

        $this->actingAs($this->operatorA, 'sanctum')
            ->postJson("/api/v1/material-lots/{$lot->id}/consume", ['batch_step_id' => $this->stepB->id, 'quantity' => 7])
            ->assertForbidden();

        $this->assertEquals(100, (float) $lot->fresh()->quantity_available);
        $this->assertDatabaseMissing('batch_step_lot_consumption', ['material_lot_id' => $lot->id]);
    }

    public function test_supervisors_and_admins_act_on_any_line(): void
    {
        foreach (['Supervisor', 'Admin'] as $role) {
            $api = $this->actingAs($this->user($role), 'sanctum');
            $unit = $this->unitOf($this->orderB);

            $api->postJson("/api/v1/serial-units/{$unit->id}/block", ['scrap_reason_id' => $this->reason->id])->assertOk();
            $api->postJson("/api/v1/serial-units/{$unit->id}/unblock", ['note' => 'Checked, fine'])->assertOk();

            $lot = $this->lot();
            $api->postJson("/api/v1/material-lots/{$lot->id}/consume", ['batch_step_id' => $this->stepB->id, 'quantity' => 1])->assertCreated();
        }
    }

    public function test_an_account_without_a_role_writes_nothing(): void
    {
        $nobody = $this->user(null);
        $api = $this->actingAs($nobody, 'sanctum');
        $loose = SerialUnit::create(['serial_no' => 'SN-LOOSE']);
        $lot = $this->lot();

        $api->postJson("/api/v1/serial-units/{$loose->id}/block", ['scrap_reason_id' => $this->reason->id])->assertForbidden();
        $api->postJson("/api/v1/serial-units/{$loose->id}/steps", ['result' => 'pass'])->assertForbidden();
        $api->postJson("/api/v1/serial-units/{$loose->id}/components", ['identifier' => 'PART-4'])->assertForbidden();
        $api->postJson('/api/v1/serial-units', ['serial_no' => 'SN-NOBODY'])->assertForbidden();
        $api->postJson("/api/v1/material-lots/{$lot->id}/consume", ['batch_step_id' => $this->stepA->id, 'quantity' => 1])->assertForbidden();

        $this->assertEquals(100, (float) $lot->fresh()->quantity_available);
    }

    public function test_guests_are_refused_and_bad_input_is_a_validation_error(): void
    {
        $lot = $this->lot();
        $unit = $this->unitOf($this->orderA);

        $this->postJson("/api/v1/serial-units/{$unit->id}/block", ['scrap_reason_id' => $this->reason->id])->assertUnauthorized();
        $this->postJson("/api/v1/material-lots/{$lot->id}/consume", ['batch_step_id' => $this->stepA->id, 'quantity' => 1])->assertUnauthorized();

        $api = $this->actingAs($this->operatorA, 'sanctum');
        $api->postJson("/api/v1/material-lots/{$lot->id}/consume", ['batch_step_id' => 999999, 'quantity' => 1])
            ->assertStatus(422)->assertJsonValidationErrors('batch_step_id');
        $api->postJson("/api/v1/material-lots/{$lot->id}/consume", ['batch_step_id' => $this->stepA->id, 'quantity' => 0])
            ->assertStatus(422)->assertJsonValidationErrors('quantity');
    }
}
