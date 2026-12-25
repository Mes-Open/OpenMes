<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\IssueType;
use App\Models\ProcessConfirmation;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\WorkOrder\WorkOrderService;
use App\Support\ProductionRules;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * DELETE /api/v1/batches/{batch} follows the same rules as the operator
 * screen's Delete button (#478): only when the plant allows it, only a batch
 * nobody has worked on, and the batch stays listed as deleted.
 */
class BatchDeleteApiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = $this->userWithRole('Admin');
        $this->allowDeleting(true);
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function allowDeleting(bool $on): void
    {
        DB::table('system_settings')->updateOrInsert(
            ['key' => ProductionRules::BATCH_DELETION_ENABLED],
            ['value' => json_encode($on)],
        );
    }

    private function batch(?string $lot = null): Batch
    {
        $order = WorkOrder::factory()->create([
            'planned_qty' => 10,
            'process_snapshot' => ['steps' => [
                ['step_number' => 1, 'name' => 'Mix'],
                ['step_number' => 2, 'name' => 'Pack'],
            ]],
        ]);

        return app(WorkOrderService::class)->createBatch($order, 10, null, $lot);
    }

    private function deleteAs(User $user, Batch $batch): TestResponse
    {
        Sanctum::actingAs($user);

        return $this->deleteJson("/api/v1/batches/{$batch->id}");
    }

    private function assertNotDeleted(Batch $batch, string $message = ''): void
    {
        $fresh = Batch::withTrashed()->findOrFail($batch->id);
        $this->assertNull($fresh->removed_at, $message);
        $this->assertNull($fresh->deleted_at, $message);
        $this->assertSame($batch->lot_number, $fresh->lot_number, $message);
    }

    public function test_an_untouched_batch_is_marked_deleted_and_stays_listed(): void
    {
        $batch = $this->batch('LOT-API-1');

        $this->deleteAs($this->admin, $batch)
            ->assertOk()
            ->assertJsonPath('message', 'Batch deleted');

        $batch = Batch::withTrashed()->findOrFail($batch->id);
        $this->assertNull($batch->deleted_at, 'not hidden: the batch stays in every list');
        $this->assertSame(Batch::STATUS_CANCELLED, $batch->status);
        $this->assertNotNull($batch->removed_at);
        $this->assertSame($this->admin->id, $batch->removed_by_id);
        $this->assertNull($batch->lot_number, 'the LOT is free again');

        $this->getJson("/api/v1/work-orders/{$batch->work_order_id}/batches")
            ->assertOk()
            ->assertJsonPath('data.0.id', $batch->id)
            ->assertJsonPath('data.0.status', Batch::STATUS_CANCELLED);
    }

    public function test_deleting_is_refused_while_the_setting_is_off(): void
    {
        $this->allowDeleting(false);
        $batch = $this->batch();

        $this->deleteAs($this->admin, $batch)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Deleting batches is turned off in Settings → System → Production.');

        $this->assertNotDeleted($batch);
        $this->assertSame(Batch::STATUS_PENDING, $batch->fresh()->status);
    }

    public function test_a_batch_without_steps_is_deleted(): void
    {
        $batch = Batch::factory()->create(['status' => Batch::STATUS_PENDING, 'produced_qty' => 0]);

        $this->deleteAs($this->admin, $batch)->assertOk();

        $this->assertNotNull($batch->fresh()->removed_at);
    }

    public function test_deleting_twice_says_the_batch_is_already_gone(): void
    {
        $batch = $this->batch();
        $this->deleteAs($this->admin, $batch)->assertOk();

        $this->deleteAs($this->admin, $batch)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Batch #1 is already cancelled or deleted.');
    }

    public function test_nothing_is_recorded_on_a_deleted_batch(): void
    {
        $batch = $this->batch();
        $step = $batch->steps()->where('step_number', 1)->firstOrFail();
        $type = IssueType::factory()->create(['is_blocking' => true]);
        $this->deleteAs($this->admin, $batch)->assertOk();
        $refusal = 'Batch #1 has been deleted; nothing can be recorded on it.';

        foreach (self::records() as $path => $payload) {
            $this->postJson("/api/v1/batches/{$batch->id}/{$path}", $payload)
                ->assertUnprocessable()
                ->assertJsonPath('message', $refusal);
        }
        $this->postJson("/api/v1/batch-steps/{$step->id}/problem", ['issue_type_id' => $type->id, 'title' => 'Jam'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.issue.0', $refusal);
        // The general issue endpoint can name the step too.
        $this->postJson('/api/v1/issues', [
            'work_order_id' => $batch->work_order_id, 'batch_step_id' => $step->id, 'issue_type_id' => $type->id, 'title' => 'Jam',
        ])->assertUnprocessable()->assertJsonPath('message', $refusal);
        $step->update(['requires_confirmation' => true]);
        $this->postJson("/api/v1/batch-steps/{$step->id}/confirm-instructions")
            ->assertUnprocessable()
            ->assertJsonPath('errors.step.0', $refusal);
        Storage::fake();
        $this->postJson("/api/v1/batch-steps/{$step->id}/documents", [
            'name' => 'SOP', 'file' => UploadedFile::fake()->create('sop.pdf', 10, 'application/pdf'),
        ])->assertUnprocessable()->assertJsonPath('message', $refusal);

        $this->assertNull($step->fresh()->confirmed_at);
        $this->assertDatabaseCount('batch_step_documents', 0);
        $this->assertSame([], Storage::allFiles());
        $this->assertDatabaseCount('process_confirmations', 0);
        $this->assertDatabaseCount('quality_checks', 0);
        $this->assertDatabaseCount('packaging_checklists', 0);
        $this->assertDatabaseCount('issues', 0);
        $this->assertNotSame(WorkOrder::STATUS_BLOCKED, $batch->workOrder->fresh()->status);
    }

    public function test_a_batch_that_was_only_cancelled_still_takes_records(): void
    {
        // Cancelled after work was done: what it made can still be checked.
        $batch = $this->batch();
        $batch->update(['status' => Batch::STATUS_CANCELLED, 'produced_qty' => 3]);
        Sanctum::actingAs($this->admin);

        foreach (self::records() as $path => $payload) {
            $this->postJson("/api/v1/batches/{$batch->id}/{$path}", $payload)->assertCreated();
        }

        $step = $batch->steps()->where('step_number', 1)->firstOrFail();
        $step->update(['requires_confirmation' => true]);
        $this->postJson("/api/v1/batch-steps/{$step->id}/confirm-instructions")->assertOk();
        $this->postJson("/api/v1/batch-steps/{$step->id}/documents", ['name' => 'SOP'])->assertCreated();
        $this->postJson('/api/v1/issues', [
            'work_order_id' => $batch->work_order_id,
            'batch_step_id' => $step->id,
            'issue_type_id' => IssueType::factory()->create()->id,
            'title' => 'Scratched',
        ])->assertCreated();
    }

    /** @return array<string, array<string, mixed>> path under the batch => a valid body */
    private static function records(): array
    {
        return [
            'confirmations' => ['confirmation_type' => 'parameters'],
            'quality-checks' => ['samples' => [
                ['sample_number' => 1, 'parameter_name' => 'Look', 'parameter_type' => 'pass_fail', 'is_passed' => true],
            ]],
            'packaging-checklist' => [
                'udi_readable' => true, 'packaging_condition' => true, 'labels_readable' => true, 'label_matches_product' => true,
            ],
        ];
    }

    public function test_a_batch_that_was_worked_on_is_not_deleted(): void
    {
        $started = $this->batch();
        $started->steps()->where('step_number', 1)
            ->update(['status' => BatchStep::STATUS_IN_PROGRESS, 'started_at' => now()]);

        $produced = $this->batch();
        $produced->update(['produced_qty' => 3]);

        $recorded = $this->batch('LOT-API-2');
        ProcessConfirmation::create([
            'batch_id' => $recorded->id,
            'confirmed_by' => $this->admin->id,
            'confirmed_at' => now(),
            'confirmation_type' => ProcessConfirmation::TYPE_DRYING,
            'value' => '30',
        ]);

        foreach (['started' => $started, 'produced' => $produced, 'recorded' => $recorded] as $case => $batch) {
            $this->deleteAs($this->admin, $batch)
                ->assertUnprocessable()
                ->assertJsonPath('message', 'Batch #1 has already been worked on, so it cannot be deleted.');
            $this->assertNotDeleted($batch, $case);
        }
    }

    public function test_a_batch_of_a_held_or_closed_order_is_not_deleted(): void
    {
        foreach ([WorkOrder::STATUS_PAUSED, WorkOrder::STATUS_CHANGE_HOLD, WorkOrder::STATUS_DONE] as $status) {
            $batch = $this->batch();
            $batch->workOrder->update(['status' => $status]);

            $message = $this->deleteAs($this->admin, $batch)->assertUnprocessable()->json('message');
            $this->assertStringContainsString('its batches cannot be deleted', $message);
            $this->assertNotDeleted($batch, "deleted on a {$status} order");
        }
    }

    public function test_guests_and_users_without_the_permission_are_refused(): void
    {
        $batch = $this->batch();

        $this->deleteJson("/api/v1/batches/{$batch->id}")->assertUnauthorized();
        $this->deleteAs($this->userWithRole('Operator'), $batch)->assertForbidden();

        $this->assertNotDeleted($batch);
    }
}
