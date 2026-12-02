<?php

namespace Tests\Feature\Web\Admin;

use App\Models\Line;
use App\Models\User;
use App\Models\Worker;
use App\Models\Workstation;
use App\Support\AccountRights;
use App\Support\InspectionPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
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

    /** Much of the application checks a role by its name, whatever its permissions. */
    public function test_a_role_the_editor_does_not_hold_is_out_of_reach_even_with_the_same_permissions(): void
    {
        $planner = Role::create(['name' => 'Planner', 'guard_name' => 'web']);
        $planner->givePermissionTo(Role::findByName('Supervisor')->permissions);
        $planner->givePermissionTo('tab:admin');
        Role::create(['name' => 'Empty', 'guard_name' => 'web']);
        $editor = User::factory()->create()->assignRole('Planner');
        $supervisor = User::factory()->create()->assignRole('Supervisor');

        foreach (['Supervisor', 'Operator', 'Empty'] as $role) {
            $this->actingAs($editor)->post(route('admin.users.store'), $this->payload(['role' => $role]))->assertSessionHasErrors('role');
        }
        $this->update($editor, $supervisor, ['password' => 'Taken0ver123!', 'password_confirmation' => 'Taken0ver123!'])->assertForbidden();
        $this->assertFalse(Hash::check('Taken0ver123!', $supervisor->fresh()->password));
        $this->assertDatabaseMissing('users', ['username' => 'newperson']);

        // A role they hold themselves they may still give.
        $this->actingAs($editor)->post(route('admin.users.store'), $this->payload(['role' => 'Planner']))->assertSessionHasNoErrors();
        $this->assertTrue(User::where('username', 'newperson')->firstOrFail()->hasRole('Planner'));
    }

    public function test_someone_limited_to_their_lines_cannot_reach_other_lines_through_an_account(): void
    {
        [$mine, $other] = [Line::factory()->create(), Line::factory()->create()];
        [$myStation, $otherStation] = [Workstation::factory()->create(['line_id' => $mine->id]), Workstation::factory()->create(['line_id' => $other->id])];
        $editor = User::factory()->create()->assignRole('Operator');
        $editor->givePermissionTo('tab:admin');
        $editor->lines()->attach($mine);
        $colleague = User::factory()->create()->assignRole('Operator');
        $colleague->lines()->attach($mine);
        $elsewhere = User::factory()->create()->assignRole('Operator');
        $elsewhere->lines()->attach([$mine->id, $other->id]);
        $bench = User::factory()->create(['account_type' => 'workstation', 'workstation_id' => $otherStation->id])->assignRole('Operator');

        $this->update($editor, $elsewhere, ['name' => 'Changed'])->assertForbidden();
        $this->update($editor, $bench, ['name' => 'Changed'])->assertForbidden();
        $this->update($editor, $colleague, ['name' => 'Changed'])->assertSessionHasNoErrors();

        $login = fn (Workstation $station) => $this->payload(['account_type' => 'workstation', 'workstation_id' => $station->id, 'role' => null]);
        $this->actingAs($editor)->post(route('admin.users.store'), $login($otherStation))->assertSessionHasErrors('workstation_id');
        $this->assertDatabaseMissing('users', ['username' => 'newperson']);
        $this->actingAs($editor)->post(route('admin.users.store'), $login($myStation))->assertSessionHasNoErrors();

        // Nor through their own account, whose role already is Operator.
        $this->update($editor, $editor, ['account_type' => 'workstation', 'workstation_id' => $myStation->id])->assertSessionHasErrors('account_type');
        $this->update($editor, $editor, ['workstation_id' => $otherStation->id])->assertSessionHasErrors('workstation_id');
        $this->assertNull($editor->fresh()->workstation_id);
    }

    public function test_a_deleted_account_with_more_rights_cannot_be_restored(): void
    {
        $formerAdmin = User::factory()->create()->assignRole('Admin');
        $operator = User::factory()->create()->assignRole('Operator');
        $formerAdmin->delete();
        $operator->delete();
        $restore = fn (User $as, User $account) => $this->actingAs($as)
            ->post(route('admin.trash.restore', ['type' => 'users', 'id' => $account->id]));

        $restore($this->editor, $formerAdmin)->assertSessionHas('error');
        $this->assertSoftDeleted($formerAdmin);

        $restore($this->editor, $operator)->assertSessionHas('success');
        $this->assertNotSoftDeleted($operator);
        $restore($this->admin, $formerAdmin)->assertSessionHas('success');
        $this->assertNotSoftDeleted($formerAdmin);
    }

    public function test_saving_their_own_account_keeps_every_role_they_hold(): void
    {
        $this->editor->assignRole('Operator');

        $this->update($this->editor, $this->editor, ['role' => 'Operator'])->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(['Operator', 'Supervisor'], $this->editor->fresh()->getRoleNames()->all());
    }

    public function test_a_permission_from_a_role_cannot_be_made_their_own(): void
    {
        Role::findByName('Supervisor')->givePermissionTo(InspectionPermissions::DISPOSITION);

        $this->update($this->editor, $this->editor, ['permissions' => [InspectionPermissions::DISPOSITION]])
            ->assertSessionHasErrors('permissions.0');
        $this->assertFalse($this->editor->fresh()->hasDirectPermission(InspectionPermissions::DISPOSITION));

        // One already granted to them directly may be sent back.
        $this->editor->givePermissionTo(InspectionPermissions::DISPOSITION);
        $this->update($this->editor->fresh(), $this->editor, ['permissions' => [InspectionPermissions::DISPOSITION]])
            ->assertSessionHasNoErrors();
    }

    public function test_disposition_includes_the_inspector_right(): void
    {
        Role::findByName('Supervisor')->revokePermissionTo(InspectionPermissions::PERFORM);
        Role::findByName('Supervisor')->givePermissionTo(InspectionPermissions::DISPOSITION);
        Role::findByName('Operator')->givePermissionTo(InspectionPermissions::PERFORM);
        $operator = User::factory()->create()->assignRole('Operator');

        $this->update($this->editor->fresh(), $operator, ['name' => 'Renamed', 'permissions' => [InspectionPermissions::PERFORM]])
            ->assertSessionHasNoErrors();
        $this->assertSame('Renamed', $operator->fresh()->name);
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

    public function test_saving_an_account_keeps_the_roles_the_form_does_not_show(): void
    {
        $account = User::factory()->create()->assignRole('Supervisor', 'Operator');

        $this->actingAs($this->admin)->get(route('admin.users.edit', $account))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('user.role', 'Operator')
                ->where('user.other_roles', ['Supervisor']));

        foreach ([$this->admin, $this->editor] as $editor) {
            $this->update($editor, $account, ['name' => 'Renamed by '.$editor->id, 'role' => 'Operator'])->assertSessionHasNoErrors();
            $this->assertSame('Renamed by '.$editor->id, $account->fresh()->name);
            $this->assertEqualsCanonicalizing(['Operator', 'Supervisor'], $account->fresh()->getRoleNames()->all());
        }

        // A different role replaces them all, also one it already had.
        $this->update($this->admin, $account, ['role' => 'Supervisor'])->assertSessionHasNoErrors();
        $this->assertSame(['Supervisor'], $account->fresh()->getRoleNames()->all());
    }

    public function test_the_list_names_every_role_and_marks_accounts_out_of_reach(): void
    {
        $colleague = User::factory()->create()->assignRole('Supervisor', 'Operator');
        $stronger = User::factory()->create()->assignRole('Operator');
        $stronger->givePermissionTo('manage system settings');

        foreach (['index', 'create'] as $page) {
            $this->actingAs($this->editor)->get(route("admin.users.{$page}"))
                ->assertInertia(fn (AssertableInertia $props) => $props
                    ->where("userRoles.{$colleague->id}", 'Operator, Supervisor')
                    // In this order and as a list: the page gets an object otherwise.
                    ->where('outOfReach', [$this->admin->id, $stronger->id]));
        }

        $this->actingAs($this->admin)->get(route('admin.users.index'))
            ->assertInertia(fn (AssertableInertia $props) => $props->where('outOfReach', []));
    }

    public function test_the_list_leaves_out_accounts_on_other_lines(): void
    {
        [$mine, $other] = Line::factory()->count(2)->create()->all();
        $editor = User::factory()->create()->assignRole('Operator');
        $editor->givePermissionTo('tab:admin');
        $editor->lines()->sync([$mine->id]);
        $accounts = collect([$mine, $other])->map(fn (Line $line) => tap(
            User::factory()->create()->assignRole('Operator'),
            fn (User $account) => $account->lines()->sync([$line->id]),
        ));

        DB::enableQueryLog();
        $outOfReach = AccountRights::outOfReach($editor);
        // The editor's lines are read once, not for every account.
        $this->assertCount(1, array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], 'inner join "line_user"') && $query['bindings'] === [$editor->id]));

        $this->assertNotContains($accounts[0]->id, $outOfReach);
        $this->assertContains($accounts[1]->id, $outOfReach);
        $this->assertNotContains($editor->id, $outOfReach);
    }

    public function test_the_form_says_whose_roles_cannot_be_changed(): void
    {
        $locked = fn (User $as, User $account) => $this->actingAs($as)->get(route('admin.users.edit', $account))
            ->viewData('page')['props']['user']['role_locked'];

        $this->assertTrue($locked($this->editor, $this->editor));
        $this->assertFalse($locked($this->editor, User::factory()->create()->assignRole('Operator')));
        $this->assertFalse($locked($this->admin, $this->admin));
    }

    public function test_guests_and_people_without_the_tab_stay_out(): void
    {
        $operator = User::factory()->create()->assignRole('Operator');

        $this->put(route('admin.users.update', $this->admin), [])->assertRedirect(route('login'));
        $this->actingAs($operator)->put(route('admin.users.update', $this->admin), $this->payload())->assertForbidden();
    }
}
