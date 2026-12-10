<?php

namespace Tests\Feature\ProcessTemplate;

use App\Models\AuditLog;
use App\Models\BomItem;
use App\Models\ProcessTemplate;
use App\Models\ProcessTemplatePhoto;
use App\Models\QualityCheckTemplate;
use App\Models\TemplateStep;
use App\Models\TemplateStepChecklistItem;
use App\Models\TemplateStepMedia;
use App\Models\User;
use App\Services\ProcessTemplate\ProcessTemplateVersioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * New version of a process template: a full, inactive copy of the current one
 * (steps and everything on them, photos and media with their files, BOM,
 * quality-check templates) under the next version number.
 */
class TemplateNewVersionTest extends TestCase
{
    use RefreshDatabase;
    use TemplateChangeFixture;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->buildTemplateChangeFixture();
    }

    private function media(?TemplateStep $step = null, string $path = 'template-media/sop.pdf'): TemplateStepMedia
    {
        Storage::put($path, 'pdf-bytes');

        return TemplateStepMedia::create([
            'process_template_id' => $this->template->id, 'template_step_id' => ($step ?? $this->fill)->id,
            'media_type' => 'pdf', 'title' => 'SOP', 'storage_path' => $path,
            'original_name' => 'sop.pdf', 'mime_type' => 'application/pdf', 'file_size' => 9,
        ]);
    }

    private function photo(?TemplateStep $step = null): ProcessTemplatePhoto
    {
        Storage::put('process-template-photos/look.jpg', 'jpg-bytes');

        return ProcessTemplatePhoto::create([
            'process_template_id' => $this->template->id, 'template_step_id' => $step?->id,
            'original_name' => 'look.jpg', 'storage_path' => 'process-template-photos/look.jpg',
            'mime_type' => 'image/jpeg', 'file_size' => 9, 'width' => 10, 'height' => 10,
        ]);
    }

    private function copy(): ProcessTemplate
    {
        return app(ProcessTemplateVersioner::class)->copy($this->template->fresh(), $this->admin);
    }

    public function test_new_version_copies_every_part(): void
    {
        $this->media();
        $this->photo($this->mix);
        $this->photo();
        BomItem::factory()->create(['process_template_id' => $this->template->id, 'template_step_id' => $this->fill->id]);
        BomItem::factory()->create(['process_template_id' => $this->template->id, 'template_step_id' => null]);
        QualityCheckTemplate::create(['process_template_id' => $this->template->id, 'name' => 'Weight check', 'parameters' => []]);

        $copy = $this->copy();

        $this->assertNotSame($this->template->id, $copy->id);
        $this->assertFalse($copy->is_active);
        $this->assertSame($this->template->id, $copy->copied_from_id);
        $this->assertSame($this->template->name, $copy->name);

        $steps = $copy->steps()->orderBy('step_number')->get();
        $this->assertSame(['Mix', 'Fill'], $steps->pluck('name')->all());
        [$mix, $fill] = [$steps[0], $steps[1]];

        $this->assertSame(['Line clearance'], $copy->checklistItems()->pluck('label')->all());
        $this->assertSame($mix->id, $copy->checklistItems()->value('template_step_id'));
        $this->assertSame($mix->id, $copy->outputs()->where('key', 'weight')->value('template_step_id'));
        $this->assertSame($fill->id, $copy->stepMedia()->value('template_step_id'));
        $this->assertEqualsCanonicalizing([$mix->id, null], $copy->photos()->pluck('template_step_id')->all());
        $this->assertEqualsCanonicalizing([$fill->id, null], $copy->bomItems()->pluck('template_step_id')->all());
        $this->assertSame(['Weight check'], $copy->qualityCheckTemplates()->pluck('name')->all());

        // The source is untouched.
        $this->assertSame(2, $this->template->steps()->count());
        $this->assertTrue($this->template->fresh()->is_active);
    }

    public function test_version_number_is_max_plus_one_per_product_type(): void
    {
        ProcessTemplate::factory()->create(['product_type_id' => $this->productType->id, 'version' => 3]);
        ProcessTemplate::factory()->create(['version' => 9]); // another product

        $this->assertSame(4, $this->copy()->version);
    }

    public function test_a_version_number_in_the_trash_is_not_reused(): void
    {
        ProcessTemplate::factory()->create(['product_type_id' => $this->productType->id, 'version' => 3])->delete();

        $this->assertSame(4, $this->copy()->version);
    }

    public function test_soft_deleted_rows_are_not_copied(): void
    {
        $gone = TemplateStep::factory()->create(['process_template_id' => $this->template->id, 'step_number' => 3, 'name' => 'Gone']);
        $gone->delete();
        TemplateStepChecklistItem::factory()->create(['process_template_id' => $this->template->id, 'template_step_id' => $this->fill->id, 'label' => 'Old item'])->delete();
        $this->media()->delete();
        BomItem::factory()->create(['process_template_id' => $this->template->id])->delete();

        $copy = $this->copy();

        $this->assertSame(['Mix', 'Fill'], $copy->steps()->orderBy('step_number')->pluck('name')->all());
        $this->assertSame(['Line clearance'], $copy->checklistItems()->pluck('label')->all());
        $this->assertSame(0, $copy->stepMedia()->count());
        $this->assertSame(0, $copy->bomItems()->count());
    }

    public function test_files_are_copied_and_survive_deleting_the_other_version(): void
    {
        $source = $this->media();
        $this->photo();

        $copy = $this->copy();
        $copied = $copy->stepMedia()->sole();
        $copiedPhoto = $copy->photos()->sole();

        $this->assertNotSame($source->storage_path, $copied->storage_path);
        $this->assertSame('template-media', dirname($copied->storage_path));
        $this->assertSame('pdf-bytes', Storage::get($copied->storage_path));
        $this->assertNotSame('process-template-photos/look.jpg', $copiedPhoto->storage_path);
        $this->assertTrue(Storage::exists($copiedPhoto->storage_path));

        $source->forceDelete();
        $this->assertFalse(Storage::exists($source->storage_path));
        $this->assertTrue(Storage::exists($copied->storage_path));
    }

    public function test_a_missing_file_skips_that_media_row(): void
    {
        $this->media();
        $this->media(path: 'template-media/vanished.pdf');
        Storage::delete('template-media/vanished.pdf');

        $copy = $this->copy();

        $this->assertSame(1, $copy->stepMedia()->count());
        $this->assertSame(2, $copy->steps()->count());
    }

    public function test_history_of_the_copy_is_one_entry(): void
    {
        $before = AuditLog::where('entity_id', $this->template->id)->where('entity_type', ProcessTemplate::class)->count();

        $copy = $this->copy();

        $history = $this->actingAs($this->admin)
            ->getJson("/admin/product-types/{$this->productType->id}/process-templates/{$copy->id}/history")
            ->assertOk()->json('data');
        $this->assertCount(1, $history);
        $this->assertSame('Created from version 1', $history[0]['summary']);
        $this->assertSame($before, AuditLog::where('entity_id', $this->template->id)->where('entity_type', ProcessTemplate::class)->count());
    }

    public function test_work_orders_stay_on_their_version(): void
    {
        $this->copy();

        $this->assertSame($this->template->id, $this->notStarted->fresh()->process_snapshot['template_id']);
        $this->assertSame($this->template->id, $this->running->fresh()->process_snapshot['template_id']);
    }

    public function test_redirects_to_the_copy_with_the_flash(): void
    {
        $response = $this->actingAs($this->admin)->post("{$this->base}/new-version");

        $copy = ProcessTemplate::where('copied_from_id', $this->template->id)->sole();
        $response->assertRedirect("/admin/product-types/{$this->productType->id}/process-templates/{$copy->id}")
            ->assertSessionHas('success', 'Version 2 created from version 1. It is inactive until you activate it.');
    }

    public function test_access(): void
    {
        $this->post("{$this->base}/new-version")->assertRedirect(route('login'));
        $this->actingAs($this->operator)->post("{$this->base}/new-version")->assertForbidden();

        $supervisor = tap(User::factory()->create(), fn ($u) => $u->assignRole('Supervisor'));
        $this->actingAs($supervisor)->post("{$this->base}/new-version")->assertForbidden();

        Role::findByName('Supervisor', 'web')->givePermissionTo(Permission::findOrCreate('tab:production', 'web'));
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($supervisor)->post("{$this->base}/new-version")->assertRedirect();

        $this->assertSame(1, ProcessTemplate::where('copied_from_id', $this->template->id)->count());
    }

    public function test_index_shows_where_a_version_was_copied_from(): void
    {
        $this->copy();

        $this->actingAs($this->admin)->get("/admin/product-types/{$this->productType->id}/process-templates")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('templates.0.version', 2)
                ->where('templates.0.copied_from_version', 1)
                ->where('templates.1.copied_from_version', null));
    }
}
