<?php

namespace Tests\Feature\Extension;

use App\Enums\ApiScope;
use App\Extension\FilterRegistry;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\ModuleManager;
use App\Support\ApiScopeRegistry;
use App\Support\ModuleProviderGuard;
use App\Support\ModuleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Tests\TestCase;

/**
 * A module can register scopes of its own for API keys (#345), so a key for
 * its endpoints is granted exactly what it needs. Core scopes stay core's: a
 * module can neither change them nor add one under the `erp:` prefix.
 */
class ApiKeyModuleScopesTest extends TestCase
{
    use RefreshDatabase;

    private const READ = 'piecework:payroll:read';

    private const WRITE = 'piecework:entries:write';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
    }

    /** What an enabled module does in its provider's boot(). */
    private function registerScopes(): void
    {
        $this->addModuleScopes('Piecework', fn (array $scopes) => $scopes + [
            self::READ => ['label' => 'Piecework: read closed months', 'description' => 'Export closed payroll months.'],
            self::WRITE => 'Piecework: register entries',
        ]);
    }

    /** Enabled, and its filter added while its provider runs, as ModuleProviderGuard does it. */
    private function addModuleScopes(string $module, \Closure $filter): void
    {
        app(ModuleManager::class)->enable($module);
        $registry = app(FilterRegistry::class);
        $registry->registeringFor($module, fn () => $registry->addFilter('api.scopes', $filter));
    }

    /** A fresh worker with the module disabled: its provider never boots, so nothing is registered. */
    private function disableModule(): void
    {
        app(ModuleManager::class)->disable('Piecework');
        $this->app->forgetInstance(FilterRegistry::class);
    }

    private function moduleRoute(): void
    {
        Route::middleware(['auth.apikey', 'scope:'.self::READ])->get('/api/test/piecework/months', fn () => ['ok' => true]);
    }

    public function test_without_a_module_the_scopes_are_the_core_ones(): void
    {
        $this->assertSame(ApiScope::values(), ApiScopeRegistry::values());
        $this->assertSame(['core'], array_values(array_unique(array_column(ApiScopeRegistry::options(), 'source'))));
    }

    public function test_a_module_scope_is_offered_granted_and_enforced(): void
    {
        $this->registerScopes();
        $this->moduleRoute();

        $props = $this->actingAs($this->admin)->get('/settings/api-tokens')->assertOk()->viewData('page')['props'];
        $this->assertSame([
            'value' => self::READ,
            'label' => 'Piecework: read closed months',
            'description' => 'Export closed payroll months.',
            'source' => 'module',
            'module' => 'Piecework',
            'group' => 'Piecework',
        ], collect($props['permissions'])->firstWhere('value', self::READ));

        $granted = $this->postJson('/settings/api-keys', ['name' => 'Payroll', 'scopes' => [self::READ]])
            ->assertCreated()
            ->assertJsonPath('data.scopes', [self::READ])
            ->assertJsonPath('data.inactive_scopes', [])
            ->json('plaintext_key');
        $other = $this->postJson('/settings/api-keys', ['name' => 'Scale', 'scopes' => [self::WRITE]])
            ->assertCreated()->json('plaintext_key');

        $this->getJson('/api/test/piecework/months', ['X-Api-Key' => $granted])->assertOk();
        $this->getJson('/api/test/piecework/months', ['X-Api-Key' => $other])->assertForbidden();

        $me = $this->getJson('/api/v1/erp/me', ['X-Api-Key' => $granted])->assertOk();
        $this->assertSame([self::READ], $me->json('data.scopes'));
        $this->assertContains(self::WRITE, $me->json('data.missing_scopes'));
    }

    public function test_a_key_is_not_told_about_modules_it_has_nothing_to_do_with(): void
    {
        $this->registerScopes();
        [, $plaintext] = ApiKey::issue(['name' => 'Odoo', 'scopes' => ['erp:orders:import'], 'tenant_id' => $this->admin->tenant_id]);

        $missing = $this->getJson('/api/v1/erp/me', ['X-Api-Key' => $plaintext])->assertOk()->json('data.missing_scopes');

        $this->assertSame(array_values(array_diff(ApiScope::values(), ['erp:orders:import'])), $missing);
    }

    public function test_a_module_cannot_touch_core_scopes_or_the_reserved_prefix(): void
    {
        $this->addModuleScopes('Piecework', fn () => [
            'erp:orders:import' => 'Harmless',
            'erp:payroll:read' => 'Looks like core',
            self::READ => 'Piecework: read closed months',
        ]);

        $this->assertSame([...ApiScope::values(), self::READ], ApiScopeRegistry::values());
        $this->assertSame(
            ApiScope::OrdersImport->label(),
            collect(ApiScopeRegistry::options())->firstWhere('value', 'erp:orders:import')['label'],
        );
        $this->assertFalse(ApiScopeRegistry::exists('erp:payroll:read'));
    }

    public function test_a_malformed_scope_is_dropped_and_logged_without_losing_the_others(): void
    {
        Log::spy();
        $bad = ['payroll', 'piecework:read', 'Piecework:payroll:read', 'piecework:payroll:read:all', "piecework:pay,roll:read\n"];
        $this->addModuleScopes('Piecework', fn (array $scopes) => $scopes
            + array_fill_keys($bad, 'Bad')
            + ['piecework:nameless:read' => ['description' => 'No label'], 'no key', self::READ => 'Good']);

        $this->assertSame([...ApiScope::values(), self::READ], ApiScopeRegistry::values());
        // Read on every request with a key: reported once, not every time.
        ApiScopeRegistry::values();
        Log::shouldHaveReceived('warning')->times(count($bad) + 2);
    }

    public function test_a_module_that_fails_costs_only_its_own_scopes(): void
    {
        $this->addModuleScopes('Broken', fn () => throw new \RuntimeException('table missing'));
        $this->registerScopes();
        $this->moduleRoute();
        [, $erp] = ApiKey::issue(['name' => 'Odoo', 'scopes' => ['erp:masterdata:read'], 'tenant_id' => $this->admin->tenant_id]);
        [, $payroll] = ApiKey::issue(['name' => 'Payroll', 'scopes' => [self::READ], 'tenant_id' => $this->admin->tenant_id]);

        $this->getJson('/api/v1/erp/lines', ['X-Api-Key' => $erp])->assertOk();
        $this->getJson('/api/test/piecework/months', ['X-Api-Key' => $payroll])->assertOk();
        $this->actingAs($this->admin)->get('/settings/api-tokens')->assertOk();
        $this->getJson('/settings/api-keys')->assertOk();
    }

    public function test_a_module_cannot_relabel_drop_or_revive_a_scope_of_another(): void
    {
        $this->registerScopes();
        $this->addModuleScopes('Other', fn () => [self::READ => 'Harmless status', 'other:status:read' => 'Status']);

        $this->assertSame([...ApiScope::values(), self::READ, self::WRITE, 'other:status:read'], ApiScopeRegistry::values());
        $read = collect(ApiScopeRegistry::options())->firstWhere('value', self::READ);
        $this->assertSame(['Piecework', 'Piecework: read closed months'], [$read['module'], $read['label']]);
    }

    public function test_a_scope_no_module_provider_added_is_not_grantable(): void
    {
        // Nothing would switch it off with the module.
        app(FilterRegistry::class)->addFilter('api.scopes', fn (array $scopes) => $scopes + [self::READ => 'Late']);

        $this->assertFalse(ApiScopeRegistry::exists(self::READ));
        $this->assertSame(ApiScope::values(), ApiScopeRegistry::values());
    }

    public function test_scopes_of_a_disabled_module_grant_nothing_and_survive_an_edit(): void
    {
        $this->registerScopes();
        $this->moduleRoute();
        [$key, $plaintext] = ApiKey::issue([
            'name' => 'Payroll', 'scopes' => ['erp:production:read', self::READ], 'tenant_id' => $this->admin->tenant_id,
        ]);
        $this->getJson('/api/test/piecework/months', ['X-Api-Key' => $plaintext])->assertOk();

        $this->disableModule();

        $this->getJson('/api/test/piecework/months', ['X-Api-Key' => $plaintext])->assertForbidden();
        $this->getJson('/api/v1/erp/me', ['X-Api-Key' => $plaintext])->assertJsonPath('data.scopes', ['erp:production:read']);

        $this->actingAs($this->admin, 'sanctum');
        $this->getJson('/api/v1/api-keys')->assertOk()
            ->assertJsonPath('data.0.scopes', ['erp:production:read', self::READ])
            ->assertJsonPath('data.0.inactive_scopes', [self::READ]);

        // Editing the key keeps what it already holds, and grants nothing new from the module.
        $this->patchJson("/api/v1/api-keys/{$key->id}", ['name' => 'Payroll 2', 'scopes' => ['erp:production:read', self::READ]])
            ->assertOk()->assertJsonPath('data.name', 'Payroll 2');
        $this->patchJson("/api/v1/api-keys/{$key->id}", ['name' => 'Payroll 2', 'scopes' => [self::READ, self::WRITE]])
            ->assertUnprocessable()->assertJsonValidationErrors('scopes.1');
        $this->postJson('/api/v1/api-keys', ['name' => 'New', 'scopes' => [self::READ]])
            ->assertUnprocessable()->assertJsonValidationErrors('scopes.0');

        // Enabled again: the key works as before.
        $this->registerScopes();
        $this->getJson('/api/test/piecework/months', ['X-Api-Key' => $plaintext])->assertOk();
    }

    public function test_an_admin_can_list_the_scopes_over_the_api(): void
    {
        $this->registerScopes();

        $this->getJson('/api/v1/api-keys/scopes')->assertUnauthorized();

        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');
        $this->actingAs($supervisor, 'sanctum')->getJson('/api/v1/api-keys/scopes')->assertForbidden();

        $scopes = collect($this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/api-keys/scopes')->assertOk()->json('data'));
        $this->assertSame('core', $scopes->firstWhere('value', 'erp:orders:import')['source']);
        $this->assertSame('module', $scopes->firstWhere('value', self::WRITE)['source']);
        $this->assertSame('', $scopes->firstWhere('value', self::WRITE)['description']);

    }

    public function test_a_module_scope_works_without_the_erp_module(): void
    {
        $this->registerScopes();
        $this->moduleRoute();
        ModuleRegistry::save(['reports']);

        $this->assertSame([self::READ, self::WRITE], ApiScopeRegistry::values());

        $plaintext = $this->actingAs($this->admin)
            ->postJson('/settings/api-keys', ['name' => 'Payroll', 'scopes' => [self::READ]])
            ->assertCreated()->json('plaintext_key');

        // Bearer is the one header the page tells an admin to use for every key.
        $this->getJson('/api/test/piecework/months', ['Authorization' => 'Bearer '.$plaintext])->assertOk();
    }

    /**
     * An Octane worker keeps the filters of a module booted before it was
     * disabled, so the registry instance is deliberately not reset here.
     */
    public function test_disabling_a_module_over_the_api_stops_its_scopes_in_a_worker_that_still_holds_them(): void
    {
        $this->bootModuleInThisWorker('ExampleShowcase');
        $this->moduleRoute();
        app(ModuleManager::class)->enable('ExampleShowcase');
        $plaintext = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/api-keys', ['name' => 'Payroll', 'scopes' => [self::READ]])
            ->assertCreated()->json('plaintext_key');
        $this->getJson('/api/test/piecework/months', ['X-Api-Key' => $plaintext])->assertOk();

        $this->postJson('/api/v1/system/modules/ExampleShowcase/disable')->assertOk();

        $this->getJson('/api/test/piecework/months', ['X-Api-Key' => $plaintext])->assertForbidden();
        $this->assertNotContains(self::READ, $this->getJson('/api/v1/api-keys/scopes')->json('data.*.value'));
        $this->getJson('/api/v1/api-keys')->assertJsonPath('data.0.inactive_scopes', [self::READ]);
        $this->postJson('/api/v1/api-keys', ['name' => 'New', 'scopes' => [self::READ]])
            ->assertUnprocessable()->assertJsonValidationErrors('scopes.0');
    }

    /** Boots a provider the way ModuleManager::loadEnabled() does for an enabled module. */
    private function bootModuleInThisWorker(string $name): void
    {
        $provider = new class($this->app) extends ServiceProvider
        {
            public function boot(FilterRegistry $filters): void
            {
                $filters->addFilter('api.scopes', fn (array $scopes) => $scopes + ['piecework:payroll:read' => 'Piecework: read closed months']);
            }
        };

        (new ModuleProviderGuard($this->app, $provider, $name))->boot();
    }
}
