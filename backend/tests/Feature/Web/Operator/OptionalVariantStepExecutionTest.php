<?php

namespace Tests\Feature\Web\Operator;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\BatchStepTimeEntry;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\TemplateStep;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Production\StepTimeService;
use App\Services\WorkOrder\BatchService;
use App\Services\WorkOrder\WorkOrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class OptionalVariantStepExecutionTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        Role::create(['name' => 'Operator', 'guard_name' => 'web']);
        $this->operator = User::factory()->create();
        $this->operator->assignRole('Operator');
    }

    /** A batch whose steps are: 1 required, 2 optional, 3/4 variant group (4 default). */
    private function makeBatch(): Batch
    {
        $pt = ProductType::factory()->create();
        $template = ProcessTemplate::factory()->create(['product_type_id' => $pt->id, 'is_active' => true]);
        TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 1, 'name' => 'Cut']);
        TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 2, 'name' => 'Polish', 'is_optional' => true]);
        TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 3, 'name' => 'Matte', 'variant_group' => 'finish']);
        TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 4, 'name' => 'Gloss', 'variant_group' => 'finish', 'is_default_variant' => true]);

        $wo = WorkOrder::factory()->create(['process_snapshot' => $template->load('steps')->toSnapshot()]);

        return app(WorkOrderService::class)->createBatch($wo, 10);
    }

    private function step(Batch $batch, int $number): BatchStep
    {
        return $batch->steps()->where('step_number', $number)->first();
    }

    private function actingOperator(Batch $batch)
    {
        return $this->actingAs($this->operator)
            ->withSession(['selected_line_id' => $batch->workOrder->line_id]);
    }

    public function test_operator_can_skip_optional_step(): void
    {
        $batch = $this->makeBatch();
        $optional = $this->step($batch, 2);

        $this->actingOperator($batch)
            ->post("/operator/batch-step/{$optional->id}/skip", ['skip_reason' => 'Not needed for this order'])
            ->assertSessionHasNoErrors();

        $optional->refresh();
        $this->assertSame(BatchStep::STATUS_SKIPPED, $optional->status);
        $this->assertSame('Not needed for this order', $optional->skip_reason);
        $this->assertSame($this->operator->id, $optional->completed_by_id);
    }

    public function test_required_step_cannot_be_skipped(): void
    {
        $batch = $this->makeBatch();
        $required = $this->step($batch, 1);

        $this->actingOperator($batch)
            ->post("/operator/batch-step/{$required->id}/skip")
            ->assertSessionHas('error');

        // First step is READY ("ready to start") and skipping it failed, so it
        // is left untouched.
        $this->assertSame(BatchStep::STATUS_READY, $required->fresh()->status);
    }

    public function test_default_variant_is_active_and_sibling_skipped(): void
    {
        $batch = $this->makeBatch();

        $this->assertSame(BatchStep::STATUS_SKIPPED, $this->step($batch, 3)->status); // matte
        // Gloss (default variant) is the active one, but cut (1) and polish (2)
        // come first: its skipped sibling must not open it ahead of them.
        $this->assertSame(BatchStep::STATUS_PENDING, $this->step($batch, 4)->status);  // gloss (default)

        $svc = app(BatchService::class);
        $svc->startStep($this->step($batch, 1), $this->operator);
        $svc->completeStep($this->step($batch, 1)->fresh(), $this->operator);
        $this->assertSame(BatchStep::STATUS_PENDING, $this->step($batch, 4)->fresh()->status);

        $svc->skipStep($this->step($batch, 2), $this->operator);
        $this->assertSame(BatchStep::STATUS_READY, $this->step($batch, 4)->fresh()->status);
    }

    public function test_skipping_an_optional_step_ahead_does_not_open_the_steps_after_it(): void
    {
        $batch = $this->makeBatch();
        $polish = $this->step($batch, 2);

        // Polish is dropped before cut (1) has even started.
        $this->actingOperator($batch)
            ->post("/operator/batch-step/{$polish->id}/skip", ['skip_reason' => 'Not in this design'])
            ->assertSessionHas('success');
        $this->assertSame(BatchStep::STATUS_SKIPPED, $polish->fresh()->status);

        // Gloss still waits for cut: not READY, and starting it is refused, naming the step.
        $gloss = $this->step($batch, 4);
        $this->assertSame(BatchStep::STATUS_PENDING, $gloss->status);
        $this->actingOperator($batch)
            ->post("/operator/batch-step/{$gloss->id}/start")
            ->assertSessionHas('error', __('Complete step :step before starting this step.', ['step' => 1]));
        $this->assertSame(BatchStep::STATUS_PENDING, $gloss->fresh()->status);

        // Once cut is done, gloss opens.
        $svc = app(BatchService::class);
        $svc->startStep($this->step($batch, 1), $this->operator);
        $svc->completeStep($this->step($batch, 1)->fresh(), $this->operator);
        $this->assertSame(BatchStep::STATUS_READY, $gloss->fresh()->status);
    }

    public function test_operator_can_switch_variant(): void
    {
        $batch = $this->makeBatch();
        $matte = $this->step($batch, 3);

        $this->actingOperator($batch)
            ->post("/operator/batch-step/{$matte->id}/choose-variant")
            ->assertSessionHasNoErrors();

        $this->assertSame(BatchStep::STATUS_PENDING, $this->step($batch, 3)->fresh()->status);
        $this->assertSame(BatchStep::STATUS_SKIPPED, $this->step($batch, 4)->fresh()->status);
    }

    public function test_batch_is_not_complete_while_a_variant_group_is_fully_skipped(): void
    {
        $batch = $this->makeBatch();
        $svc = app(BatchService::class);

        // Do the required + optional, then skip the only active variant too.
        $svc->startStep($this->step($batch, 1), $this->operator);
        $svc->completeStep($this->step($batch, 1)->fresh(), $this->operator);
        $svc->skipStep($this->step($batch, 2), $this->operator);
        // A skip of the last variant is refused; a batch left like this earlier
        // (or by data edited elsewhere) must still not count as complete.
        $this->step($batch, 4)->update(['status' => BatchStep::STATUS_SKIPPED]);

        // Group "finish" now has zero executed steps → batch must NOT be complete.
        $this->assertFalse($batch->fresh()->allStepsComplete());

        // Choosing + completing one variant resolves the group.
        $svc->chooseVariant($this->step($batch, 3)->fresh(), $this->operator);
        $svc->startStep($this->step($batch, 3)->fresh(), $this->operator);
        $svc->completeStep($this->step($batch, 3)->fresh(), $this->operator);

        $this->assertTrue($batch->fresh()->allStepsComplete());
    }

    public function test_skipping_ahead_keeps_an_accepted_order_accepted(): void
    {
        $batch = $this->makeBatch();
        $batch->workOrder->update(['status' => WorkOrder::STATUS_ACCEPTED]);

        $this->actingOperator($batch)
            ->post("/operator/batch-step/{$this->step($batch, 2)->id}/skip")
            ->assertSessionHas('success');

        $this->assertSame(WorkOrder::STATUS_ACCEPTED, $batch->workOrder->fresh()->status);
    }

    public function test_the_last_variant_of_a_group_cannot_be_skipped(): void
    {
        $batch = $this->makeBatch();
        $gloss = $this->step($batch, 4); // the default; its sibling starts SKIPPED

        $this->assertFalse($gloss->canSkip());
        $this->actingOperator($batch)
            ->post("/operator/batch-step/{$gloss->id}/skip")
            ->assertSessionHas('error', __('One variant of this group has to be done, so the last one cannot be skipped.'));
        $this->assertNotSame(BatchStep::STATUS_SKIPPED, $gloss->fresh()->status);

        // With another variant open or done there is still one to do, or it is done.
        foreach ([BatchStep::STATUS_PENDING, BatchStep::STATUS_DONE] as $status) {
            $this->step($batch, 3)->update(['status' => $status]);
            $this->assertTrue($gloss->fresh()->canSkip());
        }
    }

    public function test_order_page_says_which_steps_can_be_skipped(): void
    {
        $this->withoutVite();
        $batch = $this->makeBatch();

        $this->actingOperator($batch)
            ->get("/operator/work-order/{$batch->work_order_id}")
            ->assertInertia(fn ($page) => $page
                ->where('workOrder.batches.0.steps.0.can_skip', false)
                ->where('workOrder.batches.0.steps.1.can_skip', true)
                ->where('workOrder.batches.0.steps.3.can_skip', false));
    }

    /** A whole-batch order of one required and one trailing optional step. */
    private function makeBatchEndingOptional(bool $firstOptional = false): Batch
    {
        $pt = ProductType::factory()->create();
        $template = ProcessTemplate::factory()->create(['product_type_id' => $pt->id, 'is_active' => true]);
        TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 1, 'name' => 'Cut', 'is_optional' => $firstOptional]);
        TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 2, 'name' => 'Polish', 'is_optional' => true]);
        $wo = WorkOrder::factory()->create(['planned_qty' => 10, 'process_snapshot' => $template->load('steps')->toSnapshot()]);

        return app(WorkOrderService::class)->createBatch($wo, 10);
    }

    public function test_skipping_the_last_open_step_books_the_batch_like_completing_it(): void
    {
        $batch = $this->makeBatchEndingOptional();
        $svc = app(BatchService::class);
        $svc->startStep($this->step($batch, 1), $this->operator);
        $svc->completeStep($this->step($batch, 1), $this->operator);

        $this->mock(\App\Services\Material\MaterialAllocationService::class, function ($mock) {
            $mock->shouldReceive('allocateForBatchEnd')->once();
            $mock->shouldReceive('consumeForBatch')->once();
        });
        $this->app->forgetInstance(BatchService::class);
        app(BatchService::class)->skipStep($this->step($batch, 2), $this->operator);

        $batch->refresh();
        $this->assertSame(Batch::STATUS_DONE, $batch->status);
        $this->assertEquals(10, $batch->produced_qty);
        $this->assertEquals(10, $batch->workOrder->fresh()->produced_qty);
    }

    public function test_a_batch_with_every_step_skipped_produces_nothing(): void
    {
        $batch = $this->makeBatchEndingOptional(firstOptional: true);
        $svc = app(BatchService::class);
        $svc->skipStep($this->step($batch, 1), $this->operator);
        $svc->skipStep($this->step($batch, 2), $this->operator);

        $this->assertSame(Batch::STATUS_DONE, $batch->fresh()->status);
        $this->assertEquals(0, $batch->fresh()->produced_qty);
        $this->assertEquals(0, $batch->workOrder->fresh()->produced_qty);
    }

    public function test_skipping_a_started_step_stops_its_running_time(): void
    {
        $batch = $this->makeBatch();
        $optional = $this->step($batch, 2);
        $optional->update(['status' => BatchStep::STATUS_IN_PROGRESS, 'started_at' => now()]);
        $entry = app(StepTimeService::class)->startLabor($optional->fresh(), $this->operator);
        $this->travel(5)->minutes();

        app(BatchService::class)->skipStep($optional, $this->operator);

        $this->assertNotNull($entry->fresh()->ended_at);
        $this->assertTrue($entry->fresh()->ended_at->equalTo($optional->fresh()->completed_at));
    }

    public function test_choosing_a_variant_stops_the_time_of_a_started_alternative(): void
    {
        $batch = $this->makeBatch();
        $gloss = $this->step($batch, 4);
        $gloss->update(['status' => BatchStep::STATUS_IN_PROGRESS, 'started_at' => now()]);
        app(StepTimeService::class)->startLabor($gloss->fresh(), $this->operator);

        app(BatchService::class)->chooseVariant($this->step($batch, 3), $this->operator);

        $this->assertSame(0, BatchStepTimeEntry::open()->count());
    }
}
