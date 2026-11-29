<?php

namespace Tests\Feature\Web\Admin;

use App\Models\ProcessSegment;
use App\Models\ProcessTemplate;
use App\Models\TemplateStep;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProcessSegmentControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Admin', 'web');
        Role::findOrCreate('Supervisor', 'web');
        Role::findOrCreate('Operator', 'web');

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'code' => 'PSG-INJ-60',
            'name' => 'Injection Molding 60s cycle',
            'description' => 'Standard production injection cycle',
            'segment_type' => ProcessSegment::TYPE_PRODUCTION,
            'estimated_duration_minutes' => 60,
            'required_operators' => 1,
            'standard_instruction' => 'Run injection at 220°C, dwell 60s.',
            'required_skill_ids' => [],
            'parameters_raw' => '{"temperature_c": 220}',
            'is_active' => '1',
        ], $overrides);
    }

    public function test_admin_can_list_segments(): void
    {
        ProcessSegment::factory()->create(['code' => 'PSG-LIST-1', 'name' => 'Listed Segment']);

        // Row data is delivered client-side via live sync, not in server HTML.
        $this->actingAs($this->admin)->get(route('admin.process-segments.index'))
            ->assertStatus(200)
            ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/process-segments/Index'));
    }

    public function test_admin_can_view_segment_show_with_usage(): void
    {
        $segment = ProcessSegment::factory()->create(['code' => 'PSG-SHOW']);
        $template = ProcessTemplate::factory()->create();
        TemplateStep::create([
            'process_template_id' => $template->id,
            'process_segment_id' => $segment->id,
            'step_number' => 1,
            'name' => 'Linked step',
        ]);

        $response = $this->actingAs($this->admin)->get(route('admin.process-segments.show', $segment));

        $response->assertStatus(200);
        $response->assertSee('PSG-SHOW');
        $response->assertSee('Linked step');
    }

    public function test_admin_can_create_segment(): void
    {
        $response = $this->actingAs($this->admin)
            ->post(route('admin.process-segments.store'), $this->validPayload());

        $response->assertRedirect(route('admin.process-segments.index'));
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('process_segments', [
            'code' => 'PSG-INJ-60',
            'segment_type' => ProcessSegment::TYPE_PRODUCTION,
            'is_active' => true,
        ]);

        $segment = ProcessSegment::where('code', 'PSG-INJ-60')->first();
        $this->assertSame(['temperature_c' => 220], $segment->parameters);
    }

    public function test_admin_can_edit_segment(): void
    {
        $segment = ProcessSegment::factory()->create(['code' => 'PSG-EDIT', 'name' => 'Original']);

        $payload = $this->validPayload([
            'code' => 'PSG-EDIT',
            'name' => 'Renamed',
        ]);

        $response = $this->actingAs($this->admin)
            ->put(route('admin.process-segments.update', $segment), $payload);

        $response->assertRedirect(route('admin.process-segments.show', $segment));
        $this->assertDatabaseHas('process_segments', [
            'id' => $segment->id,
            'name' => 'Renamed',
        ]);
    }

    public function test_admin_can_delete_unused_segment(): void
    {
        $segment = ProcessSegment::factory()->create();

        $response = $this->actingAs($this->admin)
            ->delete(route('admin.process-segments.destroy', $segment));

        $response->assertRedirect(route('admin.process-segments.index'));
        $this->assertSoftDeleted('process_segments', ['id' => $segment->id]);
    }

    public function test_delete_blocked_when_segment_in_use(): void
    {
        $segment = ProcessSegment::factory()->create();
        $template = ProcessTemplate::factory()->create();
        TemplateStep::create([
            'process_template_id' => $template->id,
            'process_segment_id' => $segment->id,
            'step_number' => 1,
            'name' => 'Uses segment',
        ]);

        $response = $this->actingAs($this->admin)
            ->delete(route('admin.process-segments.destroy', $segment));

        $response->assertRedirect(route('admin.process-segments.index'));
        $response->assertSessionHas('error');
        $this->assertDatabaseHas('process_segments', ['id' => $segment->id]);
    }

    public function test_non_admin_is_forbidden_from_segments_index(): void
    {
        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');

        $response = $this->actingAs($supervisor)->get(route('admin.process-segments.index'));
        $response->assertStatus(403);
    }

    public function test_index_can_filter_by_segment_type(): void
    {
        ProcessSegment::factory()->create([
            'code' => 'PSG-INSP-1',
            'name' => 'Inspection ABC',
            'segment_type' => ProcessSegment::TYPE_INSPECTION,
        ]);
        ProcessSegment::factory()->create([
            'code' => 'PSG-PROD-1',
            'name' => 'Production XYZ',
            'segment_type' => ProcessSegment::TYPE_PRODUCTION,
        ]);

        // Filtering narrows a synced collection client-side; the server still must
        // render the Inertia page (200) when given the query string.
        $this->actingAs($this->admin)
            ->get(route('admin.process-segments.index', ['segment_type' => 'inspection']))
            ->assertStatus(200)
            ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/process-segments/Index'));
    }

    public function test_update_without_the_active_flag_keeps_it(): void
    {
        $payload = $this->validPayload();
        unset($payload['is_active']);

        foreach ([true, false] as $active) {
            $segment = ProcessSegment::factory()->create(['is_active' => $active]);

            $this->actingAs($this->admin)
                ->put(route('admin.process-segments.update', $segment), ['code' => $segment->code] + $payload)
                ->assertSessionHasNoErrors();

            $this->assertSame($active, $segment->fresh()->is_active);
        }
    }

    public function test_update_can_deactivate_a_segment(): void
    {
        $segment = ProcessSegment::factory()->create(['is_active' => true]);

        $this->actingAs($this->admin)
            ->put(route('admin.process-segments.update', $segment), $this->validPayload(['is_active' => false]))
            ->assertSessionHasNoErrors();

        $this->assertFalse($segment->fresh()->is_active);
    }

    public function test_drawer_saves_stay_on_the_page_they_came_from(): void
    {
        $index = route('admin.process-segments.index', ['page' => 2]);
        $this->actingAs($this->admin)->from($index)
            ->post(route('admin.process-segments.store'), $this->validPayload(['stay' => 1]))
            ->assertRedirect($index)
            ->assertSessionHas('success');

        $segment = ProcessSegment::where('code', 'PSG-INJ-60')->firstOrFail();
        $show = route('admin.process-segments.show', $segment);
        $this->actingAs($this->admin)->from($show)
            ->put(route('admin.process-segments.update', $segment), $this->validPayload(['stay' => 1, 'parameters_raw' => '{broken']))
            ->assertRedirect($show)
            ->assertSessionHasErrors('parameters_raw');
    }

    public function test_detail_and_edit_pages_send_every_field_the_form_saves(): void
    {
        $segment = ProcessSegment::factory()->create([
            'standard_instruction' => 'Check the gauge first.',
            'parameters' => ['temperature_c' => 220],
            'is_active' => true,
        ]);

        foreach (['show', 'edit'] as $page) {
            $this->actingAs($this->admin)->get(route("admin.process-segments.{$page}", $segment))
                ->assertInertia(fn (AssertableInertia $p) => $p
                    ->where('segment.standard_instruction', 'Check the gauge first.')
                    ->where('segment.parameters.temperature_c', 220)
                    ->where('segment.is_active', true)
                    ->has('segment.workstation_type_id')
                    ->has('segment.required_skill_ids'));
        }
    }

    public function test_drawer_options_load_only_on_request(): void
    {
        $segment = ProcessSegment::factory()->create();

        foreach ([route('admin.process-segments.index'), route('admin.process-segments.show', $segment)] as $url) {
            $this->actingAs($this->admin)->get($url)
                ->assertInertia(fn (AssertableInertia $p) => $p
                    ->missing('formOptions')
                    ->reloadOnly('formOptions', fn (AssertableInertia $r) => $r
                        ->has('formOptions.workstationTypes')
                        ->has('formOptions.skills')
                        ->has('formOptions.segmentTypes', count(ProcessSegment::TYPES))));
        }
    }
}
