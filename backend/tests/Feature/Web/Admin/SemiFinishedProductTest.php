<?php

namespace Tests\Feature\Web\Admin;

use App\Models\BomItem;
use App\Models\Material;
use App\Models\MaterialType;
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
 * The process template page says when its product is a semi-finished part: it
 * is part of another product, or makes a semi-finished material.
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
            'product_type_id' => ProductType::factory()->create(['name' => $product, 'is_active' => true])->id, 'is_active' => true, 'version' => 1,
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

    /** @return array{0: list<string>, 1: list<string>}|null codes of its materials, names of the products it goes into */
    private function semiFinished(): ?array
    {
        $use = $this->motor->semiFinishedUse();

        return $use === null ? null : [array_column($use['materials'], 'code'), array_column($use['used_in'], 'name')];
    }

    private function type(string $code): array
    {
        return ['material_type_id' => MaterialType::firstOrCreate(['code' => $code], ['name' => $code])->id];
    }

    public function test_a_product_for_sale_is_not_a_semi_finished_part(): void
    {
        $this->assertNull($this->semiFinished());

        // Its lots are traced by a material no other product is made with.
        $material = $this->produced('FG-MOTOR', $this->type('finished_good'));
        $this->assertNull($this->semiFinished());

        // Not made here, or made by another product's process.
        $this->usedIn('Pump', ['material_id' => $this->produced('BOUGHT', ['is_manufactured' => false] + $this->type(MaterialType::SEMI_FINISHED))->id]);
        $other = ProcessTemplate::factory()->create(['product_type_id' => ProductType::factory()->create()->id]);
        $this->usedIn('Gearbox', ['material_id' => $this->produced('OTHER', ['producing_process_template_id' => $other->id] + $this->type(MaterialType::SEMI_FINISHED))->id]);
        $this->assertNull($this->semiFinished());

        // A product for sale that also goes into another one, such as a kit, is one.
        $this->usedIn('Repair kit', ['material_id' => $material->id]);
        $this->assertSame([['FG-MOTOR'], ['Repair kit']], $this->semiFinished());
    }

    public function test_a_semi_finished_material_makes_it_one_before_it_goes_into_anything(): void
    {
        $material = $this->produced('MOTOR-M', $this->type(MaterialType::SEMI_FINISHED));
        $this->assertSame(
            ['materials' => [['code' => 'MOTOR-M', 'name' => 'Name of MOTOR-M']], 'used_in' => []],
            $this->motor->semiFinishedUse(),
        );

        // Whichever of its processes makes it, and each product once.
        $second = ProcessTemplate::factory()->create(['product_type_id' => $this->motor->id, 'is_active' => false, 'version' => 2]);
        $this->produced('MOTOR-B', ['producing_process_template_id' => $second->id]);
        $this->usedIn('Pump', ['material_id' => $material->id]);
        $fan = $this->usedIn('Fan', ['material_id' => $material->id]);
        BomItem::factory()->create($this->asPart() + ['process_template_id' => $fan->id]);
        $this->assertSame([['MOTOR-B', 'MOTOR-M'], ['Fan', 'Pump']], $this->semiFinished());

        $material->update(['is_active' => false]);
        $this->assertSame([['MOTOR-B'], ['Fan']], $this->semiFinished());
        $material->delete();
        $this->assertSame([['MOTOR-B'], ['Fan']], $this->semiFinished());
    }

    public function test_the_semi_finished_type_is_known_however_its_code_is_written(): void
    {
        $material = $this->produced('MOTOR-M');

        foreach (['SEMI_FINISHED' => true, 'Semi-finished' => true, 'semi finished' => true, 'finished_good' => false, 'finished' => false] as $code => $is) {
            $material->update($this->type($code));
            $this->assertSame($is, $this->semiFinished() !== null, $code);
        }
    }

    public function test_receipts_of_finished_orders_find_the_same_materials(): void
    {
        $receipts = app(WorkOrderStockDocumentService::class);
        $order = WorkOrder::factory()->create(['product_type_id' => $this->motor->id]);
        $this->assertNull($receipts->semiFinishedMaterial($order));

        $material = $this->produced('MOTOR-M');
        $this->assertTrue($receipts->semiFinishedMaterial($order)->is($material));

        // With two, it can't tell which: the order is received as a product.
        $second = $this->produced('MOTOR-B');
        $this->assertNull($receipts->semiFinishedMaterial($order));

        $second->delete();
        $this->assertTrue($receipts->semiFinishedMaterial($order)->is($material));
    }

    public function test_only_an_active_bom_of_an_active_product_counts(): void
    {
        $product = fn (ProcessTemplate $template) => ProductType::find($template->product_type_id);
        $this->usedIn('Inactive process', $this->asPart(), ['is_active' => false]);
        $this->usedIn('Deleted process', $this->asPart())->delete();
        $product($this->usedIn('Deleted product', $this->asPart()))->delete();
        $product($this->usedIn('Inactive product', $this->asPart()))->update(['is_active' => false]);
        BomItem::factory()->create($this->asPart() + ['process_template_id' => $this->process->id]);
        $this->assertNull($this->semiFinished());

        $this->usedIn('Pump', $this->asPart());
        $this->assertSame([[], ['Pump']], $this->semiFinished());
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
            ->where('semiFinished.used_in.0.name', 'Pump'));
    }
}
