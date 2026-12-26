<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'inertia';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    ...$user->only('id', 'name', 'username', 'email', 'tenant_id'),
                    'roles' => $user->getRoleNames(),
                    'initial' => mb_strtoupper(mb_substr($user->name, 0, 1)),
                    // Admin-panel tabs this user may access — drives nav filtering.
                    // Backend enforcement is in TabAccessMiddleware; this is UX only.
                    // In the admin's supervisor or operator view: the tabs that
                    // role grants, so the preview's menus match what it sees.
                    'accessibleTabs' => $this->shownTabs($user, $request),
                    // Operators get the line-selection workflow; the admin sidebar
                    // lists "Lines" first for them.
                    'isOperator' => $user->hasRole('Operator') || $user->account_type === 'workstation',
                    // Granted admin tabs as {key,label,url} — drives the operator
                    // screen's sidebar (OperatorLayout) so operators can reach the
                    // panel pages they've been given. Empty when none granted.
                    'accessibleTabLinks' => $this->accessibleTabLinks($user, $request),
                    // Ability flags for UI gating (hide buttons the user can't
                    // use). UX only — controllers and Form Requests enforce.
                    'can' => [
                        'createWorkOrders' => $user->can('create', \App\Models\WorkOrder::class),
                        'editWorkOrders' => $user->can('edit work orders'),
                    ],
                ] : null,
            ],
            // The administrator's view switcher (admin | supervisor | operator).
            // Sent only to Admins — null for everyone else, so no other role ever
            // receives the bar. Presentation only; permissions do not change.
            'viewAs' => \App\Support\ViewAs::current($request),
            // Optional feature modules switched on for this installation. The
            // admin nav gets this filtering for free through `accessibleTabs`
            // (TabRegistry consults ModuleRegistry); the supervisor tree is gated
            // by role rather than by tab, so it needs the list directly to hide
            // entries for a module an admin has turned off.
            'enabledModules' => fn () => \App\Support\ModuleRegistry::enabled(),
            // Nav chrome needs the alert badge and a CSRF token for the
            // logout form. Lazy closures so they only run when a page renders.
            'nav' => [
                'alertCount' => fn () => $this->alertCount($user),
            ],
            // Menu items registered by enabled modules via MenuRegistry. The old
            // Blade sidebar read the registry directly; the React sidebar can't,
            // so bridge it here. Only enabled modules populate the registry
            // (AppServiceProvider boots their providers), so this is self-gating.
            //   items:  { <builtin-group>: [{label,url,order}] } injected into
            //           existing dropdowns (orders|production|structure|hr|
            //           maintenance|admin).
            //   groups: [{id,label,order,items:[{label,url,order}]}] custom
            //           top-level dropdowns a module declares on its own.
            'moduleNav' => [
                'items' => fn () => app(\App\Services\MenuRegistry::class)->getAllItems(),
                'groups' => fn () => app(\App\Services\MenuRegistry::class)->getGroups(),
                //   operator: [{label,url,order,prefix}] extra tabs on the operator
                //           panel's top bar (OperatorLayout), Inertia links.
                'operator' => fn () => app(\App\Services\MenuRegistry::class)->getOperatorItems(),
                //   supervisor: { <group>: [{label,url,order,icon,badge}] } entries in the
                //           supervisor sidebar's groups (MenuRegistry::SUPERVISOR_GROUPS).
                'supervisor' => fn () => app(\App\Services\MenuRegistry::class)->getSupervisorItems(),
                //   hidden: [href] built-in sidebar entries an install hides
                //           (filter `nav.hidden`) - e.g. a module that replaces a
                //           core screen. Only the link goes; the page still works.
                'hidden' => fn () => array_values(array_unique(array_filter(
                    (array) app(\App\Extension\FilterRegistry::class)->filter('nav.hidden', [], ['user' => $request->user()]),
                    'is_string',
                ))),
            ],
            // Compiled frontends of modules installed after this app was built.
            // Their pages are not in the bundle — nothing rebuilds it on a
            // running system — so the browser fetches each module's own file and
            // the module registers its pages before the first render.
            // Plain closure, not Inertia::lazy: app.jsx reads this off the initial
            // payload on a cold load, which a lazy prop would omit.
            'moduleAssets' => fn () => app(\App\Services\ModuleManager::class)->frontendAssets(),
            // Operator chrome (OperatorLayout). Each is a seam a module can bend
            // without core knowing which module, or why:
            //   operatorTabs:      the top bar's own tabs, through filter `operator.tabs`
            //   operatorCanLogout: whether the logout button shows, filter `operator.can_logout`
            //                      (UX only — a module that forbids logout refuses the POST itself)
            //   operatorHooks:     display hook `display.operator.layout`, rendered at the
            //                      top of every operator screen
            // With no module listening these are the defaults, `true` and `{}`.
            'operatorTabs' => fn () => $this->operatorTabs($user, $request),
            'operatorCanLogout' => fn () => (bool) app(\App\Extension\FilterRegistry::class)
                ->filter('operator.can_logout', true, ['user' => $user]),
            'operatorHooks' => fn () => app(\App\Extension\HookRegistry::class)
                ->renderMany(['display.operator.layout'], ['user' => $user]),
            // The same seam for the admin chrome (AppLayout): display hook
            // `display.admin.layout`, rendered above the page on every screen
            // that uses it. For something an administrator has to see wherever
            // they are -- a licence about to lapse, a maintenance window -- and
            // `{}` with no module listening.
            'adminHooks' => fn () => app(\App\Extension\HookRegistry::class)
                ->renderMany(['display.admin.layout'], ['user' => $user]),
            // With a single line, select-line opens it directly, so a "switch
            // line" button would only land back where the operator already is.
            'operatorCanSwitchLine' => fn () => $user !== null
                && \App\Models\Line::selectableBy($user)->count() > 1,
            // Which part of the installation the user is looking at, when a
            // module divides it into scopes (plants, …) — the header switcher.
            // Null without such a module, and then the header shows nothing.
            'scopeSwitcher' => fn () => $user
                ? app(\App\Extension\Contracts\ScopeProvider::class)->switcher($user)
                : null,
            'csrf_token' => fn () => csrf_token(),
            'appVersion' => fn () => config('version.current'),
            // The commit and build date beside it (#248) — signed-in users only:
            // the exact build tells a visitor which fixes the installation lacks.
            'appBuild' => fn () => $user !== null ? \App\Support\BuildInfo::get() : null,
            // i18n: the active locale + the switcher's options. The frontend
            // loads the matching lang/<locale>.json chunk itself (see lib/i18n).
            'locale' => fn () => app()->getLocale(),
            'locales' => fn () => config('app.available_locales'),
            // Plant timezone — the frontend formats all dates/times in this zone
            // (config/app.php → APP_TIMEZONE) instead of the viewer's browser zone.
            'timezone' => fn () => config('app.timezone'),
            // Installation currency (ISO 4217) — lib/money.js formats every
            // pay and cost amount with it.
            'currency' => fn () => \App\Support\CurrencyRegistry::current(),
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
                'info' => fn () => $request->session()->get('info'),
                // The accounts a just-installed example company created, with
                // their one-time passwords, shown to the administrator once.
                // Flashed by the onboarding / Settings → Data controllers.
                'demoAccounts' => fn () => $request->session()->get('demoAccounts'),
            ],
        ];
    }

    /**
     * Tab keys the user can access (from TabRegistry), for nav filtering.
     *
     * @return array<int, string>
     */
    private function accessibleTabs($user): array
    {
        return $this->accessibleTabs ??= \App\Support\TabRegistry::accessibleFor($user);
    }

    /**
     * The tabs the interface is drawn with. An administrator previewing the
     * supervisor or operator view sees the tabs that role grants, not their own:
     * otherwise the preview would list every admin tab (the supervisor menu
     * showed Machine counters, the operator screen every admin page), which no
     * member of that role sees. Presentation only; access checks use the user's
     * own permissions.
     *
     * @return array<int, string>
     */
    private function shownTabs($user, Request $request): array
    {
        return match (\App\Support\ViewAs::current($request)) {
            \App\Support\ViewAs::SUPERVISOR => \App\Support\TabRegistry::accessibleForRole('Supervisor'),
            \App\Support\ViewAs::OPERATOR => \App\Support\TabRegistry::accessibleForRole('Operator'),
            default => $this->accessibleTabs($user),
        };
    }

    /** Memoised per request; this middleware instance does not outlive one. */
    private ?array $accessibleTabs = null;

    /**
     * Accessible tabs as {key, label, url}, in registry order — for the operator
     * screen's sidebar. Labels are English keys; the frontend translates them.
     *
     * @return array<int, array{key: string, label: string, url: string|null, prefixes: list<string>}>
     */
    private function accessibleTabLinks($user, Request $request): array
    {
        $labels = \App\Support\TabRegistry::labels();
        $registry = \App\Support\TabRegistry::all();

        $keys = $this->shownTabs($user, $request);

        return array_map(
            fn (string $key) => [
                'key' => $key,
                'label' => $labels[$key] ?? $key,
                'url' => \App\Support\TabRegistry::url($key),
                // Every page the tab opens, so a menu can link to one the user
                // does not already reach another way (the supervisor's own
                // /supervisor twin of an admin page).
                'prefixes' => array_values($registry[$key]['prefixes'] ?? []),
            ],
            // Resolved once per request — the tab set is not cheap to compute
            // and both this and the `accessibleTabs` prop need it.
            $keys,
        );
    }

    /**
     * The operator top bar's core tabs, as data a module may filter. Labels are
     * English keys; the frontend translates them. A tab is active while the path
     * starts with any of its `prefixes`.
     *
     * @return list<array{key: string, label: string, url: string, prefixes: list<string>}>
     */
    private function operatorTabs($user, Request $request): array
    {
        $tabs = [
            ['key' => 'queue', 'label' => 'Queue', 'url' => '/operator/queue', 'prefixes' => ['/operator/queue', '/operator/work-order']],
            ['key' => 'workstation', 'label' => 'Workstation', 'url' => '/operator/workstation', 'prefixes' => ['/operator/workstation']],
            ['key' => 'unit_labels', 'label' => 'SN labels', 'url' => '/operator/unit-labels/station', 'prefixes' => ['/operator/unit-labels']],
            ['key' => 'packing', 'label' => 'Packing', 'url' => '/operator/packaging', 'prefixes' => ['/operator/packaging']],
        ];
        // Only the screens this bench's step needs (a packing bench sees Packing
        // only); staff and the whole-line view keep every tab. Worked out on the
        // operator shell only - other pages skip the queries.
        if ($user && $request->routeIs('operator.*')) {
            $screens = app(\App\Services\Production\OperatorScreens::class)->forRequest($request);
            $tabs = array_values(array_filter($tabs, fn ($tab) => in_array($tab['key'], $screens, true)));
        }
        // Inbound inspections follow the person, not the bench: whoever holds
        // an inspection permission (InspectionPolicy) sees the tab everywhere.
        if ($user?->can('viewAny', \App\Models\Inspection::class)) {
            $tabs[] = ['key' => 'inspections', 'label' => 'Inspections', 'url' => '/operator/inspections', 'prefixes' => ['/operator/inspections']];
        }

        return array_values(app(\App\Extension\FilterRegistry::class)->filter('operator.tabs', $tabs, ['user' => $user]));
    }

    private function alertCount($user): int
    {
        if (! $user || ! $user->hasAnyRole(['Admin', 'Supervisor'])) {
            return 0;
        }

        try {
            return \App\Http\Controllers\Web\Admin\AlertController::totalCount();
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
