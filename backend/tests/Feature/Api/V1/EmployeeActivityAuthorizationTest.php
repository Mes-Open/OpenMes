<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\EmployeeActivity;
use App\Models\EmployeeActivityCustomType;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Employee time records feed payroll and the production cost report. Admins
 * and supervisors manage them; an operator only reads the records of the
 * worker linked to their own account; the activity-type catalogue is Admin
 * configuration.
 */
class EmployeeActivityAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private Worker $ownWorker;

    private Worker $otherWorker;

    private EmployeeActivity $othersRecord;

    private EmployeeActivity $ownRecord;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->ownWorker = Worker::factory()->create(['is_active' => true]);
        $this->otherWorker = Worker::factory()->create(['is_active' => true]);

        $this->othersRecord = EmployeeActivity::factory()->create([
            'worker_id' => $this->otherWorker->id,
            'starts_at' => '2026-12-01 08:00:00',
            'ends_at' => '2026-12-01 17:00:00',
        ]);
        $this->ownRecord = EmployeeActivity::factory()->create([
            'worker_id' => $this->ownWorker->id,
            'starts_at' => '2026-12-01 08:00:00',
            'ends_at' => '2026-12-01 16:00:00',
        ]);
    }

    private function userWithRole(string $role, ?Worker $worker = null): User
    {
        $user = User::factory()->create(['worker_id' => $worker?->id]);
        $user->assignRole($role);

        return $user;
    }

    private function validPayload(): array
    {
        return [
            'worker_id' => $this->otherWorker->id,
            'type' => 'work',
            'starts_at' => '2026-12-02 08:00:00',
            'ends_at' => '2026-12-02 12:00:00',
        ];
    }

    // ── Guests ───────────────────────────────────────────────────────────

    public function test_guests_are_rejected_everywhere(): void
    {
        $id = $this->othersRecord->id;

        $this->getJson('/api/v1/employee-activities')->assertUnauthorized();
        $this->getJson("/api/v1/employee-activities/{$id}")->assertUnauthorized();
        $this->getJson('/api/v1/employee-activities/team-day')->assertUnauthorized();
        $this->postJson('/api/v1/employee-activities', $this->validPayload())->assertUnauthorized();
        $this->patchJson("/api/v1/employee-activities/{$id}", ['notes' => 'x'])->assertUnauthorized();
        $this->deleteJson("/api/v1/employee-activities/{$id}")->assertUnauthorized();
        $this->postJson('/api/v1/employee-activity-custom-types', ['code' => 'x', 'label' => 'X'])->assertUnauthorized();
    }

    // ── Operators: the reported bypass ───────────────────────────────────

    public function test_an_operator_cannot_change_another_workers_record(): void
    {
        $operator = $this->userWithRole('Operator');

        $this->actingAs($operator, 'sanctum')
            ->patchJson("/api/v1/employee-activities/{$this->othersRecord->id}", [
                'ends_at' => '2026-12-01 23:00:00',
                'notes' => 'adjusted by op1',
            ])
            ->assertForbidden();

        $this->othersRecord->refresh();
        $this->assertSame('2026-12-01 17:00:00', $this->othersRecord->ends_at->format('Y-m-d H:i:s'));
        $this->assertNull($this->othersRecord->notes);
    }

    public function test_an_operator_cannot_reassign_create_or_delete_records(): void
    {
        $operator = $this->userWithRole('Operator', $this->ownWorker);

        $this->actingAs($operator, 'sanctum')
            ->patchJson("/api/v1/employee-activities/{$this->ownRecord->id}", ['worker_id' => $this->otherWorker->id])
            ->assertForbidden();
        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/employee-activities', $this->validPayload())
            ->assertForbidden();
        $this->actingAs($operator, 'sanctum')
            ->deleteJson("/api/v1/employee-activities/{$this->othersRecord->id}")
            ->assertForbidden();

        $this->assertNotSoftDeleted($this->othersRecord);
        $this->assertSame($this->ownWorker->id, $this->ownRecord->fresh()->worker_id);
        $this->assertSame(2, EmployeeActivity::count());
    }

    public function test_an_operator_cannot_change_the_activity_type_catalogue(): void
    {
        $operator = $this->userWithRole('Operator');
        $type = EmployeeActivityCustomType::create(['code' => 'audit', 'label' => 'Audit']);

        $this->actingAs($operator, 'sanctum')
            ->postJson('/api/v1/employee-activity-custom-types', ['code' => 'x', 'label' => 'X'])
            ->assertForbidden();
        $this->actingAs($operator, 'sanctum')
            ->patchJson("/api/v1/employee-activity-custom-types/{$type->id}", ['label' => 'Changed'])
            ->assertForbidden();
        $this->actingAs($operator, 'sanctum')
            ->deleteJson("/api/v1/employee-activity-custom-types/{$type->id}")
            ->assertForbidden();

        $this->assertSame('Audit', $type->fresh()->label);
    }

    public function test_an_operator_reads_only_their_own_workers_records(): void
    {
        $operator = $this->userWithRole('Operator', $this->ownWorker);

        $this->actingAs($operator, 'sanctum')
            ->getJson('/api/v1/employee-activities')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->ownRecord->id);

        // A worker_id filter cannot widen the view.
        $this->actingAs($operator, 'sanctum')
            ->getJson("/api/v1/employee-activities?worker_id={$this->otherWorker->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($operator, 'sanctum')
            ->getJson("/api/v1/employee-activities/{$this->ownRecord->id}")
            ->assertOk();
        $this->actingAs($operator, 'sanctum')
            ->getJson("/api/v1/employee-activities/{$this->othersRecord->id}")
            ->assertForbidden();
    }

    public function test_an_operator_without_a_linked_worker_sees_no_records(): void
    {
        $operator = $this->userWithRole('Operator');

        $this->actingAs($operator, 'sanctum')
            ->getJson('/api/v1/employee-activities')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($operator, 'sanctum')
            ->getJson('/api/v1/employee-activities/team-day?date=2026-12-01')
            ->assertOk()
            ->assertJsonCount(0, 'data.rows');
    }

    public function test_the_team_day_shows_an_operator_only_their_own_row(): void
    {
        $operator = $this->userWithRole('Operator', $this->ownWorker);

        $this->actingAs($operator, 'sanctum')
            ->getJson('/api/v1/employee-activities/team-day?date=2026-12-01')
            ->assertOk()
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.worker.id', $this->ownWorker->id);
    }

    // ── Managers ─────────────────────────────────────────────────────────

    public function test_a_supervisor_manages_every_workers_records(): void
    {
        $supervisor = $this->userWithRole('Supervisor');

        $this->actingAs($supervisor, 'sanctum')
            ->getJson('/api/v1/employee-activities')
            ->assertOk()
            ->assertJsonCount(2, 'data');
        $this->actingAs($supervisor, 'sanctum')
            ->getJson('/api/v1/employee-activities/team-day?date=2026-12-01')
            ->assertOk()
            ->assertJsonCount(2, 'data.rows');

        $created = $this->actingAs($supervisor, 'sanctum')
            ->postJson('/api/v1/employee-activities', $this->validPayload())
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($supervisor, 'sanctum')
            ->patchJson("/api/v1/employee-activities/{$this->othersRecord->id}", ['ends_at' => '2026-12-01 18:00:00'])
            ->assertOk()
            ->assertJsonPath('data.duration_min', 600);

        $this->actingAs($supervisor, 'sanctum')
            ->deleteJson("/api/v1/employee-activities/{$created}")
            ->assertOk();
        $this->assertSoftDeleted('employee_activities', ['id' => $created]);
    }

    public function test_a_change_to_a_record_is_audited_with_who_made_it(): void
    {
        $supervisor = $this->userWithRole('Supervisor');

        $this->actingAs($supervisor, 'sanctum')
            ->patchJson("/api/v1/employee-activities/{$this->othersRecord->id}", ['ends_at' => '2026-12-01 18:00:00'])
            ->assertOk();

        $log = AuditLog::where('entity_type', EmployeeActivity::class)
            ->where('entity_id', $this->othersRecord->id)
            ->where('action', 'updated')
            ->latest('id')
            ->first();

        $this->assertNotNull($log);
        $this->assertSame($supervisor->id, $log->user_id);
        $this->assertArrayHasKey('ends_at', $log->after_state);
    }

    public function test_only_an_admin_changes_the_activity_type_catalogue(): void
    {
        $supervisor = $this->userWithRole('Supervisor');
        $admin = $this->userWithRole('Admin');

        $this->actingAs($supervisor, 'sanctum')
            ->postJson('/api/v1/employee-activity-custom-types', ['code' => 'audit', 'label' => 'Audit'])
            ->assertForbidden();

        $id = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/employee-activity-custom-types', ['code' => 'audit', 'label' => 'Audit'])
            ->assertCreated()
            ->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/employee-activity-custom-types/{$id}", ['label' => 'Internal audit'])
            ->assertOk()
            ->assertJsonPath('data.label', 'Internal audit');
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/employee-activity-custom-types/{$id}")
            ->assertOk();
    }

    // ── Validation ───────────────────────────────────────────────────────

    public function test_a_record_needs_its_fields_and_an_end_after_its_start(): void
    {
        $supervisor = $this->userWithRole('Supervisor');

        $this->actingAs($supervisor, 'sanctum')
            ->postJson('/api/v1/employee-activities', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['worker_id', 'type', 'starts_at', 'ends_at']);

        $this->actingAs($supervisor, 'sanctum')
            ->postJson('/api/v1/employee-activities', ['ends_at' => '2026-12-02 07:00:00'] + $this->validPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ends_at']);

        // A PATCH of one side is checked against the stored other side.
        $this->actingAs($supervisor, 'sanctum')
            ->patchJson("/api/v1/employee-activities/{$this->othersRecord->id}", ['ends_at' => '2026-12-01 07:00:00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ends_at']);
    }

    public function test_a_record_cannot_point_at_another_tenants_worker(): void
    {
        $tenantA = Tenant::create(['name' => 'Tenant A']);
        $tenantB = Tenant::create(['name' => 'Tenant B']);
        $supervisor = User::factory()->create(['tenant_id' => $tenantA->id]);
        $supervisor->assignRole('Supervisor');
        $foreign = Worker::factory()->create(['tenant_id' => $tenantB->id]);

        $this->actingAs($supervisor, 'sanctum')
            ->postJson('/api/v1/employee-activities', ['worker_id' => $foreign->id] + $this->validPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['worker_id']);
    }

    public function test_a_custom_type_code_is_unique_within_the_tenant(): void
    {
        $admin = $this->userWithRole('Admin');
        EmployeeActivityCustomType::create(['code' => 'audit', 'label' => 'Audit']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/employee-activity-custom-types', ['code' => 'audit', 'label' => 'Again'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);
    }
}
