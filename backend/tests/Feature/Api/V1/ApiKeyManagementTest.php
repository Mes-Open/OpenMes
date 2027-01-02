<?php

namespace Tests\Feature\Api\V1;

use App\Models\ApiKey;
use App\Models\IntegrationConfig;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Webhook;
use App\Support\ModuleRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ApiKeyManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('Admin', 'web');
        $tenant = Tenant::create(['name' => 'Admin Tenant']);
        $this->admin = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->admin->assignRole('Admin');
    }

    public function test_store_returns_the_plaintext_key_exactly_once(): void
    {
        $response = $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/api-keys', [
            'name' => 'SAP prod',
            'scopes' => ['erp:orders:import', 'erp:production:read'],
        ]);

        $response->assertCreated();
        $plaintext = $response->json('plaintext_key');
        $this->assertNotNull($plaintext);
        $this->assertStringStartsWith(ApiKey::PREFIX, $plaintext);

        // The stored row keeps only the hash; the secret is never persisted.
        $this->assertDatabaseHas('api_keys', [
            'name' => 'SAP prod',
            'tenant_id' => $this->admin->tenant_id,
            'key_hash' => ApiKey::hashSecret($plaintext),
        ]);
        $this->assertDatabaseMissing('api_keys', ['key_hash' => $plaintext]);
    }

    public function test_index_never_exposes_hash_or_plaintext(): void
    {
        ApiKey::issue([
            'name' => 'listed',
            'scopes' => ['erp:production:read'],
            'tenant_id' => $this->admin->tenant_id,
        ]);

        $response = $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/api-keys');

        $response->assertOk();
        $row = $response->json('data.0');
        $this->assertArrayNotHasKey('key_hash', $row);
        $this->assertArrayNotHasKey('plaintext_key', $row);
        $this->assertArrayHasKey('key_prefix', $row);
    }

    public function test_store_validates_scopes(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/api-keys', ['name' => 'bad', 'scopes' => ['not-a-scope']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('scopes.0');
    }

    public function test_store_accepts_the_masterdata_read_scope(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/api-keys', [
                'name' => 'Odoo',
                'scopes' => ['erp:masterdata:read', 'erp:production:read'],
            ])
            ->assertCreated()
            ->assertJsonPath('data.scopes', ['erp:masterdata:read', 'erp:production:read']);

        $this->assertSame(
            ['erp:masterdata:read', 'erp:production:read'],
            ApiKey::where('name', 'Odoo')->firstOrFail()->scopes,
        );
    }

    public function test_guest_cannot_manage_keys(): void
    {
        $this->getJson('/api/v1/api-keys')->assertStatus(401);
    }

    public function test_non_admin_cannot_manage_keys(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/api-keys')
            ->assertStatus(403);
    }

    public function test_keys_are_managed_without_the_erp_module_but_its_scopes_are_not_grantable(): void
    {
        ModuleRegistry::save(['reports']); // enabled set without 'erp'

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/api-keys')->assertOk();
        $this->getJson('/api/v1/api-keys/scopes')->assertOk()->assertJsonPath('data', []);
        $this->postJson('/api/v1/api-keys', ['name' => 'x', 'scopes' => ['erp:orders:import']])
            ->assertUnprocessable()->assertJsonValidationErrors('scopes.0');
    }

    // ── Key lifecycle → owned webhooks (T2a) ─────────────────────────────

    /** @return array{0: ApiKey, 1: Webhook, 2: Webhook, 3: Webhook} key, its hook, another key's hook, an admin hook */
    private function keyWithWebhooks(): array
    {
        $tenantId = $this->admin->tenant_id;
        $key = ApiKey::factory()->create(['tenant_id' => $tenantId]);
        $otherKey = ApiKey::factory()->create(['tenant_id' => $tenantId]);

        return [
            $key,
            Webhook::factory()->create(['tenant_id' => $tenantId, 'api_key_id' => $key->id]),
            Webhook::factory()->create(['tenant_id' => $tenantId, 'api_key_id' => $otherKey->id]),
            Webhook::factory()->create(['tenant_id' => $tenantId, 'api_key_id' => null]),
        ];
    }

    public function test_toggling_a_key_off_deactivates_only_its_webhooks(): void
    {
        [$key, $own, $foreign, $admin] = $this->keyWithWebhooks();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/api-keys/{$key->id}/toggle-active")
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertFalse($own->fresh()->is_active);
        $this->assertTrue($foreign->fresh()->is_active);
        $this->assertTrue($admin->fresh()->is_active);
    }

    public function test_patching_a_key_inactive_deactivates_its_webhooks(): void
    {
        [$key, $own] = $this->keyWithWebhooks();

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/api-keys/{$key->id}", [
                'name' => $key->name,
                'scopes' => $key->scopes,
                'is_active' => false,
            ])
            ->assertOk();

        $this->assertFalse($own->fresh()->is_active);
    }

    public function test_deleting_a_key_deactivates_but_keeps_its_webhooks(): void
    {
        [$key, $own, $foreign] = $this->keyWithWebhooks();

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/api-keys/{$key->id}")
            ->assertNoContent();

        $this->assertSoftDeleted('api_keys', ['id' => $key->id]);
        $own->refresh();
        $this->assertFalse($own->is_active);
        $this->assertNull($own->deleted_at);
        $this->assertTrue($foreign->fresh()->is_active);
    }

    public function test_reactivating_a_key_does_not_reactivate_its_webhooks(): void
    {
        [$key, $own] = $this->keyWithWebhooks();

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/v1/api-keys/{$key->id}/toggle-active")->assertOk();
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/api-keys/{$key->id}/toggle-active")
            ->assertJsonPath('data.is_active', true);

        $this->assertFalse($own->fresh()->is_active);
    }

    public function test_store_accepts_the_webhooks_manage_scope(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/api-keys', ['name' => 'Odoo', 'scopes' => ['erp:webhooks:manage']])
            ->assertCreated()
            ->assertJsonPath('data.scopes', ['erp:webhooks:manage']);
    }

    public function test_an_integration_of_another_tenant_cannot_be_linked(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        $own = IntegrationConfig::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $foreign = IntegrationConfig::factory()->create(['tenant_id' => Tenant::create(['name' => 'Other'])->id]);
        $body = ['name' => 'Odoo', 'scopes' => ['erp:orders:import']];

        $this->postJson('/api/v1/api-keys', $body + ['integration_config_id' => $foreign->id])
            ->assertUnprocessable()->assertJsonValidationErrors('integration_config_id');
        $this->postJson('/api/v1/api-keys', $body + ['integration_config_id' => $own->id])->assertCreated();
    }

    public function test_scopes_and_addresses_must_be_plain_lists(): void
    {
        // Stored as sent, an object would break every screen that lists them.
        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/api-keys', [
            'name' => 'Odoo',
            'scopes' => ['a' => 'erp:orders:import'],
            'ip_allowlist' => ['office' => '10.0.0.1'],
        ])->assertUnprocessable()->assertJsonValidationErrors(['scopes', 'ip_allowlist']);
    }

    public function test_an_unknown_scope_is_refused_in_words_an_admin_understands(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/api-keys', ['name' => 'Odoo', 'scopes' => ['erp:everything']])
            ->assertUnprocessable()
            ->assertJsonPath('errors', ['scopes.0' => ['The selected permission is invalid.']]);
    }
}
