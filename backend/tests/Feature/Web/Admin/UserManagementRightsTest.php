<?php

namespace Tests\Feature\Web\Admin;

use App\Models\User;
use App\Models\Worker;
use App\Models\Workstation;
use App\Support\InspectionPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The Admin tab can be granted to someone who is not an administrator. They
 * must not be able to hand out, or take over, rights they do not hold.
 */
class UserManagementRightsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** A supervisor who was given the Admin tab. */
    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create()->assignRole('Admin');
        $this->editor = User::factory()->create()->assignRole('Supervisor');
        $this->editor->givePermissionTo('tab:admin');
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_replace([
            'account_type' => 'user', 'name' => 'New Person', 'username' => 'newperson',
            'email' => 'new@example.test', 'role' => 'Operator',
            'password' => 'StrongPass123!', 'password_confirmation' => 'StrongPass123!',
        ], $overrides);
    }

    private function update(User $as, User $account, array $overrides = [])
    {
        return $this->actingAs($as)->put(route('admin.users.update', $account), array_replace([
            'account_type' => 'user', 'name' => $account->name, 'username' => $account->username,
            'email' => $account->email, 'role' => $account->roles()->value('name'),
        ], $overrides));
    }

    public function test_nobody_but_an_admin_makes_themselves_or_anyone_else_an_admin(): void
    {
        $colleague = User::factory()->create()->assignRole('Operator');

        $this->update($this->editor, $this->editor, ['role' => 'Admin'])->assertSessionHasErrors('role');
        $this->update($this->editor, $colleague, ['role' => 'Admin'])->assertSessionHasErrors('role');
        $this->actingAs($this->editor)->post(route('admin.users.store'), $this->payload(['role' => 'Admin']))->assertSessionHasErrors('role');

        $this->assertFalse($this->editor->fresh()->hasRole('Admin'));
        $this->assertFalse($colleague->fresh()->hasRole('Admin'));
        $this->assertDatabaseMissing('users', ['username' => 'newperson']);
    }

    public function test_an_administrators_account_cannot_be_taken_over(): void
    {
        $password = $this->admin->password;

        $this->update($this->editor, $this->admin, ['password' => 'Taken0ver123!', 'password_confirmation' => 'Taken0ver123!', 'email' => 'mine@example.test'])
            ->assertForbidden();
        $this->actingAs($this->editor)->get(route('admin.users.edit', $this->admin))
            ->assertRedirect(route('admin.users.index'))->assertSessionHas('error');
        $this->actingAs($this->editor)->delete(route('admin.users.destroy', $this->admin))->assertSessionHas('error');

        $this->assertSame($password, $this->admin->fresh()->password);
        $this->assertNotSame('mine@example.test', $this->admin->fresh()->email);
        $this->assertNotSoftDeleted($this->admin);
    }

    public function test_a_role_or_account_with_more_rights_is_out_of_reach(): void
    {
        $planner = Role::create(['name' => 'Planner', 'guard_name' => 'web']);
        $planner->givePermissionTo('view work orders', 'manage system settings');
        $account = User::factory()->create(['worker_id' => Worker::factory()->create()->id])->assignRole('Planner');

        $this->actingAs($this->editor)->post(route('admin.users.store'), $this->payload(['role' => 'Planner']))->assertSessionHasErrors('role');
        $this->update($this->editor, $account, ['password' => 'Taken0ver123!', 'password_confirmation' => 'Taken0ver123!'])->assertForbidden();
        $this->actingAs($this->editor)->delete(route('admin.users.worker.unlink', $account))->assertSessionHas('error');

        $this->assertDatabaseMissing('users', ['username' => 'newperson']);
        $this->assertFalse(Hash::check('Taken0ver123!', $account->fresh()->password));
        $this->assertNotNull($account->fresh()->worker_id);
    }

    public function test_a_right_held_directly_also_protects_an_account(): void
    {
        $colleague = User::factory()->create()->assignRole('Operator');
        $colleague->givePermissionTo('manage system settings');

        $this->update($this->editor, $colleague, ['name' => 'Changed'])->assertForbidden();
    }

    public function test_nobody_but_an_admin_changes_their_own_role(): void
    {
        $station = Workstation::factory()->create(['line_id' => \App\Models\Line::factory()]);

        $this->update($this->editor, $this->editor, ['role' => 'Operator'])->assertSessionHasErrors('role');
        $this->update($this->editor, $this->editor, ['account_type' => 'workstation', 'workstation_id' => $station->id])
            ->assertSessionHasErrors('account_type');
        $this->assertTrue($this->editor->fresh()->hasRole('Supervisor'));

        // Their own details they can still change.
        $this->update($this->editor, $this->editor, ['name' => 'Renamed Editor'])->assertSessionHasNoErrors();
        $this->assertSame('Renamed Editor', $this->editor->fresh()->name);
    }

    public function test_only_a_permission_the_editor_holds_can_be_granted(): void
    {
        $permission = InspectionPermissions::ALL[0];
        Role::findByName('Supervisor')->revokePermissionTo(InspectionPermissions::ALL);
        $this->app[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        $this->actingAs($this->editor->fresh())->post(route('admin.users.store'), $this->payload(['permissions' => [$permission]]))
            ->assertSessionHasErrors('permissions.0');
        $this->assertDatabaseMissing('users', ['username' => 'newperson']);

        $this->editor->givePermissionTo(Permission::findByName($permission));
        $this->actingAs($this->editor->fresh())->post(route('admin.users.store'), $this->payload(['permissions' => [$permission]]))
            ->assertSessionHasNoErrors();
        $this->assertTrue(User::where('username', 'newperson')->firstOrFail()->hasDirectPermission($permission));
    }

    public function test_accounts_within_the_editors_rights_are_managed_as_before(): void
    {
        $station = Workstation::factory()->create(['line_id' => \App\Models\Line::factory()]);
        $this->actingAs($this->editor)->post(route('admin.users.store'), $this->payload())->assertSessionHasNoErrors();
        $this->actingAs($this->editor)->post(route('admin.users.store'), $this->payload([
            'account_type' => 'workstation', 'workstation_id' => $station->id, 'role' => null,
            'username' => 'bench', 'email' => 'bench@example.test',
        ]))->assertSessionHasNoErrors();

        $operator = User::where('username', 'newperson')->firstOrFail();
        $this->update($this->editor, $operator, ['role' => 'Supervisor', 'password' => 'Another123!x', 'password_confirmation' => 'Another123!x'])
            ->assertSessionHasNoErrors();
        $this->assertTrue($operator->fresh()->hasRole('Supervisor'));
        $this->assertTrue(Hash::check('Another123!x', $operator->fresh()->password));

        $this->actingAs($this->editor)->delete(route('admin.users.destroy', $operator))->assertSessionHas('success');
        $this->assertSoftDeleted($operator);
        $this->assertTrue(User::where('username', 'bench')->firstOrFail()->hasRole('Operator'));
    }

    public function test_the_form_offers_only_what_can_be_given(): void
    {
        Role::create(['name' => 'Planner', 'guard_name' => 'web'])->givePermissionTo('manage system settings');
        $operator = User::factory()->create()->assignRole('Operator');

        $roles = fn (User $as, User $account) => $this->actingAs($as)->get(route('admin.users.edit', $account))
            ->assertOk()->viewData('page')['props']['roles'];

        $this->assertEqualsCanonicalizing(['Operator', 'Supervisor'], collect($roles($this->editor, $operator))->all());
        $this->assertSame(['Supervisor'], collect($roles($this->editor, $this->editor))->all());
        $this->assertEqualsCanonicalizing(['Admin', 'Operator', 'Planner', 'Supervisor'], collect($roles($this->admin, $operator))->all());
    }

    public function test_an_admin_can_still_do_everything(): void
    {
        $other = User::factory()->create()->assignRole('Admin');

        $this->update($this->admin, $other, ['role' => 'Supervisor'])->assertSessionHasNoErrors();
        $this->assertFalse($other->fresh()->hasRole('Admin'));
        $this->update($this->admin, $other->fresh(), ['role' => 'Admin'])->assertSessionHasNoErrors();
        $this->assertTrue($other->fresh()->hasRole('Admin'));
    }

    public function test_guests_and_people_without_the_tab_stay_out(): void
    {
        $operator = User::factory()->create()->assignRole('Operator');

        $this->put(route('admin.users.update', $this->admin), [])->assertRedirect(route('login'));
        $this->actingAs($operator)->put(route('admin.users.update', $this->admin), $this->payload())->assertForbidden();
    }
}
