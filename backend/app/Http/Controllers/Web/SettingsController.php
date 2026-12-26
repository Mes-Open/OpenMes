<?php

namespace App\Http\Controllers\Web;

use App\Enums\ApiScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\ImportSettingsRequest;
use App\Http\Requests\UpdateProductionTargetsRequest;
use App\Http\Requests\UpdateRoleTabAccessRequest;
use App\Http\Requests\UpdateSystemSettingsRequest;
use App\Services\Dashboard\ProductionTargets;
use App\Services\Quality\FirstPassYieldService;
use App\Services\Settings\ConfigurationImporter;
use App\Services\Settings\ProductionScenarioImporter;
use App\Services\Settings\ScenarioException;
use App\Support\InspectionPermissions;
use App\Support\ModuleRegistry;
use App\Support\ProductionTargetSettings;
use App\Support\ShiftWindow;
use App\Support\TabRegistry;
use App\Support\TimezoneRegistry;
use App\Sync\CollectionBroadcaster;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Laravel\Sanctum\PersonalAccessToken;

class SettingsController extends Controller
{
    /**
     * Show settings page
     */
    public function index()
    {
        $pinSetting = DB::table('system_settings')->where('key', 'pin_login_enabled')->first();
        $pinLoginEnabled = json_decode($pinSetting?->value ?? 'false', true) === true;

        return Inertia::render('settings/Index', [
            'pinLoginEnabled' => $pinLoginEnabled,
            'hasPin' => ! empty(auth()->user()->pin),
            'twoFactorEnabled' => (bool) auth()->user()->two_factor_enabled,
            // Cards an installed module adds for its own settings page (title,
            // body, href). Asked per user, so a module can leave someone out.
            'hooks' => app(\App\Extension\HookRegistry::class)->renderMany([
                'display.settings.index.cards',
            ], ['user' => auth()->user()]),
        ]);
    }

    /**
     * Show change password form
     */
    public function showChangePasswordForm()
    {
        return Inertia::render('settings/ChangePassword');
    }

    /**
     * Update user's password
     */
    public function updatePassword(Request $request)
    {
        $validated = $request->validate([
            'current_password' => 'required',
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = auth()->user();

        // Verify current password
        if (! Hash::check($validated['current_password'], $user->password)) {
            return back()->withErrors(['current_password' => __('Current password is incorrect.')]);
        }

        // Update password
        $user->update([
            'password' => Hash::make($validated['password']),
            'force_password_change' => false,
        ]);

        // Everything issued against the old password goes with it: API tokens
        // here, and other browser sessions via AuthenticateSession, which keys
        // off the hash this update just changed. Without both, a password
        // changed after a compromise leaves the attacker exactly where he was.
        $user->tokens()->delete();

        // Keep this session alive — it is the one that just proved knowledge of
        // the old password — by re-storing the hash the guard now compares against.
        auth()->guard('web')->logoutOtherDevices($validated['password']);

        return redirect()->route('settings.index')
            ->with('success', __('Password changed successfully.'));
    }

    /**
     * Show profile edit form
     */
    public function showProfileForm()
    {
        return Inertia::render('settings/Profile');
    }

    /**
     * Update user profile
     */
    public function updateProfile(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'regex:/^[\p{L}\p{N}\s\.\-\']+$/u'],
            'email' => 'required|string|email|max:255|unique:users,email,'.auth()->id(),
        ], [
            'name.regex' => __('Name may only contain letters, numbers, spaces, dots, hyphens, and apostrophes.'),
        ]);

        auth()->user()->update($validated);

