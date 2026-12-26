<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Web\Admin\InstallModuleRequest;
use App\Services\ModuleManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class ModulesController extends Controller
{
    public function __construct(
        protected ModuleManager $manager
    ) {}

    public function index()
    {
        $modules = $this->manager->discover();

        return Inertia::render('admin/modules/Index', [
            'modules' => $modules->values(),
        ]);
    }

    public function install()
    {
        return Inertia::render('admin/modules/Install');
    }

    public function store()
    {
        return Inertia::render('admin/modules/Store');
    }

    public function enable(Request $request, string $name)
    {
        $modules = $this->manager->discover();
        $module = $modules->firstWhere('name', $name);

        if (! $module) {
            return redirect()->back()->with('error', __('Module ":name" not found.', ['name' => $name]));
        }

        // The install-time check does not cover a module that was already on
        // disk — shipped with the image, or installed before core was rolled
        // back. Enabling is the other moment it matters, and the one that runs
        // its migrations.
        $requiresCore = $this->manager->manifest($name)['requires_core'] ?? null;

        if (! $this->manager->coreSatisfies($requiresCore)) {
            return redirect()->route('admin.modules.index')->with('error', __(
                'Module ":name" requires OpenMES :required; this installation is :current.',
                ['name' => $module['display_name'], 'required' => $requiresCore, 'current' => config('version.current')],
            ));
        }

        $this->manager->enable($name);
        $this->manager->applyToRunningServer();

        // Point migrate at the module's own directory rather than relying on
        // the provider having registered it. The provider does call
        // loadMigrationsFrom, but providers are registered at boot and this
        // process booted with the module disabled — so a plain migrate() sees
        // only the application's own paths, the module's tables are never
        // created, and its screens load and then die on the first query with
        // "relation does not exist".
        try {
            $migrations = $this->manager->migrationsPath($name);

            if ($migrations !== null) {
                Artisan::call('migrate', ['--force' => true, '--path' => $migrations, '--realpath' => true]);
            }

            // The application's own pending migrations too — a module may ship
            // columns that a core migration is waiting on.
            Artisan::call('migrate', ['--force' => true]);
            $this->manager->runInstaller($name, 'install');
        } catch (\Throwable $e) {
            report($e);

            // Leave it disabled rather than half-installed: an enabled module
            // whose tables are missing breaks on every page it contributes to.
            $this->manager->disable($name);
            $this->manager->applyToRunningServer();

            return redirect()->route('admin.modules.index')->with('error', __(
                'Module ":name" could not be installed: :msg',
                ['name' => $module['display_name'], 'msg' => $e->getMessage()],
            ));
        }

        return redirect()->route('admin.modules.index')
            ->with('success', __('Module ":name" enabled.', ['name' => $module['display_name']]));
    }

    public function disable(Request $request, string $name)
    {
        $modules = $this->manager->discover();
        $module = $modules->firstWhere('name', $name);

        if (! $module) {
            return redirect()->back()->with('error', __('Module ":name" not found.', ['name' => $name]));
        }

        $this->manager->disable($name);
        $this->manager->applyToRunningServer();

        return redirect()->route('admin.modules.index')
            ->with('success', __('Module ":name" disabled.', ['name' => $module['display_name']]));
    }

    public function upload(InstallModuleRequest $request)
    {
        $zipPath = $request->file('module_zip')->store('module-uploads', 'local');
        // Ask the disk where it put the file. The `local` disk is rooted at
        // storage/app/private (Laravel 11+), so a hand-built storage/app/… path
        // pointed at a file that was never there — every upload failed with
        // "Could not open ZIP file" and the stored zip was never cleaned up.
        $fullPath = Storage::disk('local')->path($zipPath);

        try {
            $moduleName = $this->manager->installFromZip($fullPath);
        } catch (\RuntimeException $e) {
            return redirect()->back()->with('error', __('Install failed: :error', ['error' => $e->getMessage()]));
        } finally {
            @unlink($fullPath);
        }

        $this->manager->applyToRunningServer();

        return redirect()->route('admin.modules.index')
            ->with('success', __('Module ":name" installed. Enable it below.', ['name' => $moduleName]));
    }

    public function destroy(string $name)
    {
        $modules = $this->manager->discover();
        $module = $modules->firstWhere('name', $name);

        if (! $module) {
            return redirect()->back()->with('error', __('Module ":name" not found.', ['name' => $name]));
        }

        try {
            $this->manager->uninstall($name);
        } catch (\Throwable $e) {
            report($e);

            // The module is still on disk, so this can be retried once whatever
            // its uninstall hook tripped over is dealt with.
            return redirect()->route('admin.modules.index')->with('error', __(
                'Module ":name" could not be uninstalled: :msg',
                ['name' => $module['display_name'], 'msg' => $e->getMessage()],
            ));
        }

        $this->manager->applyToRunningServer();

        return redirect()->route('admin.modules.index')->with('success', __(
            'Module ":name" uninstalled. Its database tables were left in place; reinstalling keeps the data.',
            ['name' => $module['display_name']],
        ));
    }
}
