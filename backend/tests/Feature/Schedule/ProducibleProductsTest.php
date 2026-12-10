<?php

namespace Tests\Feature\Schedule;

use App\Models\BomItem;
use App\Models\Line;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\TemplateStep;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Schedule\ProducibleProductsService;
use App\Services\WorkOrder\WorkOrderService;
use App\Support\TabRegistry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Schedule → What we can make: for every product, the figure the new order
 * form gives for one.
 */
class ProducibleProductsTest extends TestCase
{
    use RefreshDatabase;

    private Material $steel;

    private Material $paint;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->steel = $this->material('STEEL', 100);
        $this->paint = $this->material('PAINT', 5);
    }

    private function material(string $code, float $stock): Material
    {
        return Material::factory()->create(['code' => $code, 'name' => ucfirst(strtolower($code)), 'unit_of_measure' => 'kg', 'stock_quantity' => $stock, 'reserved_quantity' => 0]);
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function bom(ProductType $product, array $lines, array $template = []): ProcessTemplate
    {
        $template = ProcessTemplate::factory()->create($template + ['product_type_id' => $product->id, 'is_active' => true, 'version' => 1]);
        foreach ($lines as $line) {
            BomItem::factory()->create($line + ['process_template_id' => $template->id, 'quantity_per_unit' => 1, 'scrap_percentage' => 0]);
        }

        return $template;
    }

    private function product(string $name, array $lines = [], array $attributes = []): ProductType
    {
        $product = ProductType::factory()->create($attributes + ['name' => $name, 'unit_of_measure' => 'pcs', 'is_active' => true]);
        if ($lines !== []) {
            $this->bom($product, $lines);
        }

        return $product;
    }

    private function planned(ProductType $product, float $quantity): WorkOrder
    {
        return app(WorkOrderService::class)->createWorkOrder([
            'order_no' => 'WO-'.uniqid(), 'product_type_id' => $product->id, 'planned_qty' => $quantity,
            'line_id' => Line::factory()->create(['is_active' => true])->id, 'due_date' => now()->addDay()->toDateString(),
        ]);
    }

    private function admin(): User
    {
        $user = User::factory()->create(['force_password_change' => false]);
        $user->assignRole('Admin');

        return $user;
    }

    /** @return array<string, array<string, mixed>> by product name */
    private function rows(): array
    {
        return array_column(app(ProducibleProductsService::class)->all(), null, 'name');
    }

    public function test_it_shows_what_stock_allows_before_and_after_planned_orders(): void
    {
        $case = $this->product('Case', [
            ['material_id' => $this->steel->id, 'quantity_per_unit' => 2],
            ['material_id' => $this->paint->id, 'quantity_per_unit' => 0.05],
        ]);
        $this->product('Plate', [['material_id' => $this->steel->id, 'quantity_per_unit' => 5]]);
        $this->planned($case, 30);

        $rows = $this->rows();

        // Steel: 100 / 2 = 50, and 40 / 2 = 20 after the order. There is more paint.
        $this->assertEquals([50, 20], [$rows['Case']['from_stock'], $rows['Case']['quantity']]);
        $this->assertSame('STEEL', $rows['Case']['limited_by']['material_code']);
        // The order for cases leaves 40 of the steel plates need as well.
        $this->assertEquals([20, 8], [$rows['Plate']['from_stock'], $rows['Plate']['quantity']]);
        $this->assertSame('STEEL', $rows['Plate']['limited_by']['material_code']);
        $this->assertEquals([40, 5], [$rows['Plate']['limited_by']['available_qty'], $rows['Plate']['limited_by']['per_unit_qty']]);
    }

    public function test_every_figure_is_the_one_the_new_order_form_gives(): void
    {
        $part = $this->product('Part', [['material_id' => $this->steel->id, 'quantity_per_unit' => 0.7, 'scrap_percentage' => 3]]);
        $liquid = $this->product('Liquid', [['material_id' => $this->paint->id, 'quantity_per_unit' => 0.3]], ['unit_of_measure' => 'l']);
        // A line for another product, which names a material by its code.
        $kit = $this->product('Kit', [
            ['material_id' => $this->steel->id, 'quantity_per_unit' => 0.333, 'scrap_percentage' => 7],
            ['material_id' => null, 'product_type_id' => $this->product('Paint', attributes: ['code' => 'PAINT'])->id],
        ]);
        // Packaging is entered per carton of the packing step.
        $packed = $this->product('Packed');
        $template = $this->bom($packed, []);
        $step = TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 1, 'config' => ['carton_capacity' => 12]]);
        BomItem::factory()->create(['process_template_id' => $template->id, 'template_step_id' => $step->id, 'material_id' => $this->paint->id, 'quantity_per_unit' => 1, 'per' => BomItem::PER_CARTON, 'scrap_percentage' => 0]);
        // Only the newest active version counts.
        $versions = $this->product('Versions', [['material_id' => $this->steel->id, 'quantity_per_unit' => 1]]);
        $this->bom($versions, [['material_id' => $this->steel->id, 'quantity_per_unit' => 4]], ['version' => 2]);
        $this->bom($versions, [['material_id' => $this->steel->id, 'quantity_per_unit' => 50]], ['version' => 3, 'is_active' => false]);
        $none = $this->product('None');
        $this->planned($part, 11);

        $rows = $this->rows();
        $this->actingAs($this->admin());

        foreach ([$part, $liquid, $kit, $packed, $versions, $none] as $product) {
            $form = $this->getJson("/admin/work-orders/producible?product_type_id={$product->id}")->assertOk()->json('data');
            $row = $rows[$product->name];
            $this->assertEquals($form['quantity'], $row['quantity'], $product->name);
            $this->assertEquals($form['limited_by'], $row['limited_by'], $product->name);
            $this->assertSame($form['unit_of_measure'], $row['unit_of_measure'], $product->name);
            $this->assertSame([$form['unchecked'], $form['reason']], [$row['unchecked'], $row['reason']], $product->name);
        }
        $this->assertEquals([5, 'PAINT'], [$rows['Kit']['quantity'], $rows['Kit']['limited_by']['material_code']]);
        $this->assertEquals(60, $rows['Packed']['quantity']); // 5 cartons of 12
        $this->assertEquals(25, $rows['Versions']['from_stock']);
        $this->assertEquals(16.66, $rows['Liquid']['quantity']);
    }

    public function test_products_without_a_figure_are_listed_with_the_reason(): void
    {
        $this->product('No process');
        $this->bom($this->product('Inactive process'), [['material_id' => $this->steel->id]], ['is_active' => false]);
        $this->bom($this->product('Empty'), []);
        $this->product('Product lines only', [['material_id' => null, 'product_type_id' => $this->product('Frame')->id]]);
        // Less than is kept per piece, next to another product.
        $this->product('Next to nothing', [
            ['material_id' => $this->steel->id, 'quantity_per_unit' => 0],
            ['material_id' => null, 'product_type_id' => ProductType::firstWhere('name', 'Frame')->id],
        ]);
        $gone = $this->material('GONE', 10);
        $this->product('Deleted', [['material_id' => $this->steel->id], ['material_id' => $gone->id]]);
        $gone->delete();
        $this->product('Inactive', [['material_id' => $this->steel->id]], ['is_active' => false]);
        $this->product('Fine', [['material_id' => $this->steel->id]]);

        $rows = $this->rows();

        $this->assertSame(['Deleted', 'Empty', 'Fine', 'Frame', 'Inactive process', 'Next to nothing', 'No process', 'Product lines only'], array_keys($rows));
        $this->assertSame([
            'Deleted' => 'deleted_material', 'Empty' => 'no_materials', 'Fine' => null, 'Frame' => 'no_process',
            'Inactive process' => 'no_process', 'Next to nothing' => 'no_materials', 'No process' => 'no_process', 'Product lines only' => 'only_products',
        ], array_map(fn ($row) => $row['reason'], $rows));
        foreach ($rows as $name => $row) {
            $this->assertSame($name === 'Fine', $row['quantity'] !== null && $row['from_stock'] !== null && $row['limited_by'] !== null, $name);
        }

        // The new order form says the same, also with a deleted material.
        $this->actingAs($this->admin());
        foreach ($rows as $name => $row) {
            $this->getJson("/admin/work-orders/producible?product_type_id={$row['id']}")->assertOk()
                ->assertJsonPath('data.reason', $row['reason'])
                ->assertJsonPath('data.unchecked', $row['unchecked']);
        }
    }

    public function test_a_packing_material_used_in_tiny_amounts_still_limits(): void
    {
        $this->product('Box');
        $template = $this->bom(ProductType::firstWhere('name', 'Box'), [['material_id' => $this->steel->id, 'quantity_per_unit' => 0.001]]);
        $step = TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 1, 'config' => ['carton_capacity' => 10000]]);
        // A gram of tape per carton of 10 000, and none of it in stock.
        BomItem::factory()->create(['process_template_id' => $template->id, 'template_step_id' => $step->id, 'material_id' => $this->material('TAPE', 0)->id, 'quantity_per_unit' => 0.001, 'per' => BomItem::PER_CARTON, 'scrap_percentage' => 0]);

        $row = $this->rows()['Box'];

        // Until the order needs 0.0001 kg, which is how exactly stock is kept
        // and the order check counts, there is enough: about 500 boxes, not
        // the 100 000 the steel allows.
        $this->assertSame('TAPE', $row['limited_by']['material_code']);
        $this->assertGreaterThanOrEqual(499, $row['quantity']);
        $this->assertLessThan(501, $row['quantity']);
        $this->assertEqualsWithDelta(0.0000001, collect($template->fresh()->bomSnapshot())->firstWhere('material_code', 'TAPE')['quantity_per_unit'], 1e-12);
    }

    public function test_parts_added_as_products_are_named_unless_a_material_has_their_code(): void
    {
        $lines = [
            ['material_id' => $this->steel->id, 'quantity_per_unit' => 1],
            ['material_id' => null, 'product_type_id' => $this->product('Motor', attributes: ['code' => 'MOTOR'])->id],
            ['material_id' => null, 'product_type_id' => $this->product('Gear', attributes: ['code' => 'GEAR'])->id],
        ];
        $this->product('Pump', $lines);

        $this->assertEquals([100, ['Motor', 'Gear']], [$this->rows()['Pump']['quantity'], $this->rows()['Pump']['unchecked']]);

        // Once it is also kept as a material, its stock counts.
        $this->material('GEAR', 7);
        $row = $this->rows()['Pump'];
        $this->assertEquals([7, 'GEAR', ['Motor']], [$row['quantity'], $row['limited_by']['material_code'], $row['unchecked']]);

        ProductType::firstWhere('code', 'MOTOR')->delete();
        $this->assertSame([null], $this->rows()['Pump']['unchecked']);
    }

    public function test_a_component_used_in_tiny_amounts_shows_how_much(): void
    {
        $product = $this->product('Glued');
        $template = $this->bom($product, []);
        $step = TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 1, 'config' => ['carton_capacity' => 500]]);
        BomItem::factory()->create(['process_template_id' => $template->id, 'template_step_id' => $step->id, 'material_id' => $this->material('GLUE', 1)->id, 'quantity_per_unit' => 0.01, 'per' => BomItem::PER_CARTON, 'scrap_percentage' => 0]);

        $row = $this->rows()['Glued'];

        // 1 kg / 0.00002 kg is 50 000, and the order check, rounding to four
        // decimals as stock is kept, still finds 50 002 covered (1.00004 kg).
        $this->assertEquals([50002, 0.00002], [$row['quantity'], $row['limited_by']['per_unit_qty']]);
    }

    public function test_nothing_in_stock_is_zero_and_not_a_missing_figure(): void
    {
        $this->steel->update(['stock_quantity' => -3]);
        $this->product('Plate', [['material_id' => $this->steel->id]]);

        $row = $this->rows()['Plate'];

        $this->assertEquals([0, 0, 0], [$row['from_stock'], $row['quantity'], $row['limited_by']['available_qty']]);
        $this->assertNull($row['reason']);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_products(): void
    {
        $count = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->rows();

            return count(DB::getQueryLog());
        };
        $add = function (int $from, int $to): void {
            for ($i = $from; $i <= $to; $i++) {
                $this->product("P$i", [
                    ['material_id' => $this->steel->id],
                    ['material_id' => $this->material("M$i", 10)->id, 'per' => BomItem::PER_CARTON],
                    ['material_id' => null, 'product_type_id' => $this->product("Part $i")->id],
                ]);
            }
        };

        $add(1, 2);
        $few = $count();
        $add(3, 12);

        $this->assertSame($few, $count());
    }

    public function test_the_page_needs_the_schedule_tab(): void
    {
        $this->product('Plate', [['material_id' => $this->steel->id, 'quantity_per_unit' => 5]]);
        $url = '/admin/schedule/producible';
        $this->assertSame('schedule', TabRegistry::tabForPath('admin/schedule/producible'));

        $this->get($url)->assertRedirect('/login');

        $operator = User::factory()->create(['force_password_change' => false]);
        $operator->assignRole('Operator');
        $this->actingAs($operator)->get($url)->assertForbidden();

        $supervisor = User::factory()->create(['force_password_change' => false]);
        $supervisor->assignRole('Supervisor');
        $supervisor->givePermissionTo(TabRegistry::permission('schedule'));

        foreach ([$this->admin(), $supervisor->fresh()] as $user) {
            $this->actingAs($user)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('admin/schedule/Producible')
                ->has('products', 1)
                ->where('products.0.name', 'Plate')
                ->where('products.0.quantity', 20)
                ->where('products.0.limited_by.material_code', 'STEEL')
                ->has('calculatedAt'));
        }
    }
}
