<?php

namespace Tests\Feature\Web\Operator;

use App\Models\AllocationLotPick;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialType;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\WorkOrder\WorkOrderService;
use App\Support\RecipeVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * A plant can keep its recipe from a role (#344): without `recipe.view` the
 * quantities and proportions of materials never leave the server, while the
 * order still says which material, at which step, from which lot — and a lot
 * chosen without a quantity is filled by the server.
 */
class RecipeVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private Material $material;

    private WorkOrder $workOrder;

    private Batch $batch;

    private BatchStep $step;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Operator', 'web');
        Permission::findOrCreate(RecipeVisibility::PERMISSION, 'web');
        $this->operator = User::factory()->create();
        $this->operator->assignRole('Operator');

        $type = MaterialType::create(['code' => 'RAW', 'name' => 'Raw']);
        $this->material = Material::create([
            'code' => 'API-1', 'name' => 'Active ingredient', 'material_type_id' => $type->id,
            'unit_of_measure' => 'kg', 'tracking_type' => 'batch', 'stock_quantity' => 1000,
        ]);

        $this->workOrder = WorkOrder::factory()->create([
            'planned_qty' => 10,
            'product_type_id' => ProductType::factory()->create()->id,
            'process_snapshot' => [
                'steps' => [['step_number' => 1, 'name' => 'Mix', 'is_optional' => false, 'variant_group' => null, 'is_default_variant' => false]],
                'bom' => [[
                    'material_id' => $this->material->id, 'material_code' => 'API-1', 'material_name' => 'Active ingredient',
                    'tracking_type' => 'batch', 'unit_of_measure' => 'kg',
                    'quantity_per_unit' => 2.5, 'scrap_percentage' => 4.0, 'consumed_at' => 'start', 'step_number' => null,
                ]],
            ],
        ]);
        $this->batch = app(WorkOrderService::class)->createBatch($this->workOrder, 10);
        $this->step = $this->batch->steps()->where('step_number', 1)->first();
    }

    private function seeRecipe(bool $on): void
    {
        $on ? $this->operator->givePermissionTo(RecipeVisibility::PERMISSION) : $this->operator->revokePermissionTo(RecipeVisibility::PERMISSION);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->operator->refresh();
    }

    private function asOperator(): static
    {
        return $this->actingAs($this->operator)->withSession(['selected_line_id' => $this->workOrder->line_id]);
    }

    private function lot(string $number, float $qty): MaterialLot
    {
        return MaterialLot::create([
            'material_id' => $this->material->id, 'lot_number' => $number, 'unit_of_measure' => 'kg',
            'quantity_received' => $qty, 'quantity_available' => $qty, 'received_at' => now(), 'status' => MaterialLot::STATUS_RELEASED,
        ]);
    }

    private function lotTracking(): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'lot_tracking_enabled'], ['value' => json_encode(true)]);
    }

    public function test_the_order_screen_carries_no_recipe_quantities_without_the_permission(): void
    {
        $this->seeRecipe(false);

        $response = $this->asOperator()->get(route('operator.work-order.detail', $this->workOrder))->assertOk();

        $response->assertInertia(fn (Assert $page) => $page
            ->where('recipeVisible', false)
            ->where('workOrder.process_snapshot.bom.0.material_name', 'Active ingredient')
            ->missing('workOrder.process_snapshot.bom.0.quantity_per_unit')
            ->missing('workOrder.process_snapshot.bom.0.scrap_percentage')
            ->missing('materialLines.0.need')
            ->missing('materialLines.0.missing'));
        // Not in the page data either: the raw HTML is what view-source shows.
        $this->assertStringNotContainsString('quantity_per_unit', $response->getContent());
    }

    public function test_with_the_permission_the_order_screen_shows_the_recipe(): void
    {
        $this->seeRecipe(true);

        $this->asOperator()->get(route('operator.work-order.detail', $this->workOrder))
            ->assertInertia(fn (Assert $page) => $page
                ->where('recipeVisible', true)
                ->where('workOrder.process_snapshot.bom.0.quantity_per_unit', 2.5)
                ->where('materialLines.0.need', fn ($need) => (float) $need > 0));
    }

    public function test_the_queue_carries_no_recipe_quantities_without_the_permission(): void
    {
        // The order is in the queue, with its recipe, for a role that may read it…
        $this->seeRecipe(true);
        $this->assertStringContainsString('quantity_per_unit', $this->asOperator()->get(route('operator.queue'))->assertOk()->getContent());

        // …and without the quantities for one that may not.
        $this->seeRecipe(false);
        $response = $this->asOperator()->get(route('operator.queue'))->assertOk();

        $this->assertStringContainsString('Active ingredient', $response->getContent());
        $this->assertStringNotContainsString('quantity_per_unit', $response->getContent());
    }

    public function test_the_lot_pick_preview_names_the_lots_but_not_the_quantity(): void
    {
        $this->lotTracking();
        $lot = $this->lot('LOT-A', 100);
        $this->seeRecipe(false);

        $this->asOperator()->getJson(route('operator.batch-step.pick-preview', $this->step))
            ->assertOk()
            ->assertJsonPath('materials.0.recipe_hidden', true)
            ->assertJsonMissingPath('materials.0.required_qty')
            ->assertJsonPath('materials.0.proposed', [['material_lot_id' => $lot->id]]);
    }

    public function test_lots_chosen_without_quantities_are_filled_by_the_server(): void
    {
        $this->lotTracking();
        $small = $this->lot('LOT-SMALL', 5);
        $big = $this->lot('LOT-BIG', 100);
        $this->seeRecipe(false);

        $this->asOperator()->post(route('operator.batch-step.start', $this->step), [
            'picks' => [['material_id' => $this->material->id, 'lots' => [
                ['material_lot_id' => $small->id],
                ['material_lot_id' => $big->id],
            ]]],
        ])->assertSessionHasNoErrors();

        $picks = AllocationLotPick::orderBy('id')->get(['material_lot_id', 'picked_qty']);
        $this->assertSame([$small->id, $big->id], $picks->pluck('material_lot_id')->all());
        $this->assertEqualsWithDelta(5.0, (float) $picks[0]->picked_qty, 0.0001);
        $this->assertGreaterThan(0, (float) $picks[1]->picked_qty);
        $this->assertSame(BatchStep::STATUS_IN_PROGRESS, $this->step->fresh()->status);
    }

    public function test_lots_that_do_not_cover_the_need_are_refused_without_naming_it(): void
    {
        $this->lotTracking();
        $small = $this->lot('LOT-SMALL', 5);
        $this->seeRecipe(false);

        $this->asOperator()->post(route('operator.batch-step.start', $this->step), [
            'picks' => [['material_id' => $this->material->id, 'lots' => [['material_lot_id' => $small->id]]]],
        ])->assertSessionHas('error', fn ($m) => str_contains($m, 'do not cover') && ! preg_match('/\d/', $m));

        $this->assertNotSame(BatchStep::STATUS_IN_PROGRESS, $this->step->fresh()->status);
        $this->assertSame(0, AllocationLotPick::count());
    }

    public function test_the_bom_api_refuses_without_the_permission(): void
    {
        $template = ProcessTemplate::factory()->create(['product_type_id' => $this->workOrder->product_type_id]);
        $this->seeRecipe(false);

        $this->actingAs($this->operator)->getJson("/api/v1/process-templates/{$template->id}/bom-items")->assertForbidden();
        $this->actingAs($this->operator)->getJson("/api/v1/process-templates/{$template->id}/bom-items/requirements?quantity=10")->assertForbidden();

        $this->seeRecipe(true);
        $this->actingAs($this->operator)->getJson("/api/v1/process-templates/{$template->id}/bom-items")->assertOk();
    }

    public function test_the_materials_api_leaves_out_the_bom_quantities(): void
    {
        $template = ProcessTemplate::factory()->create(['product_type_id' => $this->workOrder->product_type_id]);
        \App\Models\BomItem::create(['process_template_id' => $template->id, 'material_id' => $this->material->id, 'quantity_per_unit' => 2.5, 'scrap_percentage' => 4]);
        $this->seeRecipe(false);

        $response = $this->actingAs($this->operator)->getJson("/api/v1/materials/{$this->material->id}")->assertOk();

        $this->assertNotEmpty($response->json('data.bom_usage'));
        $this->assertStringNotContainsString('quantity_per_unit', $response->getContent());
        $this->assertStringNotContainsString('"scrap_percentage"', $response->getContent());
    }

    public function test_the_supervisor_and_admin_order_pages_leave_out_the_quantities(): void
    {
        Role::findOrCreate('Supervisor', 'web');
        Permission::findOrCreate('tab:orders', 'web');
        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');
        $supervisor->givePermissionTo('tab:orders');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (["/supervisor/work-orders/{$this->workOrder->id}", "/admin/work-orders/{$this->workOrder->id}"] as $url) {
            $response = $this->actingAs($supervisor)->get($url)->assertOk();
            $this->assertStringContainsString('Active ingredient', $response->getContent(), $url);
            $this->assertStringNotContainsString('quantity_per_unit', $response->getContent(), $url);
        }
    }

    public function test_the_producible_hint_gives_no_answer_without_the_permission(): void
    {
        Role::findOrCreate('Supervisor', 'web');
        Permission::findOrCreate('create work orders', 'web');
        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');
        $supervisor->givePermissionTo('create work orders');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->actingAs($supervisor)
            ->getJson(route('supervisor.work-orders.producible', ['product_type_id' => $this->workOrder->product_type_id]))
            ->assertOk()
            ->assertExactJson(['data' => ['recipe_hidden' => true]]);
    }

    public function test_a_stock_shortfall_names_no_quantity_without_the_permission(): void
    {
        $this->seeRecipe(false);
        $this->actingAs($this->operator);

        $message = (new \App\Exceptions\InsufficientStockException($this->material, 12.5, 3.0))->getMessage();

        $this->assertStringContainsString('Active ingredient', $message);
        $this->assertDoesNotMatchRegularExpression('/\d/', str_replace('API-1', '', $message));
    }

    public function test_a_quantity_is_refused_from_a_user_kept_from_the_recipe_and_required_from_others(): void
    {
        $this->lotTracking();
        $lot = $this->lot('LOT-A', 100);
        $pick = fn ($line) => ['picks' => [['material_id' => $this->material->id, 'lots' => [$line]]]];

        $this->seeRecipe(false);
        $this->asOperator()->post(route('operator.batch-step.start', $this->step), $pick(['material_lot_id' => $lot->id, 'picked_qty' => 25]))
            ->assertSessionHasErrors('picks.0.lots.0.picked_qty');

        $this->seeRecipe(true);
        $this->asOperator()->post(route('operator.batch-step.start', $this->step), $pick(['material_lot_id' => $lot->id]))
            ->assertSessionHasErrors('picks.0.lots.0.picked_qty');
    }

    public function test_an_expired_chosen_lot_is_skipped_and_the_next_one_fills(): void
    {
        $this->lotTracking();
        $expired = $this->lot('LOT-OLD', 100);
        $expired->update(['expiry_date' => now()->subDay()->toDateString()]);
        $good = $this->lot('LOT-GOOD', 100);
        $this->seeRecipe(false);

        $this->asOperator()->post(route('operator.batch-step.start', $this->step), [
            'picks' => [['material_id' => $this->material->id, 'lots' => [['material_lot_id' => $expired->id], ['material_lot_id' => $good->id]]]],
        ])->assertSessionHasNoErrors();

        $this->assertSame([$good->id], AllocationLotPick::pluck('material_lot_id')->all());
    }

    public function test_the_preview_proposes_only_the_first_lot(): void
    {
        $this->lotTracking();
        $first = $this->lot('LOT-1', 5);
        $this->lot('LOT-2', 5);
        $this->lot('LOT-3', 50);
        $this->seeRecipe(false);

        $this->asOperator()->getJson(route('operator.batch-step.pick-preview', $this->step))
            ->assertJsonPath('materials.0.proposed', [['material_lot_id' => $first->id]]);
    }

    public function test_allocation_rows_lose_their_quantities_down_to_the_lots(): void
    {
        $this->seeRecipe(false);
        $this->actingAs($this->operator);

        $rows = RecipeVisibility::allocationRows([[
            'name' => 'Carton', 'quantity_per_basis' => 1, 'per' => 'carton', 'required_qty' => 10, 'allocated_qty' => 10, 'consumed_qty' => 4,
            'lots' => [['lot_number' => 'C-1', 'qty' => 10]],
            'picks' => collect([['lot_number' => 'C-2', 'picked_qty' => 3]]),
        ]]);

        // The basis (per carton) is how the material is used, not how much: it stays.
        $this->assertSame([['name' => 'Carton', 'per' => 'carton', 'lots' => [['lot_number' => 'C-1']], 'picks' => [['lot_number' => 'C-2']]]], $rows);
    }

    public function test_without_the_permission_defined_the_recipe_stays_visible(): void
    {
        Permission::where('name', RecipeVisibility::PERMISSION)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertTrue(RecipeVisibility::canSee($this->operator->fresh()));
    }

    /** Start step 1 as the operator, choosing one lot without a quantity: an allocation with a lot pick. */
    private function startWithLot(MaterialLot $lot): void
    {
        $this->asOperator()->post(route('operator.batch-step.start', $this->step), [
            'picks' => [['material_id' => $this->material->id, 'lots' => [['material_lot_id' => $lot->id]]]],
        ])->assertSessionHasNoErrors();
    }

    private function supervisor(bool $seesRecipe): User
    {
        Role::findOrCreate('Supervisor', 'web');
        Permission::findOrCreate('tab:orders', 'web');
        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');
        $supervisor->givePermissionTo($seesRecipe ? ['tab:orders', RecipeVisibility::PERMISSION] : ['tab:orders']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $supervisor;
    }

    public function test_the_admin_order_page_names_the_picked_lots_but_not_their_quantities(): void
    {
        $this->lotTracking();
        $this->seeRecipe(false);
        $this->startWithLot($this->lot('LOT-PICK', 100));

        $this->actingAs($this->supervisor(false))->get("/admin/work-orders/{$this->workOrder->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('workOrder.allocations.0.lots.0.lot_number', 'LOT-PICK')
                ->has('workOrder.allocations.0.lots.0.lot_id')
                ->missing('workOrder.allocations.0.lots.0.picked_qty')
                ->missing('workOrder.allocations.0.allocated_qty'));

        $this->actingAs($this->supervisor(true))->get("/admin/work-orders/{$this->workOrder->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('workOrder.allocations.0.lots.0.lot_number', 'LOT-PICK')
                ->where('workOrder.allocations.0.lots.0.picked_qty', fn ($qty) => (float) $qty === 26.0));
    }

    public function test_a_need_as_small_as_a_ten_thousandth_is_still_filled(): void
    {
        $this->lotTracking();
        $this->workOrder->update(['process_snapshot' => [
            ...$this->workOrder->process_snapshot,
            'bom' => [[...$this->workOrder->process_snapshot['bom'][0], 'quantity_per_unit' => 0.0001, 'scrap_percentage' => 0.0]],
        ]]);
        $this->batch->steps()->delete();
        $this->batch->delete();
        $this->batch = app(WorkOrderService::class)->createBatch($this->workOrder->fresh(), 1);
        $this->step = $this->batch->steps()->where('step_number', 1)->first();
        $this->seeRecipe(false);

        $this->startWithLot($lot = $this->lot('LOT-TINY', 5));

        $this->assertEqualsWithDelta(0.0001, (float) AllocationLotPick::where('material_lot_id', $lot->id)->value('picked_qty'), 0.00001);
    }

    public function test_the_materials_api_leaves_out_what_production_took_but_not_receipts(): void
    {
        $this->lotTracking();
        $this->seeRecipe(false);
        $this->startWithLot($this->lot('LOT-MV', 100));
        \App\Models\StockMovement::create([
            'material_id' => $this->material->id, 'movement_type' => 'receipt', 'quantity' => 40, 'balance_after' => 1040,
            'source_type' => \App\Models\StockMovement::SOURCE_RECEIPT, 'performed_at' => now()->addMinute(),
        ]);

        $movements = collect($this->actingAs($this->operator)->getJson("/api/v1/materials/{$this->material->id}")->assertOk()->json('data.recent_movements'));

        $production = $movements->whereIn('source_type', RecipeVisibility::PRODUCTION_MOVEMENT_SOURCES);
        $this->assertNotEmpty($production);
        $production->each(function ($row) {
            $this->assertArrayNotHasKey('quantity', $row);
            $this->assertArrayNotHasKey('balance_after', $row);
        });
        $receipt = $movements->firstWhere('source_type', \App\Models\StockMovement::SOURCE_RECEIPT);
        $this->assertEquals(40, $receipt['quantity']);

        $this->seeRecipe(true);
        $this->actingAs($this->operator)->getJson("/api/v1/materials/{$this->material->id}")
            ->assertJsonStructure(['data' => ['recent_movements' => [['quantity', 'balance_after']]]]);
    }
}
