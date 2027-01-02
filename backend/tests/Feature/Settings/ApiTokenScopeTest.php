<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Settings → API Keys: a key that acts as its creator is made with an explicit
 * access — full, read-only, or scoped to the machine gateway, which is what the
 * OPC UA sidecar should run with.
 */
class ApiTokenScopeTest extends TestCase
{
    use RefreshDatabase;

    private function userWithRole(string $role): User
    {
        foreach (['Admin', 'Supervisor', 'Operator'] as $name) {
            Role::findOrCreate($name, 'web');
        }

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    public function test_admin_creates_a_machine_gateway_token(): void
    {
        $admin = $this->userWithRole('Admin');

        $created = $this->actingAs($admin)
            ->postJson('/settings/api-tokens', ['name' => 'OPC UA gateway', 'scope' => 'machine-gateway'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'OPC UA gateway')
            ->assertJsonPath('data.scope', 'machine-gateway')
            ->assertJsonPath('data.acts_as', $admin->name);

        $token = $admin->tokens()->sole();
        $this->assertSame(['machine-gateway'], $token->abilities);
        $this->assertTrue($token->is(PersonalAccessToken::findToken($created->json('plaintext_key'))));
    }

    public function test_full_access_has_to_be_asked_for(): void
    {
        $admin = $this->userWithRole('Admin');

        $this->actingAs($admin)
            ->postJson('/settings/api-tokens', ['name' => 'ERP'])
            ->assertUnprocessable()->assertJsonValidationErrors('scope');
        $this->assertSame(0, $admin->tokens()->count());

        $this->postJson('/settings/api-tokens', ['name' => 'ERP', 'scope' => 'full'])->assertCreated();
        $this->assertSame(['*'], $admin->tokens()->sole()->abilities);
    }

    public function test_unknown_scope_is_rejected(): void
    {
        $admin = $this->userWithRole('Admin');

        $this->actingAs($admin)
            ->postJson('/settings/api-tokens', ['name' => 'X', 'scope' => 'root'])
            ->assertUnprocessable()->assertJsonValidationErrors('scope');

        $this->assertSame(0, $admin->tokens()->count());
    }

    public function test_name_is_required(): void
    {
        $admin = $this->userWithRole('Admin');

        $this->actingAs($admin)
            ->postJson('/settings/api-tokens', ['scope' => 'machine-gateway'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_non_admin_cannot_create_a_token(): void
    {
        $operator = $this->userWithRole('Operator');

        $this->actingAs($operator)
            ->post('/settings/api-tokens', ['name' => 'X', 'scope' => 'machine-gateway'])
            ->assertForbidden();

        $this->assertSame(0, $operator->tokens()->count());
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->post('/settings/api-tokens', ['name' => 'X'])->assertRedirect('/login');
    }

    public function test_token_list_shows_the_scope(): void
    {
        $admin = $this->userWithRole('Admin');
        $admin->createToken('gateway', ['machine-gateway']);

        $this->actingAs($admin)
            ->get('/settings/api-tokens')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('tokens.0.scope', 'machine-gateway')
                ->has('scopes', 3));
    }
}
