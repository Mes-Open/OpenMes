<?php

namespace Tests\Feature\Web\Operator;

use App\Models\Batch;
use App\Models\Line;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\Shift;
use App\Models\TemplateStep;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\WorkOrder\BatchService;
use App\Services\WorkOrder\WorkOrderService;
use App\Support\ProductionFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Whole-batch flow: once a batch of a routed order is being worked step by
 * step, the station must not take a quantity straight onto the order. "Add
 * quantity" there closed the order as done while its batches were still in
 * the middle of the routing, and the receipt it posted carried no lots.
 */
class WholeBatchStationEntryTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private Line $line;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('Operator', 'web');
        $this->operator = User::factory()->create();
        $this->operator->assignRole('Operator');
        $this->line = Line::factory()->create();
        ProductionFlow::set(ProductionFlow::WHOLE_BATCH);
    }

    /** A routed order of 3 with one batch through two steps. */
    private function makeBatch(): Batch
    {
        $pt = ProductType::factory()->create();
        $template = ProcessTemplate::factory()->create(['product_type_id' => $pt->id, 'is_active' => true]);
        foreach ([1 => 'Wind', 2 => 'Test'] as $n => $name) {
            TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => $n, 'name' => $name]);
        }
        $wo = WorkOrder::factory()->create([
            'line_id' => $this->line->id,
            'planned_qty' => 3,
            'produced_qty' => 0,
            'status' => WorkOrder::STATUS_ACCEPTED,
            'process_snapshot' => $template->load('steps')->toSnapshot(),
        ]);

        return app(WorkOrderService::class)->createBatch($wo, 3);
    }

    private function startFirstStep(Batch $batch): void
    {
        app(BatchService::class)->startStep($batch->steps()->where('step_number', 1)->first(), $this->operator);
    }

    private function asOperator(): static
    {
        return $this->actingAs($this->operator)->withSession(['selected_line_id' => $this->line->id]);
    }

    public function test_add_quantity_is_refused_once_a_step_has_started(): void
    {
        $batch = $this->makeBatch();
        $this->startFirstStep($batch);
        $order = $batch->workOrder->fresh();
        $statusBefore = $order->status;

        $this->asOperator()->post("/operator/workstation/{$order->id}/complete", ['produced_qty' => 3])
            ->assertSessionHasErrors(['produced_qty' => 'Record production on the work order steps.'])
            ->assertSessionHas('error', 'Record production on the work order steps.');

        $order->refresh();
        $this->assertEquals(0, (float) $order->produced_qty);
        $this->assertSame($statusBefore, $order->status);
        $this->assertNull($order->completed_at);
    }

    public function test_shift_entry_is_refused_once_a_step_has_started(): void
    {
        $batch = $this->makeBatch();
        $this->startFirstStep($batch);
        $shift = Shift::create(['line_id' => $this->line->id, 'name' => 'Day', 'code' => 'D', 'start_time' => '00:00', 'end_time' => '23:59', 'is_active' => true]);

        $this->asOperator()->post("/operator/workstation/{$batch->work_order_id}/shift-entry", ['shift_id' => $shift->id, 'quantity' => 3])
            ->assertSessionHasErrors('quantity')
            ->assertSessionHas('error', 'Record production on the work order steps.');

        $this->assertEquals(0, (float) $batch->workOrder->fresh()->produced_qty);
        $this->assertDatabaseMissing('work_order_shift_entries', ['work_order_id' => $batch->work_order_id]);
    }

    public function test_routed_order_nobody_has_started_stays_countable_by_quantity(): void
    {
        $batch = $this->makeBatch();

        $this->asOperator()->post("/operator/workstation/{$batch->work_order_id}/complete", ['produced_qty' => 2])
            ->assertSessionHasNoErrors();

        $this->assertEquals(2, (float) $batch->workOrder->fresh()->produced_qty);
    }

    public function test_a_cancelled_batch_does_not_lock_the_order(): void
    {
        $batch = $this->makeBatch();
        $this->startFirstStep($batch);
        $batch->update(['status' => Batch::STATUS_CANCELLED]);

        $this->assertFalse($batch->workOrder->fresh()->recordsOutputOnSteps());
    }

    public function test_station_marks_which_orders_record_output_on_steps(): void
    {
        $started = $this->makeBatch();
        $this->startFirstStep($started);
        $untouched = $this->makeBatch();

        $this->asOperator()->get('/operator/workstation')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($started, $untouched) {
                $orders = collect($page->toArray()['props']['workOrders'])->keyBy('id');
                $this->assertTrue($orders[$started->work_order_id]['output_on_steps']);
                $this->assertFalse($orders[$untouched->work_order_id]['output_on_steps']);
                $this->assertFalse($orders[$started->work_order_id]['uses_step_ledger'], 'Whole-batch flow has no step ledger');
            });
    }

    public function test_transfer_flow_still_locks_a_routed_order_before_any_step(): void
    {
        ProductionFlow::set(ProductionFlow::TRANSFER);
        $batch = $this->makeBatch();

        $this->assertTrue($batch->workOrder->fresh()->recordsOutputOnSteps());
    }

    public function test_done_board_status_cannot_close_the_order_once_a_step_has_started(): void
    {
        \Illuminate\Support\Facades\DB::table('system_settings')->updateOrInsert(['key' => 'workflow_mode'], ['value' => json_encode('board_status')]);
        $done = \App\Models\LineStatus::create(['name' => 'Done', 'color' => '#22c55e', 'sort_order' => 9, 'line_id' => $this->line->id, 'is_done_status' => true]);
        $batch = $this->makeBatch();
        $this->startFirstStep($batch);

        $this->asOperator()->post("/operator/work-order/{$batch->work_order_id}/line-status", ['line_status_id' => $done->id, 'produced_qty' => 3])
            ->assertSessionHas('error', 'Record production on the work order steps.');

        $order = $batch->workOrder->fresh();
        $this->assertNotSame(WorkOrder::STATUS_DONE, $order->status);
        $this->assertEquals(0, (float) $order->produced_qty);
    }

    public function test_queue_marks_which_orders_record_output_on_steps(): void
    {
        $started = $this->makeBatch();
        $this->startFirstStep($started);
        $untouched = $this->makeBatch();

        $this->asOperator()->get('/operator/queue')
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($started, $untouched) {
                $orders = collect($page->toArray()['props']['activeWorkOrders'])->keyBy('id');
                $this->assertTrue($orders[$started->work_order_id]['output_on_steps']);
                $this->assertFalse($orders[$untouched->work_order_id]['output_on_steps']);
            });
    }

    public function test_an_earlier_shift_entry_cannot_be_corrected_once_a_step_has_started(): void
    {
        \Illuminate\Support\Facades\DB::table('system_settings')->updateOrInsert(['key' => 'production_qty_edit_policy'], ['value' => json_encode('full')]);
        $batch = $this->makeBatch();
        $shift = Shift::create(['line_id' => $this->line->id, 'name' => 'Day', 'code' => 'D', 'start_time' => '00:00', 'end_time' => '23:59', 'is_active' => true]);
        $this->asOperator()->post("/operator/workstation/{$batch->work_order_id}/shift-entry", ['shift_id' => $shift->id, 'quantity' => 1])
            ->assertSessionHasNoErrors();
        $entry = \App\Models\WorkOrderShiftEntry::where('work_order_id', $batch->work_order_id)->firstOrFail();
        $this->startFirstStep($batch);

        $this->asOperator()->put("/operator/shift-entry/{$entry->id}/correct", ['quantity' => 3])->assertForbidden();

        $this->assertEquals(1, (float) $entry->fresh()->quantity);
        $this->assertEquals(1, (float) $batch->workOrder->fresh()->produced_qty);
    }

    public function test_user_without_an_operator_role_is_forbidden(): void
    {
        $batch = $this->makeBatch();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->withSession(['selected_line_id' => $this->line->id])
            ->post("/operator/workstation/{$batch->work_order_id}/complete", ['produced_qty' => 1])
            ->assertForbidden();
        $this->assertEquals(0, (float) $batch->workOrder->fresh()->produced_qty);
    }

    public function test_guest_is_sent_to_login(): void
    {
        $batch = $this->makeBatch();

        $this->post("/operator/workstation/{$batch->work_order_id}/complete", ['produced_qty' => 1])
            ->assertRedirect('/login');
        $this->assertEquals(0, (float) $batch->workOrder->fresh()->produced_qty);
    }
}
