<?php

namespace Tests\Feature\ProcessTemplate;

use App\Models\ProcessSegment;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\TemplateStep;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Planned step times take fractions of a minute, up to three decimal places:
 * a step of 2.75 min or 0.125 min per unit is stored as entered instead of
 * being forced to whole minutes.
 */
class FractionalStepTimesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $operator;

    private ProductType $productType;

    private ProcessTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
        $this->operator = User::factory()->create();
        $this->operator->assignRole('Operator');

        $this->productType = ProductType::factory()->create();
        $this->template = ProcessTemplate::factory()->create(['product_type_id' => $this->productType->id]);
    }

    private function stepsUrl(): string
    {
        return "/admin/product-types/{$this->productType->id}/process-templates/{$this->template->id}/steps";
    }

    public function test_admin_can_enter_step_times_with_three_decimal_places(): void
    {
        $this->actingAs($this->admin)->post($this->stepsUrl(), [
            'name' => 'Trim edges',
            'estimated_duration_minutes' => '2.75',
            'setup_time_minutes' => '1.5',
            'run_time_per_unit_minutes' => '0.125',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $step = TemplateStep::where('name', 'Trim edges')->sole();
        $this->assertSame(2.75, $step->estimated_duration_minutes);
        $this->assertSame(1.5, $step->setup_time_minutes);
        $this->assertSame(0.125, $step->run_time_per_unit_minutes);
    }

    public function test_whole_minutes_still_work(): void
    {
        $this->actingAs($this->admin)->post($this->stepsUrl(), [
            'name' => 'Pack',
            'estimated_duration_minutes' => '15',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(15.0, TemplateStep::where('name', 'Pack')->sole()->estimated_duration_minutes);
    }

    public function test_admin_can_change_a_step_to_a_fractional_time(): void
    {
        $step = TemplateStep::factory()->create([
            'process_template_id' => $this->template->id,
            'estimated_duration_minutes' => 3,
        ]);

        $this->actingAs($this->admin)->put($this->stepsUrl()."/{$step->id}", [
            'name' => $step->name,
            'estimated_duration_minutes' => '0.333',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(0.333, $step->fresh()->estimated_duration_minutes);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function invalidTimes(): array
    {
        return [
            'four decimal places' => ['estimated_duration_minutes', '1.2345'],
            'negative' => ['estimated_duration_minutes', '-0.5'],
            'not a number' => ['setup_time_minutes', 'abc'],
            'too large' => ['run_time_per_unit_minutes', '100000.5'],
        ];
    }

    #[DataProvider('invalidTimes')]
    public function test_invalid_times_are_rejected(string $field, mixed $value): void
    {
        $this->actingAs($this->admin)
            ->post($this->stepsUrl(), ['name' => 'Bad step', $field => $value])
            ->assertSessionHasErrors($field);

        $this->assertDatabaseMissing('template_steps', ['name' => 'Bad step']);
    }

    public function test_guest_and_operator_cannot_add_steps(): void
    {
        $this->post($this->stepsUrl(), ['name' => 'X', 'estimated_duration_minutes' => '1.5'])
            ->assertRedirect(route('login'));

        $this->actingAs($this->operator)
            ->post($this->stepsUrl(), ['name' => 'X', 'estimated_duration_minutes' => '1.5'])
            ->assertForbidden();

        $this->assertDatabaseMissing('template_steps', ['name' => 'X']);
    }

    public function test_api_accepts_fractional_times_and_rejects_four_decimals(): void
    {
        $token = $this->admin->createToken('test')->plainTextToken;

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson("/api/v1/process-templates/{$this->template->id}/steps", [
                'name' => 'Deburr',
                'estimated_duration_minutes' => 4.125,
                'setup_time_minutes' => 0.5,
            ])->assertCreated();

        $step = TemplateStep::where('name', 'Deburr')->sole();
        $this->assertSame(4.125, $step->estimated_duration_minutes);
        $this->assertSame(0.5, $step->setup_time_minutes);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->patchJson("/api/v1/template-steps/{$step->id}", ['estimated_duration_minutes' => 4.1255])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('estimated_duration_minutes');
    }

    public function test_process_segment_takes_a_fractional_duration(): void
    {
        $this->actingAs($this->admin)->post('/admin/process-segments', [
            'code' => 'SEG-FRAC',
            'name' => 'Quick check',
            'segment_type' => 'production',
            'estimated_duration_minutes' => '0.75',
            'required_operators' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(0.75, ProcessSegment::where('code', 'SEG-FRAC')->sole()->estimated_duration_minutes);
    }

    public function test_order_estimate_sums_fractions_then_rounds_up_to_whole_minutes(): void
    {
        $order = new WorkOrder([
            'planned_qty' => 4,
            'process_snapshot' => ['steps' => [
                ['estimated_duration_minutes' => 0.5],
                ['estimated_duration_minutes' => 0.75],
                ['estimated_duration_minutes' => 2.125],
            ]],
        ]);

        // 3.375 min of work takes four whole planning minutes, never three.
        $this->assertSame(4, $order->estimatedDurationMinutes());
    }

    public function test_standard_time_uses_fractional_setup_and_run_times(): void
    {
        $order = new WorkOrder([
            'planned_qty' => 8,
            'process_snapshot' => ['steps' => [
                ['setup_time_minutes' => 1.5, 'run_time_per_unit_minutes' => 0.125], // 1.5 + 8 × 0.125 = 2.5
                ['setup_time_minutes' => 0.25, 'run_time_per_unit_minutes' => 0.375], // 0.25 + 3 = 3.25
            ]],
        ]);

        $this->assertSame(6, $order->estimatedStandardProductionMinutes()); // 5.75 → 6
    }
}
