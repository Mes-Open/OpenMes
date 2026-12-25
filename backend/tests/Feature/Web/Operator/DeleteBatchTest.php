<?php

namespace Tests\Feature\Web\Operator;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Line;
use App\Models\User;
use App\Models\ProcessConfirmation;
use App\Models\WorkOrder;
use App\Models\WorkOrderChangeRequest;
use App\Services\Traceability\TraceabilityService;
use App\Services\WorkOrder\WorkOrderService;
use App\Support\ProductionRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A batch created by mistake can be deleted while nobody has worked on it
 * (#478), when Settings → System → Production allows it (off by default).
 * It is not hidden: it is cancelled and marked as deleted, so the order and
 * traceability keep showing it. Once work has begun it can only be cancelled.
 */
class DeleteBatchTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private Line $line;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('Operator', 'web');
        Role::findOrCreate('Supervisor', 'web');
        Role::findOrCreate('Admin', 'web');
        $this->operator = User::factory()->create();
        $this->operator->assignRole('Operator');
        $this->line = Line::factory()->create();
        $this->allowDeleting(true);
    }

    private function allowDeleting(bool $on): void
    {
        DB::table('system_settings')->updateOrInsert(
            ['key' => ProductionRules::BATCH_DELETION_ENABLED],
            ['value' => json_encode($on)],
        );
    }

    private function actingAsOperator(?Line $line = null): static
    {
        return $this->actingAs($this->operator)->withSession(['selected_line_id' => ($line ?? $this->line)->id]);
    }

    private function batch(?string $lot = null): Batch
    {
        $order = WorkOrder::factory()->create([
            'line_id' => $this->line->id,
            'planned_qty' => 10,
            'process_snapshot' => ['steps' => [
                ['step_number' => 1, 'name' => 'Mix'],
                ['step_number' => 2, 'name' => 'Pack'],
            ]],
        ]);

        return app(WorkOrderService::class)->createBatch($order, 10, null, $lot);
    }

    private function deleteBatch(Batch $batch): \Illuminate\Testing\TestResponse
    {
        return $this->actingAsOperator()->delete(route('operator.batch.destroy', $batch));
    }

    public function test_an_untouched_batch_is_marked_deleted_and_stays_visible(): void
    {
        $batch = $this->batch();

        $this->actingAsOperator()->delete(route('operator.batch.destroy', $batch))
            ->assertRedirect(route('operator.work-order.detail', $batch->work_order_id))
            ->assertSessionHas('success');

        $batch->refresh();
        $this->assertNull($batch->deleted_at, 'not hidden: the batch stays in every list');
        $this->assertSame(Batch::STATUS_CANCELLED, $batch->status);
        $this->assertNotNull($batch->removed_at);
        $this->assertSame($this->operator->id, $batch->removed_by_id);
        $this->assertSame(2, $batch->steps()->count());
    }

    public function test_deleting_is_off_by_default(): void
    {
        DB::table('system_settings')->where('key', ProductionRules::BATCH_DELETION_ENABLED)->delete();
        $batch = $this->batch();

        $this->assertFalse(ProductionRules::batchDeletionEnabled());
        $this->actingAsOperator()->delete(route('operator.batch.destroy', $batch))->assertSessionHas('error');

        $this->assertNull($batch->fresh()->removed_at);
        $this->assertSame(Batch::STATUS_PENDING, $batch->fresh()->status);
    }

    public function test_the_order_screen_shows_the_deleted_batch_and_the_switch(): void
    {
        $batch = $this->batch();
        $this->actingAsOperator()->delete(route('operator.batch.destroy', $batch));

        $this->actingAsOperator()->get(route('operator.work-order.detail', $batch->work_order_id))
            ->assertInertia(fn ($page) => $page
                ->where('batchDeletionEnabled', true)
                ->where('workOrder.batches.0.batch_number', 1)
                ->where('workOrder.batches.0.status', Batch::STATUS_CANCELLED)
                ->where('workOrder.batches.0.removed_by.id', $this->operator->id)
                ->has('workOrder.batches.0.removed_at'));
    }

    public function test_the_admin_and_supervisor_order_pages_show_the_batch_as_deleted(): void
    {
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $batch = $this->batch();
        $this->actingAsOperator()->delete(route('operator.batch.destroy', $batch));

        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');

        foreach ([[$admin, "/admin/work-orders/{$batch->work_order_id}"], [$supervisor, "/supervisor/work-orders/{$batch->work_order_id}"]] as [$user, $url]) {
            $this->actingAs($user)->get($url)
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->where('workOrder.batches.0.status', Batch::STATUS_CANCELLED)
                    ->whereNot('workOrder.batches.0.removed_at', null)
                    ->where('workOrder.batches.0.removed_by', $this->operator->name));
        }
    }

    public function test_traceability_shows_the_batch_as_deleted(): void
    {
        $batch = $this->batch();
        $this->actingAsOperator()->delete(route('operator.batch.destroy', $batch));

        $trace = app(TraceabilityService::class)->workOrderTrace($batch->workOrder);
        $row = collect($trace['work_orders'][0]['batches'] ?? [])->firstWhere('batch_number', 1);

        $this->assertNotNull($row, 'the deleted batch is still listed');
        $this->assertTrue($row['removed']);
        $this->assertNotNull($row['removed_at']);
        $this->assertSame($this->operator->name, $row['removed_by']);
    }

    public function test_no_step_of_a_deleted_batch_can_be_started(): void
    {
        $batch = $this->batch();
        $this->actingAsOperator()->delete(route('operator.batch.destroy', $batch));
        $step = $batch->steps()->where('step_number', 1)->first();

        $this->expectException(\DomainException::class);
        app(\App\Services\WorkOrder\BatchService::class)->startStep($step, $this->operator);
    }

    public function test_no_step_of_a_deleted_batch_can_be_skipped(): void
    {
        $batch = $this->batch();
        $this->deleteBatch($batch);
        $step = $batch->steps()->where('step_number', 1)->first();
        $before = $step->status;

        try {
            app(\App\Services\WorkOrder\BatchService::class)->skipStep($step, $this->operator, 'test');
            $this->fail('a step of a deleted batch was skipped');
        } catch (\DomainException) {
        }

        $this->assertSame(Batch::STATUS_CANCELLED, $batch->fresh()->status);
        $this->assertSame($before, $step->fresh()->status);
    }

    public function test_a_batch_with_something_recorded_against_it_is_not_deleted(): void
    {
        $batch = $this->batch();
        ProcessConfirmation::create([
            'batch_id' => $batch->id,
            'confirmed_by' => $this->operator->id,
            'confirmed_at' => now(),
            'confirmation_type' => ProcessConfirmation::TYPE_DRYING,
            'value' => '30',
        ]);

        $this->deleteBatch($batch)->assertSessionHas('error');

        $this->assertNull($batch->fresh()->removed_at);
    }

    public function test_the_operator_screen_records_nothing_on_a_deleted_batch(): void
    {
        $batch = $this->batch();
        $this->deleteBatch($batch)->assertSessionHas('success');
        $refusal = 'Batch #1 has been deleted; nothing can be recorded on it.';

        foreach ([
            'operator.batch.confirm' => ['confirmation_type' => 'parameters'],
            'operator.batch.quality-check' => ['samples' => [
                ['sample_number' => 1, 'parameter_name' => 'Look', 'parameter_type' => 'pass_fail', 'is_passed' => true],
            ]],
            'operator.batch.packaging-checklist' => [
                'udi_readable' => true, 'packaging_condition' => true, 'labels_readable' => true, 'label_matches_product' => true,
            ],
        ] as $route => $payload) {
            $this->actingAsOperator()->post(route($route, $batch), $payload)->assertSessionHas('error', $refusal);
        }
        $step = $batch->steps()->where('step_number', 1)->firstOrFail();
        $step->update(['requires_confirmation' => true]);
        $this->actingAsOperator()->post(route('operator.batch-step.confirm-instructions', $step))->assertSessionHas('error', $refusal);

        $this->assertNull($step->fresh()->confirmed_at);
        $this->assertDatabaseCount('process_confirmations', 0);
        $this->assertDatabaseCount('quality_checks', 0);
        $this->assertDatabaseCount('packaging_checklists', 0);
    }

    public function test_deleting_frees_the_lot_for_the_batch_made_again(): void
    {
        $batch = $this->batch('LOT-RETRY-1');

        $this->deleteBatch($batch)->assertSessionHas('success');
        $this->assertNull($batch->fresh()->lot_number);

        $again = app(WorkOrderService::class)->createBatch($batch->workOrder, 10, null, 'LOT-RETRY-1');
        $this->assertSame('LOT-RETRY-1', $again->lot_number);
    }

    public function test_a_batch_of_a_held_or_closed_order_is_not_deleted(): void
    {
        foreach ([WorkOrder::STATUS_PAUSED, WorkOrder::STATUS_CHANGE_HOLD, WorkOrder::STATUS_DONE] as $status) {
            $batch = $this->batch();
            $batch->workOrder->update(['status' => $status]);

            $this->deleteBatch($batch)->assertSessionHas('error');
            $this->assertNull($batch->fresh()->removed_at, "deleted on a {$status} order");
        }
    }

    public function test_a_batch_a_change_request_takes_effect_from_is_not_deleted(): void
    {
        $batch = $this->batch();
        WorkOrderChangeRequest::factory()->create([
            'work_order_id' => $batch->work_order_id,
            'effective_from_batch_id' => $batch->id,
            'status' => \App\Enums\ChangeRequestStatus::Submitted->value,
        ]);

        $this->deleteBatch($batch)->assertSessionHas('error');

        $this->assertNull($batch->fresh()->removed_at);
    }

    public function test_the_execution_panel_falls_back_to_the_last_batch_still_in_play(): void
    {
        $first = $this->batch();
        $first->update(['status' => Batch::STATUS_DONE, 'produced_qty' => 10]);
        $second = app(WorkOrderService::class)->createBatch($first->workOrder, 5);
        $this->deleteBatch($second)->assertSessionHas('success');

        $this->actingAsOperator()->getJson(route('operator.work-order.panel', $first->work_order_id))
            ->assertOk()
            ->assertJsonPath('batch.batch_number', 1);
    }

    public function test_the_deleter_stays_named_after_their_account_is_deleted(): void
    {
        $batch = $this->batch();
        $this->deleteBatch($batch);
        $name = $this->operator->name;
        $this->operator->delete();

        $trace = app(TraceabilityService::class)->workOrderTrace($batch->workOrder->fresh());

        $this->assertSame($name, $trace['work_orders'][0]['batches'][0]['removed_by']);
    }

    public function test_the_migration_survives_a_lot_shared_with_a_batch_in_the_trash(): void
    {
        $live = $this->batch('LOT-SHARED');
        $trashed = $this->batch();
        $trashed->delete();
        \Illuminate\Support\Facades\DB::table('batches')->where('id', $trashed->id)->update(['lot_number' => 'LOT-SHARED']);

        $migration = require database_path('migrations/2026_12_10_120000_add_removed_at_to_batches.php');
        $migration->down();
        $migration->up();

        // The LOT index is partial again: a second live batch with that LOT is refused.
        $this->expectException(\Illuminate\Database\QueryException::class);
        \Illuminate\Support\Facades\DB::table('batches')->insert([
            'work_order_id' => $live->work_order_id, 'batch_number' => 99, 'target_qty' => 1, 'produced_qty' => 0,
            'status' => Batch::STATUS_PENDING, 'lot_number' => 'LOT-SHARED', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_next_batch_does_not_reuse_the_deleted_number(): void
    {
        $batch = $this->batch();
        $this->actingAsOperator()->delete(route('operator.batch.destroy', $batch));

        $next = app(WorkOrderService::class)->createBatch($batch->workOrder, 5);

        $this->assertSame(2, $next->batch_number);
    }

    public function test_a_batch_with_a_started_step_is_not_deleted(): void
    {
        $batch = $this->batch();
        $batch->steps()->where('step_number', 1)->update(['status' => BatchStep::STATUS_IN_PROGRESS, 'started_at' => now()]);

        $this->actingAsOperator()->delete(route('operator.batch.destroy', $batch))
            ->assertSessionHas('error');

        $this->assertNull($batch->fresh()->removed_at);
    }

    public function test_a_batch_that_has_produced_is_not_deleted(): void
    {
        $batch = $this->batch();
        $batch->update(['produced_qty' => 3]);

        $this->actingAsOperator()->delete(route('operator.batch.destroy', $batch))->assertSessionHas('error');

        $this->assertNull($batch->fresh()->removed_at);
    }

    public function test_a_cancelled_batch_is_not_deleted(): void
    {
        $batch = $this->batch();
        $batch->update(['status' => Batch::STATUS_CANCELLED]);

        $this->actingAsOperator()->delete(route('operator.batch.destroy', $batch))->assertSessionHas('error');

        $this->assertNull($batch->fresh()->removed_at);
    }

    public function test_an_operator_on_another_line_cannot_delete_it(): void
    {
        $batch = $this->batch();

        $this->actingAsOperator(Line::factory()->create())->delete(route('operator.batch.destroy', $batch))
            ->assertSessionHas('error');

        $this->assertNull($batch->fresh()->removed_at);
    }

    public function test_guests_and_users_without_a_production_role_are_refused(): void
    {
        $batch = $this->batch();

        $this->delete(route('operator.batch.destroy', $batch))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->delete(route('operator.batch.destroy', $batch))->assertForbidden();

        $this->assertNull($batch->fresh()->removed_at);
    }
}