        return redirect()->route('settings.index')
            ->with('success', __('Profile updated successfully.'));
    }

    /**
     * Show admin-only system settings page.
     */
    public function showSystemSettings(Request $request)
    {
        $rows = DB::table('system_settings')->get()->keyBy('key');

        $settings = [
            'production_period' => json_decode($rows['production_period']?->value ?? '"none"', true) ?? 'none',
            // Same reader the production code uses, so the switch shows what is enforced.
            'allow_overproduction' => \App\Support\ProductionRules::allowOverproduction(),
            'block_negative_stock' => json_decode($rows['block_negative_stock']?->value ?? 'false', true) ?? false,
            // Opt-in: an installation that was never asked does not report.
            'telemetry_enabled' => json_decode($rows['telemetry_enabled']?->value ?? 'false', true) ?? false,
            'telemetry_last_sent_at' => json_decode($rows['telemetry_last_sent_at']?->value ?? 'null', true),
            'telemetry_last_status' => json_decode($rows['telemetry_last_status']?->value ?? 'null', true),
            'force_sequential_steps' => \App\Support\ProductionRules::forceSequentialSteps(),
            'batch_deletion_enabled' => \App\Support\ProductionRules::batchDeletionEnabled(),
            'workstation_routing_enabled' => json_decode($rows['workstation_routing_enabled']?->value ?? 'false', true) ?? false,
            'backflush_on_pallet_creation' => json_decode($rows['backflush_on_pallet_creation']?->value ?? 'false', true) ?? false,
            'hold_on_material_shortage' => json_decode($rows['hold_on_material_shortage']?->value ?? 'false', true) ?? false,
            'pallet_stock_documents' => \App\Services\Warehouse\PalletStockDocumentService::mode(),
            'lot_tracking_enabled' => json_decode($rows['lot_tracking_enabled']?->value ?? 'false', true) ?? false,
            'lot_picking_strategy' => json_decode($rows['lot_picking_strategy']?->value ?? '"fefo"', true) ?? 'fefo',
            'batch_lot_manual_entry' => \App\Services\Lot\BatchLotRules::manualEntryAllowed(),
            'ship_requires_release' => \App\Services\Logistics\PalletReleaseGate::enabled(),
            'workflow_mode' => json_decode($rows['workflow_mode']?->value ?? '"status"', true) ?? 'status',
            'pin_login_enabled' => json_decode($rows['pin_login_enabled']?->value ?? 'false', true) ?? false,
            // The stored system language, not this admin's session choice: the
            // whole form is posted on every save, so showing the session locale
            // here made saving any tab overwrite the plant-wide language with it.
            'language' => $this->systemLanguage($rows['language']->value ?? null),
            'schedule_view_mode' => json_decode($rows['schedule_view_mode']?->value ?? '"weekly"', true) ?? 'weekly',
            'schedule_shifts_per_day' => json_decode($rows['schedule_shifts_per_day']?->value ?? '1', true) ?? 1,
            'schedule_show_weekends' => json_decode($rows['schedule_show_weekends']?->value ?? 'true', true) ?? true,
            'realtime_mode' => json_decode($rows['realtime_mode']?->value ?? '"polling"', true) ?? 'polling',
            'production_tracking_mode' => json_decode($rows['production_tracking_mode']?->value ?? '"per_operation"', true) ?? 'per_operation',
            'production_flow_mode' => \App\Support\ProductionFlow::mode(),
            // No row means no cross-origin access (DynamicCors): show that, not `*`,
            // or saving the Security tab would open the API to every site.
            'cors_allowed_origins' => json_decode($rows['cors_allowed_origins']?->value ?? '""', true) ?? '',
            'production_qty_edit_policy' => json_decode($rows['production_qty_edit_policy']?->value ?? '"none"', true) ?? 'none',
            'production_qty_edit_window_minutes' => json_decode($rows['production_qty_edit_window_minutes']?->value ?? '1', true) ?? 1,
            'scanner_mode' => json_decode($rows['scanner_mode']?->value ?? '"hid"', true) ?? 'hid',
            ...app(\App\Support\UnitSerialisation::class)->all(),
            'standard_weekly_hours' => json_decode($rows['standard_weekly_hours']?->value ?? '40', true) ?? 40,
            // Effective value: a stored code outside the allowlist reads as PLN.
            'default_currency' => \App\Support\CurrencyRegistry::current(),
            'default_pay_type' => json_decode($rows['default_pay_type']?->value ?? '"hourly"', true) ?? 'hourly',
            'default_pay_rate' => json_decode($rows['default_pay_rate']?->value ?? 'null', true),
            // Stored raw (not JSON) by TimezoneRegistry, and falls back to
            // whatever APP_TIMEZONE resolved to when nothing is stored yet.
            'app_timezone' => TimezoneRegistry::current(),
        ];

        // Same source as the validation rule and the language switcher.
        $availableLocales = config('app.available_locales', ['en' => 'English']);

        // Append CORS fields not in the standard settings map (they may exist in DB)
        $corsRow = DB::table('system_settings')->where('key', 'cors_allowed_methods')->first();
        $settings['cors_allowed_methods'] = json_decode($corsRow?->value ?? '"GET, POST"', true) ?? 'GET, POST';
        $corsMaxRow = DB::table('system_settings')->where('key', 'cors_max_age')->first();
        $settings['cors_max_age'] = json_decode($corsMaxRow?->value ?? '0', true) ?? 0;

        // Read backups list
        $backups = [];
        $backupsDir = storage_path('app/backups');
        if (is_dir($backupsDir)) {
            $backups = collect(glob($backupsDir.'/*.zip'))
                ->map(function ($file) {
                    return [
                        'filename' => basename($file),
                        'size_bytes' => filesize($file),
                        'created_at' => date('c', filemtime($file)),
                    ];
                })
                ->sortByDesc('created_at')
                ->values()
                ->toArray();
        }

        return Inertia::render('settings/System', [
            'settings' => $settings,
            'availableLocales' => $availableLocales,
            // Every IANA identifier, grouped by region — same source the
            // installer's timezone step uses.
            'timezones' => TimezoneRegistry::grouped(),
            // Same allowlist the Form Request validates against.
            'currencies' => \App\Support\CurrencyRegistry::options(),
            'appUrl' => config('app.url'),
            'modules' => \App\Support\ModuleRegistry::forForm(),
            'backups' => $backups,
            // The example companies on offer, and which one (if any) is already
            // installed — the picker is a one-time choice per database.
            'demoDatasets' => \App\Support\DemoDatasetRegistry::forDisplay(),
            'loadedDemoDataset' => json_decode(
                DB::table('system_settings')->where('key', 'sample_data_loaded')->value('value') ?? 'null',
                true,
            ),
            // Tabs a module adds to this page: {slot, title, component} each.
            // The module's component saves through its own route. `{}` when none.
            'hooks' => app(\App\Extension\HookRegistry::class)->renderMany(['display.settings.system.tabs']),
            // Shift FPY and planned minutes are real queries only the Production
            // tab shows: sent up front when the page opens on that tab, otherwise
            // left out until the tab asks for them with a partial reload.
            'productionTargets' => $request->query('tab') === 'production'
                ? fn () => $this->productionTargetsPayload()
                : Inertia::optional(fn () => $this->productionTargetsPayload()),
        ]);
    }

    /** The stored system language, or the configured default when none is valid. */
    private function systemLanguage(?string $raw): string
    {
        $locale = $raw === null ? null : json_decode($raw, true);

        return is_string($locale) && array_key_exists($locale, config('app.available_locales', []))
            ? $locale
            : (string) config('app.fallback_locale', 'en');
    }

    /**
     * The Production targets card: the two stored quality targets plus the
     * current shift's figures, so an admin can see the calculation is live.
     */
    private function productionTargetsPayload(): array
    {
        $window = ShiftWindow::current();

        return [
            // The installation's values: this page edits them, whatever plant
            // the administrator happens to be looking at.
            'max_scrap_rate_pct' => ProductionTargetSettings::installationValue(ProductionTargetSettings::SCRAP_KEY),
            'min_fpy_pct' => ProductionTargetSettings::installationValue(ProductionTargetSettings::FPY_KEY),
            'quality_enabled' => ModuleRegistry::isModuleEnabled('quality'),
            'current_shift_fpy' => app(FirstPassYieldService::class)->forWindow($window->start, $window->end),
            'plant_oee_target' => round(app(ProductionTargets::class)->plantOeeTarget($window), 1),
        ];
    }

    /**
     * Save the plant's quality targets (admin only). Separate from the main
     * system form so it can never reset — or be blocked by — other settings.
     */
    public function updateProductionTargets(UpdateProductionTargetsRequest $request)
    {
        $validated = $request->validated();

        ProductionTargetSettings::save((float) $validated['max_scrap_rate_pct'], (float) $validated['min_fpy_pct']);

        return redirect()->route('settings.system', ['tab' => 'production'])
            ->with('success', __('Production targets updated.'));
    }

    /**
     * Show PIN setup form.
     */
    public function showPinForm()
    {
        $pinEnabled = json_decode(
            DB::table('system_settings')->where('key', 'pin_login_enabled')->value('value') ?? 'false',
            true
        );

        if (! $pinEnabled) {
            return redirect()->route('settings.index')
                ->with('error', __('PIN login is not enabled by administrator.'));
        }

        $hasPin = ! empty(auth()->user()->pin);

        return Inertia::render('settings/Pin', compact('hasPin'));
    }

    /**
     * Set or update the user's PIN.
     */
    public function updatePin(\App\Http\Requests\UpdatePinRequest $request)
    {
        $pinEnabled = json_decode(
            DB::table('system_settings')->where('key', 'pin_login_enabled')->value('value') ?? 'false',
            true
        );

        if (! $pinEnabled) {
            return redirect()->route('settings.index')
                ->with('error', __('PIN login is not enabled by administrator.'));
        }

        $validated = $request->validated();

        if (! Hash::check($validated['current_password'], auth()->user()->password)) {
            return back()->withErrors(['current_password' => __('Current password is incorrect.')]);
        }

        auth()->user()->update([
            'pin' => Hash::make($validated['pin']),
        ]);

        return redirect()->route('settings.index')
            ->with('success', __('PIN set successfully. You can now use it to log in.'));
    }

    /**
     * Remove the user's PIN.
     */
    public function removePin(Request $request)
    {
        $validated = $request->validate([
            'current_password' => 'required|string',
        ]);

        if (! Hash::check($validated['current_password'], auth()->user()->password)) {
            return back()->withErrors(['current_password' => __('Current password is incorrect.')]);
        }

        auth()->user()->update(['pin' => null]);

        return redirect()->route('settings.index')
            ->with('success', __('PIN removed.'));
    }

    /**
     * Show API tokens management page (admin only).
     */
    public function showApiTokens()
    {
        // Only what this admin can revoke (revokeApiToken allows own tokens
        // only) and what still works: listing other users' tokens — and the
        // expired 15-minute sign-in tokens of the mobile app — put a Revoke
        // button next to each that ended on a 403 page.
        $tokens = auth()->user()->tokens()
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->with('tokenable')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'tokenable_name' => $t->tokenable?->name ?? 'Unknown',
                'scope' => \App\Enums\ApiTokenScope::fromAbilities($t->abilities)->value,
                'scope_label' => \App\Enums\ApiTokenScope::fromAbilities($t->abilities)->label(),
                'created_at_formatted' => $t->created_at->translatedFormat('d M Y, H:i'),
                'last_used_at_human' => $t->last_used_at?->diffForHumans(),
            ]);

        $erpEnabled = ModuleRegistry::isModuleEnabled('erp');

        return Inertia::render('settings/ApiTokens', [
            'tokens' => $tokens,
            'newToken' => session('new_token'),
            'newTokenName' => session('new_token_name'),
            'newTokenScope' => session('new_token_scope'),
            'appUrl' => config('app.url'),
            'scopes' => array_map(
                fn (\App\Enums\ApiTokenScope $scope) => ['value' => $scope->value, 'label' => $scope->label(), 'description' => $scope->description()],
                \App\Enums\ApiTokenScope::cases(),
            ),
            // ERP integration keys are managed client-side against /api/v1/api-keys;
            // the section only exists while the ERP module (and that API) is on.
            'erpEnabled' => $erpEnabled,
            'erpScopes' => $erpEnabled ? ApiScope::options() : [],
            // Fields an installed module adds to the ERP key form (e.g. the
            // plant a key is bound to) — data core renders, `{}` without one.
            'erpKeyHooks' => $erpEnabled
                ? app(\App\Extension\HookRegistry::class)->renderMany([\App\Http\Controllers\Api\V1\ApiKeyController::FIELDS_HOOK])
                : [],
        ]);
    }

    /**
     * Create a new API token (admin only).
     */
    public function createApiToken(\App\Http\Requests\CreateApiTokenRequest $request)
    {
        $name = $request->validated('name');
        $token = $request->user()->createToken($name, $request->scope()->abilities());

        return redirect()->route('settings.api-tokens')
            ->with('new_token', $token->plainTextToken)
            ->with('new_token_name', $name)
            ->with('new_token_scope', $request->scope()->value);
    }

    /**
     * Revoke (delete) an API token (admin only).
     */
    public function revokeApiToken(Request $request, PersonalAccessToken $token)
    {
        abort_if(
            $token->tokenable_id !== auth()->id() || $token->tokenable_type !== get_class(auth()->user()),
            403
        );

        $token->delete();

        return redirect()->route('settings.api-tokens')
            ->with('success', __('Token revoked successfully.'));
    }

    /**
     * Load sample data (admin only).
     */
    public function loadSampleData(\App\Http\Requests\LoadSampleDataRequest $request)
    {
        return \App\Support\SampleDataLock::run(
            fn () => $this->loadSampleDataUnderLock($request),
            fn () => redirect()->route('settings.system', ['tab' => 'data'])
                ->with('info', __('Sample data is already being loaded. Please wait for it to finish.')),
        );
    }

    /**
     * The body of the above, with the lock held.
     *
     * Reading `sample_data_loaded` is part of the work, not a preamble to it:
     * checked outside the lock it could be minutes stale by the time the wipe
     * acts on it.
     */
    private function loadSampleDataUnderLock(\App\Http\Requests\LoadSampleDataRequest $request)
    {
        $alreadyLoaded = DB::table('system_settings')->where('key', 'sample_data_loaded')->exists();
        $replace = (bool) ($request->validated()['replace'] ?? false);

        // The datasets are alternative plants, not layers: seeding a second on
        // top would leave two sets of lines and products in one install, and
        // re-running one over itself races on unique keys. So a switch is a
        // replacement — everything goes, then the chosen company is installed.
        if ($alreadyLoaded && ! $replace) {
            return redirect()->route('settings.system', ['tab' => 'data'])
                ->with('info', __('Sample data has already been loaded. Tick the confirmation to replace it with a different example company.'));
        }

        $dataset = $request->validated()['dataset'];

        try {
            if ($alreadyLoaded) {
                $this->wipeForReplacement();
            }

            // Each dataset names its own seeders; the registry is the only
            // place a class name comes from, so the request cannot pick one.
            \App\Support\DemoAccountCredentials::reset();
            foreach (\App\Support\DemoDatasetRegistry::seedersFor($dataset) as $seeder) {
                Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
            }
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('settings.system', ['tab' => 'data'])
                ->with('error', __('Could not load sample data: :msg', ['msg' => $e->getMessage()]));
        }

        DB::table('system_settings')->updateOrInsert(
            ['key' => 'sample_data_loaded'],
            ['value' => json_encode($dataset), 'updated_at' => now()],
        );

        return redirect()->route('settings.system', ['tab' => 'data'])
            ->with('demoAccounts', \App\Support\DemoAccountCredentials::all())
            ->with('success', __(
                'Sample data loaded successfully: :company. Lines, work orders, operators and product types have been created.',
                ['company' => \App\Support\DemoDatasetRegistry::labelFor($dataset)],
            ));
    }

    /**
     * Clear the database so a different example company can be installed.
     *
     * Deliberately the same wipe the Reset System button performs, because the
     * seeded data cannot be told apart from anything added on top of it — they
     * share the same tables. The admin is recreated from the configured
     * credentials and signed straight back in, so switching companies does not
     * also mean losing the session.
     */
    /**
     * Empty every table except the migration ledger.
     *
     * The ledger has to survive: it is the record of which migrations have run,
     * and clearing it would make Laravel try to replay them all against tables
     * that already exist.
     *
     * PostgreSQL does the whole thing in one statement — one lock, one pass,
     * sequences reset, foreign keys followed. SQLite has no TRUNCATE, so it
     * gets DELETE with the key checks suspended for the duration; that path
     * exists for the test suite, which runs in memory.
     */
    private function truncateAllTables(): void
    {
        $driver = DB::connection()->getDriverName();

        $tables = collect(DB::connection()->getSchemaBuilder()->getTables())
            ->pluck('name')
            ->reject(fn (string $name) => in_array($name, ['migrations', 'sqlite_sequence'], true))
            ->values();

        if ($tables->isEmpty()) {
            return;
        }

        if ($driver === 'pgsql') {
            $quoted = $tables->map(fn (string $t) => '"'.str_replace('"', '""', $t).'"')->implode(', ');
            DB::statement("TRUNCATE TABLE {$quoted} RESTART IDENTITY CASCADE");

            return;
        }

        if ($driver === 'sqlite') {
            // Two pragmas because they cover different situations and only one
            // of them works in each. `foreign_keys` cannot be changed inside a
            // transaction and is silently ignored there; `defer_foreign_keys`
            // is made for exactly that case and resets itself at the end of the
            // transaction. The test suite runs inside one, so without the
            // second the deletes fail on the first table with a dependent row.
            DB::statement('PRAGMA foreign_keys = OFF');
            DB::statement('PRAGMA defer_foreign_keys = ON');

            try {
                $tables->each(fn (string $t) => DB::table($t)->delete());
                // Identity columns restart from 1, matching the PostgreSQL path
                // so a test cannot pass on one driver and fail on the other.
                if (DB::connection()->getSchemaBuilder()->hasTable('sqlite_sequence')) {
                    DB::table('sqlite_sequence')->delete();
                }
            } finally {
                DB::statement('PRAGMA foreign_keys = ON');
            }

            return;
        }

        // MySQL/MariaDB: no multi-table TRUNCATE, so one each with the key
        // checks off.
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $tables->each(fn (string $t) => DB::table($t)->truncate());
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    private function wipeForReplacement(): void
    {
        $username = config('openmmes.admin.username');
        $email = config('openmmes.admin.email');
        $password = config('openmmes.admin.password');

        if (empty($username) || empty($email) || empty($password)) {
            throw new \RuntimeException(__('Cannot replace the sample data: ADMIN_USERNAME, ADMIN_EMAIL or ADMIN_PASSWORD is not configured.'));
        }

        // No connection juggling any more. It was here because the schema was
        // being dropped and Octane would otherwise reuse a handle and query
        // plans pointing at tables that no longer existed. Emptying tables
        // leaves the schema alone, so the connection stays valid — which also
        // means this whole operation is now transaction-safe and the tests can
        // exercise it for real instead of mocking it away.

        // Which modules are installed is not sample data — it is how this
        // installation is put together. migrate:fresh drops the settings table
        // along with everything else, so without carrying these across, loading
        // an example company quietly uninstalls every module the user added.
        $installation = DB::table('system_settings')
            ->whereIn('key', ['modules_enabled', 'enabled_modules'])
            ->pluck('value', 'key');

        // Empty the tables rather than drop and rebuild them. migrate:fresh was
        // doing this by tearing the whole schema down and replaying 249
        // migrations — to delete rows from a schema that was already correct.
        // On the demo database, 2.4 GB across 144 tables, that is the
        // difference between a click and a coffee break.
        $this->truncateAllTables();

        // Cheap insurance, and a no-op on an up-to-date schema: migrate:fresh
        // used to guarantee the schema matched the code, and dropping that
        // guarantee silently would be a poor trade for the speed.
        Artisan::call('migrate', ['--force' => true]);
        Artisan::call('db:seed', ['--force' => true]);

        foreach ($installation as $key => $value) {
            DB::table('system_settings')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'updated_at' => now()],
            );
        }

        $admin = \App\Models\User::create([
            'name' => 'Administrator',
            'username' => $username,
            'email' => $email,
            'password' => Hash::make($password),
            'account_type' => 'user',
            'force_password_change' => false,
            'email_verified_at' => now(),
        ]);
        $admin->assignRole('Admin');

        // Sessions are cookie-backed, so the wipe does not end this one — but
        // the user row it points at is gone, so log the new admin in.
        \Illuminate\Support\Facades\Auth::login($admin);
    }

    /**
     * Update system settings (admin only).
     */
    public function updateSystemSettings(UpdateSystemSettingsRequest $request)
    {
        $validated = $request->validated();

        $shiftsPerDay = (int) $validated['schedule_shifts_per_day'];

        $map = [
            ...($request->has('block_negative_stock') ? ['block_negative_stock' => (bool) $validated['block_negative_stock']] : []),
            // Guarded by has() like the one above: saving an unrelated tab must
            // never quietly switch reporting back on for somebody who turned it
            // off.
            ...($request->has('telemetry_enabled') ? ['telemetry_enabled' => (bool) $validated['telemetry_enabled']] : []),
            'production_period' => $validated['production_period'],
            'allow_overproduction' => (bool) ($validated['allow_overproduction'] ?? false),
            'force_sequential_steps' => (bool) ($validated['force_sequential_steps'] ?? false),
            // has()-guarded: a form that does not send the switch leaves it as it was.
            ...($request->has('batch_deletion_enabled') ? ['batch_deletion_enabled' => (bool) $validated['batch_deletion_enabled']] : []),
            'workstation_routing_enabled' => (bool) ($validated['workstation_routing_enabled'] ?? false),
            'backflush_on_pallet_creation' => (bool) ($validated['backflush_on_pallet_creation'] ?? false),
            'hold_on_material_shortage' => (bool) ($validated['hold_on_material_shortage'] ?? false),
            'pallet_stock_documents' => $validated['pallet_stock_documents'] ?? \App\Services\Warehouse\PalletStockDocumentService::mode(),
            'lot_tracking_enabled' => (bool) ($validated['lot_tracking_enabled'] ?? false),
            'lot_picking_strategy' => $validated['lot_picking_strategy'] ?? 'fefo',
            // has()-guarded: the default is "allowed", so a form that does not
            // send the switch must not turn hand-typed LOTs off.
            ...($request->has('batch_lot_manual_entry') ? ['batch_lot_manual_entry' => (bool) $validated['batch_lot_manual_entry']] : []),
            ...($request->has('ship_requires_release') ? ['ship_requires_release' => (bool) $validated['ship_requires_release']] : []),
            'workflow_mode' => $validated['workflow_mode'],
            'pin_login_enabled' => (bool) ($validated['pin_login_enabled'] ?? false),
            // Only when sent: a form without the field must not reset the
            // plant language to English.
            ...(! empty($validated['language']) ? ['language' => $validated['language']] : []),
            'schedule_view_mode' => $validated['schedule_view_mode'],
            'schedule_shifts_per_day' => $shiftsPerDay,
            'schedule_show_weekends' => (bool) ($validated['schedule_show_weekends'] ?? false),
            'realtime_mode' => $validated['realtime_mode'],
            'production_tracking_mode' => $validated['production_tracking_mode'],
            'production_flow_mode' => $validated['production_flow_mode'] ?? \App\Support\ProductionFlow::mode(),
            // Each only when sent (the page posts them from the Security tab): a
            // form without one must neither clear nor reset what is stored.
            ...($request->has('cors_allowed_origins') ? ['cors_allowed_origins' => trim($validated['cors_allowed_origins'] ?? '') ?: ''] : []),
            ...($request->has('cors_allowed_methods') ? ['cors_allowed_methods' => trim($validated['cors_allowed_methods'] ?? 'GET, POST') ?: 'GET, POST'] : []),
            ...($request->has('cors_max_age') ? ['cors_max_age' => max(0, min(86400, (int) ($validated['cors_max_age'] ?? 0)))] : []),
            'production_qty_edit_policy' => $validated['production_qty_edit_policy'],
            // Only with the timed policy (the request drops it otherwise), so the
            // stored window survives a switch to another policy and back.
            ...(isset($validated['production_qty_edit_window_minutes']) ? ['production_qty_edit_window_minutes' => (int) $validated['production_qty_edit_window_minutes']] : []),
            'scanner_mode' => $validated['scanner_mode'],
            'unit_identifier_normalize' => (bool) ($validated['unit_identifier_normalize'] ?? false),
            'unit_serial_pattern' => trim($validated['unit_serial_pattern'] ?? ''),
            'unit_psn_pattern' => trim($validated['unit_psn_pattern'] ?? ''),
            'unit_psn_required' => (bool) ($validated['unit_psn_required'] ?? false),
            'unit_psn_unique' => (bool) ($validated['unit_psn_unique'] ?? false),
            'unit_pack_requires_serial' => (bool) ($validated['unit_pack_requires_serial'] ?? false),
            'unit_pack_requires_order' => (bool) ($validated['unit_pack_requires_order'] ?? false),
            'unit_test_fail_policy' => $validated['unit_test_fail_policy'] ?? \App\Support\UnitSerialisation::FAIL_BLOCK,
            'unit_test_max_attempts' => max(1, (int) ($validated['unit_test_max_attempts'] ?? 1)),
            'unit_test_attempts_scope' => $validated['unit_test_attempts_scope'] ?? \App\Support\UnitSerialisation::ATTEMPTS_UNIT,
            'standard_weekly_hours' => (float) ($validated['standard_weekly_hours'] ?? 40),
            'default_pay_type' => $validated['default_pay_type'] ?? 'hourly',
            'default_pay_rate' => isset($validated['default_pay_rate']) && $validated['default_pay_rate'] !== null
                ? (float) $validated['default_pay_rate']
                : null,
        ];

        foreach ($map as $key => $value) {
            DB::table('system_settings')->updateOrInsert(
                ['key' => $key],
                ['value' => json_encode($value)]
            );
        }

        // The flow mode is cached per request; this save bypasses ProductionFlow::set().
        \App\Support\ProductionFlow::forget();
        app(\App\Support\UnitSerialisation::class)->forget();

        // Installation currency — relabels amounts recorded in the old one.
        if (! empty($validated['default_currency'])) {
            \App\Support\CurrencyRegistry::change($validated['default_currency']);
        }

        // Plant timezone — only when submitted, and applied immediately so the
        // redirect that follows already renders in the new zone.
        $timezoneChanged = ! empty($validated['app_timezone']) && $validated['app_timezone'] !== TimezoneRegistry::current();
        if (! empty($validated['app_timezone'])) {
            TimezoneRegistry::save($validated['app_timezone']);
            TimezoneRegistry::apply();
        }

        // Optional feature modules (#144) — only when the section was submitted,
        // so saving unrelated settings never resets the module selection.
        if ($request->has('enabled_modules')) {
            \App\Support\ModuleRegistry::save($validated['enabled_modules'] ?? []);
        }

        Cache::forget(\App\Http\Middleware\DynamicCors::CACHE_KEY);

        // The page posts the language only from the General tab, where its
        // picker is. Saved there, it shows straight away for this admin — even
        // over a stale login-screen choice in the session (#205), and even when
        // the system language itself did not change. Saving any other tab
        // leaves this admin's own choice alone.
        $languageChanged = isset($map['language']) && $map['language'] !== app()->getLocale();
        if (isset($map['language'])) {
            $request->session()->put('locale', $map['language']);
        }

        // A new UI language or plant timezone is read once when the page boots
        // (locale chunk, date helpers), so the browser has to load the page
        // afresh. A full visit from the server, rather than the page reloading
        // itself after an Inertia redirect, so the flash survives into it.
        if ($languageChanged || $timezoneChanged) {
            // In the language the page will load in, not the one it was saved from.
            $request->session()->flash('success', __('System settings updated.', [], $languageChanged ? $map['language'] : null));

            return \Inertia\Inertia::location(route('settings.system', $this->tabSavedFrom()));
        }

        return redirect()->route('settings.system', $this->tabSavedFrom())
            ->with('success', __('System settings updated.'));
    }

    /**
     * The tab the settings form was saved from, so the admin lands back on it.
     *
     * Every tab posts to the same URL, and the page keeps the open tab only in
     * its own address (?tab=…), so the referring URL is where it comes from.
     * Only a tab name is taken from it, never the URL itself.
     *
     * @return array<string, string>
     */
    private function tabSavedFrom(): array
    {
        parse_str((string) parse_url(url()->previous(), PHP_URL_QUERY), $query);
        $tab = $query['tab'] ?? null;

        return is_string($tab) && preg_match('/^[a-z0-9-]{1,40}$/', $tab) && $tab !== 'general'
            ? ['tab' => $tab]
            : [];
    }

    /**
     * The exact report this installation would send, for the admin to read.
     *
     * Built through the same snapshot the job uses, deliberately: a preview
     * assembled by a second code path would be a description of our intentions
     * rather than evidence of what happens. Answers even when telemetry is
     * switched off — "show me what you would send" is most often asked by the
     * person who has just turned it off and wants to know what they stopped.
     */
    public function previewTelemetry()
    {
        return response()->json(
            (new \App\Services\Telemetry\TelemetrySnapshot)->build(),
            200,
            [],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * Forget this installation's pseudonymous id; a new one is minted next time.
     *
     * For the case of a production box cloned to staging, where both copies
     * would otherwise report as the same installation.
     */
    public function resetTelemetryId()
    {
        $ok = \App\Support\TelemetryIdentity::reset();

        return redirect()->route('settings.system', ['tab' => 'security'])->with(
            $ok ? 'success' : 'error',
            $ok
                ? __('Installation ID reset. A new one will be created on the next report.')
                : __('The installation ID could not be reset.'),
        );
    }

    /**
     * Export full system configuration as JSON file
     */
    public function exportSettings()
    {
        $export = [
            'exported_at' => now()->toISOString(),
            'version' => config('version.current'),
            // The webhook network allowlist is security config, not portable data.
            'system_settings' => DB::table('system_settings')
                ->where('key', '!=', \App\Support\WebhookNetworkAllowlist::SETTING_KEY)
                ->pluck('value', 'key')->toArray(),
        ];

        // Everything the import reads back (its table list), so a file round-trips.
        $tables = array_keys(ConfigurationImporter::TABLES);

        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $query = DB::table($table);
            if (Schema::hasColumn($table, 'deleted_at')) {
                $query->whereNull('deleted_at'); // the trash stays here
            }
            $excluded = array_flip(ConfigurationImporter::EXCLUDED_COLUMNS[$table] ?? []);
            $export[$table] = $query->get()->map(fn ($r) => array_diff_key((array) $r, $excluded))->toArray();
        }

        return response()->json($export, 200, [
            'Content-Disposition' => 'attachment; filename="openmes-config-'.date('Y-m-d').'.json"',
        ]);
    }

    /**
     * Import a JSON file: configuration, and/or a production scenario (the
     * `scenario` section) replayed on top of it. One transaction - a scenario
     * event that fails leaves nothing from the file behind.
     */
    public function importSettings(ImportSettingsRequest $request, ConfigurationImporter $importer, ProductionScenarioImporter $scenario)
    {
        $data = json_decode((string) file_get_contents($request->file('settings_file')->getRealPath()), true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($data)) {
            return back()->with('error', __('Invalid JSON file.'));
        }

        try {
            // Without live deltas: a plant file and its scenario touch a thousand
            // rows or more, and each delta is a synchronous call to the websocket
            // server made after the commit - on a slower host enough of them to
            // run the request past its time limit (an empty 500, the data saved).
            // The admin's page reloads after the import; other screens refresh
            // from their snapshot, as after the data import (which mutes too).
            [$imported, $events] = CollectionBroadcaster::muted(fn () => DB::transaction(fn () => [
                $importer->import($data),
                is_array($data['scenario'] ?? null) ? $scenario->import($data['scenario'], $request->user()) : null,
            ]));
            Cache::flush();

            return back()->with('success', $events === null
                ? __(':count configuration items imported successfully.', ['count' => $imported])
                : __('Imported :count configuration items and replayed :events production events.', ['count' => $imported, 'events' => $events]));
        } catch (ScenarioException $e) {
            return back()->with('error', __('The production scenario was not imported - nothing from the file was saved. :message', ['message' => $e->getMessage()]));
        } catch (\Throwable $e) {
            // Logged when the log can be written; a broken log must not turn the
            // answer into an empty 500 that hides why nothing was imported.
            rescue(fn () => report($e), report: false);

            // Admins only reach this screen: the reason is theirs to see, so a
            // failed import on a server can be read without its logs.
            return back()->with('error', __('Failed to import settings - nothing from the file was saved. :message', [
                'message' => class_basename($e).': '.\Illuminate\Support\Str::limit($e->getMessage(), 300),
            ]));
        }
    }

    /** Work-order permissions listed (read-only) on the Access page. */
    private const WORK_ORDER_ABILITIES = [
        ['key' => 'create work orders', 'label' => 'Create work orders'],
        ['key' => 'edit work orders', 'label' => 'Edit work orders'],
    ];

    /**
     * Show the role × tab access matrix. Rows are tabs, columns are roles;
     * Admin is locked to full access (handled in the UI + Gate::before).
     */
    public function showAccess()
    {
        $roles = \Spatie\Permission\Models\Role::with('permissions')->orderBy('name')->get();

        $matrix = [];
        foreach ($roles as $role) {
            $matrix[$role->name] = $role->permissions
                ->pluck('name')
                ->filter(fn ($p) => str_starts_with($p, 'tab:'))
                ->map(fn ($p) => substr($p, 4))
                ->values()
                ->all();
        }

        // The same matrix for the grantable permissions: quality (inspector /
        // disposition) and reading recipe quantities (#344).
        $grantable = [...InspectionPermissions::ALL, \App\Support\RecipeVisibility::PERMISSION];
        // Until the recipe permission exists every role reads recipes
        // (RecipeVisibility::canSee), so the matrix shows it ticked for all of
        // them; saving creates it (updateAccess).
        $recipeDefined = \Spatie\Permission\Models\Permission::where('name', \App\Support\RecipeVisibility::PERMISSION)
            ->where('guard_name', 'web')->exists();
        $grantMatrix = $roles->mapWithKeys(fn ($role) => [
            $role->name => $role->permissions->pluck('name')
                ->when(! $recipeDefined, fn ($names) => $names->push(\App\Support\RecipeVisibility::PERMISSION))
                ->intersect($grantable)->values()->all(),
        ]);

        return Inertia::render('settings/Access', [
            'tabs' => collect(TabRegistry::labels())
                ->map(fn ($label, $key) => ['key' => $key, 'label' => $label])
                ->values(),
            'roles' => $roles->pluck('name')->values(),
            'matrix' => $matrix,
            'grants' => [
                ...array_map(fn ($o) => $o + ['group' => 'quality'], InspectionPermissions::options()),
                ...\App\Support\RecipeVisibility::options(),
            ],
            'grantMatrix' => $grantMatrix,
            // Work-order abilities per role, shown read-only next to the tab
            // matrix: the Orders tab opens the list, these decide who may
            // create or edit there (WorkOrderPolicy). Not editable here.
            'workOrderAbilities' => self::WORK_ORDER_ABILITIES,
            'workOrderAbilityMatrix' => $roles->mapWithKeys(fn ($role) => [
                $role->name => $role->permissions->pluck('name')
                    ->intersect(array_column(self::WORK_ORDER_ABILITIES, 'key'))->values()->all(),
            ]),
            'lockedRole' => 'Admin',
        ]);
    }

    /**
     * Persist the matrix: for each role (except the always-full Admin) replace
     * its tab:* permissions with the submitted set, preserving non-tab perms.
     * The quality grants work the same way, for the roles the form sent them for.
     */
    /**
     * Create a grantable permission on first use. The recipe permission (#344)
     * means "may read recipes" for everyone until it exists, so when it is
     * created here every role gets it first — ticking it for one role must not
     * take it from all the others.
     */
    private function ensureGrantablePermission(string $name): void
    {
        if (\Spatie\Permission\Models\Permission::where('name', $name)->where('guard_name', 'web')->exists()) {
            return;
        }

        \Spatie\Permission\Models\Permission::findOrCreate($name, 'web');

        if ($name === \App\Support\RecipeVisibility::PERMISSION) {
            \Spatie\Permission\Models\Role::where('guard_name', 'web')->get()->each->givePermissionTo($name);
            app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();
        }
    }

    public function updateAccess(UpdateRoleTabAccessRequest $request)
    {
        $validated = $request->validated();
        $access = $validated['access'] ?? [];
        $grants = $validated['grants'] ?? [];

        // The recipe permission must exist before any role's grants apply: an
        // empty list for a role has to take it away, not leave everyone reading
        // recipes because the permission was never created.
        if ($grants !== []) {
            $this->ensureGrantablePermission(\App\Support\RecipeVisibility::PERMISSION);
        }

        foreach (array_unique([...array_keys($access), ...array_keys($grants)]) as $roleName) {
            if ($roleName === 'Admin') {
                continue; // Admin always keeps full access
            }

            $role = \Spatie\Permission\Models\Role::with('permissions')
                ->where('name', $roleName)->where('guard_name', 'web')->first();

            if (! $role) {
                continue;
            }

            $names = $role->permissions->pluck('name');

            if (array_key_exists($roleName, $access)) {
                $names = $names->reject(fn ($p) => str_starts_with($p, 'tab:'))
                    ->merge(collect($access[$roleName])
                        ->filter(fn ($k) => TabRegistry::exists($k))
                        ->map(fn ($k) => TabRegistry::permission($k)));
            }

            if (array_key_exists($roleName, $grants)) {
                foreach ($grants[$roleName] as $name) {
                    $this->ensureGrantablePermission($name);
                }
                $grantable = [...InspectionPermissions::ALL, \App\Support\RecipeVisibility::PERMISSION];
                $names = $names->reject(fn ($p) => in_array($p, $grantable, true))
                    ->merge($grants[$roleName]);
            }

            $role->syncPermissions($names->unique()->values()->all());
        }

        app()[\Spatie\Permission\PermissionRegistrar::class]->forgetCachedPermissions();

        return back()->with('success', __('Tab access updated successfully.'));
    }
}
