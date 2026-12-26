<?php

namespace Tests\Feature\Api;

use App\Models\Attachment;
use App\Models\Issue;
use App\Models\IssueAction;
use App\Models\IssueType;
use App\Models\Line;
use App\Models\MaintenanceEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Who may read and handle issues and their attachments over the API.
 *
 * Plant One has two lines; the operator works on line one only. Plant Two is a
 * second tenant with its own supervisor.
 */
class IssueAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private User $supervisor;

    private User $otherTenantSupervisor;

    private WorkOrder $ownLineOrder;

    private WorkOrder $otherLineOrder;

    private Issue $ownLineIssue;

    private Issue $otherLineIssue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        Storage::fake('local');

        $plantOne = Tenant::create(['name' => 'Plant One']);
        $plantTwo = Tenant::create(['name' => 'Plant Two']);

        $lineOne = Line::factory()->create(['tenant_id' => $plantOne->id]);
        $lineTwo = Line::factory()->create(['tenant_id' => $plantOne->id]);

        $this->operator = User::factory()->create(['tenant_id' => $plantOne->id]);
        $this->operator->assignRole('Operator');
        $this->operator->lines()->attach($lineOne);

        $this->supervisor = User::factory()->create(['tenant_id' => $plantOne->id]);
        $this->supervisor->assignRole('Supervisor');

        $this->otherTenantSupervisor = User::factory()->create(['tenant_id' => $plantTwo->id]);
        $this->otherTenantSupervisor->assignRole('Supervisor');

        $this->ownLineOrder = WorkOrder::factory()->create([
            'tenant_id' => $plantOne->id, 'line_id' => $lineOne->id, 'status' => 'IN_PROGRESS',
        ]);
        $this->otherLineOrder = WorkOrder::factory()->create([
            'tenant_id' => $plantOne->id, 'line_id' => $lineTwo->id, 'status' => 'BLOCKED',
        ]);

        $blocking = IssueType::factory()->create(['is_blocking' => true]);

        $this->ownLineIssue = Issue::factory()->create([
            'work_order_id' => $this->ownLineOrder->id,
            'issue_type_id' => $blocking->id,
            'title' => 'Line one jam',
        ]);
        $this->otherLineIssue = Issue::factory()->create([
            'work_order_id' => $this->otherLineOrder->id,
            'issue_type_id' => $blocking->id,
            'title' => 'Line two contamination',
            'status' => 'ACKNOWLEDGED',
        ]);
    }

    private function attachTo(string $type, int $id, User $uploader): Attachment
    {
        Storage::put("attachments/{$type}-{$id}.txt", 'file body');

        return Attachment::create([
            'entity_type' => $type,
            'entity_id' => $id,
            'original_name' => "{$type}-{$id}.txt",
            'storage_path' => "attachments/{$type}-{$id}.txt",
            'mime_type' => 'text/plain',
            'file_size' => 9,
            'uploaded_by_id' => $uploader->id,
        ]);
    }

    // ── Reading issues ────────────────────────────────────────────────────

    public function test_operator_lists_only_issues_of_own_lines_and_own_reports(): void
    {
        $reportedElsewhere = Issue::factory()->create([
            'work_order_id' => $this->otherLineOrder->id,
            'reported_by_id' => $this->operator->id,
        ]);

        $ids = collect($this->actingAs($this->operator, 'sanctum')
            ->getJson('/api/v1/issues')
            ->assertOk()
            ->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$this->ownLineIssue->id, $reportedElsewhere->id], $ids);
    }

    public function test_operator_cannot_open_an_issue_of_another_line(): void
    {
        $this->actingAs($this->operator, 'sanctum')
            ->getJson("/api/v1/issues/{$this->otherLineIssue->id}")
            ->assertForbidden();
        $this->actingAs($this->operator, 'sanctum')
            ->getJson("/api/v1/issues/{$this->otherLineIssue->id}/actions")
            ->assertForbidden();

        $this->actingAs($this->operator, 'sanctum')
            ->getJson("/api/v1/issues/{$this->ownLineIssue->id}")
            ->assertOk()
            ->assertJsonPath('data.title', 'Line one jam');
    }

    public function test_supervisor_of_another_tenant_sees_none_of_the_issues(): void
    {
        $this->actingAs($this->otherTenantSupervisor, 'sanctum')
            ->getJson('/api/v1/issues')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        $this->actingAs($this->otherTenantSupervisor, 'sanctum')
            ->getJson("/api/v1/issues/{$this->ownLineIssue->id}")
            ->assertForbidden();
    }

    public function test_supervisor_sees_every_issue_of_own_tenant(): void
    {
        $this->actingAs($this->supervisor, 'sanctum')
            ->getJson('/api/v1/issues')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_line_stats_are_limited_to_visible_lines(): void
    {
        $this->actingAs($this->operator, 'sanctum')
            ->getJson("/api/v1/issues/stats/line?line_id={$this->otherLineOrder->line_id}")
            ->assertForbidden();

        $this->actingAs($this->otherTenantSupervisor, 'sanctum')
            ->getJson("/api/v1/issues/stats/line?line_id={$this->ownLineOrder->line_id}")
            ->assertNotFound();

        $this->actingAs($this->operator, 'sanctum')
            ->getJson("/api/v1/issues/stats/line?line_id={$this->ownLineOrder->line_id}")
            ->assertOk();
    }

    // ── Reporting ─────────────────────────────────────────────────────────

    public function test_operator_cannot_report_on_an_order_of_another_line(): void
    {
        $this->actingAs($this->operator, 'sanctum')
            ->postJson('/api/v1/issues', [
                'work_order_id' => $this->otherLineOrder->id,
                'issue_type_id' => $this->ownLineIssue->issue_type_id,
                'title' => 'Not my line',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('issues', ['title' => 'Not my line']);
    }

    // ── Handling issues ───────────────────────────────────────────────────

    public function test_operator_cannot_handle_an_issue_even_on_own_line(): void
    {
        $issue = $this->ownLineIssue;

        $this->actingAs($this->operator, 'sanctum')
            ->postJson("/api/v1/issues/{$issue->id}/acknowledge")->assertForbidden();
        $this->actingAs($this->operator, 'sanctum')
            ->postJson("/api/v1/issues/{$issue->id}/resolve", ['resolution_notes' => 'x'])->assertForbidden();
        $this->actingAs($this->operator, 'sanctum')
            ->postJson("/api/v1/issues/{$issue->id}/close")->assertForbidden();
        $this->actingAs($this->operator, 'sanctum')
            ->putJson("/api/v1/issues/{$issue->id}/disposition", ['disposition' => 'use_as_is'])->assertForbidden();
        $this->actingAs($this->operator, 'sanctum')
            ->postJson("/api/v1/issues/{$issue->id}/actions", ['type' => 'corrective', 'title' => 'x'])->assertForbidden();
        $this->actingAs($this->operator, 'sanctum')
            ->patchJson("/api/v1/issues/{$issue->id}", ['title' => 'Renamed'])->assertForbidden();
        $this->actingAs($this->operator, 'sanctum')
            ->deleteJson("/api/v1/issues/{$issue->id}")->assertForbidden();

        $issue->refresh();
        $this->assertSame('OPEN', $issue->status);
        $this->assertSame('Line one jam', $issue->title);
        $this->assertDatabaseCount('issue_actions', 0);
    }

    public function test_operator_cannot_resolve_a_blocking_issue_of_another_line_to_unblock_its_order(): void
    {
        $this->actingAs($this->operator, 'sanctum')
            ->postJson("/api/v1/issues/{$this->otherLineIssue->id}/resolve", ['resolution_notes' => 'x'])
            ->assertForbidden();
        $this->actingAs($this->operator, 'sanctum')
            ->putJson("/api/v1/issues/{$this->otherLineIssue->id}/disposition", ['disposition' => 'use_as_is'])
            ->assertForbidden();

        $this->assertSame('ACKNOWLEDGED', $this->otherLineIssue->fresh()->status);
        $this->assertSame('BLOCKED', $this->otherLineOrder->fresh()->status);
    }

    public function test_supervisor_of_another_tenant_cannot_handle_the_issue(): void
    {
        $this->actingAs($this->otherTenantSupervisor, 'sanctum')
            ->postJson("/api/v1/issues/{$this->otherLineIssue->id}/resolve", ['resolution_notes' => 'x'])
            ->assertForbidden();
        $this->actingAs($this->otherTenantSupervisor, 'sanctum')
            ->putJson("/api/v1/issues/{$this->otherLineIssue->id}/disposition", ['disposition' => 'use_as_is'])
            ->assertForbidden();

        $this->assertSame('ACKNOWLEDGED', $this->otherLineIssue->fresh()->status);
    }

    public function test_operator_and_other_tenant_cannot_change_a_corrective_action(): void
    {
        $action = IssueAction::factory()->create(['issue_id' => $this->ownLineIssue->id, 'title' => 'Original']);

        $this->actingAs($this->operator, 'sanctum')
            ->putJson("/api/v1/issue-actions/{$action->id}", ['title' => 'Changed'])
            ->assertForbidden();
        $this->actingAs($this->otherTenantSupervisor, 'sanctum')
            ->putJson("/api/v1/issue-actions/{$action->id}", ['title' => 'Changed'])
            ->assertForbidden();

        $this->assertSame('Original', $action->fresh()->title);
    }

    public function test_supervisor_resolves_an_issue_of_own_tenant(): void
    {
        $this->actingAs($this->supervisor, 'sanctum')
            ->postJson("/api/v1/issues/{$this->otherLineIssue->id}/resolve", ['resolution_notes' => 'Cleaned'])
            ->assertOk();

        $this->assertSame('RESOLVED', $this->otherLineIssue->fresh()->status);
    }

    // ── Attachments ───────────────────────────────────────────────────────

    public function test_operator_cannot_reach_attachments_of_another_lines_issue(): void
    {
        $file = $this->attachTo('issue', $this->otherLineIssue->id, $this->supervisor);

        $this->actingAs($this->operator, 'sanctum')
            ->getJson("/api/v1/attachments?entity_type=issue&entity_id={$this->otherLineIssue->id}")
            ->assertForbidden();
        $this->actingAs($this->operator, 'sanctum')
            ->getJson("/api/v1/attachments/{$file->id}")
            ->assertForbidden();
        $this->actingAs($this->operator, 'sanctum')
            ->get("/api/v1/attachments/{$file->id}/download")
            ->assertForbidden();
        $this->actingAs($this->operator, 'sanctum')
            ->post('/api/v1/attachments', [
                'entity_type' => 'issue',
                'entity_id' => $this->otherLineIssue->id,
                'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->assertSame(1, Attachment::count());
    }

    public function test_other_tenant_cannot_download_or_delete_an_attachment(): void
    {
        $file = $this->attachTo('work_order', $this->ownLineOrder->id, $this->operator);

        $this->actingAs($this->otherTenantSupervisor, 'sanctum')
            ->get("/api/v1/attachments/{$file->id}/download")
            ->assertForbidden();
        $this->actingAs($this->otherTenantSupervisor, 'sanctum')
            ->deleteJson("/api/v1/attachments/{$file->id}")
            ->assertForbidden();

        $this->assertNotSoftDeleted($file);
    }

    public function test_batch_attachments_follow_the_batch_work_order(): void
    {
        $batch = \App\Models\Batch::factory()->create(['work_order_id' => $this->otherLineOrder->id]);
        $this->attachTo('batch', $batch->id, $this->supervisor);

        $this->actingAs($this->operator, 'sanctum')
            ->getJson("/api/v1/attachments?entity_type=batch&entity_id={$batch->id}")
            ->assertForbidden();
        $this->actingAs($this->supervisor, 'sanctum')
            ->getJson("/api/v1/attachments?entity_type=batch&entity_id={$batch->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_maintenance_event_attachments_follow_the_event_line(): void
    {
        $event = MaintenanceEvent::create([
            'title' => 'Line two service',
            'line_id' => $this->otherLineOrder->line_id,
        ]);
        $file = $this->attachTo('maintenance_event', $event->id, $this->supervisor);

        $this->actingAs($this->operator, 'sanctum')
            ->get("/api/v1/attachments/{$file->id}/download")
            ->assertForbidden();
        $this->actingAs($this->otherTenantSupervisor, 'sanctum')
            ->get("/api/v1/attachments/{$file->id}/download")
            ->assertForbidden();
        $this->actingAs($this->supervisor, 'sanctum')
            ->get("/api/v1/attachments/{$file->id}/download")
            ->assertOk();
    }

    public function test_attachment_on_a_missing_record_is_refused(): void
    {
        $this->actingAs($this->supervisor, 'sanctum')
            ->getJson('/api/v1/attachments?entity_type=issue&entity_id=999999')
            ->assertForbidden();
    }

    public function test_operator_reads_and_downloads_attachments_of_own_lines_issue(): void
    {
        $file = $this->attachTo('issue', $this->ownLineIssue->id, $this->supervisor);

        $this->actingAs($this->operator, 'sanctum')
            ->getJson("/api/v1/attachments?entity_type=issue&entity_id={$this->ownLineIssue->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->actingAs($this->operator, 'sanctum')
            ->get("/api/v1/attachments/{$file->id}/download")
            ->assertOk();
    }
}
