<?php

namespace Tests\Feature\Extension;

use App\Extension\HookRegistry;
use App\Models\ProcessTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A module may replace the routing graph of a process template: display hook
 * `display.admin.process_templates.graph`, asked with the process.
 */
class ProcessTemplateGraphHookTest extends TestCase
{
    use RefreshDatabase;

    private const HOOK = 'display.admin.process_templates.graph';

    private User $admin;

    private ProcessTemplate $process;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('Admin');
        $this->admin = User::factory()->create(['force_password_change' => false]);
        $this->admin->assignRole('Admin');
        $this->process = ProcessTemplate::factory()->create();
    }

    /** @return array<string, mixed> */
    private function hooks(): array
    {
        // Not via assertInertia's dot paths: hook names contain dots.
        return $this->actingAs($this->admin)
            ->get(route('admin.product-types.process-templates.show', [$this->process->product_type_id, $this->process]))
            ->assertOk()->viewData('page')['props']['hooks'];
    }

    public function test_a_community_install_contributes_nothing(): void
    {
        $this->assertSame([], $this->hooks());
    }

    public function test_a_module_contributes_a_component_for_the_process_shown(): void
    {
        app(HookRegistry::class)->listen(self::HOOK, fn (array $context) => [
            'component' => 'ext:Example/Graph',
            'props' => ['process' => $context['processTemplate']->id],
        ]);

        $this->assertSame(
            [['component' => 'ext:Example/Graph', 'props' => ['process' => $this->process->id]]],
            $this->hooks()[self::HOOK],
        );
    }

    public function test_the_page_still_opens_when_a_module_fails(): void
    {
        app(HookRegistry::class)->listen(self::HOOK, fn () => throw new \RuntimeException('broken'));

        $this->assertSame([], $this->hooks());
    }
}
