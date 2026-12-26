# OpenMES Module Hooks

OpenMES can be extended with **modules** that plug into the core without editing
it. A module hooks into three kinds of extension point:

1. **Domain events** — react to production activity (an order is saved, a step
   completes, any resource changes, a work order is scheduled).
2. **Menu hooks** — add links and dropdowns to the sidebar.
3. **Dashboard widget hooks** — add cards to the admin dashboard.

> **New to modules?** Start with the step-by-step tutorial —
> [`backend/modules/README.md`](backend/modules/README.md) — which builds a working
> module from an empty folder and maps every core piece. This file is the
> **reference** (every hook + payload); the tutorial is the **how-to**.

Three reference modules ship in the repo (all disabled by default):

- [`backend/modules/ExampleShowcase`](backend/modules/ExampleShowcase) — exercises **every** hook; copy it as a starting point.
- [`backend/modules/ExampleHooks`](backend/modules/ExampleHooks) — a smaller "hello world".
- [`backend/modules/OrderPinger`](backend/modules/OrderPinger) — the output of the [step-by-step tutorial](backend/modules/README.md), kept as its tested proof.

## 📋 Contents

- [How modules work](#how-modules-work)
- [Module structure](#module-structure)
- [1. Domain event hooks](#1-domain-event-hooks)
  - [Event catalog](#event-catalog)
  - [Generic CRUD hook — `ResourceChanged`](#generic-crud-hook--resourcechanged)
  - [Scheduling hook — `WorkOrderScheduled`](#scheduling-hook--workorderscheduled)
- [2. Menu hooks](#2-menu-hooks)
- [3. Dashboard widget hooks](#3-dashboard-widget-hooks)
- [4. Page display hooks and filters](#4-page-display-hooks-and-filters)
- [Enabling a module](#enabling-a-module)
- [Best practices](#best-practices)
- [Complete hook reference](#complete-hook-reference)

---

## How modules work

- A module lives in `backend/modules/<Name>/` and is described by a `module.json`
  manifest. The `Modules\` namespace is PSR-4-mapped to that directory, so module
  classes autoload with no extra config.
- `App\Services\ModuleManager` discovers modules (`discover()`) and, for the ones
  that are **enabled**, registers their service provider on every boot
  (`loadEnabled()` in `AppServiceProvider`). A disabled module's provider never
  boots — **zero listeners, zero menu entries, zero widgets, zero runtime cost**.
- All wiring happens in the module's `ServiceProvider::boot()`.

There is no `config/app.php` editing and no `composer.json` provider entry — a
module is dropped into `backend/modules/` and toggled in the UI.

## Module structure

```
backend/modules/YourModule/
├── module.json                         # manifest (name, provider, declared hooks)
├── Hooks.php                           # your event-handler methods (optional convention)
├── Providers/
│   └── YourModuleServiceProvider.php   # boot(): wires events + menu + widgets
├── routes.php                          # your own page routes (optional)
├── views/                              # your own Blade pages/partials (optional)
└── README.md
```

### `module.json`

```json
{
    "name": "YourModule",
    "display_name": "Your Module",
    "version": "1.0.0",
    "description": "What it does.",
    "author": "You",
    "provider": "Modules\\YourModule\\Providers\\YourModuleServiceProvider",
    "hooks": [
        "WorkOrder\\WorkOrderCreated",
        "Resource\\ResourceChanged",
        "Menu\\addItem"
    ],
    "requires": []
}
```

`provider` is a **single** provider class string (must start with `Modules\`).
`hooks` is documentation only — the actual wiring is in the provider.

### The provider

```php
namespace Modules\YourModule\Providers;

use App\Events\WorkOrder\WorkOrderCreated;
use App\Services\MenuRegistry;
use App\Services\WidgetRegistry;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Modules\YourModule\Hooks;

class YourModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Own routes/views first (menu links below may point at them).
        $this->loadViewsFrom(__DIR__.'/../views', 'your-module');
        $this->loadRoutesFrom(__DIR__.'/../routes.php');

        // 1) Domain events
        Event::listen(WorkOrderCreated::class, [Hooks::class, 'onWorkOrderCreated']);

        // 2) Menu hooks
        $menu = app(MenuRegistry::class);
        $menu->addItem('production', 'My Page', url('/modules/your-module'));

        // 3) Widget hooks
        app(WidgetRegistry::class)->register('kpi', [
            'title' => 'My metric', 'metric' => '42',
        ]);
    }
}
```

---

## 1. Domain event hooks

Hooks are plain Laravel events. Listen to them in your provider's `boot()`.
Handlers may be a class with a `handle()` method, an invokable, a closure, or a
`[Class::class, 'method']` pair (the PrestaShop-style "one method per hook" that
`ExampleShowcase/Hooks.php` uses).

```php
use App\Events\WorkOrder\WorkOrderCompleted;

Event::listen(WorkOrderCompleted::class, function (WorkOrderCompleted $e) {
    ExternalErp::notifyCompletion($e->workOrder);   // read + act, never mutate the order
});
```

The **lifecycle** events — `WorkOrderCreated/Updated/Completed`, `BatchCreated`,
`StepStarted/Completed` — fire from the **model layer** (observers /
`$dispatchesEvents`), so they trigger on every save path (admin UI, CSV import,
ERP API, services) without each caller opting in. The others fire from a specific
place: `ResourceChanged` from a wildcard Eloquent listener, `WorkOrderScheduled`
from the planner controller, `UserAssignedToLine` from line assignment, and the
machine events from the signal pipeline.

### Event catalog

| Event | Fires when | Payload |
|---|---|---|
| `WorkOrder\WorkOrderCreated` | a work order is created | `workOrder` |
| `WorkOrder\WorkOrderUpdated` | a work order is updated | `workOrder`, `changes` (array of changed attributes) |
| `WorkOrder\WorkOrderCompleted` | a work order first enters `DONE` | `workOrder` |
| `Batch\BatchCreated` | a batch is created | `batch` |
| `BatchStep\StepStarted` | a step enters `IN_PROGRESS` | `batchStep` |
| `BatchStep\StepCompleted` | a step enters `DONE` | `batchStep` |
| `Machine\WorkstationStateChanged` | the signal pipeline changes a workstation state | `workstation`, `from`, `to`, `state` |
| `MachineMessageReceived` | an inbound MQTT message is parsed | `message` |
| `User\UserAssignedToLine` | a user is assigned to a line | `user`, `line` |
| `Resource\ResourceChanged` | **any** curated resource is created/updated/deleted | `model`, `action` |
| `Schedule\WorkOrderScheduled` | a work order is (re)placed on the planner | `workOrder`, `changes` |

See [Machine Connectivity](docs/machine-connectivity.md) for the signal-pipeline
events (`WorkstationStateChanged`, `MachineMessageReceived`).

### Generic CRUD hook — `ResourceChanged`

Instead of a separate event per entity, **one** event covers create/update/delete
for every user-CRUD-able resource — work orders, customers, materials, lines,
product types, and every other entry in `App\Support\SoftDeleteRegistry::MODELS`.
A single wildcard Eloquent listener re-dispatches it, so you hook any resource
save without wiring each model.

```php
use App\Events\Resource\ResourceChanged;
use App\Models\Customer;

Event::listen(ResourceChanged::class, function (ResourceChanged $e) {
    // $e->action is 'created' | 'updated' | 'deleted'
    // $e->model  is the affected model; $e->type() is its short class name
    if ($e->model instanceof Customer && $e->action === 'created') {
        Crm::push($e->model);
    }
});
```

The **typed** events (`WorkOrderCreated`, `BatchCreated`, …) still fire too — use
those when you care about one specific entity, and `ResourceChanged` when you want
"any resource".

### Scheduling hook — `WorkOrderScheduled`

Fired from the planner whenever a work order's placement changes — assigned to a
line, moved to another day/shift, resized, or unassigned.

```php
use App\Events\Schedule\WorkOrderScheduled;

Event::listen(WorkOrderScheduled::class, function (WorkOrderScheduled $e) {
    // $e->changes = the placement fields that were written
    Calendar::sync($e->workOrder, $e->changes);
});
```

---

## 2. Menu hooks

`App\Services\MenuRegistry` lets a module add entries to the sidebar. They are
bridged to the React frontend as the `moduleNav` Inertia prop and rendered by
`AppLayout`. Because module pages are server-rendered, menu links do a **full page
load** (not an Inertia visit).

```php
$menu = app(MenuRegistry::class);

// (a) inject a link into a built-in dropdown
//     keys: orders | production | structure | hr | maintenance | admin
$menu->addItem('production', 'My Page', url('/modules/your-module'), order: 90);

// (b) declare your own top-level dropdown …
$menu->addGroup('yourmod', 'Your Module', order: 55);
// (c) … and add links to it
$menu->addGroupItem('yourmod', 'Overview', url('/modules/your-module'), order: 10);

// Optional: a Lucide icon, and the access tab the viewer needs to see the entry.
$menu->addItem('warehouses', 'Certificates', '/admin/certificates', order: 35, icon: 'file-badge', tab: 'materials');

// The supervisor sees their own sidebar; reach it with addSupervisorItem()
// (see "Supervisor sidebar" below). The module's routes must let Supervisor in.
$menu->addSupervisorItem('production', 'Register', '/admin/register', order: 90, icon: 'list-checks');
```

Resolve URLs with `url()` (not `route()`) so registration never depends on route
load order or a cached route table.

Every entry a module contributes is tinted with the accent colour in the sidebar,
and lights up as active on its own pages (the registered URL is matched by path).

### Operator panel tabs

A module that ships an operator screen registers it as a tab on the operator
top bar, next to Queue / Workstation:

```php
// label, url, order (built-in tabs are 10 and 20), optional path prefix that
// keeps the tab highlighted (defaults to the link's own path).
$menu->addOperatorItem('Team', url('/operator/team'), order: 30);
```

Operator tabs are Inertia links — the page behind them is a React page under the
module's `resources/js/Pages/`. Wrap it in `@core/layouts/OperatorLayout` to keep
the operator top bar; the tabs show once the page is sent a `line` prop
(`{id, name, code}`). Send `selectedWorkstation` too when the page knows the bench
(`null` means the whole line); leave it out to keep the one the operator has picked. They arrive in the browser as `moduleNav.operator`
and render tinted like sidebar entries.

### Supervisor sidebar

Supervisors have their own menu (their pages live under `/supervisor`), so
`addItem` / `addGroup` entries, which target the admin sidebar, never reach
them. A module whose screen a supervisor uses registers it here too:

```php
// group (orders | production | materials | logistics | reports - any other key
// throws), label, url, order, optional Lucide icon and badge.
$menu->addSupervisorItem('production', 'Pallets', url('/modules/pallets'), order: 60, icon: 'boxes', badge: 'BH');
```

They arrive as `moduleNav.supervisor` and merge into the supervisor dropdowns.
What a supervisor may open is still decided by the route's own middleware.

### Traceability

The traceability console (`/admin/traceability`) takes two filters, both
speaking the same section shape:

```php
// A code core does not know (your carton, your container): return a result
// for it, or pass $found through. The first module that answers wins.
$filters->addFilter('traceability.resolve', fn ($found, array $ctx) => $found ?? $this->resolve($ctx['term']));

// Add sections to any result. $ctx: type (batch | material_lot | pallet | serial
// | component | work_order | customer_order | module), model (what the term
// resolved to, or null) and term.
$filters->addFilter('traceability.sections', fn (array $sections, array $ctx) => [...$sections, ...$this->sections($ctx)]);
```

A result is `['kind', 'id', 'status' => null, 'facts' => [['label', 'value', 'mono', 'link']], 'sections' => [...]]`;
a section is `['key', 'title', 'columns' => [['key', 'label', 'mono', 'link']], 'rows' => [[...]], 'empty' => null]`.
Labels are translated by the module. A column or fact with `link` renders its
value as an identifier that opens its own trace.

### Translations

A module's own strings live in `modules/<Name>/lang/<locale>.json` (the same
source-string-keyed shape as core's `lang/*.json`). The frontend merges them
under the core file at bootstrap — a module can add strings, never redefine a
core one — and the provider loads the same directory for PHP:

```php
$this->loadJsonTranslationsFrom(__DIR__.'/../lang');
```

### Import entities

`ImportRegistry` (Admin → Import) accepts importers from modules through the
`import.entities` filter:

```php
app(FilterRegistry::class)->addFilter('import.entities', fn ($e) => [...$e, MyImporter::class]);
```

`MyImporter` extends `App\Import\AbstractEntityImporter`; the screen, the queued
job, the sample file and the routes pick it up.

### Testing a module

`Tests\Support\ModuleTestCase` registers the module's provider on each test's
fresh application and migrates the module's directory inside the test
transaction (the suite's `migrate:fresh` runs before any provider boots, so a
module's tables are never part of that schema):

```php
class MyModuleTest extends \Tests\Support\ModuleTestCase
{
    protected string $module = 'MyModule';
    protected string $provider = \Modules\MyModule\Providers\MyModuleServiceProvider::class;
    protected string $probeTable = 'my_module_things';
}
```

## 3. Dashboard widget hooks

`App\Services\WidgetRegistry` lets a module add cards to the admin dashboard.
A widget is **structured data** (not a Blade view): the React dashboard renders a
standard card and escapes every field, so a module never ships raw HTML. It is
exposed as the `moduleWidgets` prop by `DashboardController`.

```php
$widgets = app(WidgetRegistry::class);

$widgets->register('kpi', [
    'title'    => 'Open jobs',
    'metric'   => (string) $count,   // optional big number
    'body'     => 'Awaiting start',  // optional caption
    'href'     => url('/modules/your-module'), // optional link
    'external' => true,              // optional: full page load
], order: 50);
```

A value that changes (a count, a status) belongs in a callable, not in an array
built in `boot()`: under Octane a provider boots once per worker, so the array
would keep the value of that moment. The callable runs on every dashboard render
and returns the card, or `null` for none:

```php
$widgets->register('kpi', fn () => ['title' => 'Open jobs', 'metric' => (string) Job::open()->count()]);
```

Zones: `kpi` and `sidebar` render as compact cards in the grid under the core
KPIs; `main` renders as a full-width card at the bottom of the dashboard column.

---

## 4. Page display hooks and filters

`App\Extension\HookRegistry` carries contributions to named points on a page; the
controller that owns the page resolves its points with `renderMany()` and hands them
over as the `hooks` prop, and the page renders `<Hook name=… hooks={hooks} …context />`
from `resources/js/lib/hooks.jsx`. `App\Extension\FilterRegistry` lets a module
change a value core computed. With no module listening, a page is sent `{}` and every
filter returns its default — a community install renders exactly what it did before.

A point that **replaces** a core control (marked below) skips its own control when a
module contributed something it can render. `<Replaceable name=… hooks={hooks} as={Control} …props />`
does this for a whole control. It draws the first contributed component this installation
has, with the control's own props. If there is none, or it fails to render, it draws the
core control.

```php
app(HookRegistry::class)->listen('display.operator.work_order.sections', fn (array $ctx) => [
    'title' => 'Recipe vs weighed',
    'body'  => Recipe::summary($ctx['workOrderId']),
]);

app(FilterRegistry::class)->addFilter('operator.can_logout', fn (bool $can, array $ctx) => $can && ! Panel::isShared($ctx['user']));
```

> A `component` (`ext:<Dir>/<Name>`) is the module's
> `resources/js/Components/<Dir>/<Name>.jsx`. A build that contained the module has it
> compiled in. A module installed from a ZIP registers it at runtime. Building it with
> `openmesModule()` from `@openmes/module` (and `@vitejs/plugin-react`, for JSX) does
> that for every `.jsx` file under `resources/js/Components/`. All of them can then only
> import what `packages/module/contract.js` lists, the module's own files and packages
> it bundles.
>
> - Core's styles cover only the classes core uses, and its translations aren't
>   extended. Bring your own CSS, and send translated texts in `props`.
> - A module is one script, so an error while it loads also takes its pages with it. An
>   older core shares less: use what it may lack only inside components, or have
>   `requires_core` name a core that has it.
> - Module scripts are loaded when the app opens. A tab that was already open when the
>   module was enabled has its components after a reload. Until then they are missing.
> - A component that fails to render is left out, and the rest of the page stays. At a
>   point that replaces a core control, that control is shown instead: in all the shift
>   cells, even if another module's work.
> - A module built before this contributes plain card fields instead.

### Display hooks

Every contribution's `href` must be a path on this site (`/…`) or an http(s) URL;
anything else (`javascript:`, `//host`, a backslash or a control character) is
dropped with a warning in the log. A listener that throws is reported and skipped,
so a failing module loses its contribution instead of breaking the page.

```
display.operator.workstation.shift_cell   context: entry, workOrder, shift, canCorrect   (replaces the whole shift cell)
display.operator.work_order.sections      context: workOrder                 (rendered after the BOM section)
display.operator.quantity_field           props: value, onChange, variant     (replaces the operator's number input, page-wide)
display.operator.layout                   (no context)                        (rendered at the top of every operator screen)
display.admin.layout                      (no context)                        (rendered above the page on every admin screen)
display.admin.process_templates.graph     props: RoutingGraph's               (replaces the routing graph of a process template)
display.settings.system.tabs              contribution: slot, title, component (one tab each on Settings → System)
display.settings.index.cards              context: user; contribution: title, body, href (one card each on Settings)
display.auth.login.before                 (no context)                        (rendered above the sign-in form)
display.auth.login.after                  (no context)                        (rendered below the sign-in form)
```

The PHP-side context a listener receives:

| Hook | Resolved by | PHP context |
|---|---|---|
| `display.operator.workstation.shift_cell` | `Operator\WorkstationController::index` | `line`, `workstation`, `lineId`, `workstationId` |
| `display.operator.work_order.sections` | `Operator\WorkOrderController::show` | `workOrderId`, `workstationId` |
| `display.operator.quantity_field` | `WorkstationController::index`, `WorkOrderController::show` + `::queue` | same as the page's other points |
| `display.operator.layout` | `HandleInertiaRequests` (shared `operatorHooks`) | `user` |
| `display.admin.layout` | `HandleInertiaRequests` (shared `adminHooks`) | `user` |
| `display.admin.process_templates.graph` | `Admin\ProcessTemplateManagementController::show` | `processTemplate` |
| `display.settings.system.tabs` | `SettingsController::showSystemSettings` | — |
| `display.settings.index.cards` | `SettingsController::index` | `user` |
| `display.auth.login.before`, `display.auth.login.after` | `AuthController::showLoginForm` | — |

Notes:

- **`quantity_field`** — `QuantityField.jsx` renders the first contributed component
  this installation has, with `value`, `onChange(value)` (the value, not an event), `variant`
  (`big` for a modal's single field, `compact` inline) and every other input prop
  (`min`, `max`, `step`, `aria-label`, …) passed through.
- **`process_templates.graph`** — the component gets everything core's `RoutingGraph`
  would. To add to that graph rather than build another, render
  `@core/components/flow/RoutingGraph` with the same props and an `extra`: nodes and
  edges drawn around the steps, and how to lay them out (described in
  `RoutingGraph.jsx`). Draw them with `@xyflow/react`, which modules share with core.
  The steps, their links and editing stay core's. After steps are reordered, the page
  reloads only the process and its `hooks`, so the listener runs again.
- **`settings.system.tabs`** — each contribution becomes a tab with value
  `ext-<slot>` (linkable as `?tab=ext-<slot>`) labelled `title`. Its component
  renders outside the core settings form, so core's Save button is not shown
  there: the module saves through its own route.
- **`settings.index.cards`** — each contribution is a card in the list every user
  sees on Settings, after core's own, linking to the module's settings page:
  `title`, optional `body` (the line under it) and `href` (a path on this site or
  an http(s) URL; anything else is not shown). Plain fields, so a module installed
  from a ZIP can add one. The card is a full page load, so the page behind it may
  be Blade or Inertia. The listener gets the signed-in `user` — return `null` to
  leave someone out (a page only admins may open, say). Hiding the card is
  cosmetic: the module's route must still check who may open it (`role:` middleware
  or a policy), since anyone can type the address.
- **`operator.layout`** and **`admin.layout`** are resolved on every Inertia
  response, like any shared prop — a listener should return `null` cheaply where
  it has nothing to show.
- **`auth.login.before`** / **`auth.login.after`** are resolved for a visitor who
  has not signed in: the context carries no user, and what is contributed is
  shown to anybody who can reach the page. They are for a notice or a link — which
  installation this is, single sign-on, a forgotten password — and the form
  between them stays core's own, posting to core's own routes.

### Filters

```
operator.tabs          list of {key, label, url, prefixes}   the operator top bar's core tabs
operator.module_tabs   list of {label, url, order, prefix}   module tabs, per request
operator.can_logout    bool (default true)                   whether the operator chrome shows its logout button
operator.step_time     array (see below)                     operator time shown on a step in the operator panel
production.step_start_blockers  list of strings (default [])  reasons a step may not start; the first one refuses it
nav.hidden             list of hrefs (default [])            built-in sidebar links to hide (admin and supervisor)
```

`nav.hidden` receives `['user' => $user]` and hides only the link - the page keeps
working at its address. Use it when a module replaces a core screen.

`operator.tabs` and `operator.can_logout` receive `['user' => $user]` as context.
`operator.module_tabs` runs over what `addOperatorItem()` registered, on every
request, so a module can show a tab only where it applies without re-registering.
`operator.can_logout` hides the button only — a module that forbids logout must
still refuse the `POST /logout` itself.

`operator.step_time` is for a module that clocks operators on itself, so core has no
open time entry for them: one person working on several orders at once, say. It runs for
every step of the order in the operator's execution panel, with `['step' => BatchStep,
'user' => User]` as context (the user is the one looking), over what core worked out:

```php
$filters->addFilter('operator.step_time', function (array $time, array $ctx) {
    // labor_minutes, machine_minutes, clocked_on, operators_on, machine_running
    $shared = SharedTime::on($ctx['step']);
    if ($shared->isEmpty()) {
        return $time;
    }
    $mine = $shared->has($ctx['user']);

    return [
        'labor_minutes' => $time['labor_minutes'] + $shared->minutes(),
        'operators_on'  => $time['operators_on'] + $shared->count(),
        'clocked_on'    => $time['clocked_on'] || $mine,
    ] + ($mine ? [
        'labor_note' => 'Shared between 3 orders',                               // after the minutes
        'labor_link' => ['label' => 'Open group', 'url' => '/operator/groups/7'], // instead of Clock on / off
    ] : []) + $time;
});
```

Only `labor_minutes`, `operators_on`, `clocked_on`, `labor_note` and `labor_link` are
read back; machine time stays core's. `clocked_on` counts only together with a
`labor_link`: core's *Clock off* ends core's own entries only, so the link is the way off.
While core has an open entry for the user, its button stays and the link is left out. The
`url` must be a path on this site or an http(s) URL. Send the note and the label
translated. What is shown is not stored: the step's recorded time is still the sum of its
time entries. If a listener throws, the error is reported and the panel shows core's own
time, without what other modules added.

`production.step_start_blockers` runs in `BatchService::startStep()` inside the
start's transaction, after core's own checks, with `['step' => BatchStep, 'user' => User]`
as context. Return the list you received plus your reason (a sentence the
operator reads) to refuse the start; core throws it as a `DomainException`, which
the operator panel shows and the API returns as 422. Keep the listener read-only
and cheap: it runs on every start, and on PostgreSQL a failing query inside it
aborts the start's transaction.

#### Validation rules of the QC template API

```
validation.api.qc_templates   rule array   POST /api/v1/process-templates/{id}/qc-templates, PATCH /api/v1/qc-templates/{id}
```

Context: `action` (`store` / `update`) and `template` (the edited
`QualityCheckTemplate`, `null` on create). A module that keeps its own rules for
control templates applies them here too, so the API refuses what its screen
refuses — e.g. a closure on `parameters.*` that rejects a maximum below the
minimum. Add rules; do not remove core ones.

---

## Enabling a module

1. **Admin → Modules → your module → Enable** (or add its name to the
   `system_settings.modules_enabled` set).
2. On a production install with cached routes, run `php artisan route:cache` after
   enabling — module routes are registered at boot, not baked into the core route
   file. (Under Octane, reload workers so the newly enabled provider boots:
   `php artisan octane:reload`.)

Disable it again and every hook detaches — back to zero runtime cost.

---

## Best practices

1. **Never mutate core state from an event handler.** Handlers observe; they must
   not save/update the core models they are notified about, or you can cause
   double counts, re-entrant events and broken transactions. Do your side effects
   (notify, export, write your own tables) instead.
2. **Keep listeners focused** — one listener per concern. Register several rather
   than one giant closure.
3. **Queue heavy work** — implement `ShouldQueue` on listeners that call slow
   external systems, so they run in the background.
4. **Handle your own errors** — wrap external calls in try/catch and log; don't let
   your failure break the user's save or other listeners.
5. **Don't rely on listener order** across modules.
6. **Version and document** your module (`README.md`, semantic `version`).

```php
use Illuminate\Contracts\Queue\ShouldQueue;

class SyncToErp implements ShouldQueue
{
    public function handle(\App\Events\WorkOrder\WorkOrderCompleted $e): void
    {
        try {
            Erp::sync($e->workOrder);
        } catch (\Throwable $ex) {
            \Log::error('ERP sync failed', ['wo' => $e->workOrder->id, 'err' => $ex->getMessage()]);
        }
    }
}
```

---

## Complete hook reference

**Domain events** (`App\Events\…`): `WorkOrder\WorkOrderCreated`,
`WorkOrder\WorkOrderUpdated`, `WorkOrder\WorkOrderCompleted`, `Batch\BatchCreated`,
`BatchStep\StepStarted`, `BatchStep\StepCompleted`,
`Machine\WorkstationStateChanged`, `MachineMessageReceived`,
`User\UserAssignedToLine`, `Resource\ResourceChanged` (generic CRUD),
`Schedule\WorkOrderScheduled`.

**Menu** (`App\Services\MenuRegistry`): `addItem`, `addGroup`, `addGroupItem`, `addSupervisorItem`.

**Widgets** (`App\Services\WidgetRegistry`): `register` — zones `kpi`, `main`,
`sidebar`.

**Display hooks** (`App\Extension\HookRegistry`): `display.operator.workstation.actor`,
`display.operator.workstation.shift_cell`, `display.operator.work_order.sections`,
`display.operator.quantity_field`, `display.operator.layout`,
`display.admin.layout`, `display.admin.process_templates.graph`,
`display.settings.system.tabs`, `display.settings.index.cards`,
`display.auth.login.before`, `display.auth.login.after`.

**Filters** (`App\Extension\FilterRegistry`): `operator.tabs`,
`operator.module_tabs`, `operator.can_logout`, `operator.step_time`, `import.entities`,
`traceability.resolve`, `traceability.sections`, `validation.api.qc_templates`.

---

## Support

- Issues: <https://github.com/Mes-Open/OpenMes/issues>
- Want a new hook? Open an issue with the name, when it should fire, its payload,
  and your use case.
