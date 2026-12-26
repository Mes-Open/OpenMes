<?php

namespace Tests\Feature\ProcessTemplate;

use App\Models\AuditLog;
use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProcessTemplatePhoto;
use App\Models\TemplateStep;
use App\Models\TemplateStepChecklistItem;
use App\Models\TemplateStepMedia;
use App\Models\TemplateStepOutput;
use App\Services\ProcessTemplate\TemplateHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Every change to a process template is written to the audit log against the
 * template, whichever path wrote it (web, API, import): the data behind the
 * template page's Change history.
 */
class TemplateHistoryRecordingTest extends TestCase
{
    use RefreshDatabase;
    use TemplateChangeFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTemplateChangeFixture();
        // The fixture's own rows are not what these tests look at.
        AuditLog::query()->delete();
    }

    /** @return \Illuminate\Support\Collection<int, AuditLog> */
    private function entries()
    {
        return AuditLog::where('entity_type', ProcessTemplate::class)
            ->where('entity_id', $this->template->id)
            ->orderBy('id')->get();
    }

    public function test_adding_renaming_and_deleting_a_step_writes_three_entries(): void
    {
        $this->actingAs($this->admin)->post("{$this->base}/steps", ['name' => 'Mixing'])->assertRedirect();
        $step = TemplateStep::where('name', 'Mixing')->firstOrFail();
        $this->actingAs($this->admin)->put("{$this->base}/steps/{$step->id}", ['name' => 'Blending'])->assertRedirect();
        $this->actingAs($this->admin)->delete("{$this->base}/steps/{$step->id}")->assertRedirect();

        $entries = $this->entries();
        $this->assertSame(['template_step.created', 'template_step.updated', 'template_step.deleted'], $entries->pluck('action')->all());
        $this->assertSame(['name' => 'Mixing'], $entries[1]->before_state['fields']);
        $this->assertSame(['name' => 'Blending'], $entries[1]->after_state['fields']);
        $this->assertSame('Blending', $entries[2]->before_state['label']);
        $this->assertSame($this->admin->id, $entries[0]->user_id);
    }

    public function test_reorder_writes_one_entry_and_no_per_step_entries(): void
    {
        $third = TemplateStep::factory()->create(['process_template_id' => $this->template->id, 'step_number' => 3, 'name' => 'Pack']);
        AuditLog::query()->delete();

        $this->actingAs($this->admin)->postJson("{$this->base}/steps/reorder", ['order' => [$third->id, $this->mix->id, $this->fill->id]])->assertSuccessful();

        $this->assertSame(['template_steps.reordered'], $this->entries()->pluck('action')->all());
    }

    public function test_api_reorder_writes_one_entry(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/process-templates/{$this->template->id}/steps/reorder", ['step_ids' => [$this->fill->id, $this->mix->id]])->assertSuccessful();

        $entries = $this->entries();
        $this->assertSame(['template_steps.reordered'], $entries->pluck('action')->all());
        $this->assertSame([1 => 'Mix', 2 => 'Fill'], $entries[0]->before_state);
        $this->assertSame([1 => 'Fill', 2 => 'Mix'], $entries[0]->after_state);
    }

    public function test_a_step_number_only_change_writes_nothing(): void
    {
        $this->fill->update(['step_number' => 5]);

        $this->assertCount(0, $this->entries());
    }

    public function test_checklist_output_media_photo_and_bom_changes_are_recorded(): void
    {
        TemplateStepChecklistItem::factory()->create(['process_template_id' => $this->template->id, 'template_step_id' => $this->fill->id, 'label' => 'Seal check']);
        TemplateStepOutput::create(['process_template_id' => $this->template->id, 'template_step_id' => $this->fill->id, 'key' => 'temp', 'label' => 'Temperature', 'value_type' => 'number']);
        TemplateStepMedia::create(['process_template_id' => $this->template->id, 'template_step_id' => $this->fill->id, 'media_type' => 'pdf', 'title' => 'SOP', 'storage_path' => 'x/sop.pdf', 'original_name' => 'sop.pdf', 'mime_type' => 'application/pdf', 'file_size' => 10]);
        ProcessTemplatePhoto::create(['process_template_id' => $this->template->id, 'template_step_id' => $this->fill->id, 'original_name' => 'look.jpg', 'storage_path' => 'x/look.jpg', 'mime_type' => 'image/jpeg', 'file_size' => 10, 'width' => 10, 'height' => 10]);
        $material = Material::factory()->create(['name' => 'Sugar']);
        BomItem::factory()->create(['process_template_id' => $this->template->id, 'template_step_id' => $this->fill->id, 'material_id' => $material->id]);

        $entries = $this->entries()->keyBy('action');
        foreach (['template_checklist_item', 'template_output', 'template_media', 'template_photo', 'bom_item'] as $subject) {
            $this->assertArrayHasKey("{$subject}.created", $entries->all(), $subject);
            $this->assertSame(['number' => 2, 'name' => 'Fill'], $entries["{$subject}.created"]->after_state['step'], $subject);
        }
        $this->assertSame('Seal check', $entries['template_checklist_item.created']->after_state['label']);
        $this->assertSame('Sugar', $entries['bom_item.created']->after_state['label']);
    }

    public function test_template_fields_are_recorded(): void
    {
        $this->template->update(['name' => 'Syrup v2']);

        $entry = $this->entries()->sole();
        $this->assertSame('process_template.updated', $entry->action);
        $this->assertSame('Syrup v2', $entry->after_state['fields']['name']);
    }

    public function test_api_step_edit_is_recorded(): void
    {
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/v1/template-steps/{$this->mix->id}", ['name' => 'Premix'])->assertSuccessful();

        $entry = $this->entries()->sole();
        $this->assertSame('template_step.updated', $entry->action);
        $this->assertSame(['name' => 'Premix'], $entry->after_state['fields']);
    }

    public function test_deleting_and_restoring_a_step_writes_one_entry_each_not_one_per_child(): void
    {
        // Mix carries a checklist item and an output; both cascade with it.
        $this->mix->delete();
        $this->assertSame(['template_step.deleted'], $this->entries()->pluck('action')->all());

        AuditLog::query()->delete();
        $this->mix->restore();
        $this->assertSame(['template_step.restored'], $this->entries()->pluck('action')->all());
        $this->assertNotNull(TemplateStepChecklistItem::find($this->item->id), 'the cascade itself still ran');
    }

    public function test_names_are_stored_with_the_entry(): void
    {
        $press1 = \App\Models\Workstation::factory()->create(['line_id' => $this->line->id, 'name' => 'Press 1']);
        $press2 = \App\Models\Workstation::factory()->create(['line_id' => $this->line->id, 'name' => 'Press 2']);
        $this->mix->update(['workstation_id' => $press1->id]);
        $this->mix->update(['workstation_id' => $press2->id]);

        $entry = $this->entries()->last();
        $this->assertSame(['workstation_id' => 'Press 1'], $entry->before_state['names']);
        $this->assertSame(['workstation_id' => 'Press 2'], $entry->after_state['names']);
    }

    public function test_nothing_is_recorded_while_muted(): void
    {
        TemplateHistory::muted(function () {
            $this->mix->update(['name' => 'Silent']);
            TemplateHistory::muted(fn () => $this->fill->update(['name' => 'Quiet']));
            $this->mix->update(['name' => 'Still silent']);
        });
        $this->assertCount(0, $this->entries());

        $this->mix->update(['name' => 'Loud']);
        $this->assertCount(1, $this->entries());
    }
}
