<?php

namespace Tests\Feature\ProcessTemplate;

use App\Models\AuditLog;
use App\Models\ProcessTemplate;
use App\Models\TemplateStep;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The template page's Change history: the recorded entries as plain sentences,
 * newest first, 50 per page, for whoever may open the template.
 */
class TemplateHistoryPageTest extends TestCase
{
    use RefreshDatabase;
    use TemplateChangeFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTemplateChangeFixture();
        AuditLog::query()->delete();
    }

    private function history(?User $user = null, int $page = 1)
    {
        return $this->actingAs($user ?? $this->admin)->getJson("{$this->base}/history?page={$page}");
    }

    public function test_history_lists_sentences_newest_first(): void
    {
        $this->actingAs($this->admin)->put("{$this->base}/steps/{$this->mix->id}", ['name' => 'Blending'])->assertRedirect();
        $this->actingAs($this->admin)->delete("{$this->base}/steps/{$this->fill->id}")->assertRedirect();

        $data = $this->history()->assertOk()->json('data');

        $this->assertSame('Step 2 "Fill" deleted', $data[0]['summary']);
        $this->assertSame('Step 1 "Mix" changed', $data[1]['summary']);
        $this->assertSame([['field' => 'Name', 'from' => 'Mix', 'to' => 'Blending']], $data[1]['changes']);
        $this->assertSame($this->admin->name, $data[1]['user']);
        $this->assertNotEmpty($data[1]['at']);
    }

    public function test_entries_render_from_stored_state_after_the_row_is_gone(): void
    {
        $this->mix->update(['name' => 'Blending']);
        $this->mix->forceDelete();

        $data = $this->history()->assertOk()->json('data');

        $this->assertSame('Step 1 "Mix" changed', collect($data)->firstWhere('summary', 'Step 1 "Mix" changed')['summary']);
    }

    public function test_child_rows_name_their_step(): void
    {
        $this->item->update(['label' => 'Area cleared']);

        $entry = $this->history()->json('data.0');

        $this->assertSame('Checklist item "Line clearance" changed', $entry['summary']);
        $this->assertSame('Step 1 "Mix"', $entry['context']);
        $this->assertSame([['field' => 'Label', 'from' => 'Line clearance', 'to' => 'Area cleared']], $entry['changes']);
    }

    public function test_values_are_shown_readably(): void
    {
        $this->weight->update(['is_required' => false, 'options' => ['A', 'B']]);
        $this->mix->update(['instruction' => str_repeat('x', 200)]);

        $data = collect($this->history()->json('data'));
        $output = $data->firstWhere('summary', 'Output "Weight" changed');
        $this->assertContains(['field' => 'Required', 'from' => 'Yes', 'to' => 'No'], $output['changes']);
        $this->assertContains(['field' => 'Options', 'from' => null, 'to' => 'A, B'], $output['changes']);

        $step = $data->firstWhere('summary', 'Step 1 "Mix" changed');
        $this->assertSame(121, mb_strlen($step['changes'][0]['to']));
        $this->assertStringEndsWith('…', $step['changes'][0]['to']);
    }

    public function test_referenced_rows_show_the_name_they_had_even_after_rename_or_delete(): void
    {
        $press1 = \App\Models\Workstation::factory()->create(['line_id' => $this->line->id, 'name' => 'Press 1']);
        $press2 = \App\Models\Workstation::factory()->create(['line_id' => $this->line->id, 'name' => 'Press 2']);
        $this->mix->update(['workstation_id' => $press1->id]);
        $this->mix->update(['workstation_id' => $press2->id]);
        $press1->delete();
        $press2->update(['name' => 'Press 2B']);

        $entry = $this->history()->json('data.0');

        $this->assertSame([['field' => 'Workstation', 'from' => 'Press 1', 'to' => 'Press 2']], $entry['changes']);
    }

    public function test_legacy_controller_entries_are_presented(): void
    {
        AuditLog::create([
            'user_id' => $this->admin->id, 'entity_type' => ProcessTemplate::class, 'entity_id' => $this->template->id,
            'action' => 'template_step.updated',
            'before_state' => ['id' => $this->mix->id, 'step_number' => 1, 'name' => 'A', 'instruction' => 'same'],
            'after_state' => ['id' => $this->mix->id, 'step_number' => 1, 'name' => 'B', 'instruction' => 'same'],
        ]);

        $entry = $this->history()->json('data.0');

        $this->assertSame('Step 1 "A" changed', $entry['summary']);
        $this->assertSame([['field' => 'Name', 'from' => 'A', 'to' => 'B']], $entry['changes']);
    }

    public function test_reorder_entry_shows_old_and_new_order(): void
    {
        $this->actingAs($this->admin)->postJson("{$this->base}/steps/reorder", ['order' => [$this->fill->id, $this->mix->id]])->assertSuccessful();

        $entry = $this->history()->json('data.0');

        $this->assertSame('Step order changed', $entry['summary']);
        $this->assertSame([['field' => 'Order', 'from' => 'Mix → Fill', 'to' => 'Fill → Mix']], $entry['changes']);
    }

    public function test_pages_by_fifty(): void
    {
        foreach (range(1, 51) as $i) {
            $this->template->update(['name' => "Name {$i}"]);
        }

        $first = $this->history()->assertOk();
        $this->assertCount(50, $first->json('data'));
        $this->assertSame(2, $first->json('next_page'));

        $second = $this->history(page: 2)->assertOk();
        $this->assertCount(1, $second->json('data'));
        $this->assertNull($second->json('next_page'));
    }

    public function test_only_this_templates_entries_are_listed(): void
    {
        $other = ProcessTemplate::factory()->create(['product_type_id' => $this->productType->id, 'version' => 2]);
        TemplateStep::factory()->create(['process_template_id' => $other->id, 'step_number' => 1, 'name' => 'Elsewhere']);

        $this->assertSame([], $this->history()->json('data'));
    }

    public function test_a_template_of_another_product_type_is_not_found(): void
    {
        $foreign = ProcessTemplate::factory()->create();

        $this->actingAs($this->admin)
            ->getJson("/admin/product-types/{$this->productType->id}/process-templates/{$foreign->id}/history")
            ->assertNotFound();
    }

    public function test_access(): void
    {
        $this->getJson("{$this->base}/history")->assertUnauthorized();
        $this->history($this->operator)->assertForbidden();

        $supervisor = tap(User::factory()->create(), fn ($u) => $u->assignRole('Supervisor'));
        $this->history($supervisor)->assertForbidden();

        Role::findByName('Supervisor', 'web')->givePermissionTo(Permission::findOrCreate('tab:production', 'web'));
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->history($supervisor)->assertOk();
    }

    public function test_polish_sentences(): void
    {
        $this->mix->update(['name' => 'Blending']);

        // The viewer's language, as chosen in the session (SetLocale).
        $entry = $this->withSession(['locale' => 'pl'])->history()->json('data.0');

        $this->assertSame('Zmieniono krok 1 „Mix”', $entry['summary']);
        $this->assertSame('Nazwa', $entry['changes'][0]['field']);
    }
}
