<?php

namespace Tests\Feature\Web;

use App\Models\User;
use App\Support\InspectionPermissions;
use App\Support\RecipeVisibility;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The recipe permission (#344) in Settings → Access: every role holds it after
 * the upgrade, an admin can take it from a role, and that survives the reseed
 * every container start runs.
 */
class RecipePermissionAccessTest extends TestCase
{
    use RefreshDatabase;

    private function reseed(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_every_role_reads_the_recipe_after_the_upgrade(): void
    {
        $this->reseed();

        foreach (['Admin', 'Supervisor', 'Operator'] as $role) {
            $this->assertTrue(Role::findByName($role, 'web')->hasPermissionTo(RecipeVisibility::PERMISSION), $role);
        }
    }

    public function test_taking_it_from_operators_in_settings_survives_the_reseed(): void
    {
        $this->reseed();
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $this->actingAs($admin)->get('/settings/access')
            ->assertInertia(fn (Assert $page) => $page
                ->where('grants', fn ($grants) => collect($grants)->contains(fn ($g) => $g['key'] === RecipeVisibility::PERMISSION && $g['group'] === 'recipe'))
                ->where('grantMatrix.Operator', fn ($granted) => collect($granted)->contains(RecipeVisibility::PERMISSION)));

        // Operators keep the inspector right, lose the recipe.
        $this->actingAs($admin)->post('/settings/access', [
            'access' => ['Operator' => []],
            'grants' => ['Operator' => [InspectionPermissions::PERFORM]],
        ])->assertSessionHasNoErrors();
        $this->reseed();

        $operator = Role::findByName('Operator', 'web');
        $this->assertFalse($operator->hasPermissionTo(RecipeVisibility::PERMISSION));
        $this->assertTrue($operator->hasPermissionTo(InspectionPermissions::PERFORM));
        $this->assertTrue(Role::findByName('Supervisor', 'web')->hasPermissionTo(RecipeVisibility::PERMISSION));
    }

    public function test_a_custom_role_keeps_the_recipe_after_the_upgrade(): void
    {
        $this->reseed();
        \Spatie\Permission\Models\Permission::where('name', RecipeVisibility::PERMISSION)->delete();
        $packer = Role::create(['name' => 'Packer', 'guard_name' => 'web']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->reseed(); // the upgrade: the permission appears for the first time

        $this->assertTrue($packer->fresh()->hasPermissionTo(RecipeVisibility::PERMISSION));
    }

    public function test_ticking_the_permission_before_it_exists_hides_nothing_from_the_other_roles(): void
    {
        $this->reseed();
        \Spatie\Permission\Models\Permission::where('name', RecipeVisibility::PERMISSION)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $this->actingAs($admin)->post('/settings/access', [
            'access' => ['Operator' => []],
            'grants' => ['Operator' => [RecipeVisibility::PERMISSION]],
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Role::findByName('Supervisor', 'web')->hasPermissionTo(RecipeVisibility::PERMISSION));
        $this->assertTrue(Role::findByName('Operator', 'web')->hasPermissionTo(RecipeVisibility::PERMISSION));
    }

    public function test_before_it_exists_the_matrix_shows_it_held_and_an_empty_list_takes_it_away(): void
    {
        $this->reseed();
        \Spatie\Permission\Models\Permission::where('name', RecipeVisibility::PERMISSION)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        // Every role reads recipes until the permission exists, and the page says so.
        $this->actingAs($admin)->get('/settings/access')
            ->assertInertia(fn (Assert $page) => $page
                ->where('grantMatrix.Operator', fn ($granted) => collect($granted)->contains(RecipeVisibility::PERMISSION))
                ->where('grantMatrix.Supervisor', fn ($granted) => collect($granted)->contains(RecipeVisibility::PERMISSION)));

        $this->actingAs($admin)->post('/settings/access', [
            'access' => ['Operator' => []],
            'grants' => ['Operator' => []],
        ])->assertSessionHasNoErrors();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertFalse(Role::findByName('Operator', 'web')->hasPermissionTo(RecipeVisibility::PERMISSION));
        $this->assertTrue(Role::findByName('Supervisor', 'web')->hasPermissionTo(RecipeVisibility::PERMISSION));
    }

    public function test_an_unknown_grant_is_refused(): void
    {
        $this->reseed();
        $admin = User::factory()->create();
        $admin->assignRole('Admin');

        $this->actingAs($admin)->post('/settings/access', [
            'access' => ['Operator' => []],
            'grants' => ['Operator' => ['recipe.edit']],
        ])->assertSessionHasErrors();
    }
}
