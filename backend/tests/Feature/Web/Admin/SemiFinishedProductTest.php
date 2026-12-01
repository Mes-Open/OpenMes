<?php

namespace Tests\Feature\Web\Admin;

use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Warehouse\WorkOrderStockDocumentService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The process template page says when its product is a semi-finished part: one
 * of its processes produces a material, or another product's BOM has it.
 */
class SemiFinishedProductTest extends TestCase
{
    use RefreshDatabase;

    private ProductType $motor;

    private ProcessTemplate $process;

    protected function setUp(): void
    {
        parent::setUp();
        $this->motor = ProductType::factory()->create(['name' => 'Motor']);
        $this->process = ProcessTemplate::factory()->create(['product_type_id' => $this->motor->id, 'is_active' => true, 'version' => 1]);
    }

    private function usedIn(string $product, array $line, array $template = []): ProcessTemplate
    {
        $template = ProcessTemplate::factory()->create($template + [
            'product_type_id' => ProductType::factory()->create(['name' => $product])->id, 'is_active' => true, 'version' => 1,
        ]);
        BomItem::factory()->create($line + ['process_template_id' => $template->id]);

        return $template;
    }

    private function asPart(): array
    {
        return ['material_id' => null, 'product_type_id' => $this->motor->id];
    }

    private function produced(string $code, array $attributes = []): Material
    {
        return Material::factory()->create($attributes + [
            'code' => $code, 'name' => "Name of $code", 'is_manufactured' => true, 'producing_process_template_id' => $this->process->id,
        ]);
    }

    public function test_a_product_for_sale_is_not_a_semi_finished_part(): void
    {
        // Bought, made by another product's process, or only an ordinary component.
        $this->usedIn('Pump', ['material_id' => $this->produced('BOUGHT', ['is_manufactured' => false])->id]);
        $other = ProcessTemplate::factory()->create(['product_type_id' => ProductType::factory()->create()->id]);
        $this->usedIn('Gearbox', ['material_id' => $this->produced('OTHER', ['producing_process_template_id' => $other->id])->id]);

        $this->assertNull($this->motor->semiFinishedUse());
    }

    public function test_a_part_kept_in_stock_shows_its_materials_and_where_they_go(): void
    {
        $material = $this->produced('MOTOR-M');
        $this->assertEquals(
            ['materials' => [['code' => 'MOTOR-M', 'name' => 'Name of MOTOR-M']], 'used_in' => []],
            $this->motor->semiFinishedUse(),
        );

        // Whichever of its processes makes it, and each product once.
        $second = ProcessTemplate::factory()->create(['product_type_id' => $this->motor->id, 'is_active' => false, 'version' => 2]);
        $this->produced('MOTOR-B', ['producing_process_template_id' => $second->id]);
        $this->usedIn('Pump', ['material_id' => $material->id]);
        $pump = $this->usedIn('Fan', ['material_id' => $material->id]);
        BomItem::factory()->create($this->asPart() + ['process_template_id' => $pump->id]);

        $use = $this->motor->semiFinishedUse();
        $this->assertSame(['MOTOR-B', 'MOTOR-M'], array_column($use['materials'], 'code'));
        $this->assertSame(['Fan', 'Pump'], $use['used_in']);

        // The rule receipts of finished orders go by.
        Material::firstWhere('code', 'MOTOR-B')->delete();
        $order = WorkOrder::factory()->create(['product_type_id' => $this->motor->id]);
        $this->assertTrue(app(WorkOrderStockDocumentService::class)->semiFinishedMaterial($order)->is($material));
    }

    public function test_a_part_of_another_products_active_bom_counts_and_the_rest_does_not(): void
    {
        $this->usedIn('Inactive process', $this->asPart(), ['is_active' => false]);
        $this->usedIn('Deleted process', $this->asPart())->delete();
        ProductType::find($this->usedIn('Deleted product', $this->asPart())->product_type_id)->delete();
        BomItem::factory()->create($this->asPart() + ['process_template_id' => $this->process->id]);
        $this->assertNull($this->motor->semiFinishedUse());

        $this->usedIn('Pump', $this->asPart());
        $this->assertSame(['materials' => [], 'used_in' => ['Pump']], $this->motor->semiFinishedUse());
    }

    public function test_the_process_template_page_says_so(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->create(['force_password_change' => false]);
        $admin->assignRole('Admin');
        $url = "/admin/product-types/{$this->motor->id}/process-templates/{$this->process->id}";
        $page = fn () => $this->actingAs($admin)->get($url)->assertOk();

        $page()->assertInertia(fn (Assert $inertia) => $inertia->component('admin/process-templates/Show')->where('semiFinished', null));

        $this->usedIn('Pump', ['material_id' => $this->produced('MOTOR-M')->id]);
        $page()->assertInertia(fn (Assert $inertia) => $inertia
            ->where('semiFinished.materials.0.code', 'MOTOR-M')
            ->where('semiFinished.used_in', ['Pump']));
    }
}
