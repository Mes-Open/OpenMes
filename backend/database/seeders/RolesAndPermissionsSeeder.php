<?php

namespace Database\Seeders;

use App\Support\InspectionPermissions;
use App\Support\RecipeVisibility;
use App\Support\TabRegistry;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        // One unit of work: the first-seed grants (inspection, recipe) are decided
        // by whether their permissions exist yet, so a start killed between
        // creating a permission and granting it must leave neither behind.
        DB::transaction(fn () => $this->seedRolesAndPermissions());

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
    }

    private function seedRolesAndPermissions(): void
    {
        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = [
            // Work Orders
            'view work orders', 'create work orders', 'edit work orders', 'delete work orders',
            // Change control (#182) — kept separate from 'edit work orders' so a plant
            // can let a planner raise a change while only a reviewer approves it.
            'approve work order changes',

            // Batch & Steps
            'start batch step', 'complete batch step', 'skip batch step',

            // Issues
            'view issues', 'create issues', 'assign issues', 'resolve issues', 'close issues',

            // Lines & Workstations
            'view lines', 'manage lines',

            // Product & Process
            'view products', 'manage products', 'view process templates', 'manage process templates',

            // Engineering documents (#179)
            'view engineering documents', 'manage engineering documents',

            // CSV Import
            'import csv', 'view import history',

            // Users
            'view users', 'manage users',

            // Audit
            'view audit logs', 'view event logs',

            // System
            'manage system settings',

            // Gate 2 — Company structure
            'view factories', 'manage factories',
            'view divisions', 'manage divisions',
            'view workstation types', 'manage workstation types',
            'view subassemblies', 'manage subassemblies',

            // Gate 3 — Basics
            'view companies', 'manage companies',
            'view anomaly reasons', 'manage anomaly reasons',

            // Gate 4 — HR
            'view wage groups', 'manage wage groups',
            'view crews', 'manage crews',
            'view skills', 'manage skills',
            'view workers', 'manage workers',

            // Gate 5 — Tracking advanced
            'view production anomalies', 'manage production anomalies',

            // Gate 6 — Costing
            'view cost sources', 'manage cost sources',

            // Gate 7 — Maintenance
            'view tools', 'manage tools',
            'view maintenance events', 'manage maintenance events',

            // Attachments (cross-cutting)
            'manage attachments',

            // Inbound inspections: the quality inspector right and the higher
            // disposition right (releasing a lot) — see InspectionPolicy.
            ...InspectionPermissions::ALL,
            // Reading recipe quantities (#344): configurable per role in Settings → Access.
            RecipeVisibility::PERMISSION,
        ];

        // Per-tab access permissions (tab:<key>) backing the Settings → Access
        // role × tab matrix. Admin gets all of them via syncPermissions below;
        // other roles start with none (they have no admin-panel access today).
        $permissions = array_merge($permissions, TabRegistry::permissions());

        // The inspection permissions are new on an upgraded installation the
        // first time this runs. Only then do Supervisors get them by default
        // (they inspected and decided before the permissions existed); after
        // that the role keeps whatever Settings → Access says, so revoking them
        // there survives the next container start.
        $firstInspectionSeed = Permission::whereIn('name', InspectionPermissions::ALL)->doesntExist();

        // The same for the recipe permission (#344): every role read recipes before
        // it existed, so on its first seed Supervisor and Operator get it and an
        // upgrade changes nothing. After that only Settings → Access decides.
        $firstRecipeSeed = Permission::where('name', RecipeVisibility::PERMISSION)->doesntExist();

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        // Every role that exists when the recipe permission first appears keeps
        // reading recipes (#344) — custom roles and module roles too; the core
        // roles below get it in their canonical sets. Only Settings → Access
        // takes it away afterwards.
        if ($firstRecipeSeed) {
            Role::where('guard_name', 'web')->get()->each->givePermissionTo(RecipeVisibility::PERMISSION);
        }

        // Admin — all permissions
        $adminRole = Role::firstOrCreate(['name' => 'Admin', 'guard_name' => 'web']);
        $adminRole->syncPermissions(Permission::all());

        // This seeder runs on every container start (docker-entrypoint.sh), so
        // syncPermissions() resets only the permissions core itself defines the
        // canonical role sets for. Everything else a role holds survives: the
        // per-role tab:* and inspection grants an admin configured through
        // Settings → Access, and permissions an installed module created and
        // granted (a module grants them once, in its migration - resetting them
        // here silently took them away again on the next start). Admin keeps
        // everything anyway (Permission::all()); fresh installs have none, so
        // nothing leaks.
        $coreManaged = array_diff($permissions, TabRegistry::permissions(), InspectionPermissions::ALL, [RecipeVisibility::PERMISSION]);
        $keepGranted = fn (Role $role) => $role->permissions
            ->pluck('name')
            ->reject(fn ($name) => in_array($name, $coreManaged, true))
            ->all();

        // Supervisor — operational read + production management
        $supervisorRole = Role::firstOrCreate(['name' => 'Supervisor', 'guard_name' => 'web']);
        $supervisorRole->syncPermissions(array_merge($keepGranted($supervisorRole), [
            'view work orders', 'create work orders', 'edit work orders',
            // Supervisors are the reviewers on the shop floor: they approve and apply
            // production changes (#182).
            'approve work order changes',
            // The one admin tab a supervisor gets. Everything else they need has
            // its own route under /supervisor (gated by role) — customers,
            // priority rules, CSV import, the shift monitor — but change control
            // (#182) lives on the /admin work-order pages, and a supervisor who
            // cannot open those cannot stop a line or review the change that
            // releases it. `orders` is scoped to exactly those screens; the
            // commercial pages that used to share it are on `order_data`, which
            // supervisors do not hold. An admin can grant more through
            // Settings → Access if a particular plant wants it.
            'tab:orders',
            'start batch step', 'complete batch step',
            'view issues', 'create issues', 'assign issues', 'resolve issues', 'close issues',
            'view lines', 'view products', 'view process templates',
            'view engineering documents', 'manage engineering documents',
            'import csv', 'view import history',
            'view users', 'view audit logs', 'view event logs',
            // Gate 2
            'view factories', 'view divisions', 'view workstation types', 'view subassemblies',
            // Gate 3
            'view companies', 'view anomaly reasons',
            // Gate 4
            'view wage groups', 'view crews', 'view skills', 'view workers',
            // Gate 5
            'view production anomalies', 'manage production anomalies',
            // Gate 6
            'view cost sources',
            // Gate 7
            'view tools', 'view maintenance events',
        ], $firstInspectionSeed ? InspectionPermissions::ALL : [], $firstRecipeSeed ? [RecipeVisibility::PERMISSION] : []));

        // Operator — minimal: view queue + execute steps + report issues
        $operatorRole = Role::firstOrCreate(['name' => 'Operator', 'guard_name' => 'web']);
        $operatorRole->syncPermissions(array_merge($keepGranted($operatorRole), [
            'view work orders',
            'start batch step', 'complete batch step',
            'view issues', 'create issues',
            // Operators must be able to view/download engineering docs at the station.
            'view engineering documents',
        ], $firstRecipeSeed ? [RecipeVisibility::PERMISSION] : []));
    }
}
