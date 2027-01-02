# Changelog

All notable changes to OpenMES are documented in this file.
Format based on [Keep a Changelog](https://keepachangelog.com/).

---

## [Unreleased]

### Added

- **One page for API keys, each with its own permissions.** *Settings → API Tokens* is now
  *Settings → API Keys*: tokens and ERP keys are created with one form and shown in one list.
  - *Selected permissions* is the default; *Read-only*, *Full API access* and *Machine gateway*
    are the other choices, and full access has to be picked on purpose.
  - Keys no longer depend on the ERP integration module; switching it off only stops its own
    permissions.
  - Existing tokens and keys keep working (#345).
- **Modules can add their own API key permissions.** A module with REST endpoints of its own can
  register scopes for them, and an admin grants them like the core ones, so a terminal or a payroll
  system gets a key for exactly what it needs. Core scopes cannot be changed by a module. When the
  module is disabled its scopes stop working, and the key's row says so.
  `GET /api/v1/api-keys/scopes` lists every scope that can be granted (#345).
- **Machine data in Traceability.** Tracing a work order or a batch now shows what the machines
  recorded while it was made, using the production context stored on every machine event.
  - **Devices:** every connection and workstation that reported, its link status now, first and
    last signal, good and rejected counts, and the longest silence while a step was running, so
    a gap in the record stands out.
  - **Measured values:** min, max, average, sample count and last reading for each telemetry
    value (temperature, pressure, recipe...).
  - **Alarms and state changes:** newest first, each with the batch and step it happened in.

### Fixed

- **Switching a module on or off over the API now works like on the Modules page.**
  - The running server is reloaded, so the module's pages and endpoints appear or stop at once
    instead of after a restart.
  - Enabling creates the module's tables and runs its installer first. If that fails, the module
    stays disabled and the answer is `422` with the reason.
  - A module that needs a newer OpenMES is refused with `422`, an unknown one with `404` (#345).
- **API keys show when they expire**, and an expired key no longer looks like a working one (#345).
- **Creating an API key over the API is checked more strictly.** An integration of another tenant
  can no longer be linked, and `scopes` and `ip_allowlist` must be plain lists (#345).
- **Interactive 3D viewers for engineering documents now open.** Uploading the HTML viewer
  exported from a CAD tool used to show an empty frame.
  - A single-file export, which carries its viewer and model inside the HTML, runs again.
    This is the usual output of CAD "save as HTML" exports.
  - In a .zip package, the viewer can load its own model data, modules, fonts and images by
    relative path, so packages work as exported, without editing their HTML.
  - Viewers that compile WebAssembly at runtime work too.
  - Each viewer can still reach only its own files. It cannot call the OpenMES API, open
    another document, contact an outside server, read the user's session or change the
    page around it.
  - A viewer link now stays valid for 30 minutes instead of 5, so large assemblies that load
    parts on demand keep working while an operator has the viewer open. Set
    `ENGINEERING_VIEWER_TTL` (seconds) to change it.

## [0.31.0] - 2026-12-25

### Security

- **Issue and attachment access over the API now follows the web screens.**
  - Issues are listed and opened only within the user's own plant; operators see the issues
    of their assigned lines and the ones they reported.
  - Acknowledging, editing, resolving and closing an issue, recording its disposition and
    managing its corrective actions now need the same permissions as on the Issues page
    (Supervisor or Admin by default).
  - Attachments can be listed, downloaded, uploaded and deleted only by users who can see
    the work order, batch, issue or maintenance event they belong to.

### Added

- **Production flow on the dashboard.** A new card under *Last 30 days* shows four
  numbers as one set:
  - work in progress now: orders underway and batches by the step they are at or wait for;
  - quality yield, (produced − scrap) ÷ produced, per line and per product. It is the
    Scrap Reports maths, so yield and the scrap rate add up to 100 %;
  - output per shift with a 30-day trend and pcs/h. A night shift counts for the day it
    started, and the running shift matches *Output per hour*;
  - lost downtime, with the main reasons.

  The line filter narrows the whole card, and it can be switched off under *Dashboard
  Setup*. The work order report now calls produced ÷ planned **Plan attainment** instead
  of "Yield", so the two numbers are no longer confused (#343).

- **The recipe can be hidden from a role.** A new permission in *Settings → Access → Recipe*,
  *See recipe quantities*, held by every existing role after the upgrade. Taken from a role, its users
  no longer get the quantities and proportions of materials: on the operator's order screen (bill of
  materials, need / have / missing, "can build"), in the order queue, on the supervisor's and admin's
  order pages, in the "how much can we make" hint, in the lot pick before a step and on the packing
  station, and the BOM, material and allocation-preview API endpoints refuse or leave them out (the
  material's stock history keeps receipts and adjustments, not what production took). They
  are removed on the server, so they are not in the page data either, and stock messages name the
  material without the quantity. The order still says which material, at which step and from which
  lot; lots are chosen without quantities and the server fills them, in the order chosen (#344).

- **Machine data is tied to the work order it was recorded for.** A machine is assigned to a
  workstation, and every machine event it reports (telemetry such as temperature or
  pressure, alarms, state changes, counter pulses) is now stored with the work order, batch
  and step that were running on that workstation at the moment the machine reported it. The
  machine does not need to know any order IDs.
  - The reported time decides, so readings a gateway buffered during a network outage land
    on the order that was running when they were taken.
  - When nothing was running (changeover, downtime) or several orders ran at once on the
    same workstation, the event keeps only its workstation instead of a guessed order.
  - Events recorded before this version keep no order.

- **A production counter can follow the step in progress.** In *Connectivity → Counters* a
  counter can be set to count on whichever step is running on its workstation, instead of
  being pinned to one batch step and reassigned by hand for every order. Readings taken while
  no step, or more than one, is running wait for review as before. A workstation can have one
  such good-count channel, and a step with its own pinned channel is left to that channel so
  no part is counted twice.

- **The exact build next to the version.** A Docker image now records the commit it was built from
  and when, and the version badge shows the short commit (`v0.29.3 · 8f90f82`); *Settings → System*
  and the badge's tooltip give the full commit and the build date, and the ERP key check
  (`GET /api/v1/erp/me`) returns them as `app_commit` and `app_built_at`. Built without a `.git`
  directory (from a downloaded archive), the image has only the date; a successful in-app update
  removes the image's record, since the code running is then the release's. Only signed-in users
  see it (#248).

- **A process template shows when its product is a semi-finished part.** The header has a
  light blue tint and a *semi-finished* label. It also says which material it makes and
  which products it goes into. A product is one when it is part of another active product
  (as itself, or as a material it makes), or when it makes a material of the
  *Semi-Finished Product* type. A product for sale that only makes a material to trace its
  lots is not one.

- **How much can we make?** When creating an order, the form now shows under *Planned Qty*
  how much of the product there is material for, after the planned orders have taken
  theirs, and which component runs out first. It uses the BOMs chosen in the form, and turns
  amber when the order asks for more. It never blocks saving. Products counted in pieces
  get a whole number.

- **What we can make.** A new page under *Schedule* shows this for every active product:
  how much available stock allows, how much is left for it after the planned orders, and
  which component runs out first. The figures are the same as in the order form. Each
  product is counted on its own: products can share materials, so the quantities don't add
  up. A part kept as a material counts only as far as it is in stock. A part added to the
  BOM as a product is checked only when a material has the same code. Otherwise its row
  names it. Products without a figure say why, here and under *Planned Qty* in the order
  form. The page needs the *Schedule* tab.

- **A line can run several work orders at once in the planner.** The line form has a new
  *Parallel work orders* field (`lines.max_parallel_orders`, default 1); on edit it shows
  how many workstations the line has. The planner marks an overlap, and asks before saving
  one (HTTP 409), only when more orders than this share a moment on the line. Orders that
  touch end to start never count as running together. The default of 1 keeps the old rule
  on every existing line. The conflict dialog now shows the server's reason. The field is
  also in the line API (`POST`/`PATCH /api/v1/lines`) and on the planner board's lines.
  The limit covers placing orders on the planner board; the finite scheduler
  (auto-schedule, simulation) does not read it yet.
  The line edit page now also loads the stored planning efficiency instead of showing 100.

- **Change history on a process template.** *Change history* on the template page
  lists every change to the template, newest first. Each entry is a plain sentence
  with who made the change and when, e.g. *Step 3 "Mixing" deleted*, *Checklist item
  "Check pH" added* on a step, or *Name: Mixing → Blending*. Recorded changes:
  - the template itself (name, active flag, ideal cycle);
  - its steps and the order of the steps;
  - each step's checklist items, outputs, media and photos;
  - BOM lines.

  Changes are recorded whether they come from the admin panel, the REST API or the
  ERP import.

- **New version as a copy.** *New version* (on the template page and in the list of
  versions) creates the next version of a product's process template as a full copy:
  steps, checklists, outputs, media and photos with their files, BOM and quality-check
  templates. The copy starts inactive, so it can be edited before new orders use it;
  orders keep the version they were released with. The list shows which version each
  copy was made from. *New template* still starts empty.

- **Modules can hide built-in sidebar links.** Filter `nav.hidden` (list of hrefs) removes
  core entries from the admin and supervisor sidebar, e.g. when a module replaces a core
  screen; the page itself keeps working at its address. See HOOKS.md.

- **Modules can label issues on the Issues page.** A module fills the `issues.references`
  filter (issue id → label, e.g. a non-conformance number) and *Issues* shows a **Reference number**
  column (searchable, sortable) plus the label in the disposition and actions dialogs.
  Without such a module nothing changes. Labels load with the page, so an issue filed
  since shows its label after a reload.

- **A module can extend the routing graph of a process template.** The new
  `display.admin.process_templates.graph` hook replaces it with a module's component.
  That component can reuse core's graph and add its own nodes and lines around the steps,
  while editing stays core's. If it fails to render, core's graph is shown. At any other
  display hook, a component that fails to render is now left out instead of taking the
  page with it, and the operator's number input and shift cells go back to core's own.
  The number input now takes the first component that is installed, not only the first
  one contributed. Modules
  installed from a ZIP can now contribute components to any display hook. They have to be
  built with the `@openmes/module` from this version. For them, the module contract now
  includes `@xyflow/react` and `RoutingGraph`. Modules that are already installed keep
  working. Building a module now includes every `.jsx` file under its
  `resources/js/Components`, so from core these can only import what the contract lists.
  See `HOOKS.md`.

- **Module entries in the supervisor menus take an icon and a badge.** `addSupervisorItem()`
  now also accepts an optional icon and badge and can add to the materials and logistics
  dropdowns, so a supervisor reaches a module's register or approval queue from the menu.
  See HOOKS.md.

- **Shelf life on the product, batch expiry known from the start.** A product type takes a
  shelf life (days or months). A new batch gets its expiry date when it is created — the
  creation day plus the shelf life, months without overflow (31 Jan + 1 month = 28/29 Feb) —
  and the operator's batch bar shows it next to the LOT, so the date printed during packaging
  comes from the system. Releasing for sale no longer overwrites an existing expiry with
  "completion + 3 years"; that default remains only for a batch of a product without a shelf
  life that has no expiry yet.

- **Batch LOT rules.** A LOT belongs to one live batch: creating, renaming or restoring a batch
  with a LOT another batch uses is refused (and a partial unique index backs it). New setting
  *Batch LOT can be typed by hand* (Settings → System → Production Rules, on by default): off,
  the operator and the API cannot type a LOT and every batch LOT comes from the LOT sequence.

- **Ship only goods released for sale** (setting, off by default). A pallet ships only when its
  batch — or every started batch of its work order — is released for sale and the order is not
  blocked by an open non-conformance.

- **Modules can validate QC templates written over the API.** Filter
  `validation.api.qc_templates` on `POST /api/v1/process-templates/{id}/qc-templates` and
  `PATCH /api/v1/qc-templates/{id}`. See HOOKS.md.

- **Modules can extend the traceability console.** Two filters: `traceability.resolve`
  answers for a code only a module knows (its carton, its container), `traceability.sections`
  adds sections to any trace (a batch's cartons and pallets, the containers a lot went
  into). Recall readiness then covers what modules record, in one place. See HOOKS.md.

### Changed

- **Settings → Access says what the tab table does not do.** It covers the admin panel only — the
  Supervisor and Operator screens come with the role; a tab is not read-only; creating and editing
  orders needs a permission on top of the Orders tab; and the quality permissions work without any
  tab, on the operator screen too. The administrator guide explains the same (#352).

- **The planner checks material in the order the plan runs.** Each order was checked on its
  own, so the same stock could cover several of them. Planned orders now take material one
  after another: orders in progress first, also while paused, blocked or on hold, then by
  start. Orders in other weeks and on other lines count too. An order that is short takes
  nothing, so it doesn't hold up the ones behind it, unless it is in progress: that one
  keeps what there is. The order on the board decides, so a changed shift counts, and
  segments on inactive lines don't. Material an operator returned is no longer counted
  twice, what a finished batch gave back is needed again, material booked by packing on a pallet no longer counts as still needed, and BOM
  lines for another product no longer count as missing material. The shortage tooltip shows
  what orders ahead take. Backlog orders now show shortages as well, each checked against
  what the plan leaves. Starting a batch is still checked against current stock only. With
  5,000 open orders, working this out adds about a second to the board. When orders keep
  changing, the board now waits 5 seconds after a refresh before it shows the next changes
  together. The first change, and your own, still show at once.

- **Automatic scheduling leaves planned orders their material.** A run now also leaves out
  the material of orders it doesn't schedule that are in progress or have a planned start.
  It used to count only the orders in the run, so new orders could be planned with material
  that was already spoken for. Orders in progress, in the run or outside it, take theirs
  first. A step that is already running stays in the schedule when its order is short, and keeps
  its workstation ahead of waiting work of a higher priority. A
  draft can't be applied once there is no longer enough material for an order it placed.

- **An order planned for a week keeps the year that week belongs to.** The import filled in
  the calendar year, so at New Year a week could count as the one a year earlier or later: 1
  January 2027, for example, is in week 53 of 2026. *Year* now starts empty in a weekly
  import, which saves the year in which the week is closest to today. A year that is entered
  is the one the week belongs to, and week 53 is refused in a year without one. If the week
  is changed through the planner API, its year changes with it (`production_year` can be
  sent too), and undo restores both. A month and year in an import leave an order planned
  for a week in that week, with its year and without a month, so it stays on the board. A week or month
  imported without a year gets it when the file is uploaded, also when the import waits in
  the queue past New Year, and a week the year doesn't have is never saved. The planner, the material check and line load all
  use the saved year. The planner board used to show an order in that week of every year,
  and the month view left out its last week when that was only partly in view. A migration
  fills in a missing year, and moves a week 53 saved with a year that has none to the year
  next to it that has one (an import on 1 January 2027 saved week 53 of 2027). A saved week
  and year that exist are never changed, as a year that was typed in can't be told from one
  the import filled in: an order imported around New Year can still have the calendar year.
  Import it again with its week, or move it on the planner, to fix it. An order in a week
  that doesn't exist is now in the backlog: it used to be on no board.

- **Clearer Polish labels for the production flow setting.** In Settings → System →
  Production, the section is now "Przekazywanie sztuk między krokami" and its options
  "Całą partią" and "Na bieżąco". The old title used the same word as one of the options,
  which made that option look like the default. Messages and hints that name the setting
  or its options (e.g. step corrections, the process template hint, the configuration
  import) use the new wording too. English is unchanged.

- **Process template edits reach orders that have not started, and only those.** An
  order now freezes each step's checklist items, typed outputs and work-instruction media
  together with its steps. Editing a template (steps, checklist, outputs, media — from the
  admin pages, the REST API or an import) leaves orders **in progress** exactly as they
  were released: a checklist item added later does not block them, a deleted required
  output still has to be recorded, new media is not shown. Orders **not started yet**
  (PENDING / ACCEPTED, nothing produced, no step started) take the edit: their steps
  get a new configuration version (reason *process template edited*, kept in the order's
  version history) and the steps of their batches are rebuilt — keeping a step's manual
  workstation assignment, scheduled operations and documents when the step is still in
  the process. Their BOM is rebuilt from the template too, as when an order is created
  (BOM edits of the template now reach them as well): a material removed from the template
  leaves the order, a new one is added, and a material consumed during a step follows that
  step when steps are reordered — order BOM lines now record the step they belong to, and
  the order screen shows the step's name next to the material. An order with any material
  already allocated counts as started and is not touched. Deleting a step that materials
  are consumed at asks what happens to them — remove them from the BOM, or move them to
  another step of the template (web and API; without a choice the delete is refused with
  the materials named). The refresh runs as a queued job after the
  edit is saved (a rolled-back edit changes nothing). The template page says how many
  orders keep the previous version, how many will take the change and how many use the
  template only as an additional BOM (not updated). An operator acting on a step that was
  rebuilt meanwhile is asked to reload. Media deleted from a template stays viewable only
  to users who can open an order still released with it. Orders released before this
  change keep reading the live template. Deleting a checklist item or output stays a soft
  delete; permanently deleting a template row that has values recorded against it is
  refused. Deleting a step no longer risks a unique-index clash while renumbering.

### Fixed

- **Reclassified material keeps its lot.** Reclassifying a quantity out of a lot to another
  material (a regrade, from the work order's materials panel or the API) took it off the lot
  but added it to the target as stock no lot accounted for: it could not be picked by lot,
  and a recall of the source lot did not reach it. When the target material is tracked by
  lot, the quantity now lands in a new lot of it, numbered after the source lot
  (`L-100-R12`), with the source lot's supplier references, dates, warehouse and quality
  status (a lot on hold stays on hold). A recall of the source lot lists the regraded lots
  and the orders that used them, and the backward trace of a regraded lot leads to the lot
  it came from. Reclassifications done before this version are not changed.

- **A batch created by mistake can be deleted.** A new switch in *Settings → System → Production*,
  *Allow deleting batches* (off by default), gives a batch nobody has worked on yet a *Delete* button
  with a confirmation on the operator's order screen. Nobody has worked on it means no step started,
  finished or skipped, nothing produced, and nothing recorded against it (material, confirmations,
  quality checks, serial units, issues, …); the order must not be closed or on hold, and no change
  request may take effect from it. The batch is not hidden: it is cancelled and shown as *Deleted*,
  with who deleted it and when, on the operator's, supervisor's and admin's order pages and in
  traceability. Its number is not reused; its LOT is freed, so the batch can be made again with the
  same LOT. No more work can be recorded on a cancelled batch (#478).

- **A copy of a module no longer shows up as a second install.** Any directory under `modules/`
  with a `module.json` was listed, so an updater's rollback copy appeared in *Admin → Modules*
  as a second, enabled module with its own *Uninstall*. Only a directory named after its module
  is listed now; anything else is skipped and logged once (#333).

- **Supervisors see the admin pages granted to them.** An admin tab granted to Supervisor in
  *Settings → Access* (e.g. *Schedule*) worked only by typing its address. The supervisor menu
  now has an *Admin panel* group with a link to each granted page. Tabs the supervisor already
  has as their own screens (orders, dashboard, import, reports, shift screens) are not repeated (#349).

- **A module's routing graph keeps its nodes together.** When a module extending the
  process template graph laid out its own nodes somewhere new, a step the user had dragged
  stayed where it was and the module's nodes drifted away from it. The graph now re-flows
  (dragged steps return to the layout) whenever any node lands somewhere new, and keeps
  the drag when a refresh lays everything out the same. A module that adds or drops its
  `frame` callback also re-frames the view.

- **The operator station's grouped table lines up.** The product column took all spare
  width while status, due date and progress were squeezed, and the last column kept 270px
  even when it held only an "Add quantity" button. Columns are now balanced, the order
  number has room (and shows in full on hover), and the last column is sized to what it
  holds, without changing width when the list is filtered. The line under the product
  name now follows the columns the operator keeps visible in the table view, and leaves
  out yes/no fields, which showed as a bare "true". The saved column choice now also
  remembers which columns existed, so a field the orders start carrying later is shown
  instead of counting as switched off.

- **The operator station no longer closes a routed order behind its steps
  (whole-batch flow).** "Add quantity" and the shift quantity cells wrote the quantity
  straight onto the order. On an order whose batches were already being worked step by
  step, that marked the order done while its batches were still mid-routing, and the
  receipt posted on completion carried none of the batches' lots. The station now
  refuses it ("Record production on the work order steps.") once a step of a live batch
  has started, and offers "Record output" instead, which opens the order. The same
  holds for a "done" status on the Queue board (board-status workflow) and for
  correcting an earlier shift entry. Transfer flow already refused all three. A routed
  order nobody has started stays countable by quantity, for lines that only count at
  the station. Machine counts and the admin and supervisor "complete with quantity"
  actions are unchanged.

- **Step times on the work order page show seconds.** A step finished in a few seconds
  read "0 min", because the stored duration is whole minutes. The page now works the
  time out from the step's start and completion timestamps ("5 s", "3 min 12 s",
  "1 h 5 min") and still compares it with the estimate, which reads in the same units.
  The supervisor's work order page shows step times the same way.

- **A packing material used in tiny amounts is no longer dropped.** A BOM line counted per
  carton or per pallet was frozen into an order rounded to six decimals, so a gram of tape
  per carton of 10 000 became nothing: the order took none of it, and it never limited how
  much could be made. It is now kept exactly.

- **A connectivity container could switch the web app into debug mode.** The backend and
  the optional `mqtt-listener`, `modbus-poller` and `queue-worker` containers share
  `bootstrap/cache`, and every one of them compiled its own configuration into it on start.
  The last to start won, so a sidecar without `APP_DEBUG` in its environment could turn on
  debug mode (detailed error pages) for the whole application, and a restarting sidecar
  deleted the backend's caches while it was serving. Sidecars now compile into a directory
  private to their container; only the backend writes the shared cache.

- **Machine messages were sometimes applied out of order.** With the `workers` profile on,
  two queue workers took MQTT messages at the same time, so a later reading could be applied
  before an earlier one. Machine messages now go on their own `mqtt` queue, consumed only by
  the single worker inside the backend container; the standalone `queue-worker` handles the
  `default` queue.

- **Step outputs follow the order's instructions.** A typed output value is checked against
  the type and options the order was released with, not the template as edited since, so
  an edited select no longer blocks orders already running.

- **"Ship only goods released for sale" is checked at the scan.** An unreleased pallet or
  carton is refused when it is scanned at the dock, not first when the load is confirmed,
  and a carton loaded on its own is gated too.

- **A supervisor with the Production tab can delete a template step**, like adding, editing
  and reordering steps; deleting returned 403 to anyone but an Admin.

- **A failed refresh of not-started orders no longer fails the template edit.** On the sync
  queue it is logged instead of answering the saved edit with a 500.

- **A sidebar group whose every link is hidden disappears** (`nav.hidden`), also when the
  group carries a link of its own.

- **Printing several labels without choosing a template.** *Print multiple* without a
  template crashed (500); it now uses the type's default template.

- **Default label template change is recorded.** Making a label template the default clears
  the flag on the previous one per template, so audit and change history see it.

- **A refused step output shows why.** When a typed output value is refused (a validation
  rule or a module check, e.g. a scanned code that does not match), the operator screen now
  shows the message under that field; before, the save failed silently and the old value
  stayed without a word.

- **Material lot page in the selected language.** The lot status badge, the sublot and
  consumption table headers, sublot statuses and the inspection status were always shown
  in English.

- **Supervisor menu links to granted material pages.** A supervisor given the *Materials &
  tracing* tab in Settings → Access now sees *Traceability*, *Material Lots* and *Materials*
  in the sidebar; before, the pages worked only by URL. Supervisors also get an
  *Operator panel* link (they may use the operator screens, but had to type the URL).

- **Operator messages in the selected language.** Messages on the operator path that were
  always shown in English are now translated: step start / complete / skip refusals (e.g.
  "Work order is blocked by issues"), batch release refusals and the "Batch released (LOT …)"
  confirmation, checklist, output, downtime and workstation-panel confirmations, quality
  control and corrective-action status errors, and the **Cancel** buttons in the operator
  work order dialogs.

- **FEFO no longer proposes expired lots.** The automatic lot pick and the operator's pick list
  skip lots past their expiry date — FEFO used to put them first, having the earliest date of
  all. A lot is usable through its expiry day. A manual pick and the consume API refuse an
  expired lot with its date, and the consume API refuses a lot of a material that is not on the
  order's recipe.

- **Permissions a module grants survive a restart.** The roles seeder runs on every
  container start and reset each role to its canonical permission set, keeping only
  `tab:*` and inspection grants - so a permission an installed module created and granted
  to Supervisor or Operator in its migration was silently taken away on the next start.
  The seeder now resets only the permissions core defines and leaves the rest alone.

- **Option lists and field labels follow the interface language.** Pages are loaded before
  the translations were, so anything a screen translated while loading - the trigger types on
  *Quality Control Triggers*, the field labels of issue types, product types, tools, cost
  sources, companies and a dozen more forms - stayed in English whatever language was set.
  The active language is now loaded first.

- **Quality tasks and quality control triggers are in the admin menu.** Both screens existed
  but an admin could open them only by typing the address. They are now under *Production*,
  next to *Issues*.

- **Polish wording of step outputs.** The values an operator records on a process step were
  called *wyjścia* ("outputs" in the electrical sense), which meant nothing to Polish users.
  They are now *wyniki kroku* in the template editor, on the operator's order screen and in
  the related messages.

- **The administrator's view switcher stays in step with the session.**
  - **Back / Forward.** After switching to the supervisor view, *Back* showed the
    previous page as *Administrator*, while the session was still in the supervisor
    view. Clicking *Administrator* then did nothing, and the next link opened in the
    supervisor view. A page restored from history now reloads the active view.
  - **Other tabs.** A switch made in one tab now updates the others.
  - **The highlighted view.** Clicking it now always works.

- **The operator view works for an administrator without lines.** An administrator
  assigned to no line got *No lines assigned… contact your administrator* in the
  operator view and on the operator screens. The line picker now lists every active
  line for an administrator. Operators still see only their assigned lines.

- **The supervisor and operator views show that role's menu.** Menus in the preview
  followed the administrator's own access, so the supervisor view listed *Machine
  counters*, which a supervisor without that tab does not see. Both views now use the
  tabs the role grants. Only the display changes; the administrator's permissions stay
  the same.

- **A work order's materials reconciliation lists its materials again.** The panel always
  said there was nothing to reconcile, even on an order that had used up its materials, so
  consumption could not be recorded and leftovers could not be returned from that page.

- **A material receipt that names a lot books the stock into that lot.** A warehouse
  document names a lot by its typed number, and posting raised the material's stock while
  the lot stayed empty, or never existed. A lot-tracked material then had stock nobody
  could pick and that no lot accounted for. Posting now books the line into the lot with
  that number, and a receipt of a lot-tracked material creates the lot it brings in. A lot
  number that belongs to another material is refused. An issue must name a released lot
  that holds the quantity in that warehouse. A delivery that leaves a lot holding more than
  it was received with raises the quantity the lot received. A material without lots, or
  a plant that does not track lots, keeps the number as a note, as before.

- **The planner no longer cuts off a line's name.** In a row with one lane of orders the
  name under the line code lost the bottom of its letters, or disappeared completely.

- **A product for sale that makes a material goes to the finished-goods warehouse.** A
  product can have such a material to trace its lots. Its finished orders created a
  material receipt into the raw-material warehouse, and now create a product receipt.
  Only semi-finished parts are received as a material. A part's material is of the
  *Semi-Finished Product* type, or it is used: in a BOM or an open order (as itself or as
  its product), or as a sub-assembly registered for the order or scanned into a unit.
  With lot tracking on, a product for sale still gets its lots. They are for tracing only
  and stay empty. Receipts that already exist don't change: cancel a wrong one and create a
  product receipt by hand. Receipts booked by pallet were not affected.

- **A material receipt of something else no longer stops a part's own receipt.** When
  material was returned from the floor for an order making a semi-finished part, the
  finished order got no receipt of the part.

- ***Add Step* in the header of a process template can be read in dark mode.** The text
  was white on a light button.

- **The process template page speaks Polish throughout.** Adding or removing a checklist
  item and uploading or deleting step media confirmed in English, and the step buttons
  (edit, move, delete) and segment/workstation pickers were announced in English to
  screen readers. The delete-step dialog now lists its two material choices one under the
  other, so a long option no longer wraps out of line with its radio button. Counts use
  the language's plural forms: "2 zlecenia w toku zachowują…", "4 kroki", not "2 zleceń…"
  and "4 kroków".

- **A finished step's checklist and outputs can no longer be changed.** On the operator
  page a checklist tick could still be removed or added, and a recorded output value
  overwritten, after the step was done (or skipped) — the overwrite replaced the value the
  completion had been checked against. Ticks and output values are now accepted only while
  the step is in progress; otherwise the operator sees *Checklist and outputs can only be
  recorded while the step is in progress.* (422 for JSON callers), and the checklist and
  output fields are read-only outside a running step. A change after completion needs a
  correction with a reason, which core does not offer yet.

- **A step left running on a finished order no longer stops machine time.** It counted as a
  second running step at its workstation, so a machine signal could not tell which step it
  was for and recorded nothing. A signal now goes to the one step of an open order. A
  finished order's step gets machine time only when no open order has a step running there,
  as a batch can still be running after its order reached the plan. In the transfer flow it
  never does. A paused, blocked or held order doesn't take the machine time of one that is
  being worked on either. Also, two people entering time for the same operator or machine at the same
  moment, on different steps, can no longer record the same period twice.

- **An ERP sync no longer puts back material open orders have used.** The ERP learns what
  an order used once the order is finished. Until then its figures still include it, and
  reading them in put it back:
  - a warehouse balance got back the consumption already booked there, so available stock
    was too high as well. This covers running batches and finished batches of an order
    that is still open;
  - a lot got back what had been picked from it, so the same material could be picked
    again;
  - `stock_quantity` in material imports left out running batches, but not the finished
    batches of an open order.

  All of this is now left out until the order is finished, cancelled or rejected. If a
  finished order is reopened, only batches that end after that are left out. Usage booked without
  picking lots also stays off a warehouse total that a lot list rebuilds. So does usage
  that had no warehouse to be booked at, for example with the Warehouses module off, also
  when a running batch used more than it was given. The query that checks stock in the
  warehouse rollout guide counts the same. A lot
  that had run out can be picked again once the ERP reports more than was ever received.
  Send the ERP's figures as they are. A physical count has to include what open orders have used
  (see the warehouse rollout guide).

- **Saving an account no longer drops roles the form doesn't show.** The form shows one role,
  and saving someone else's account removed any others. They now stay unless a different
  role is chosen, which replaces them all. The form names the other roles and says what
  saving will do, and the list shows every role. The mobile app sends the role only when it
  was changed. People who aren't administrators can't change their own roles, and the form
  now says so.

- **Every way of finishing an order records when it was finished.** The API and machine
  messages didn't. The time no longer moves when a batch is still running after that.

- **Resolving an issue that stopped a line also releases its own order when that has moved
  to another line.** The order stayed blocked with no issue left open.

- **The user list no longer offers Edit and Delete on accounts the server would refuse.**

- **Sign-ins and sign-outs are logged once.** Laravel registered the listeners in
  `app/Listeners` a second time, so each one ran twice and every sign-in, sign-out and
  failed sign-in was in the audit log twice. Existing entries stay as they are.

- **Pages with one centred column have their margins back.** On screens no wider than the
  column, many pages (for example *Net requirements*, the reports and most forms)
  ran right up to the edges. Lists still use the full width.

- **Cancelling or rejecting an order returns its unused material.** Only its status
  changed before, so the material its unfinished batches had taken stayed off stock and
  reserved. Now what they have used is kept, and the rest goes back to stock and its lots.
  It works the same from the panel (also the status in the edit form), bulk actions, the
  API, the ERP and machine messages.
  - Recorded usage is kept as it is. Without a record, material counts as used for the
    pieces that its step has passed on, scrapped or holds for rework, and for pieces
    reported on the order itself.
  - Reopening the order takes the returned material again, from the same lots where
    possible. It is refused when there is not enough material and negative stock is
    blocked, or when the released lots cannot cover it.
  - No step of a cancelled or rejected order, or of a cancelled batch, can be started,
    finished or skipped. When whole batches move between steps, this used to work and put
    a cancelled order back in progress.
  - Cancelling a single batch (API) follows the same rules. It used to return everything,
    even recorded usage. ERP imports now leave out what a cancelled batch used, as they do
    for finished ones. When the release document is based on the BOM, it lists that usage
    on separate lines, which do not take it off stock again.
  - A cancelled or rejected order has to be reopened before it can be finished. In transfer
    flow, what a cancelled batch has passed on no longer counts as produced, also in the
    receipt of a semi-finished part, and an order that waited only for that batch is
    finished. A reopened one is finished only if another batch has ended
    since. Usage beyond what was picked is traced to the lot it was booked to.
  - A step that a machine message finishes passes its pieces on. If the count of its last
    piece comes after that, it is not added again. No machine message finishes a step of a
    cancelled or rejected order.
  - Usage can no longer be recorded on material that has just been settled.
  - Orders and batches cancelled before this version are not changed.

- **What a finished batch didn't use goes back to its lots.** It went back to stock only,
  so the lots showed less than there was. The whole picked quantity was also traced as used
  and listed on a release document based on lots. Both now show what was used. A release
  document based on the BOM leaves out material that was recorded as not used at all. A lot
  that has run out can be put on hold while a running batch may still give some of it back.
  Batches finished before this version are not changed.

- **Usage is booked off the lots it came from.** How much of each picked lot had been
  booked was worked out from the picked quantities, so returning part of an allocation
  moved later bookings, corrections and ERP lot figures to the wrong lot and warehouse. It
  is now kept for each picked lot, and lots that have been used are no longer handed back
  as unused. Existing bookings are shared out as before. If a lot moves to another
  warehouse before its order is reopened, what is picked again is booked there.

- **The last of a lot can be used when a recipe has four decimals.** Lots and picks kept
  four decimals, but location balances, the plant-wide stock and what was charged to each
  pick kept three. Every booking of a quantity like 0.0713 kg a piece was rounded at the
  location, and the roundings added up: the last batch of a lot was refused as more than
  the location held, and with negative stock blocked it could never end. All stock
  quantities are now stored, booked and shown with four decimals, and a manual receipt
  takes four too. A migration widens the columns without changing any value. It does
  not repair balances that have already drifted; correct those with a stock adjustment.
  Right after the upgrade, a few small movements of less than a thousandth can appear:
  orders still open give back what the rounding over-charged, and a stock sync settles
  differences between the plant-wide stock and the stores that were too small to count
  before. The API now returns these quantities with four decimals (`"12.5000"` instead
  of `"12.500"`).

## [0.30.2] - 2026-12-10

### Security

- **The live-sync WebSocket secret is now unique per installation.** Previously
  installations could share the fixed fallback Reverb secret from `docker-compose.yml`.
  - `install.sh` now generates a random `REVERB_APP_KEY`, `REVERB_APP_SECRET` and
    `REVERB_APP_ID` per installation, writes them to `.env` and reuses them on re-run.
  - The fixed secret fallback is removed from `docker-compose.yml`.
  - In production the container now refuses to start when the Reverb secret is unset or the
    known default, with instructions to run `install.sh` or set `REVERB_APP_SECRET`.

  Upgrade note: an existing Docker installation that still uses the default secret must set
  a private `REVERB_APP_SECRET` (shared by every service) before it will start on this
  version. Re-running `install.sh` does this automatically.

  Reported by soovwv.

- **Example-company accounts now get random one-time passwords.** Loading an example
  company (first-run screen or Settings → Data) used to create its Supervisor and Operator
  accounts with fixed passwords.
  - The seeders now generate a random password per account and flag each one to change its
    password at first sign-in.
  - The administrator is shown the created accounts and their one-time passwords once, on
    the screen after the install.
  - A migration resets the password of any account still using the old fixed one
    (existing installations) and flags the account for a password reset.

  Reported by Jakub Żukowski.

### Changed

- **Step times take fractions of a minute.** A process step's estimated duration, setup
  time and run time per unit now accept up to three decimal places (for example 2.75 or
  0.125 minutes) instead of whole minutes only. This applies to the routing editor, the
  process segments a step is pre-filled from, the REST API
  (`/api/v1/process-templates/{id}/steps`, `/api/v1/template-steps/{id}`,
  `/api/v1/process-segments`) and the ERP routing import
  (`/api/v1/erp/process-templates/import`). A fourth decimal place is rejected with a
  validation error.
  - The scheduler still plans in whole minutes: the step times of an order are added up
    first and the total is rounded up, so a short step never drops to zero.
  - Times the operator reports when finishing a step stay whole minutes.
  - The API now returns these three fields as numbers (`2.5`), not strings (`"2.50"`).

## [0.30.1] - 2026-12-01

### Security

- **Employee time records can no longer be changed by any signed-in user.** The
  employee-activity API (`/api/v1/employee-activities` and
  `/api/v1/employee-activity-custom-types`) checked only that the caller was signed in,
  so an operator could read, change, reassign and delete any employee's time records,
  which feed payroll and the production cost report. It now goes through a policy:
  - Admins and Supervisors read and manage every worker's records;
  - anyone else reads only the records of the worker linked to their own account,
    in the list, a single record and the team day view; they cannot create, change
    or delete records;
  - only an Admin changes the custom activity types.

  Reported by nsqk.

### Fixed

- **Employee time record changes are audited.** Every create, change and delete is
  written to the audit log with the user who made it and the values before and after.
- **Employee time records validate against the caller's own tenant.** A worker, work
  order or line from another tenant is rejected, and a custom activity type code only
  has to be unique within the tenant. Validation moved into Form Requests, and a change
  to only the start or the end of a record is checked against the stored other end.

## [0.30.0] - 2026-11-30

### Added

- **A module can set a shift for a group of lines (one plant's shifts).** A shift with a
  line still runs on that line, and one without still runs on every line. Through the
  new `shifts.coverage` filter, a module can narrow a shift with no line to a group of
  lines. Everything that asks which shift runs on a line goes through one place
  (`Shift::coverage()` / `runsOnLine()`):
  - the current shift;
  - shift windows;
  - capacity and the finite scheduler;
  - staffing;
  - OEE;
  - the shift columns on the operator station.

  When shifts with different coverage run at the same time on a line, the narrowest is
  that line's shift: its own, then its group's, then the one for every line.
  Shifts only clash with shifts set for the same lines. The shift form takes module
  fields (`display.admin.shifts.form.fields`, `validation.admin.shifts`,
  `persist.admin.shifts`; it runs inside the save's transaction, before the overlap check,
  so its listeners only write to the database). The shift list can name such a group in its Line column
  (`admin.shifts.coverage_column`). Shift validation moved to a Form Request.

- **Extension points for dividing one installation into scopes (several plants).** Core
  still has no notion of a plant. A module can now answer a new `ScopeProvider` contract
  (`App\Extension\Contracts`); without one, nothing changes. The contract covers:
  - the header switcher (`scopeSwitcher` page prop);
  - narrowing synced-collection snapshots;
  - partitioned live channels. A changed row is also published on
    `col.{tenant}@{partition}.{collection}`. A row that moves out of a partition is
    deleted there.

  Also new:
  - module form fields on the production-line form and the ERP API key form, through the
    same hooks as the user form (`display.admin.lines.form.fields`,
    `validation.admin.lines`, `persist.admin.lines`,
    `display.settings.api_keys.form.fields`, `validation.api_keys`, `persist.api_keys`,
    plus `api_keys.labels` for tags on a key's row);
  - a `checkbox-group` module field type;
  - a `settings.value` filter on the production targets (scrap rate, first-pass yield).
    Settings → System keeps editing the installation's own values.

- **Rework routing (#400).** From an issue, a supervisor sends affected pieces back to an
  earlier step (*Issues → Rework*), with quantity, reason and the step to redo. Until the
  rework ends, the pieces are held at the step where the defect was found: they can't move
  on or count as produced, and that step can't be completed.
  - **On the operator panel:** the operator starts the rework, clocks on and runs the
    machine for it, then completes it. Accepted pieces return to their step; scrapped
    pieces are booked as scrap there.
  - **Cancelling** releases the pieces unchanged.
  - **Unchanged:** the original step's quantities, times and material. No material is
    allocated again.
  - **Time:** the rework records its own operator and machine time.
  - **REST:** `/api/v1/issues/{id}/rework-operations` and `/api/v1/rework-operations/…`.
- **Separate operator and machine time per operation (#400).** A running step now records
  operator (labor) time and machine time independently. On the operator panel, the operator
  taps **Clock on** / **Clock off**, and **Start machine** / **Stop machine** for the
  machine. A machine keeps running unattended after its operator clocks off to work
  elsewhere. Time is never counted twice:
  - clocking onto another step closes the open one;
  - a machine cannot run for two steps at once;
  - time a supervisor enters afterwards may not overlap time already recorded;
  - totals merge any overlapping intervals.

  On a connected machine, the workstation's *Running* state records machine time on the step
  in progress there. Completing a step closes its open time. The step's start, completion,
  elapsed, setup and run times are unchanged. REST endpoints:
  - `GET /api/v1/batch-steps/{id}/time-entries`;
  - `POST …/labor/start|stop`, `…/machine/start|stop`;
  - manual entry and delete for supervisors;
  - `GET /api/v1/work-orders/{id}/operation-times`;
  - the ERP `?include=operations` section.

  Costing is unchanged: labor cost still comes from logged work time.
- **Icons, access tabs and supervisor entries for module menu items.** `MenuRegistry::addItem()`
  and `addGroupItem()` take an optional Lucide `icon` and a `tab`; an entry with a tab is hidden
  from users who do not hold it, instead of leading them to a 403. `addSupervisorItem()` adds
  an entry to the supervisor sidebar (orders, production, reports), which never showed module
  entries before.
- **Dashboard widgets that stay current.** `WidgetRegistry::register()` also takes a
  callable, called on every dashboard render and returning the card (or null for none). A
  count or status built in a module's `boot()` used to keep the value of the moment the
  Octane worker started.
- **Workstation devices: operator panels.** *Admin → Workstation devices* now also lists
  every browser running the operator panel. While an operator is logged in, the panel
  reports itself every 20 seconds; the roster shows its status (**Active** / **Inactive**),
  **who** is logged in, the IP address and the selected line. A panel that
  is hidden, closed or logged out is shown inactive at once, and one that sends nothing for
  over a minute is inactive too (the window for Workstation clients is now 60 s as well).
  A **Type** column (Operator panel / Workstation client) with a filter and an
  *Active: n / total* counter sit on top. Admins can **rename** a station (e.g. "Tablet –
  Line 2, assembly"); the panel never overwrites that name. Panel rows not seen for
  30 days move to the trash daily (`workstation-devices:prune-panels`,
  `WORKSTATION_PANEL_PRUNE_DAYS`, 0 disables); Workstation client rows are never pruned.
- **Modules can add a card to Settings.** Display hook `display.settings.index.cards`
  (title, description, link; asked with the signed-in user) puts a module's own settings
  page in the list on *Settings*, next to Profile and Password, so it can be found without
  knowing its address. No module listening – no change.
- **Modules can refuse a step start.** Filter `production.step_start_blockers` runs in
  `BatchService::startStep()` after core's own checks, with the step and the user; a reason a
  listener returns stops the start and is shown to the operator (422 in the API). Lets a
  module enforce e.g. a valid welder qualification for the step. No listener – no change.
- **Quality holds in the scheduler.** An order held back by quality — an open quality
  control whose trigger is blocking, or an open or acknowledged issue that blocks the work
  order — is no longer placed by *Automatic scheduling*. Its operations get the new status
  *Infeasible — quality hold* with the control or issue named in the reason, and the next order
  takes the freed slot; a step already running stays pinned and only later steps are held. A
  material shortage still wins over a quality hold. A new **Quality holds** checkbox (on by
  default, saved with each simulation as `respect_quality`) lets a planner plan as if the holds
  were lifted. The *Production Planner* flags a held order already on the visible plan with an
  amber **QC** marker in its shift and a new *Quality* insight (filter *Quality*) that names the
  hold and links to *Quality tasks* or *Issues*; performing the control or resolving the issue
  clears it, and an acknowledged insight reopens when a new hold appears.
- **Scan-to-load verification (#400).** A shipment (one truck / load) now carries the list
  of pallets and cartons it must take, and the dock scans every label against that list
  before the truck leaves. Supervisors and admins plan loads under *Warehouses → Shipments*
  (supervisors: *Logistics → Shipments*) by pasting label numbers — one per line, pallet or
  carton detected or chosen — or uploading a CSV. Operators open the new **Loading terminal**
  (`/logistics/loading`): one large input for a keyboard-wedge scanner answers each scan at
  once without leaving the page — green *loaded*, amber *duplicate*, red *not on this load*,
  *unknown code* or *blocked* (pallet still open, failed or not released by quality, held
  units, a carton on a pallet not released by quality, already shipped, already loaded on
  another truck — a carton and its pallet never go on two trucks). A carton riding on a
  listed pallet is reported, not counted twice; labels scanned faster than the answers come
  back are queued, never dropped. Every scan is written to an append-only scan log, a mistaken scan can be
  undone (logged as *removed*), and the expected / loaded / missing list updates live on every
  screen watching the load. Scans lock the shipment and then the unit, so a label scanned at
  two terminals or two docks at once is loaded once. *Confirm loading* re-checks every loaded
  unit and ships all or nothing: pallets become *shipped* (their units follow) and loose
  cartons are stamped shipped with their units. A short load can only be confirmed by a supervisor
  or admin, with a reason. Confirmed and cancelled shipments reject further scans.
  REST: `/api/v1/shipments` (list, show, create with `items[]`, scan, unload, confirm). ERP:
  `POST /api/v1/erp/shipments` (scope `erp:shipments:write`; re-sending a planned load
  replaces it) and `GET /api/v1/erp/shipments/{shipment_no}` plus a `?since=` feed (scope
  `erp:shipments:read`) return the load result — loaded units with counts, missing,
  unexpected, who confirmed and when. A new webhook event, `shipment.confirmed`, sends the
  same result. Shipments, their items and scans are soft-deleted (the load ID can be reused
  after a delete). See [docs/shipment-loading.md](docs/shipment-loading.md).
- **Planning insights in the Production Planner.** *Scheduler → Production Planner* (weekly
  and daily views) now shows, in every line × shift cell, a staffing badge: people available
  over people the planned work needs, green with people to spare, amber with exactly enough,
  red when short, *not tracked* on a line nobody is assigned to. A person assigned to two lines
  is counted once, exactly as automatic scheduling counts them. Work-order blocks in a short
  shift get a red marker, and a day header shows how many people are away. A new **Insights**
  button with the number of open insights opens a drawer on the right: how many need action,
  how many to watch and how many were resolved today, filters *All / People / Skills / Plan*,
  and one card per problem — a shift short of people (naming who is absent), an operator shared
  with another line and booked there at the same time, a skill only one person on the line
  holds (when qualifications are recorded), work on a line nobody is assigned to, and an order
  whose staffing changed after it was planned (an operator taken off its line, a new absence).
  Each card explains why with the numbers, lists the affected orders with their due date and
  whether they would be late, and suggests actions ranked by their effect, the best one marked:
  *Move order to* the first shift with enough people, *Bring in* a free operator from another
  line (assigns them to the line after a confirmation), *Open in Automatic scheduling*,
  *Assign operators*, *Acknowledge*. *Show on plan* outlines the cells on the board. Whatever
  was done is listed under *Resolved today* with who did it and an **Undo** that puts the order
  back or takes the operator off the line again — refused once the order was edited since, so
  it never clobbers a later change. A moved order keeps its length in real shifts (shiftless
  columns and weekends do not count). When two planners act on the same card, the second is
  told who already handled it and nothing of theirs is applied. An acknowledged card stays
  resolved in the weekly and the daily view alike. The drawer updates live when orders, line
  assignments or acknowledgements change. An **Insights** tab fixed to the right edge of the
  screen (red when something needs action, amber when only something to watch) is always in
  reach; clicking a red or amber badge, or a card's warning marker, opens the drawer on its
  explanation; `I` opens and closes it; and on the first visit of a session it opens by itself
  when something needs action (*Don't open automatically* turns that off). Admins and
  Supervisors with the Schedule tab see it; operators never do. See *Planning insights* in
  [docs/finite-capacity-scheduling.md](docs/finite-capacity-scheduling.md).
- **Auto-schedule staffing breakdown.** After *Simulate* on *Scheduler → Automatic
  scheduling*, a *Staffing by shift* grid shows, per line and per day and shift, the people
  available over the people the draft needs (e.g. *2/3*), in the same colours as the planner,
  one week at a time; who is absent and who is busy on another line is in the cell and its
  tooltip. A step that people pushed past the slot its machines allowed now says so:
  *"Delayed by staffing: 12.10 06:00 → 13.10 06:00 — Needs 3 operators, 2 available (1 absent:
  Jan Kowalski)."* — its status stays *Scheduled* / *Scheduled late*. An *Absences in this
  horizon* list names each absent person with the work orders their absence delayed or
  blocked. The same data is in the simulation API as `staffing` and as the
  `delayed_by_staffing` reason.
- **Auto-schedule explains people shortfalls.** When *Scheduler → Automatic scheduling*
  cannot place a step for lack of people, the simulation now says how many it needs and how
  many there were: *"Needs 3 operators, 2 available (1 absent: Jan Kowalski)."*, plus how many
  were busy with other work and which window was checked. A qualification shortfall also names
  the skills. The same numbers (`required`, `available`, `in_use`, `window_start`/`window_end`,
  `absent_workers`, `required_skills`) are in the reason JSON of the finite-schedule API. A
  new *Staffing* panel lists the operators assigned per line. A line nobody is assigned to is
  flagged *"Staffing not tracked — scheduled on machine capacity only"*, with a link to assign
  operators, and its steps carry a *staffing not tracked* chip. The simulation's `workforce`
  section reports the same per line.
- **Quantity entry per process step** (process template → step → *Quantity entry*, used by
  the transfer flow). *Record quantities* (the default) has the operator type good and scrap
  counts, with a small *+1* for a single piece and *All n good*. *+1 per piece* replaces the
  fields with one large *+1* per good piece and one per scrapped piece, for a station that
  hands pieces on one at a time. The choice is frozen into the order like the rest of the
  routing.

### Changed

- **Modules hear about a change only once it is committed.** `ResourceChanged` now waits for the
  database commit, as webhooks and live broadcasts already did. A write that is rolled back no
  longer reaches a module listener, for example a shift refused for overlapping another.
  Outside a transaction it still fires at once. The listener gets the model as that write left
  it, so `getOriginal()` and `wasChanged()` still describe that write even when a later save in
  the same transaction changed it again.

- **Flash messages float instead of pushing the page down.** "Step completed.", "Saved." and
  every other message after a redirect now appears as a floating notice, so nothing on the
  screen jumps. On operator screens it is larger and centred just under the top bar; on
  desk screens it sits top-right. Each kind has its own colour, icon and time on screen —
  success 4 s, info 6 s, warning 8 s — and an **error stays until the operator closes it**.
  A countdown bar shows the time left, and pointing at a notice pauses it. The same message
  twice replaces the one on screen instead of stacking.

- **A step waiting for an earlier one says why.** On *Scheduler → Automatic scheduling*, a
  step that cannot run because an earlier step of its order had too few people now reads
  *"Waits for step 10, which is short of operators (needs 3, 2 available)."* instead of *"An
  earlier step of this order could not be scheduled."*; other causes name the step too.
- Assigning an operator to a line or taking them off it — on *Admin → Lines → Operators*
  or through the REST API (`/api/v1/lines/{line}/users`, `/api/v1/users/{user}/lines`) —
  now refreshes open planners live.
- **Redesigned operator screens.** Queue and Workstation now share one shell:
  - a top bar with the line, the shift, the view switch, connection, a Light / Dark switch
    and the operator;
  - a shift strip: in progress, made this shift, blocked, due today, workstations, and how far
    through the shift the clock is.

  The **Queue** lists orders grouped as Running / Blocked / Paused / Up next / Done, with
  search and status filters. A **workstation picker** replaces the row of station buttons and
  now appears on the Workstation view too. Stations can be searched by code or name, are grouped
  by station type (or code family) in natural order, and each shows how many orders are waiting
  at it. With a station picked, the list shows only that station's orders. The **Workstation** table is grouped the same way. Each row has a
  *Log output* control: pick the shift, type the pieces, Add.

  Selecting an order opens an **execution panel** beside the list, or a drawer on tablets.
  It shows the order's figures, its process steps, and the current step's instructions,
  media, read-confirmation and checklist, with the button that starts or completes the step.
  Anything the panel has no form for (documents, typed outputs, quantity logs, new batches)
  links to the order page on that step. The earlier table and card views are still available
  from the view switch. The Report issue dialog now shows whether the chosen issue type stops
  the order.

- **Redesigned SN Label Station.** The scans sit in a panel on the left and the line's recent
  units fill the right.
  - **Scans:** each scan is a numbered step with a large field. The step the scanner is filling
    is outlined and marked *Scan*; a filled step turns its number into a tick. The outcome of the
    last scan stays in a fixed slot under the steps, and a counter shows how many scans went
    through and how many were refused this sitting.
  - **Recent units:** search by SN, PSN or order, status chips with counts, and the row actions
    (label, components, block, release, scrap) as icon buttons.
  - **Dialogs:** blocking a unit lists the error codes as choices instead of a dropdown;
    release, scrap, re-bind and removing a component ask for the reason in a text box; a batch
    is sized with large − / + buttons. A refusal stays in the dialog, and a done block,
    release, scrap or removal shows as a toast.

- **Redesigned Packing Station.** The packer's bench sits in a panel on the left and the
  station's work fills the right; the header shows what was packed this shift, the plan, the
  backlog and the completion.
  - **Bench:** one large scan field takes a PSN or a serial number, and *Pack into* says where
    the unit goes. A step that weighs units adds a weight field. The outcome of the last scan
    stays in a fixed slot under the button, next to a count of packed and refused scans.
  - **My carton and My pallet:** what is being filled, with a slot per piece from the step's
    capacities. A pallet counts its closed cartons. Close, print, put down and resume stay on
    the card; a pallet for an order is opened from chips, or a searchable list above six orders.
  - **Tabs:** *Packing steps* expand to the step's packaging, per unit, carton and pallet, with
    *Pick packaging* choosing the lots. *Open pallets* shows who is filling each one, with
    *Take over* and *Resume*. EAN scanning has its own tab where the line uses it.

- **Redesigned operator work order page.**
  - **Header:** one row with the order, product, priority, due date (with days overdue),
    produced / planned with what is left, and the Print label, Scrap, Report issue and
    Create batch buttons. The page now fills the screen: the tabs and the sidebar scroll on
    their own.
  - **Material banner:** a shortage now reads as one line ("n of m components short · can build
    x of y") with a link to the materials.
  - **Tabs:** the body is split into Batches, Materials, Instructions and Serial units.
    - Each batch shows its route as a row of steps grouped into segments, with what each
      started step passed out of what it received. Below it is one card for the step on show:
      the current one, or any step picked on the route. *Your station* and *All steps* lay out
      the station's steps, or every step, as cards grouped by station.
    - On the current step's card, the left side holds the instructions, the label and media
      buttons, and a *Before completing* list (read confirmation, checklist, documents to
      validate, outputs). The right side holds the step's incoming / waiting / passed / scrap
      figures, the quantity log and *Complete step* with
      the reason it is not ready yet.
    - The routing graph is one click away, and the station the operator works at can be
      cleared from the card.
    - The Materials tab lists every BOM line against stock: need, have, missing, on hand and
      reserved by other batches. You can filter it to the short lines and search by code. The
      recipe table is kept below it.
  - **Sidebar:** Issues, Scrap and Order details. On lines that record scrap per step, the
    Scrap buttons say so instead of being hidden. Below 1280 px it moves under the order's
    work instead of squeezing the step card.
- **Operator Queue and Workstation remember the view and status filter per operator**, not
  per browser, so the next shift on a shared tablet starts unfiltered. When a filter or a
  search hides every order, the list says so with *Clear filters*. The station picker's
  per-station counts now update live. A packing station with EAN goods and no serialised
  packing step opens on its EAN tab.

### Fixed

- **User administration no longer gives more rights than the editor has.** Someone who is
  not an administrator but can open Admin → Users could give any role or quality
  permission, and change an account with more rights than their own. They can now give
  only roles and permissions they hold themselves, and edit, delete, unlink or restore
  from Trash only accounts with no more rights than theirs:
  - a role counts by itself, not only its permissions, because much of the application
    checks it by name. A supervisor can also give the Operator role;
  - someone limited to their own lines can't change an account assigned to other lines,
    or create or move a workstation login to a line that isn't theirs;
  - *Quality disposition* includes the inspector right;
  - only an administrator can give the Admin role, change an administrator's account, or
    change their own role or account type, or give themselves a quality permission.
    Saving their own account keeps every role they hold.

  The form lists only the roles and permissions that can be given, and shows why an
  account type or permission was refused. Administrators see no difference.
- **Workstation routing works across lines on the operator screens.** With routing on,
  the queue of a workstation listed orders of another line whose steps run there, but
  the execution panel ("Could not load this work order"), the order page, creating a
  batch and every step action refused them as "not on the selected line". A workstation
  now opens such an order, creates its batches and works the steps assigned to it. It
  still cannot act on steps of other workstations. The reach across lines needs routing
  on and a workstation the operator may work at: a workstation account's own, or one on
  a line they are assigned to (any for Admins and Supervisors). Picking another line's
  workstation in the station picker opens nothing, and an operator with an assigned
  workstation reaches across lines only from that one. A link that names the
  workstation (`?workstation=`) opens the order too. Such a workstation's queue and the
  routed order's page also refresh live: a change to the order, its batches or any of
  its steps now nudges the lines of all the workstations it routes through, including
  those assigned to a step later, and the order page listens on that workstation's line.
- **Optional steps can be skipped from the operator screens.** The server accepted a skip
  of an optional or variant step, but neither the execution panel nor the order page
  offered one, so operators had to start and finish a step that was not done. Both now
  show *Skip* on such steps, also on one still waiting for an earlier step, and ask for an
  optional reason, which is kept on the step. The skip messages are translated.
- **Finishing a step just as its machine stops no longer fails.** Completing a step and
  recording operator or machine time locked the same rows in opposite order, so the
  database could end one of them with a deadlock: the operator saw an error, or the
  machine's state change was lost until its next signal. Time tracking now locks the step
  (or rework) before its time entries everywhere, also when an operator's open time has
  just moved to another step. Choosing a variant locks all of the group's variants first.
  Related fixes:
  - a machine stop no longer overwrites the end time that completing the step has just set;
  - no time opens on a step completed in the meantime, where it would never have been closed;
  - machine time is recorded only after the machine's state change is saved, so an error in
    time tracking can't undo that change;
  - deleting time while its step is being completed no longer leaves the deleted minutes in
    the step's total.
- **Time tracking ends when its batch or order is called off.** Operator and machine time
  kept running after a batch was cancelled, after an order was cancelled or rejected, and
  after a machine message (`update_batch_step`) completed a step. It now ends at that
  moment, rework time too, and none opens on a cancelled batch, or on a cancelled or
  rejected order. An order that reaches its plan while another batch is running keeps that
  batch's time running. A step left in progress on a cancelled batch also no longer stops
  machine signals from recording time on later steps at its workstation.
- **Skipping a step no longer leaves a batch stuck or half-closed.** The last variant of
  a group cannot be skipped, as the batch could then never finish. Skipping the last open
  step of a whole-batch order now books its quantity and material like finishing it does
  (not when every step was skipped). Operator and machine time still running on a skipped
  step, or on an alternative dropped when choosing a variant, now stops.
- **A skipped step no longer opens the steps after it too early.** With sequential steps
  on, a step waited only for the step right before it. A step skipped ahead of time (or
  the skipped sibling of a default variant) therefore opened the next step while earlier
  ones were still to be done.
  A step now waits until every earlier step is done or skipped, and a refused start names
  the first step still open.
- **Skipping a step ahead no longer undoes an order's acceptance.** An order whose batch had
  not started yet was put back from *Accepted* to *Pending* whenever its status was
  recalculated, which a skip does. An accepted order now stays accepted until it starts.
- **Process segments use the current design.** The detail page and the create and edit
  forms were still in the old style. A segment is now added from the list, and edited on
  its detail page, in a drawer. The list shows the translated segment type, a segment's
  workstation type can be cleared, and the form has an Active switch.
- **Material a running batch has taken no longer counts against stock twice.** It was
  taken off the stock and then off what is available again as a reservation. With 6 on
  hand and 3 taken, another order that needed 3 saw none available and was reported
  short, or refused when negative stock or a shortage holds production. Available is now
  the stock that is left. The material page and the shortage details show what is on
  hand together with active batches, so on hand − reserved = available; the stock value
  covers what is on hand. The API returns it as `on_hand_quantity`, and the mobile app
  shows it.
- **A stock sync during a batch no longer brings its material back.** Warehouse balances,
  and stock figures imported from another system, still include what running batches
  have taken, so reading one in made that material available again and left the stock
  too high after the batch. It is now left out. A cancelled or closed order no longer
  holds material here. `stock_quantity` in material imports is therefore read as the
  count including everything running batches have taken, also what they have already
  used. **After upgrading**, sync or import stock once: a figure that was read in during a
  batch still running may be too high until then.
- **Editing a process segment no longer deactivates it.** The edit form never sent the
  Active flag and the server read that as "off". A save without the flag now keeps it.
- **Whole-plant screens show the plant's shift again, not one line's.** With a shift set
  for one line next to a plant-wide one, the shift board, plant overview, shift KPIs and
  schedule could take the line's shift as "the current shift" of the whole plant. With no
  line given, the broadest shift now comes first.
- **Overlapping shifts of a line are planned once.** Where a line's own shift overlaps its
  plant's shift (or a plant's shift the global one), the narrower one replaces the
  broader one instead of adding to it. This applies to OEE planned time, capacity, the
  finite scheduler and the operator station's shift columns.
- **Which shift replaces which is worked out on the real days.** A night shift is compared
  with the next morning's shifts, a shift replaced on one weekday still runs on the others,
  a shift that itself gave way no longer removes a broader one, and a shift of no length
  replaces nothing. Before, capacity, the scheduler and OEE could lose working hours or
  count them twice. Recalculating OEE for a day also removes that day's records of
  replaced shifts, so reports no longer add the same hours twice. Run
  `php artisan oee:calculate --date=` for an older day to clean it up too.
- **Smaller shift fixes.** An overlapping shift can be switched off, and clearing
  `sort_order` over the API keeps the stored value instead of failing.
- **A failed custom-field upload no longer loses or leaves files.** Files stored before the
  one that failed are deleted, and the ones being replaced stay.
- **The operator station only books output under a shift of the order's line.** Any
  other shift id is refused (new `ShiftEntryRequest`).
- **The shift API checks overlaps and takes module fields like the admin form.**
  `POST`/`PATCH /api/v1/shifts` refuse an overlapping shift with a 422, accept the fields
  a module adds (`validation.admin.shifts`) and fire `persist.admin.shifts`. Validation
  moved to a Form Request, and a non-admin gets a 403 before validation.
- **Saving a shift with custom fields is one write.** Modules hear one `created`, and the
  persist hook sees the custom fields. Files a refused new shift uploaded are removed.
- A module's `shifts.coverage` filter may return the lines as a Collection. An unusable
  answer keeps the shift's own coverage instead of breaking every shift lookup. A shift's
  rank follows its coverage, not its `line_id`. The overlap message now says "on the
  same lines".
- **The site switcher's arrow sits inside its border.**
- **Admin pages no longer scroll the whole window.** Screen-reader-only text in the page
  content (e.g. the severity of a *Needs action* row on the dashboard) escaped the scroll
  area and stretched the document, so scrolling moved the sidebar and page away and left a
  grey band at the bottom. The content area now contains it.
- **"x minutes ago" and live status are no longer an hour off.** Rows that load from live
  sync carry UTC timestamps without a time zone, and relative times read them as the
  browser's local time. East of UTC a panel that had just reported in showed as
  *Inactive*, "1 hour ago", until its next heartbeat. Relative times now read these
  values as UTC and use each language's plural forms ("5 godzin temu", not "5 hours temu").
- **An order between two batches stays in progress.** In whole-batch flow, finishing a
  batch that left the order short of its plan put it back to `PENDING`. An order that had
  already made parts could then be deleted or rejected through the API, could not be
  paused, and MRP planned its whole material demand again (a 40%-done order of 100 at
  2 per unit showed a shortage of 200). A finished batch now keeps the order
  `IN_PROGRESS`, as the transfer flow already did. Unblocking an order whose pre-block
  status was never recorded uses the same rule.
- **The stale-draft warning in Automatic scheduling appears when you come back to the tab.** A change made elsewhere (an operator taken off a line in another tab) showed only after a reload or an Apply; the page now asks a cheap status endpoint when the tab regains focus or becomes visible.
- **Only a badge an insight is about opens the drawer.** An amber "exactly enough" badge (or a shift that is over) shows its tooltip only, instead of opening the drawer on nothing.
- **The insights drawer says why it is empty and names the range it shows**: "Nothing needs attention in this week: every shift has the people its work needs.", with "Week 07.12 – 13.12" or "Day 24.11" in its header instead of always "This week".
- **Esc closes the insights drawer** (not while a confirm dialog is open — Esc closes the dialog first).
- **The Planner's badges and insights follow line-operator changes live, for Admins and Supervisors.** The board watched `lines_active` for a change of `updated_at`, a column that collection does not carry, so an operator assigned or taken off a line only showed up with the drawer's minute poll — or not at all with the drawer closed. A new `lines_staffing` collection (line ids and `updated_at`, readable with the Schedule tab) carries the touch every assignment makes, and the Planner re-reads its badges and drawer on it.
- **A draft stored before the upgrade keeps the shortfall it recorded.** Its staffing grid turned a red 3/4 into a green 3/2, because a step the people could not staff was never booked and only the booked peak was read. The grid now adds the stored shortfall, as the server does.
- **Plural and Polish wording fixes.** "1 work order could not be fully scheduled and kept its placement.", "Kitting Cell 1 · 1 operator assigned" (the browser now has a `transChoice()` like Laravel's `trans_choice()`), Polish numbers take their Polish plural form ("2 miejsca zostają nieobsadzone", "5 miejsc zostaje nieobsadzonych"), and Polish strings no longer decline people's names ("Ściągnij: Adam Nowak").
- **"Resolved today" is shown in the language of whoever reads it.** The title and summary are kept as a translation key with its values and worded when read; entries stored before keep their text.
- **No insights for shifts that are over.** Their badges stay on the board, but they no longer count under *Needs action* or *To watch*.
- **"Bring in substitute" on an insight with several places missing says "Covers 1 of N missing"**, and once the substitute is assigned the insight re-opens under *Needs action* while places stay empty, instead of staying resolved.
- **Planning insights list each affected order once** — an order on two lines of a group was listed (and counted) twice.
- **An overbooked group of lines sharing people is raised as the shortfall it is, even when only one of its lines ends short.** Two lines needing four people between three used to read "Shared operator holds back …" under *To watch* next to a red badge. The insight is now "<line> short of shared people on <shift>", "Need 4, 3 covered", under *Needs action*, and its explanation gives every line of the group its count. "Shared operator holds back" stays for a line short while its group as a whole has enough people.
- **The auto-schedule grid and the Planner now agree on an order dropped onto a shift.** A drop saves the shift start to the midnight after the end date; the scheduler booked that whole stretch, so the evening shifts of the same day looked busy and short in the grid while the Planner showed them empty. Midnight is an exclusive end: the scheduler now books the cells the order was dropped on, as the Planner does.
- **The auto-schedule staffing grid no longer shows a false shortage when lines sharing one person get their work one after another.** A step that waited for the shared person and moved to a later shift was counted as people missing in the shift it left, so a cell with one order for one person read 1/2 and an idle line 0/1. Only people a step lacks with nothing else running (an absence, too few qualified) now count against the shift it left.
- **Employee schedule: night blocks across midnight.** An activity whose end time is earlier than its start (22:00–06:00) now ends the next day instead of being refused, and the day, team and month views show each part on the day it falls on. Adding or removing an activity shows its confirmation again, and the form validates through a Form Request.
- **Lines that share operators no longer all show short when together they need more people than they have.** Each line used to count as if the other lines got the shared people first, so two lines needing four people between three showed three missing and raised a mirror-image warning on each line. The shortfall is now counted once, on the line actually left short, and the insight says what the lines need together and have.
- **"Schedule applied to 1 work order."** The confirmation after applying a schedule is singular for one order.
- **Automatic scheduling no longer shows "undefined/undefined" in the staffing grid for a draft generated before the upgrade.** A draft stored by an earlier version keeps its older staffing fields; the grid now reads them, and a cell without a count shows a dash.
- **The staffing breakdown no longer counts a shared operator on two lines at once.** In the
  auto-schedule *Staffing by shift* view, someone assigned to two lines showed as present on
  both, so a shift could look covered while the other line's work held the only person. They
  are now counted once, and the cell names who is busy where. A step that only waited within
  its own shift (for a shared person to finish elsewhere) no longer shows that shift as short.
- **Auto-schedule no longer books one operator on two lines at once.** An operator assigned
  to several lines (Admin → Lines → Operators, or as a worker on another line's station) is
  now counted as one person across those lines. Work on line B waits while the people it
  shares with line A are busy there, and its reason says why: *"Waited for operators busy on
  Line A."* An unplaced step names the line too: *"1 busy with other work on Line A."*
  Capacity providers that only return counts behave as before; providers can name their
  people through the new optional `WorkforceRosterAware` contract.
- **Auto-schedule no longer books one multi-skilled operator on two skilled steps at once.**
  When the only person holding both *Welding* and *Painting* is on a Welding step, a Painting
  step on another machine now starts after it instead of alongside it. People are matched to
  every step running at the same moment, each step to people holding its skills, so someone
  with two skills counts once. The step's reason says why it waited: *"Waited: only 1
  qualified operator for Painting (Jan Kowalski), busy with other work."* — with *"on CNC
  Turning"* added when another line holds them. A step that cannot be
  placed for lack of qualified people now names the scarcest skill and who holds it:
  *"Painting is held only by Jan Kowalski."* The *Staffing* panel flags every required skill
  only one person on a line holds, on the lines where a step needing it can run — *"Painting — single qualified operator: Jan Kowalski"* —
  and the simulation's `workforce` section lists them as `single_holder_skills`. When several
  machines of one line would finish a step at the same time, it now goes to the one only
  people held back, so its reason shows the real cause; the order's own line still wins over
  another line. Steps already in the plan keep holding the people with their skills when the
  planner generates again. Providers that only return counts, or that do not
  record skills, behave as before.

- **Absences no longer block the night shift that started the evening before.** An absence
  recorded for a date now takes the worker out of the shifts that *start* on that date, the
  payroll convention. With a 22:00–06:00 night shift and the only operator away on Tuesday,
  *Scheduler → Automatic scheduling* now plans an 8 h step Monday 22:00 → Tuesday 06:00,
  instead of starting it Wednesday 00:00 in the middle of a shift and splitting it across two
  nights. A Monday absence still blocks Monday's night shift. After a staffing conflict the
  scheduler retries at the next shift start as well as an hour later, so back-to-back shifts
  no longer get work started mid-shift. A draft also goes stale on an absence the day before
  its horizon when a shift crosses midnight. The workforce contracts' docblocks now state this
  meaning for providers outside core; the capacity grid's crew axis already counted night
  shifts this way.
- **Auto-schedule drafts go stale when staffing changes.** A simulation generated with
  *Respect operator availability* now notices when, after *Generate*, an operator is assigned
  to or removed from a line, a worker moves station, is deactivated or flagged logistics, a
  crew's lines change, or someone on a line is reported absent on a day of the horizon. The
  page shows *"Staffing changed since this draft was generated — generate it again."* above
  the simulation, before *Apply* is clicked, and *Apply* refuses with the same message. Any
  other stale reason (changed orders, shifts, maintenance) is flagged there the same way.
- **Batches are checked on the server as well as in the Create batch dialog** (operator
  screen and API). A batch may not plan more than the order still needs unless
  *Settings → Production → Allow overproduction* is on. A finished short batch frees what it
  did not make, an open batch holds its whole target and a cancelled one holds nothing. The
  saved setting is now read; before, only the `ALLOW_OVERPRODUCTION` environment value counted.
  Done, rejected and cancelled orders take no new batch. The dialog prefills and caps with the
  same figure, and *Create batch* is hidden once the batches cover the order.
- **Whole pieces for products counted in pieces.** Good, scrap, a correction or a batch
  target of 1.5 is refused for a product measured in pcs (or `szt`, `ea`, … or no unit).
  Products measured in kg, m, l and similar still take fractions.
- **The *Create batch* dialog says why it refuses.** A quantity over what the order still needs,
  or a fraction of a product counted in pieces, is explained under the field and *Create Batch*
  stays disabled. Before, the first showed only the browser's own tooltip and the second closed
  the dialog with an error at the top of the page.
- **A process serial in the wrong format is refused in words.** *Start unit on PSN* now says
  "The process serial number does not match the configured format." instead of "The psn field
  format is invalid."
- **Serial unit actions stay on the operator's line.** Blocking, releasing, scrapping,
  starting, labelling and binding components are refused for a unit of another line's order,
  even by a hand-made request. The station's unit list shows the line's own units only.
  Admins act on any line.
- **Edits that would strand a running order are refused** (admin, supervisor and API edit).
  Planned below what was already produced is refused. So is moving the order to another line
  while a batch is still open there, and changing the product (supervisor form) after
  production has started.
- **Packing counts every unit on the packing step, or refuses it.** A unit used to be packed
  and marked done even when the routing's packing step could not count it, with nothing said.
  This happened when the step was not reached yet, had nothing waiting, the order was blocked,
  or the order had no batch. The scan is now refused with the reason. Orders without a packing
  step pack as before.
- **Operator screens on tablets.**
  - The queue list fits at 768 px, with the step under the order number until there is room
    for its own column. Before, the Open / Start buttons were cut off.
  - The SN station's unit list keeps the serial number and the actions pinned while the
    other columns scroll. Below 1280 px the action buttons show only their icons. Block and
    Scrap are red as intended.
  - The Workstation table keeps its actions pinned and shows one row of controls. The
    four-line hint under a disabled *+1* is gone; *Record output* beside it opens the order.
- **Routing graph on the order page** follows the step on show and its neighbours instead
  of shrinking a long routing to unreadable size. Its zoom controls are no longer blank white
  boxes in dark mode.
- **Execution panel:** in the transfer flow, steps already running after the current one
  show as running instead of greyed out like steps not reached yet.
- `@openmes/ui` DataTable: a column can be pinned to the left or right edge with
  `meta.sticky`.
- **A unit scrapped after packing leaves its box's count.** The carton and pallet piece counts
  drop by one and the carton label no longer lists it. The pallet's quality is re-read. The unit
  keeps its carton and pallet link, so the packing list and the trace still show where it was
  scrapped from.
- **No new output on a stopped order from the Workstation view.** *Add quantity* and the
  per-shift output used to accept pieces for a blocked, paused, held, rejected or cancelled
  order, which the order's steps already refused. They now refuse it with the same reason
  ("Resolve the blocking issues…" / "Production is stopped…"), and the Workstation table
  shows such an order's shift cells read-only. Correcting an entry already recorded still
  works.
- **Report issue from the Queue and Workstation panels asks for the issue's custom fields**,
  as the work order page does. A required custom field used to refuse the report with
  nothing on screen to fill in.

## [0.29.3] - 2026-11-18

### Changed

- **Anonymous usage reports are on by default for new installations.** The web
  installer already showed the question with the box ticked; a Docker install, which
  skips that installer, now records "on" at first start as well, unless
  `OPENMES_TELEMETRY=false` is set. `install.sh` no longer asks: it installs with
  reporting on and says so in its final summary, together with where to switch it off
  (*Settings → System → Usage reporting*); `./install.sh --no-telemetry` installs with
  it off. Existing installations keep their current setting — an upgrade never turns
  reporting on. What is sent is unchanged: information about the software only, never
  anything entered into OpenMES (see `docs/telemetry.md`).

### Fixed

- **Warehouse: consumed material no longer leaves stock twice.** When a work order
  completed, the generated production material release listed what the shop floor had
  consumed, and posting that release took every line off stock again. Allocation had
  already moved the lot and the plant-wide quantity, and consumption had moved the
  location balance, so a lot emptied by production went negative and the warehouse total
  dropped by the order's consumption twice. Release lines for material allocated to the
  order are now flagged `booked_at_source`: posting or cancelling such a line confirms the
  paperwork for the warehouse and the ERP without moving stock again. Material that was
  never allocated still leaves stock only when the release is posted. The flag is set only
  by the release generator; the stock document form does not accept it.

## [0.29.2] - 2026-11-17

### Added

- **ERP API: key introspection, read-only master data, multi-status export.** An ERP
  integration (Odoo, SAP, …) can now ask `GET /api/v1/erp/me` what its key may do — name,
  granted and missing scopes, tenant, expiry, whether the ERP and Warehouses modules are on,
  and the app version; the key's prefix and hash are never returned. A new scope,
  `erp:masterdata:read`, lets a key list lines (`/erp/lines`), product types
  (`/erp/product-types`, with unit of measure and whether an active process template
  exists) and warehouses (`/erp/warehouses`, with the ERP warehouse code; only while the
  Warehouses module is on), cursor-paginated with `?since=` and `?active=`, so line and
  product codes no longer have to be typed in on the ERP side.
  `/erp/production/completions` accepts several statuses (`status[]=DONE&status[]=IN_PROGRESS`)
  or `status=all` in one request; without `status` it still returns completed orders only.
  *Settings → API Tokens* gains an **ERP API keys** section (while the ERP integration module
  is on) to create a key with a name, scopes — each with a short description — and an
  optional expiry, copy the full key once, and revoke keys. See the *ERP Integration API*
  section of `docs/API_DOCUMENTATION.md`.
- **Webhooks: full work-order payloads and new events.** Work-order events now carry the
  same fields as the ERP production export (`GET /api/v1/erp/production/...`): `order_no`,
  `customer_order_no`, `status`, quantities, `line_code`, `product_type_code`,
  `completed_at` and `updated_at`, plus `id` and `previous_status`. The old `line_id` and
  `product_type_id` keys stay. A receiver no longer has to call the API back to resolve
  codes. Four new events can be ticked under *Admin → Webhooks → Edit → Subscribed events*:
  *Work order created*, *Work order progress* (`produced_qty` changed, at most once per
  order every 30 s, set with `WEBHOOK_PROGRESS_THROTTLE_SECONDS`), *Stock document posted*
  (same shape as `/api/v1/erp/stock-documents`) and *Quality issue created* (same shape as
  `/api/v1/erp/quality/issues`, for issues raised against a work order).
- **Webhooks: timestamped signatures.** Every delivery sends `X-OpenMES-Timestamp` (unix
  seconds). The delivery log (*Webhooks → Deliveries*) shows it in a new *Signed at* column,
  next to the *Signature* scheme used (`v1` or *Legacy*). Each endpoint has a new **Legacy
  signature** option; see *Changed* below. `docs/API_DOCUMENTATION.md` now has a *Webhooks*
  section with step-by-step signature verification (with a 5-minute tolerance) and PHP,
  Node and Python examples.

- **Unit aliases and unit checks for ERP imports.** *Settings → Units of Measure* is a new
  Admin page listing the names ERPs use for a unit and the unit OpenMES stores for each
  (`Units`, `szt`, `Stück`, `C62` → `pcs`; `KGM` → `kg`; …), pre-filled with common
  names and UN/ECE codes and editable per tenant. Product and material imports store
  the OpenMES unit instead of the ERP's spelling; an unknown unit is still saved as sent,
  and the import report lists it under a new `warnings` key. **Behaviour change:** a
  stock or material-lot row whose unit does not match the item's unit (340 `g` for a
  material kept in `kg`) now fails with a readable `unit_of_measure` error instead of
  being stored with the wrong unit; quantities are never converted. Rows without a unit
  behave as before. Each tenant gets its own copy of the defaults (new tenants on
  creation), and deleting an alias really stops imports from using it.
- `ResourceForm` text fields accept `maxLength`.
- **ERP: read an order back by number, cancel it, and follow change requests.**
  `GET /api/v1/erp/work-orders/{id}` now also takes the order number
  (`?by=order_no`, with `/` sent as `%2F`) and returns the order's `id` and its
  `change_requests`. The work-order import report gains `results` — one entry per row
  with `order_no`, `id` and `action` (`created`, `updated`, `skipped`,
  `change_requested`); the existing counters are unchanged. New
  `POST /api/v1/erp/work-orders/{id}/cancel` (scope `erp:orders:import`, optional
  `reason`) cancels an order that has not started at once and, for an order in
  production, raises a cancellation request for a manager (`202`); a finished order
  answers `409` with its status. New `GET /api/v1/erp/change-requests`
  (scope `erp:production:read`, `since`, cursor) tells the ERP whether each request was
  approved, rejected, applied or withdrawn, with `decided_at` and the rejection reason.
- **Production → Change requests.** A list of every change request, open ones first,
  filterable by status, in the admin and the supervisor menus. Requests raised by an ERP
  show the API key as the requester (*"API key: SAP prod"*) and a *Requested via API
  key* badge. A cancellation request reads *"This request cancels the work order."*;
  approving and applying it cancels the order the same way the order's *Cancel* action
  does.

- **ERP work orders carry their source, customer and price currency.** The ERP import
  (`POST /api/v1/erp/work-orders/import`) accepts `external_system`, `external_ref`,
  `customer_name`, `price_currency` (ISO 4217, from the supported currency list) and
  `extra_data` (an object of simple values, at most two levels and 16 KB) per order, on
  create and on update. They come back in `GET /erp/work-orders/{id}` and
  `production/completions`, and stock documents add `work_order_external_system` /
  `work_order_external_ref`, so the ERP can match what production booked to its own order.
  The admin work-order page shows them in a read-only *Source* card. Payloads without the
  new fields behave as before.
- **Routings from the ERP: process templates over the ERP API.** A product and its routing
  sent from the ERP are now enough to accept the first work order — no manual work in
  OpenMES first. The new `POST /api/v1/erp/process-templates/import` (scope
  `erp:masterdata:write`) takes each product's operations — number, name, workstation (and
  optionally line), setup time, run time per piece, instruction — and turns them into a
  process template. By default it adds a new active version, exactly like *Production →
  Product Types → Process Templates* does: earlier versions stay, orders already released
  keep the steps they were frozen with, and the recipe moves onto the new version. Re-sending
  an unchanged routing is reported as *skipped* instead of stacking versions; `mode:
  replace_draft` rewrites an inactive draft instead. A routing naming an unknown product or
  workstation fails as one row (207) and is written not at all. `POST
  /api/v1/erp/products/import` also accepts `create_default_template: true`: a product type
  with no template gets an active one with a single *Production* step (name configurable via
  `default_step_name`, in the plant language by default), reported as `template_created` in
  the new per-row `rows` list. See *ERP Integration API → Process Templates* in
  `docs/API_DOCUMENTATION.md`.

- **ERP API: settle a work order in one call.** `GET /api/v1/erp/work-orders/{id}` and
  `GET /api/v1/erp/production/completions` accept `?include=consumption,scrap,costs`
  (scope `erp:production:read`, API key only): actual material consumption with material
  code, unit and picked lots; scrap with quantity, reason and production step; and costs —
  materials, labour and additional costs with amounts and currency, the same figures as the
  *Production Cost* report. Without `include` the response is unchanged; an unknown value is
  a `422`. With `include`, `limit` on the completions list is capped at 100 (default 50) and
  the sections are loaded per page, not per order. See `docs/API_DOCUMENTATION.md`.
- **ERP integrations can register their own webhooks.** An API key with the new
  `erp:webhooks:manage` scope can list, create, update and delete webhooks through
  `/api/v1/erp/webhooks` (event catalog: `/api/v1/erp/webhook-event-types`). A key sees
  only the webhooks it created itself: webhooks created by an administrator or by another
  key return 404. The signing secret appears once, in the create response. Deactivating
  or deleting a key deactivates its webhooks; reactivating the key leaves them off.
  Deliveries for a key that has expired are not sent. One key can own at most 25
  webhooks. *Settings → API Keys* has a new *ERP integration keys* section for creating
  scoped keys (shown once), deactivating them and deleting them. *Webhooks → Endpoints*
  shows whether each webhook came from an API key or an admin.
- **Webhooks to receivers in the local network.** *Webhooks → Endpoints* has a new
  *Local network receivers* card. There an administrator lists the private networks (CIDR,
  e.g. `192.168.1.0/24`) or exact hostnames that webhooks may reach, for example an
  on-premises Odoo or another ERP. The list is empty by default, so private addresses stay
  blocked as before. Loopback, link-local and cloud-metadata addresses are always blocked,
  even when the list covers them. The same rule is checked again on every delivery, and
  each delivery is still pinned to the checked IP. Only Admins can change the list, every
  change is written to the audit log (`webhook_network_allowlist_updated`), and the list is
  not included in settings export or import.

### Changed

- **Settings look the same everywhere.** *Settings → Custom fields* uses the standard black
  *New* button and icon buttons for Edit / Activate / Delete instead of the old blue button
  and text links, and the field form has the same labels, inputs and buttons as every other
  form. The example-company picker on *System → Data* uses the design's radio instead of the
  browser's blue one, *Tab Access* has the usual back link, and the ERP key form's *Scopes*
  label matches the other labels. Every on/off switch on *System Settings* can now be flipped
  by clicking its name or description too, and its rows share one spacing; sub-headings use
  one style, the *Material availability* options no longer touch, and the *Labor costing*
  fields line up.

- **Webhook receivers: the signature now covers the timestamp.** `X-OpenMES-Signature` keeps
  its `sha256=<hex>` format but is computed as `HMAC-SHA256(secret, "{X-OpenMES-Timestamp}.{body}")`
  instead of over the body alone. **Existing endpoints are not affected yet:** the upgrade
  migration turns on *Legacy signature* for every webhook that already exists, so they keep
  the body-only HMAC. Endpoints created after the upgrade (in the admin UI or through
  `POST /api/v1/webhooks`) use the new scheme. Update your receiver to the verification in
  `docs/API_DOCUMENTATION.md#verifying-the-signature`, then untick *Legacy signature*.
- In work-order webhook payloads, `planned_qty` and `produced_qty` are now JSON numbers
  (`100.0`) rather than decimal strings (`"100.00"`), as in the ERP API.
- A webhook delivery row and its queued job are now created after the database transaction
  that raised the event commits, so a rolled-back change no longer sends an event.
- **ERP `update_or_create` no longer overwrites orders in production.** Until now a
  work-order import overwrote the line, quantity, due date and description of an order
  that was `IN_PROGRESS`, `PAUSED`, `BLOCKED` or in `CHANGE_HOLD`. It now leaves the order
  untouched and raises a change request with only the fields that differ
  (`action: change_requested`); a manager approves or rejects it. A later import for the
  same order revises that request instead of opening another. A different product type,
  priority, customer order number or unit price on a running order is a row error.
  `REJECTED` orders are now skipped like `DONE` and `CANCELLED` ones. Orders that have not
  started (`PENDING`, `ACCEPTED`) are updated directly as before. The CSV importer and
  *Admin → Import* are unchanged.

### Security

- **Webhooks: replay protection and tenant isolation.** Because the timestamp is signed, a
  captured delivery can no longer be replayed outside the receiver's tolerance window.
  Webhook events are now matched on the tenant that owns the work order, issue, batch or
  stock document (an issue without a work order belongs to the reporting user's tenant, so
  existing `issue.created` integrations keep receiving those). Before, events raised without a logged-in user (machine counting, MQTT,
  queue workers) could reach other tenants' endpoints. A webhook whose tenant differs from
  the entity's (for example one created by a tenant-less super-admin) no longer receives
  that tenant's events.

### Fixed

- **Work-order import picks the newest active process template.** With several active
  versions of a product's process template, the CSV and ERP work-order imports took an
  unspecified one; they now take the newest active version, like the rest of OpenMES.
- **Custom fields: Number fields take decimals.** A custom field of type *Number* refused a
  value like 12.5 in the browser ("nearest valid values are 12 and 13"), which blocked the
  whole form from saving. The *Min* and *Max* of a Number field can now be decimals too.
- **Custom fields: no more Site and Area entities.** *Settings → Custom fields* offered
  *Site* and *Area* as entities, but OpenMES has no sites or areas, so fields defined for
  them never appeared anywhere. They are no longer offered.
- **Two-factor login works in the browser.** The code entered on the 2FA challenge was never
  sent, so accounts with 2FA turned on could not sign in to the web app.
- **Quick PIN is 6 digits everywhere.** Settings accepted a 4–6 digit PIN that the login form
  (6 digits only) then refused.
- **Settings → System: a rejected save always says so.** Saving no longer fails silently when
  a field that is not on screen (another tab, or the hidden correction window) holds an
  invalid value; the page shows "Settings were not saved." with the reasons. The stored
  correction window is kept when another correction policy is chosen.
- **Settings import restores the production targets** (max scrap rate, min first-pass yield)
  on an installation where they were never saved.
- **The system settings API validates every production setting.** The tracking mode,
  correction policy and window, scanner mode, workstation routing, default pay type and rate
  and standard weekly hours used to accept any value.
- **Finished goods by pallet:** closing a pallet at the packing station, or when it fills up,
  now creates its finished-goods receipt in Drafts/Posted mode.
- **Sample data lots can be picked.** Material lots in the example companies are created as
  released, so lot tracking can use them.
- **Serial and process-serial patterns:** an invalid pattern is reported by the field's name,
  and a malformed value no longer causes a server error.
- **API Tokens lists only your own, unexpired tokens.** Other users' tokens were listed with a
  Revoke button that failed with "Forbidden".
- **ERP API key expiry is stored at the exact moment sent** when it carries a timezone
  (e.g. "…Z"); it used to be off by the plant's UTC offset.
- **Modules:** switching off Materials & tracing now also blocks Material Types, and switching
  off Company structure blocks Workstation Devices. Switching off Warehouses no longer hides
  Materials, Material Types, Material Lots and Pallets from the menu.
- **Dates west of UTC:** the planner, schedule and operator screens no longer show a calendar
  date one day early.
- **Profile, password, PIN and API-token messages are translated.**
- **Admin → Trash names deleted unit aliases** by their alias instead of their id.
- Removed the *Setup Wizard* card from Settings; it only led back to the dashboard.

## [0.29.0] - 2026-11-16

### Added

- **The API reports the plant time zone.** `GET /api/auth/me` now includes
  `plant: { timezone, utc_offset }`, from Settings → System. API timestamps are UTC
  instants; clients such as the MCP server need the zone to show them in plant time and to
  tell which plant day a timestamp falls on.

- **Paging and range filters for the OEE and downtime APIs.** `GET /api/v1/oee` and
  `GET /api/v1/downtimes` used to return only the newest 100 records / 50 downtimes, so an
  integration asking for a week across several lines got a silently truncated list. Both
  now accept `page` and `per_page` (1–100) and then answer with a `meta` block
  (`current_page`, `per_page`, `total`, `last_page`). Downtimes gain `date_from` / `date_to`
  (by the plant-local day the stop started, inclusive), `workstation_id` and `active` (open
  or finished stops only); OEE gains `workstation_id`. `lean=1` on either embeds only the id
  and name of each related line, shift, workstation, reason and reporter, which keeps large
  answers small. All of it is opt-in: without these parameters both endpoints answer exactly
  as before, so the mobile app is unaffected. Line and workstation ids are checked within the
  caller's tenant only, so another tenant's id is answered like one that does not exist.
  Malformed filters (a non-numeric `line_id`, an unparseable `date`) now return 422 on both
  endpoints instead of a server error.

- **Shift handover details and history in the REST API.** Items in `recent` of
  `GET /api/v1/shift-handover` now carry the whole handover: `notes`, `discrepancies`,
  `breakdown`, `scrap_qty`, the WIP figures, `shift_end`, `line_id`, `shift_id`/`shift_name`
  and `confirmed_by_id`, next to the existing fields (unchanged); `recent` is still the 20 latest
  handovers across all lines. New `GET /api/v1/shift-handover/history` pages through older
  handovers (`per_page`, default 25, max 100) and filters them by `line_id` and
  `business_date_from`/`business_date_to`; new `GET /api/v1/shift-handover/{id}` returns one
  handover. Both stay Supervisor/Admin only and limited to the caller's tenant.
  `discrepancies` and `breakdown` are always JSON objects, and `shift_name` is the name saved
  with the handover, so renaming a shift does not rewrite history.

- **Shift handover keeps names of deleted records.** *Supervisor → Shift Handover* and the API
  now show the line, shift and confirming user of a past handover even after that line, shift
  or user has been deleted.

- **Unit-level where-used for a material lot (API).** `GET /api/v1/material-lots/{id}/where-used`
  answers "which units contain this lot?" in one call: every serial unit the lot was scanned
  into as a component, and every unit that contains one of those up the component bindings
  (a pinion inside a repair kit inside a carton), each with its work order, batch, pallet
  and status, plus counts per work order and which units are outermost. A `precision` field
  says how exact the answer is: `unit` when the lot has component bindings, `batch` when
  only batch-step consumption was recorded (the consuming batches are then listed with how
  many units each produced - an upper bound, not a list of affected units), `none` otherwise.
  The walk is cycle-safe and bounded (`max_depth`, `limit`, flagged when cut short);
  `include_removed` also follows parts that were taken out again. Same access as the lot
  genealogy endpoints.

- **Find a material lot by its lot number (API).** `GET /api/v1/material-lots` takes
  `lot_number` (exact match on the plant's own lot number) next to the existing filters.

- **Paging, search and lean listing on the work-orders API.** `GET /api/v1/work-orders`
  accepts new, optional query parameters: `page` (with `per_page`, 1–100, default 25) returns
  one page plus a `meta` block (`current_page`, `per_page`, `total`, `last_page`); `search`
  matches the order number, customer order number, description and product type name or code,
  ignoring case; `due_from` / `due_to` limit the list to a due-date range; and `include`
  (`line`, `product_type`, `batches`, `batches.steps`) picks which related data comes with each
  order, so a client that only needs the list can skip the batch steps. `fields=summary`
  returns only each order's summary columns (number, status, quantities, dates, line and
  product) and leaves out the large routing snapshot and custom data, which shrinks a page of
  orders several times over. A request without
  these parameters gets the same response as before — every order, with batches and steps.
  `per_page` on its own still returns the full list, as existing clients expect. Bad values
  are rejected with `422`. The API documentation for this endpoint has been corrected to
  match what it actually accepts.

- **Read-only API tokens.** *Settings → API Tokens* has a new *Access* option, *Read-only*,
  next to *Full API access* and *Machine gateway (OPC UA)*, with a line under the picker
  saying what the chosen access allows. A read-only token reads everything its creator can
  read and gets *403 "This token is read-only."* on every request other than GET, HEAD and
  OPTIONS: on core routes, module routes, and on `/api/auth/refresh`, so it cannot be traded
  for a full token. Use it for reporting tools and AI assistants that should look but not
  change anything. `GET /api/auth/me` now also returns `token.scope` (`full`, `read-only` or
  `machine-gateway`; `null` for a browser session) so a client can show only the actions its
  token allows. Existing tokens keep the access they have.

- **Serial numbers printed ahead of the line go onto units started on their PSN.** A unit
  started on its process serial at the first station and an SN label from a batch printed
  ahead (*Issue a batch of numbers*) are now one unit when the label is scanned together with
  the unit's PSN: the unit takes the serial number, the batch's placeholder for that number
  is dropped and its issue entry moves to the unit's history (with the PSN printed beside the
  number kept as superseded). A pre-issued number that already has a component, a carton or
  any processing is still refused as before.

- **Packing can require a serial number and a work order.** *Settings → System → Unit
  serialisation* has two new switches, *Pack only units with a serial number* and *Pack only units on
  a work order* (both off by default). When on, the packing station refuses a unit that has
  only its process serial, or one not assigned to an order - for plants whose ERP receives
  finished units by serial number on an order.

- **`traceability:import-jsonl --record-only`.** Loads historical tester logs as history
  without applying the failed-test policy, so old failed runs do not block or scrap units.

- **Open the daily planner from the weekly view** (#396, thanks @AswinArun). Each day header
  (weekday and date) on the production planner's weekly view is a button that opens the Daily
  view for that date and keeps the current line filter.

- **An issue can stop the whole line or one machine** (#398). The issue form has a new effect,
  *Blocks the line and machine*: it opens a downtime on the line (or the chosen machine) with a
  downtime reason and holds every active order on that line at every production gate until the
  issue is resolved.

- **Machine counters are their own tab in Settings → Access** (#398). A supervisor can be given
  the machine counters without the connectivity configuration; the new `tab:machine_counters`
  permission is granted to every role that already holds `tab:connectivity`.

- **"Sort by" on the traceability work-orders table** (#397): newest entered (default), recent
  activity, recently completed, planned start and due date.

- **`MachineShopLifecycleSeeder`** (#397), run after `MachineShopDemoSeeder`, replays a live week
  of orders through the application's own services — finished, running, blocked and planned
  orders, sub-assembly chains, lots, pallets, serial history — so every demo screen has linked data.

### Changed

- **Upgrade notes for machine data collection** (#398). Recreate the Modbus poller
  (`docker compose --profile connectivity up -d modbus-poller`; one `modbus:poll` now serves every
  active connection and `MODBUS_CONNECTION_ID` is no longer used), rebuild the OPC UA gateway
  image (`OPCUA_PASSWORD` is only a fallback now), and re-save any invalid MQTT mapping
  condition — an unreadable condition now never matches.

### Security

- **Patched dependencies.** Laravel 12.72.0 and Symfony 7.4.23 (`http-client`, `http-foundation`,
  `http-kernel`, `routing`, `yaml`) close the advisories `composer audit` reported, among them
  trusted-proxy address spoofing, HEAD requests bypassing method rules and credential leaks in
  scoped HTTP clients. Front end: axios 1.21.1 and follow-redirects 1.16.3; `npm audit --omit=dev`
  is clean.

- **Live-sync collections now check who is asking.** The snapshot behind every live list
  (`GET /api/collections/{name}`) served any collection to any signed-in user, so an
  Operator could read customer, company, worker and user records meant for the admin panel.
  Each collection now declares who may read it: Admin and Supervisor read every collection;
  anyone else reads only the collections behind the admin tabs they were granted in the
  access matrix, plus the pallet list the shop-floor logistics terminal needs. The live
  update channel uses the same rule, so an Operator granted a tab now also gets that page's
  live updates. Reported by Peter Wilfahrt ([@p-w](https://github.com/p-w)), #403.

- **Machine-gateway API tokens** (#395). *Settings → API Tokens* can issue a *Machine gateway
  (OPC UA)* token that may only read its connection's settings and send machine data; it gets
  `403` on every other route, including routes registered by modules.

- The collection snapshot role check from #403 (thanks @p-w) is superseded by the per-collection
  readers check described above.

### Fixed

- **Work-order search in the REST API works on PostgreSQL.** `GET /api/v1/work-orders?search=…`
  answered every search with a 500 on PostgreSQL: the `LIKE … ESCAPE` clause used a
  backslash, which the database driver misread as an escaped quote. The escape
  character is now `!`; `%`, `_`, `!` and `\` in a search term still match literally.

- **A non-numeric record id is "not found", not a server error.** `/admin/lines/abc`,
  `/admin/material-lots/null` and similar links answered 500 on PostgreSQL; they now answer 404
  without querying the database.

- **Signing in returns you to the page you opened.** A link opened while signed out now leads
  back to that page after the password or two-factor login, instead of the dashboard.

- **Tables say when a search hides every row.** "Nothing matches the current search or
  filters." replaces the "nothing here yet" text when rows exist but none match.

- **Calendar dates no longer read as the previous day.** DB `date` columns (`expiry_date`,
  `manufacturing_date`, `record_date`, `business_date`, `production_date`, `next_service_at`,
  `value_date`, issue-action `due_date`, document `effective_from`/`effective_to`) were
  serialized as a UTC instant, so a plant east of UTC got `2026-01-15` back as
  `2026-01-14T23:00:00.000000Z`. Every client reading the date part, including the mobile
  app, showed the day before. The admin tool form saved `next_service_at` one day earlier on
  every edit, and the live update of a material lot showed a different expiry than the first
  load. These fields now serialize as `YYYY-MM-DD` in the API, Inertia props and live-sync
  deltas, matching the live-sync snapshot. The web `formatDate()` helper shows such a date as
  the day it names in every plant time zone, including plants west of UTC. Timestamp columns,
  including work-order `due_date`, are unchanged. **API clients** that parsed these fields as
  full timestamps now receive a plain date.

- **Analytics counted on the wrong dates.** `GET /api/v1/analytics/*` (also used by the
  mobile app):
  - `done_today_work_orders` counted every DONE order edited today, not completed today.
  - `throughput` put each order's whole output on the last day anything about it changed.
    It now sums the output ledger by the day the units were made, and `days=7` means the
    last seven plant days including today (it returned eight).
  - `production-by-line` left out orders created on `end_date`, so a one-day window was always
    empty. Both dates are now inclusive.
  - A non-numeric `days`, `line_id` or a malformed date answered *500*; they are now *422*. A
    `line_id` of another tenant is treated as unknown.

- **Downtime report no longer fails on non-conformances raised outside an order.** An
  inbound-inspection issue (raised against a material, with no work order) in the chosen
  period made `GET /api/v1/reports/downtime` and its CSV export answer *500*. Such issues are
  now listed with an empty work order number.

- **Machine-shop demo records match their own story.** Reported issues were filed against the
  first order of a line, moved between orders in groups, and then pinned to whichever step was
  running or to the middle step of the routing — so a broken turning insert sat on a grinding
  step, an oversize ground bearing seat on a turning step, and a pinion's hardness failure on a
  housing. Each seeded issue now names its part and routing step, lands on an order of that
  part and on a batch step of that operation, and a blocked order stops on the step its
  blocking issue describes. The lifecycle plan keeps an order of each part with a live
  problem running whenever it is replayed, so the demo always has its two blocked orders
  and its acknowledged issue — even on a Monday morning or while a part is between orders.
  Scrap notes follow the operation instead of the station type (no
  more "undersize after finishing pass" on centre drilling), downtime notes fit the station (no
  spindle fault on the furnace), undated backlog orders stay in the backlog, and order
  descriptions no longer claim a state or customer the order does not have.

- **The machine-shop lifecycle seeder runs on Postgres for a full week.** It ran inside one
  transaction, and on a weekend (a full week to replay) Postgres ran out of lock-table space
  (`out of shared memory`) about a third of the way in, rolling the whole demo back. The
  replay now commits order by order. It also no longer records anything after the present:
  a finished order whose steps ran long is left in progress, and the rejected goods-in lot
  is last Friday's delivery when the replay runs before Monday's goods-in.

- **The OPC UA gateway says why it is not connected** (#395, #387). The start command on the
  connection page includes the token, a `localhost`/`127.0.0.1` endpoint is flagged with the
  address that works from Docker, the connectivity pages carry a setup guide, and a gateway that
  runs but cannot reach its machine reports the error on the connection page.

- **Machine data collection is reliable** (#398). OPC UA counts are accepted, queued while
  OpenMES is down and never counted twice; Modbus and MQTT survive a lost PLC or broker without
  stalling the other connections, reconnect with back-off and refresh their settings every 60 s;
  MQTT processes each message once and `plant/+/#` matches; machine timestamps are stored in the
  plant time zone; status dots show *connected* only while the collector runs; `total` counters
  are no longer added to good output. A nightly `machine-counters:prune-readings` drops unchanged
  readings older than 7 days.

- **Table search and filters match what the cells show** (#394). Searching for a status, a
  Yes/No or a looked-up name now finds the rows that display it, and select filters list labels
  instead of raw codes, across 23 columns (work orders, materials, lots, issues, customers and more).

- **Traceability step durations are exact to the second** (#397); sub-minute steps showed `0s`.

- **The dashboard OEE overview shows the meaningful record per line** (#397): the whole-day
  record, else the shift with an OEE value and the most output — not a shift that has not started.

## [0.28.0] - 2026-11-01

### Added

- **View switcher for administrators.** A slim bar on top of every screen, shown to Admins
  only, switches the interface between the *Administrator*, *Supervisor* and *Operator*
  views: the menu and the screen shell redraw as that role sees them, with no second login.
  While another view is on, the bar turns amber and says so: *"View: Supervisor — your
  permissions have not changed."* It is presentation only — the account, its roles and every
  permission stay the administrator's, so it shows what a role sees, not what it may do. The
  choice is kept in the session (never the URL) and ends at logout; the server sends the bar
  and accepts the switch for Admins only. In the operator view the operator screen lists the
  admin tabs the *Operator* role grants, and line selection shows the lines the administrator
  is assigned to.
- **Indian Rupee (INR) as the installation currency** (#389, thanks @Jovinmathew). *Settings →
  System → General → Currency* now offers INR alongside the other supported currencies.
- **Plant overview header on the admin dashboard.** *Admin → Dashboard* now opens with a
  *Plant overview* header: a *Live* indicator, the plant shift running now with its hours
  and the time left (from *Settings → Shifts*, in the plant timezone), and a *+ New work
  order* button for users who can open work orders. The header refreshes every 60 s while
  the browser tab is visible; the *Live* dot turns grey when a refresh fails. Time left
  reads "2 h 59 min" under three hours and whole hours, rounded up, above. With no shifts
  set up, the header shows the default 06–18 / 18–06 window the sections report on. A line
  whose machine collector has sent nothing (no reading and no gateway heartbeat) for more
  than 10 minutes shows *No data* instead of its last known state, while stops logged by
  hand still show. The existing widgets and the line filter are unchanged and now sit
  under a *Last 30 days* heading.
- **Line activity on the admin dashboard.** The first section under the *Plant overview*
  header, *Line activity · this shift*, draws one bar per active line from the start to
  the end of the current plant shift: Running (green), Idle (grey), Blocked (orange) and
  Down (red) up to a *Now* marker, with an hour scale and a legend. A line is Down in any
  minute one of its stations is down (fault, maintenance, unplanned stop). Lines without a
  machine collector are drawn from their batches, work orders and stops reported by hand;
  a line nothing is known about shows *No data*. Hovering a segment shows the state, its
  times, duration and the stop reason. The *Uptime* column is running time ÷ time since
  the shift started (green from 85 %, orange from 70 %, red below). Clicking a line name
  opens its *Shift Overview* for users who can open the shift monitor.
- **Line cards and plant summary on the dashboard.** The *Plant overview* now has a
  *Lines* section: one card per active line with its state (*Running* / *Blocked* /
  *Idle* / *Down*; blocked and down cards get an amber / red edge), the progress of the
  order it is working on (`produced / planned pcs · product code`, *+N more* when the line
  holds several) and either the ETA — *On track · ETA 13:05* / *Late · ETA 14:40*, from
  the last hour's output or, without one, the planned end — or why the line is not moving
  (*Maintenance · 1h 16m*). A line without an order reads *No active order*. Clicking a card
  opens that line's *Shift Overview*; *Plant board →* opens the plant board. Below it a
  summary strip shows *Work orders today* (running · pending, plant day), *Materials* below
  minimum, *Open non-conformances* (only issues marked as non-conformances) and the *Next
  order*, each linking to its list; fields of switched-off modules are hidden.
- **Production targets.** *Settings → System → Production* has a new *Production targets*
  card (Admin only): *Max scrap rate (%)* (default 2.0) and *Min first-pass yield (%)*
  (default 95.0), 0–100 with at most one decimal. The card shows the current shift's
  first-pass yield — batches whose first quality check passed, out of batches first
  checked in the shift — or *No quality checks this shift*. The OEE target is not a
  separate setting: it is each line's *Planning efficiency (%)* (100 = not set, 85 % is
  used), and the plant target is those weighted by each line's planned minutes in the
  shift.
- **Downtime on the admin dashboard.** *Admin → Dashboard* has a *Downtime* card next to
  OEE: the total downtime of the shift running now (open stops count up to now, stops that
  began before the shift count from its start), *across N lines · X% of planned time*,
  and one row per reason, longest first, with the affected line codes, the time and a bar
  (red for unplanned, grey for planned and changeover). Stops still waiting for a cause
  show as *Unclassified* with a *Classify in Shift Monitor* link, and *Downtime report →*
  opens Plant Board. Planned stops count in the total but not in the percentage, which is
  measured in line time: stations of one line stopped together, or a machine stop and a
  hand-reported line stop over the same period, count once, so it never passes 100 %.
  With no stops the card reads *No downtime this shift*. *Plant board*'s header now shows
  the same *Downtime this shift* total (whole-plant board only); a stop reported by hand
  against a whole line reaches it on the board's next poll rather than instantly.
- **"OEE · this shift" on the admin dashboard.** Under the *Plant overview* header, a new
  card shows the plant's live OEE since the start of the current shift, how far it is
  from target and which of availability / performance / quality loses the most, the
  three components as bars with a target tick, and every active line's OEE sorted best
  first, coloured against that line's own target (its *Planning efficiency (%)*). The
  figures come from the same machine data as *Plant board*, so a line matches its tiles;
  lines with no machine data show "—". The *(i)* button explains how OEE is computed and
  where the target comes from. The nightly OEE report is unchanged.
- **Planned vs actual production and output per hour on the dashboard.** *Admin →
  Dashboard* gains two plant-overview sections. *Production · planned vs actual* shows
  pieces made this shift against the schedule (e.g. *636 / 1,312 pcs · 48% of shift plan ·
  −179 pcs behind pace*) and a cumulative chart: the dashed plan line for the whole shift,
  the orange actual line up to *now*, and the gap at now. *Output per hour* shows a bar per
  shift hour (the running hour hatched, future hours empty) against the plan in pcs/h, and
  one sentence such as *Below plan since 09:00 · 47 min unplanned downtime on L5*. The plan
  is each scheduled order's *Planned qty* spread over its planned start–end on the
  *Schedule* (orders placed only by date and shift carry no hourly plan); with nothing
  scheduled the sections say *No plan scheduled for this shift* instead of showing 0.
  Actual output comes from a new ledger, `work_order_output_entries`, that records every
  change to a work order's produced quantity with its time — whichever path made it
  (operator, batches, machine counters, corrections). Hourly output is recorded from the
  upgrade on; output reported before the upgrade is not in the hourly figures. The section names how
  many scheduled orders make up the plan, with an *Open schedule* link for users who can
  open the Schedule. On the example companies the demo data records output for the orders
  scheduled in the live shift, at 72–98 % of their plan each hour, so a fresh demo shows
  actual output against the plan.
- **Shift KPI tiles on the dashboard.** The *Plant overview* now shows four tiles for the
  current shift: *Orders not scheduled* (the same backlog the *Production Planner* shows,
  with how many are due this week and overdue, in the plant timezone), *Lines producing*
  (running out of active lines, with how many are down, blocked or idle), *Scrap rate*
  (against the *Max scrap rate* target) and *First-pass yield* (against the *Min
  first-pass yield* target, or *No quality checks this shift*). The caption colour follows
  the target, and each tile links to its screen when you can open it.
- **Dashboard: Needs action list.** *Admin → Dashboard* has a *Needs action · N* section
  listing what is wrong right now, critical (red) before warning (amber), oldest first,
  each with how long it has lasted: down lines (*Open ticket* raises the Shift Monitor's
  maintenance escalation; *View ticket* once raised; the Shift Monitor when no order was
  running), blocked lines and materials below minimum (*Resolve* opens the work order or
  material), failed inbound inspections awaiting a disposition and quarantined lots
  (*Review*), and overdue corrective actions (*Open* lists that issue — *Admin → Issues*
  now accepts `?issue=<id>`). Six rows show, *Show all* expands the rest; *All alerts →*
  opens the Alerts page. A button only appears for users who can open its target, and rows
  of a switched-off module are hidden. N is not the menu's alert count: that counts open
  issues, overdue and blocked work orders; this list counts blocked lines once per line
  and adds down lines, low stock, inspections, quarantined lots and overdue actions.
- **Link an account to an existing worker.** The *Worker profile* section of the account
  form (*Admin → Users & Accounts*) now offers *Create new profile* or *Link existing
  worker*: a searchable list of HR workers that have no account yet. Linking does not
  change the worker record. An account's worker profile can be unlinked from the edit
  page; the worker stays in HR. The users list gains a *Worker* column. A worker can
  hold only one live account — enforced in the form, the API and a new partial unique
  index on `users.worker_id`. On upgrade, if several live accounts already shared one
  worker, only the oldest keeps the link; the others are unlinked.
- **One currency per installation for pay and production costs.** *Settings → System →
  General → Currency* now validates against a fixed ISO 4217 list (web form and
  `PUT /api/v1/system/settings/default_currency`); an unknown code is a 422 instead of being
  stored. The worker form shows the currency beside the pay rate, the worker detail page has
  a new **Compensation** card with the rate in that currency, and every amount in the
  Production Cost Report reads with it (labor rates as `… EUR/h`). Amounts are now always
  shown with two decimals.
- Switching the installation currency relabels material prices, consumption price snapshots
  and additional costs that were recorded in the previous installation currency (the numbers
  are kept, not converted), so the cost report no longer shows old-currency lines under a
  new-currency total. Amounts explicitly recorded in another currency are left as they are.
  The settings page says so before you save.
- New materials and additional costs without a currency take the installation currency instead of a hardcoded PLN. On the cost
  report detail, lines recorded in another currency are highlighted and the mixed-currency
  warning names that currency.
- Shared money formatting: `App\Support\Money::format()` on the server and `formatMoney()`
  (`resources/js/lib/money.js`) in the browser, for core and modules alike.
- **Quality inspector and Quality disposition permissions.** Inbound inspections can now be given to
  named people instead of only Supervisors and Admins. *Quality inspector* lets someone start,
  fill in and complete an inspection; *Quality disposition* also lets them decide on the inspected
  lot. Grant them to one person on Admin → Users → Edit, or to a whole role on Settings → Access.
  Operators who hold either permission get an **Inspections** tab on the operator tablet.

### Changed

- **Worker code is explained in the forms.** The *Code* field on the worker form and the
  *Worker Code* field in the account form's *Worker profile* section now show a hint: what the
  code identifies, an example (`W-201`), and that it must be unique (English and Polish).
- Saving an account that has a worker profile no longer overwrites the worker's name and
  email with the account's. Those belong to the HR record, which may now predate the
  account. A new profile created from the account form still takes them from the account.
- The per-worker `pay_currency` field is no longer accepted by the worker forms — pay is
  always in the installation currency. The column and its data are kept.
- An upgrade migration uppercases the stored currency and resets a code outside the
  supported list to **PLN**; an admin can re-select it in Settings (or the code can be added
  to `CurrencyRegistry`).

### Security

- **Patched PHP dependencies** (#385, thanks @AsteaFrostweb). Composer-locked packages moved to
  releases that resolve published security advisories: Laravel framework 12.70.2, Symfony
  HttpFoundation, Mime and Yaml 7.4.22, League CommonMark 2.10.4, Flysystem 3.36.0,
  PhpSpreadsheet 1.30.7 and Laravel Excel 3.1.70. `composer audit` reports no advisories.
- **Creating and editing work orders now requires the matching permission.** On the
  admin (`/admin/work-orders`) and supervisor (`/supervisor/work-orders`) pages, the
  create form and save need `create work orders`, and the edit form and save need
  `edit work orders` (`WorkOrderPolicy`). Access to the *Orders* tab is no longer enough.
  Without the permission the pages return 403, and the *New Work Order* button (work-order
  lists, planner, weekly schedule) and the *Edit* row action are hidden. Admin and
  Supervisor keep both permissions. An Operator given the *Orders* tab in *Settings →
  Access* can still open the list, but can no longer create or edit orders there. That
  list now says so ("You can view work orders, but not create them."), the detail page
  hides *Edit* without the permission, and *Settings → Tab Access* shows, read-only,
  which roles hold *Create work orders* and *Edit work orders*.

- **The inspections API now checks permissions.** `/api/v1/inspections` only required a login: any
  operator token could start, fill in and complete an inspection, and with lot tracking on,
  completing one put a released lot into stock. Every inspection endpoint, including the read
  endpoints, now requires one of the two permissions above, through the same policy the operator
  screen uses. Completing an inspection now creates the lot only when the person completing it
  holds *Quality disposition*; otherwise the lot is created when the disposition is applied.
  Supervisors and Admins keep their current access: the seeder grants them both permissions. The
  Docker image runs it on start; on an installation upgraded without Docker, run
  `php artisan db:seed --class=RolesAndPermissionsSeeder --force` after migrating, or Supervisors
  lose access to inspections until you do. A shared workstation login cannot hold either permission.
- **A disposition needs a completed inspection.** Accepting a lot before its inspection was completed
  released the material, and a later fail did not hold it again. A decision on a pending inspection
  is now refused, and concurrent decisions no longer create a second lot.

### Fixed

- **The sidebar search no longer repeats the Settings row** (#390, thanks @AswinArun). Every
  change to the search query added another *Settings* result, because the Settings group and
  the footer link were indexed under the same key.
- **Dashboard OEE gauges show today in the plant timezone.** The *OEE Overview* widget picked
  "today" by the UTC date, so for the first hours of the day east of UTC it showed yesterday's
  (or no) OEE.
- **Overdue alerts follow the plant's midnight, not UTC's.** The sidebar alert badge, its
  *Latest alerts* panel, the *Alerts* page and the *Work orders → Overdue* filter decided
  "overdue" against the UTC date, so outside UTC an order changed state hours away from the
  plant's midnight (in Warsaw, yesterday's orders dropped out of the badge between 00:00 and
  02:00) and the badge disagreed with the server's count. They now use today's date in the
  plant timezone (*Settings → System*), the same day boundary as the server, and the badge
  updates at midnight without a page reload. The *Alerts* page states the cut-off it uses
  ("Due before 24/10/2026 (Europe/Warsaw)"); the *Latest alerts* panel says when the count is
  made only of work orders, and closes when you click through to the *Alerts* page.
- **Settings → Tab Access saves again.** On a fresh install, saving the page always failed
  without a message, because Admin and Supervisor hold the same quality grants and a
  validation rule wrongly treated that as a duplicate. The save now goes through, and
  any validation error is shown above the *Save* button.
- **Operators granted admin tabs can reach them again.** An Operator given tabs in
  *Settings → Access* (for example *Orders*) once more sees a sidebar on the operator
  screens, with *Lines* first and then each granted tab. A redesign had dropped the
  sidebar, so the granted pages could only be opened by typing their address.
- **Inspection links no longer lead to a 404.** The admin dashboard's inspections widget ("View all")
  and the material lot page linked to `/inspections`, which does not exist; they now open the
  inspection screens.
- **The API and the tablet start the same inspection.** Without a chosen plan the API now uses the
  published plan for the material, as the tablet does; a draft plan or another material's plan is
  refused. Releasing a lot that was held now makes its received quantity available, and a lot
  created by a decision records the person who decided.
- **Checkboxes line up with their labels in the HR forms.** In the worker form, *Active* and
  *Logistics operator* now sit on their own rows instead of side by side at different heights.
  Checkbox labels everywhere stay level with the box and left-aligned when they wrap on narrow
  screens. This covers the worker and user-account forms, including the worker-profile skills.

## [0.27.1] - 2026-10-30

### Security

- **PHP 8.3.36 against PHP2Shell (CVE-2026-109618, CVE-2026-109619).** The image is
  now built on `php:8.3.36-fpm-alpine`; releases up to v0.27.0 shipped PHP 8.3.29–8.3.35,
  which are affected. The publish workflow pulls the base image on every build
  (`pull: true`) so a cached layer can no longer keep an older PHP. Upload progress
  tracking (`session.upload_progress.enabled`) is turned off, since OpenMES does not use
  it and CVE-2026-109619 lives there. The bundled Docker setup serves requests through
  RoadRunner, not PHP-FPM or mod_php, but installations running OpenMES on their own
  PHP-FPM or Apache must upgrade PHP themselves.

## [0.27.0] - 2026-10-14

### Added

- **Finite-capacity scheduling.** Until now the planner showed overload but left every
  conflict for the planner to resolve by hand. *Schedule → Automatic scheduling* now
  calculates a feasible plan step by step from each order's frozen routing. It takes into
  account:
  - shift calendars, scheduled maintenance and each line's new **planning efficiency (%)**
    (default 100, so existing capacity figures are unchanged);
  - work already planned and the order of the routing steps;
  - material shortages, netted across orders in scheduling order (no material-ready date is ever invented);
  - fixed workstations, and automatic selection from the equipment-class pool;
  - operator and skill counts: the operators and workers assigned to each line, less absences, and
    their skills where the workforce module records them (lines nobody is assigned to
    stay machine-constrained; the simulation form can switch people off for a run);
  - optional sequence-dependent **changeover rules**.

  The plan is a what-if draft. Nothing changes until a Supervisor or Admin applies it, and
  applying goes through the planner's normal change log and undo. Every operation that cannot
  be placed carries a machine-readable reason. The capacity view now shows calendar capacity
  beside effective capacity. Drag & drop is unchanged. See
  `docs/finite-capacity-scheduling.md`.

## [0.26.1] - 2026-10-14

### Fixed

- **The backend keeps one encryption key across upgrades.** `docker-compose.yml` passed
  `APP_KEY` to every service except `backend`, so the backend made up its own key inside the
  container — and a recreated container (every image upgrade) made up another. Everything
  encrypted under the old one became unreadable: webhook secrets (the webhook form failed with
  a 500, "The MAC is invalid"), integration credentials, every session. The queue worker had the
  host key meanwhile, so it could not read what the backend encrypted even without an upgrade.
  The backend now gets the host's `APP_KEY` like the rest. Without one (an install older than the
  installers writing it, or a hand-made compose file) the entrypoint generates a key once and
  keeps it on the storage volume (`storage/app/.app_key`) instead of a new one per start.

  **Upgrading an existing install:** run `install.sh` / `install.ps1` again — it now takes the
  key from the running backend when `.env` has none. If you upgrade with `docker compose` instead,
  copy the running backend's key into `.env` first, or secrets saved since the last upgrade are
  lost once more:
  `docker compose exec backend grep '^APP_KEY=' .env` → paste that line into the `.env` next to
  `docker-compose.yml`, replacing its `APP_KEY`.
- **Modules installed through the panel survive an image upgrade.** `modules/` and
  `public/modules/` live in the image layer and the stock compose file mounts a volume over
  `storage/` only, so `docker compose pull && up -d` deleted every uploaded module while the
  database still listed it as enabled. The installer now keeps each module's archive in
  `storage/app/module-packages`, and every container runs `modules:restore --publish` at start:
  a missing module is installed again from its archive (through the same checks as an upload,
  `requires_core` included) and the frontend of every enabled module is republished. A module
  that updates itself can hand over its new archive with `ModuleManager::rememberPackage()`;
  uninstalling forgets it. A module that no longer installs is reported and skipped, never fatal.
- **Reinstalling an enabled module publishes its new frontend.** The bundle was copied to
  `public/modules/` only by `enable()`, so an upgrade of a module that was already enabled kept
  the old bundle — or none, after a recreated container — and every page of the module rendered
  "Page unavailable" until someone disabled and re-enabled it.

## [0.26.0] - 2026-10-13

### Added

- **The bill of materials can be read one step at a time.** A template's component list
  and its routing graph now drive the same filter: clicking a step on the graph shows only
  what that step consumes, and each step carries a badge with how many components it takes.
  The filter lives in the URL (`?step_id=`), so a link to one step's components survives a
  reload and can be sent to somebody else. Each component also states when it is consumed —
  at the start of the step, during it, or at the end.
- **The ionCube Loader ships in the Docker image.** A module can be installed into a running
  OpenMES from the admin panel, and a module distributed as encoded PHP cannot run without
  the loader. Without it in the stock image, installing one would mean swapping the whole
  installation for a different image first, which defeats the point of installing through the
  panel at all. The loader is inert until something asks it to run an encoded file — a couple
  of megabytes and no behaviour change for anybody not running such a module.
- **Vietnamese translations for the mobile app**, and the strings that were still hardcoded in
  the production screens are now translatable.
- **A module can now add to the sign-in page.** A module with something to say before
  anybody is signed in — which installation this is, a link to single sign-on or to a
  forgotten password — had one way to say it: replace the page, form and all, and then
  follow every change core made to signing in. Display hooks `display.auth.login.before`
  and `display.auth.login.after` are rendered above and below the form, which stays core's
  own. They are resolved without a user, since there is none yet, and with no module
  listening they are `{}` and render nothing.
- **A module can now say something on every admin screen.** The operator panel has had a
  layout hook since the workstation seams went in; the admin layout had none, so a module with
  news for an administrator — a licence about to lapse, a maintenance window — could only put
  it on its own pages, which is where nobody is when it matters. Display hook
  `display.admin.layout` is resolved with the signed-in user and rendered above the page
  wherever `AppLayout` is used. With no module listening it is `{}` and renders nothing.

### Fixed

- **Every enabled module boots, not just the last one.** Laravel keys its provider list by
  class name, and each module was registered as its own `ModuleProviderGuard` — the same class
  every time — so each guard overwrote the previous one's entry. `register()` ran for all of
  them and `boot()` only for the last module enabled: with two or more modules installed the
  others had no routes, no menus and no migrations, and nothing was logged because nothing
  failed. Modules now register through a single provider that holds every module's guard and
  runs both phases for each in turn, each still inside its own guard so a module that throws
  costs only itself.
- **Workers are scoped to their tenant.** Workers carried no tenant, so on a multi-tenant
  installation every tenant's users could see, open and change every other tenant's workers —
  contact and pay data included. `Worker` now behaves like users, lines and work orders:
  queries are scoped to the signed-in user's tenant, a new worker is stamped with its
  creator's, and the live-sync snapshot scopes the collection on its own. The migration
  backfills existing workers from the strongest evidence first — the tenant of their user
  account, then of their schedule entries and pallet moves, and only then the oldest tenant.
  A worker whose own records point at different tenants is left without one rather than
  assigned to a guess.
- **MQTT credentials and TLS settings reach the broker.** `ConnectionSettings` in the MQTT
  client is immutable — every setter returns a modified copy — and the results were being
  discarded, so the username, password and TLS options configured on a device were never
  sent. Against a broker with anonymous access disabled the listener was simply refused, with
  nothing on screen suggesting the credentials had not left the building.
- **Machine counts arriving over MQTT reach the browser live.** The listener was pinned to the
  log broadcaster, so the deltas it produced went to a file instead of to Reverb and a counter
  reading only appeared after a manual reload. The same was true of the Modbus poller and the
  queue worker, which set no broadcaster at all and fell back to a default with no host
  configured. Every process that writes rows now broadcasts them.
- **Inspection plans show how many criteria they hold.** The column was missing from the
  collection's shape, so the list counted from a snapshot that never carried it and every
  plan read "Criteria: 0" however many were stored.
- **An unhandled error is written to the log again.** The exception handler counts faults for
  telemetry in a `report` callback that ended in `return false`, which Laravel reads as "handled,
  skip the default logger". Since that callback was added, a request that failed with a 500
  left nothing in `laravel.log` — the System Logs screen and anyone reading the file saw a
  system with nothing wrong. The callback now returns nothing and logging is as it was.
- **Warnings and notices sent with a redirect are now shown.** The server shares four kinds
  of flash message and the admin layout rendered two of them, so a redirect explained with
  `->with('warning', …)` or `->with('info', …)` landed the user on a page they had not asked
  for with no word why. All four are rendered now, warnings and errors announced as alerts.
- **A work order can be raised for a product whose bill of materials holds a material with
  no type.** Material types became optional, and the snapshot taken when an order is raised
  still read the type's code unconditionally — one typeless material in the BOM and every order
  for that product failed with a server error. The snapshot now records no type for it.
- **The installer no longer runs over an installation that is in use.** What shuts the wizard
  is a marker file in `storage/`, which is lost with the volume (`down -v`, a move to another
  host). Its steps need no session, so with the marker gone the first visitor could rewrite the
  environment file, run `migrate:fresh` or create themselves an administrator. The three steps
  that write now check for existing accounts first; finding any, they put the marker back and
  send the visitor to sign in, as a preset install joining an existing database already did.
- **A page from a compiled-in module now gets its own styles.** Pages under
  `modules/<Name>/resources/js/Pages` are compiled into the bundle when they are present at
  build time, but Tailwind never scanned them: it takes what to scan from `.gitignore`, which
  lists `modules/`. Such a page rendered with every utility class core happens to use and
  none of its own. The build now writes one `@source` per module that ships pages
  (`openmesModuleSources()` in `@openmes/module`), because an ignored directory is only
  scanned when it is named outright — a glob across it is skipped all the same.
- **WebP uploads work in the Docker image.** The image built GD without WebP, so re-encoding
  an uploaded `image/webp` failed with an undefined `imagewebp()`. The test suite did not
  catch it because it runs on the CI runner's PHP, not in the image; the build now fails
  outright if GD is missing a format the application accepts.
- **`tenants:prune` is scheduled only in demo mode.** It was written for the public demo,
  where an account is meant to disappear, and ran every minute on every installation. Nothing
  outside the demo sets a tenant's `expires_at`, so it found nothing — but a tenant given an
  expiry by hand would have been deleted, with everything cascading from it, within a minute.
  The command can still be run by hand.

### Changed

- Operator line selection: an operator assigned to a single line goes straight to it (keeping the bench already picked on that line) instead of a picker with one card, and the "Switch line" / "Change line" buttons are hidden since they would only land back on the same line. The bench is still chosen from the queue's workstation filter.

## [0.25.0] - 2026-09-29

### Added

- **A module installed after the fact now has a working frontend.** Its React pages were
  never in the bundle — the bundle is compiled before the module exists, and the production
  image deletes `node_modules` right after building — so every page of an uploaded module
  rendered the missing-page card while its routes answered normally. A module now ships its
  own compiled JS, which core loads before the first render and reads as a third source in
  the page resolver. Precedence is unchanged: core, then a compiled-in module, then a runtime
  one. The shared contract lives in `packages/module`, so core's runtime and a module's
  externals come from one list rather than two maintained by hand — and a module carries no
  React of its own, which would break hooks with two copies on a page.
- **The install scripts now ask about anonymous usage reports.** The web setup wizard has
  asked since reporting became opt-in, but a Docker install never reaches that wizard — the
  entrypoint creates the admin and marks the application installed — so nobody installing with
  `install.sh` or `install.ps1` was ever asked. The prompt defaults to **no**, and an
  unattended run is treated as no rather than as consent. The answer is written to
  `OPENMES_TELEMETRY` in `.env`, passed to the container, and recorded once by the entrypoint
  before the install is marked complete, so it can never overwrite a later choice made in
  Settings → System.
- **A module can reach the operator's station screen**: a display region on the workstation
  page, and the same rule filter the user and worker forms use, so a module's own key
  survives `validated()` when a step is started or completed. Nothing else was needed —
  `StepStarted` and `StepCompleted` are already dispatched from the model observer, inside
  the service transaction and on every path that moves a step.

- **A module's `requires_core` is now enforced.** Every manifest has carried it and nothing
  read it, so a module built against extension points this core does not have installed
  cleanly and then quietly did nothing. Installing or enabling one now says so instead,
  naming both versions. A module that declares no requirement is unaffected, and an
  unreadable one is refused rather than treated as "any version".
- **A module can add its own fields to the user and worker forms** — shown by core,
  validated server-side, stored by the module. Three pieces: `HookRegistry` (complete but
  until now unused) carries the field's description to the page, where `ModuleFields` draws
  it; the Form Request rule sets pass through a `FilterRegistry` filter, which is what makes
  the module's key survive `validated()` — without a declared rule it was dropped between the
  browser and the controller, silently; and a new `persist.*` hook tells the module, inside
  the controller's transaction, that the record was saved, so a failed write there rolls the
  whole save back rather than leaving the field lost. With no module listening none of it
  costs anything: the page is sent `{}` and the rule set comes back untouched.

  A module distributed as a ZIP cannot ship working React into a released install — the page
  globs are expanded when core is built — so contributing data that core renders is the only
  arrangement that works at all.
- Module seams: `MenuRegistry::addOperatorItem()` puts a module's screen on the operator top bar as a tab; `modules/<Name>/lang/<locale>.json` strings are merged into the frontend translations; `ImportRegistry` accepts module importers through the `import.entities` filter; `Tests\Support\ModuleTestCase` migrates a module's tables inside the test transaction. Module-contributed nav entries are tinted with the accent colour and highlight on their own pages (they registered absolute URLs, which the path-based active check never matched).

### Fixed

- **A failing module no longer takes the whole application down.** Providers were registered
  inside a try/catch, but Laravel calls `boot()` later, outside it — so a module throwing
  there took every route with it, including the admin screen needed to disable the module.
  Recovery meant deleting its directory by hand. Providers now run behind
  `ModuleProviderGuard`, which catches both phases: a module that fails contributes nothing
  and is logged, and the rest of the application is unaffected.
- The first scan or save after signing in no longer fails with 419: screens that post with fetch read the CSRF token from the page head, which an Inertia visit did not refresh after login regenerated it. The head now follows the token every page carries.
- Printing a label (work order, finished goods, pallet, carton, unit, IQC), a packing list or a batch report no longer fails with a server error when the order, lot or pallet number contains a slash: download names are made safe.
- A held unit no longer leaves as shipped with its pallet (nor counts in its finished-goods documents), and the scrap-on-failed-test policy leaves units that already shipped alone.
- Tester logs in the one-cycle layout: a step's `lo`/`hi` limits are kept with its measurement, a run that crosses midnight ends the next day instead of before it started, the closing verdict letter decides the run as documented, and a failed step numbered 0 is no longer dropped.
- Putting a carton on a pallet judged the pallet's quality before the carton's units were on it, so a pallet of tested units stayed "pending" and could not be shipped.
- The "Batch created" message on the operator's order page was not translated.
- Putting a carton on a pallet counts each unit once (a unit scanned straight
  onto the pallet before its box was placed is no longer counted twice), refuses
  another order's pallet and a box whose unit already sits on a different pallet.
- Packing history rows (packed, palletised) and cartons opened at the bench are
  attributed to the bench the operator picked for the session, not only to the
  account's default workstation.
- A scanned component lot matches its material lot whatever the identifier
  normalise setting says (both sides are folded for the comparison).
- The tester event-stream parser skips a `step_start` without `step_id` and a
  `run_start` without `station` instead of failing the whole import.
- Blocked serialised units show a red "Blocked" chip on the label station and
  in traceability instead of a neutral chip with the raw status key.
- The operator workstation page drops the two dead "Cleaning" / "Failure"
  buttons under the line name (disabled stubs; the machine-state panel above
  them does that job). Setting a stop state there (stopped, fault, waiting,
  cleaning, maintenance) now asks for an optional note, stored with the state.
- The operator header no longer overflows on tablet widths (iPad Mini and
  narrower): the links drop to their own row and the bar grows with them.

- Number fields in the admin forms carry the same bounds the server enforces
  (a planned quantity cannot be typed as negative or zero, a price or priority
  as negative), so the browser refuses the value instead of a failed round trip.
- Lot tracking of materials and its picking strategy can be switched from
  Settings → System → Production; before, the setting existed only in the
  database.
- A unit blocked after failed tests is released by a later passing verdict, as
  the fail policy always said; before, the only way out of a block was scrap.
- A pallet's quality gate now reads each unit's latest verdict; it used to read
  the oldest, so a unit that passed and later failed could still ship.
- Rescanning a unit's label at the packing station no longer counts it on the
  packing step again, a unit does not go into a carton or onto a pallet of
  another work order, and a unit already on a pallet is not moved to another
  one by a scan (which left the first pallet's count wrong).
- Carton numbers come from a database sequence on Postgres, like pallet
  numbers, so two benches opening a carton at once no longer collide.
- The traceability search normalises the typed identifier the way scanning
  does, so a serial typed with spaces or in lower case is found.
- Compact tester logs without a run id are no longer recorded twice when the
  same file is imported again.
- The unit label puts the production date on its own line under the order and
  product, where the height allows, instead of cutting the line off under the
  QR code on small labels.
- **The release package no longer ships without the Modules admin screen.** The rsync rules
  that keep locally installed modules out of a release were unanchored, so they matched any
  directory called `modules` — and this repository has a second one,
  `resources/js/Pages/admin/modules`. Three files were dropped from every package, which left
  the one screen that installs a module answering "Page unavailable" with no way to tell why.
  The rules are anchored to `backend/modules`, and the release now fails if any tracked file
  under `backend/resources` is missing from the package.
- **The Docker build no longer downloads the RoadRunner binary from GitHub.** `vendor/bin/rr
  get-binary` asked api.github.com for the release list on every build, and five services in
  `docker-compose.yml` build from this Dockerfile — so one `up --build` made that call several
  times over, in parallel. A resolver that answered NODATA under that burst failed the whole
  install with an error that pointed at RoadRunner rather than at the network. The binary now
  comes from the official image, pinned to the `spiral/roadrunner` release in `composer.lock`.
- **Uninstalling a module now runs the module's own uninstall hook**, while its classes are
  still on disk — afterwards there is nothing left to call, so the hook never ran at all. It
  is a module's only chance to undo what it did outside its own tables. A hook that fails
  leaves the module in place to be retried, and the success message now says plainly that the
  module's database tables are kept.
- **The scanner mode setting now does something.** Settings → System has offered a choice
  between a keyboard-wedge reader and manual entry since it was merged, and its own
  description promised the operator "a visible field" — but the packing station never read
  the setting, and no such field existed. Picking `manual` therefore left the station with
  no way to enter a code at all. The station now honours the setting: `hid` keeps the
  document-level capture, `manual` detaches it and shows the field.

### Changed

- Settings → Import no longer sends a live update per imported row. A plant file with its production scenario touches a thousand rows or more, each update a synchronous call to the websocket server after the commit; on a slower host that ran the request past its time limit and answered an empty error 500, although the data had been saved. Open screens pick the new data up when they next load, as after a data import. A failed import now names its reason on the page (the screen is admin-only) instead of a generic message, and a log that cannot be written no longer turns that answer into an empty 500.
- The audit log page no longer trips a PHP deprecation on rows that name no entity (a login, a settings change), and the `deprecations` log channel is declared in `config/logging.php`: under Octane the channel the framework added at runtime never reached the log manager, so every deprecation notice ended in "Log [deprecations] is not defined" through the emergency logger.

- SN label station per workstation: the workstation form picks what the station offers there - start units on PSN, bind the serial label, issue numbers, components, sub-assemblies - so the first bench shows only "Start unit on PSN" and the labelling bench only the two scans. Nothing ticked keeps everything; supervisors, admins and the whole-line view always see everything.
- The operator's work order view lists the order's serial units - serial number, PSN, status, last event and carton/pallet - next to the step quantities.
- Packing station: on "auto" a unit of another order than the bench's open carton goes into a carton of its own order (the operator's open one, else a new one) instead of being refused; the scan field reads "PSN or serial number", and the EAN cards show only when EAN packing is in use.
- Packing station: rescanning a unit that is already packed says so ("already packed - nothing changed", with its carton, pallet and packing time) instead of repeating the green confirmation; on "auto" such a rescan no longer aims at the bench's own box, so it is neither refused nor leaves an empty carton open.
- Unit hold: a blocked unit no longer gets its serial label at the label station (it read as the next step done); it waits for a passing retest or a supervisor's release. A supervisor's PSN re-binding still goes through.
- Packing station: the carton size is enforced by the server (a full box is refused, "auto" starts the next one) and the station closes a full box whichever carton the unit went into, also without a pallet on the bench; a box with no pallet goes onto the bench's pallet with the unit, and a box already on another pallet is refused; "auto" no longer takes over a box another packer is filling; a refused scan leaves no empty carton behind; closing a box or a pallet twice (a double click, two stations) books its packaging once; a unit already packed is not weighed again; each unit counts on its own batch's packing step; the "Pack into" choice falls back to "auto" when its carton or pallet closes.
- Tester API: a run is booked on the token that sent it (the log's operator name is kept, it no longer picks the account); a run with a blank serial number is refused instead of landing on a unit still waiting for its label; an unknown station stays unknown rather than taking the account's own bench; only a test's pass lifts a test hold, and an older pass arriving late does not.
- Components: a held, scrapped or shipped sub-assembly is not installed; a shipped or scrapped product keeps its parts (no unbinding); two benches scanning the same board at once cannot both install it.
- Label station: the actions pinned to a workstation are enforced by the server too; a supervisor can re-bind the PSN of a blocked unit from the station.
- BOM: per-carton and per-pallet lines are divided by the packing step's size in BOM explosion, net requirements and the requirements endpoint too; editing a line without sending its basis keeps it; BOM validation moved into Form Requests; the web step form validates the weight check like the API.
- Configuration import: BOM lines are matched with their component product type, and lot sequences from older files (no purpose) import as LOT sequences; a scenario file can no longer create administrator accounts.
- Migrations: the lot-sequence uniqueness is partial (a deleted sequence frees its slot) and the new migrations roll back on SQLite and PostgreSQL.
- Traceability console: the serial-units list syncs units on the floor plus those finished in the last 30 days, not the whole table.
- UI: dropdown search no longer raises the keyboard on touch screens and its clear button has a label; the active-orders table's column picker shows column names; pallet actions wrap on phones; failed pallet and label-station actions say so.
- Unit hold: a hold put on by failed tests is now a moment in the unit's history ("Blocked after 3 failed tests", right after the fail that caused it), and so is its release by a passing retest; before, only the status changed and the history showed no reason.
- Demo data: the print-shop and machine-shop demos can be re-seeded before the shift starts (their running orders no longer start in the future), which failed the seeder tests every night.
- Traceability: a unit's process-history rows show test parameters under the caption and wrap long titles, so the result chip and the date are no longer cut off.
- Test attempts can be counted per test: a new setting (Settings → Production → Unit serialisation) counts only the failed verdicts at the same test station since its last pass, so a retest loop per tester holds the unit after N attempts. The default keeps counting every failed verdict of the unit.
- Sub-assemblies registered by their own serial where they are made: the SN label station gets a Sub-assemblies mode listing the serial-tracked materials the order's routing produces; scanning one into a product later links the product to that unit and its history. Benches that make such parts get the label-station tab automatically. Production scenarios can replay it (`subassembly` event).
- Finished goods by pallet (setting, off by default): a closed pallet is received into the finished-goods warehouse and a shipped one issued from it, as drafts or posted at once; the work-order completion receipt is skipped then. Stock documents record their pallet.
- IQC label: a Material lot (IQC) label template type with the lot, material, quantity, inspection status and supplier lot, printed from the material lot page (PDF/ZPL); a default template is seeded and an install without one prints the built-in layout.
- Production hold on material shortage: Settings → Production → Material availability gains a third choice, holding a batch until stock covers its whole work order (the planner's shortage check, enforced at the batch start, with the operator told what is missing); the choice also blocks steps like the existing option. The card now sets both switches from one choice.
- Settings → Import carries warehouses too, so a plant file can set up its finished-goods warehouse and link lines to it.
- Traceability console: browse work orders, material lots and pallets in searchable, filterable tables and open a trace from the row instead of pasting a number; work orders are now traceable by their own order number.
- Traceability results redesigned on the shared components: identifier and status chip header, routing drawn as the step list with per-step duration and consumed lots, ingredient lots as a table, translated statuses throughout; batch status and step durations added to the trace payload.
- Stepper gains a `body` slot for block content under a step's caption.
- Serialised units: identifier formats, normalisation, process-serial requirement and uniqueness, and the failed-test policy (block after N attempts, or scrap) are now system settings (Settings → System → Unit serialisation) instead of fixed behaviour. Binding a label records who, where and when in the unit's history; a re-bind needs a supervisor and a reason; packing refuses scrapped or blocked units and records the packing event.
- Components: scan sub-assemblies, lots or bare vendor serials into a serialised unit at the SN Label Station (Components mode) or via `POST /api/v1/serial-units/{unit}/components`; the traceability console shows a unit's installed and removed components and traces a component identifier to every unit it went into.
- Test-station log import (`traceability:import-jsonl`) understands more than one file layout, detected by structure and listed in `config/traceability.php`; runs are stamped with the tester's own time, applied in time order, and de-duplicated by run id.
- Lot pattern tokens: `[doy]` (1-based, 3-digit day of year) and `[date:o1]` (last digit of the ISO week-numbering year); a plain `[date]` no longer errors.
- Default label templates include a Serial Unit label; its barcode and QR carry the serial number itself.
- Settings → Import accepts a configuration file prepared by hand for a new plant, not only an export: tables are applied in dependency order whatever order the file uses, a row's `id` is the file's own reference (foreign keys such as a workstation's line, a step's workstation or a BOM item's step and material are remapped to the rows the import created), rows are upserted by their natural key so a re-import updates instead of duplicating, and label templates, lot sequences, product–line links and system settings not yet stored (from the settings form's own keys) are imported too. Each setting from a file is checked against the settings form's own rule (a serial pattern must compile, attempt counts stay in range) and invalid ones are skipped; the plant timezone applies at once; the production flow mode is never taken from a file. A reference into a table the file carries but that did not land is dropped instead of borrowing whatever row has that id here, other `*_id` columns (users and the like) are never copied, and a live row wins over a deleted one with the same key. The export writes the same table set and leaves soft-deleted rows out.
- Settings → Import replays an optional production scenario (`scenario` section): operator accounts, material lots and a timed list of shop-floor events — work orders, schedule placements, batches, step starts/logs/completions, units started on a PSN, SN labels, components, tester runs, holds, scrap, packing, cartons and pallets — each through the same service the operator screens use, with the clock set to the event's time. One transaction with the configuration: a failing event saves nothing and names the event. Format in the admin guide.
- Operators see only the tabs their bench needs. The tabs follow the steps the
  routing sends to the selected workstation: a packing step gives "Packing", a
  production step gives the queue and the workstation table, plus "SN labels"
  when the product has a serial or process-serial sequence. Picking a packing
  bench opens straight on the packing station. An admin can pin a bench's tabs
  by hand (Lines, Workstations, "Operator screens"; the default is "Automatic"). Supervisors, admins and the
  whole-line view keep every tab; a hidden screen still opens from a link. The
  workstation create/update validation moved to Form Requests.
- `Dropdown` (`@openmes/ui`, web and native) gets a search box: on any list
  longer than 4 rows (or with `searchable`), the menu opens with a focused
  search field that narrows the rows as you type, case- and accent-insensitive;
  ↑/↓/Enter pick from the matches, Escape closes. The placeholder and the
  "no matches" note come from the app root through the new `UILabelsProvider`,
  so every dropdown (DataTable's column filters included) is translated without
  per-call props.
- The operator's line and bench travel in the address (`?line=…&workstation=…`)
  on every operator screen (including a work order's detail page) and in the
  top links, so a bookmarked or shared link to the queue, a station or an order
  opens on that line and bench; a line the operator is not assigned to is ignored.
- The operator workstation table is the app's data table too: search, filters
  on the configurable columns, the column picker (still remembered per line),
  sorting; the production block (to produce / produced / remaining, a column per
  shift, the actions) is fixed. `DataTable` gained `rowDetail` (a fold-out row,
  used for the routing graph) and `columnVisibility` /
  `onColumnVisibilityChange` so a page can remember the reader's columns.
- The operator queue's "Active work orders" list is the app's data table
  (search, per-column filters, column picker, paging) instead of a hand-built
  table; double-click opens the order, the board-status badge still cycles on
  tap. The label station stacks its scan fields (process serial over serial
  label; unit over component) with the action button below them.
- The operator's work order page shows the routing graph above the batch
  steps, each node carrying the step's live status. Clicking a step shows only
  its station's steps and jumps to it; clicking it again shows every step. The
  graph component moved to `components/flow/RoutingGraph.jsx` (shared with the
  process template editor) and operator screens now have a toast provider.
- The operator's workstation table folds a routing graph out under every order
  that tracks steps ("Show routing" for all of them, or the arrow button on one
  row); clicking a step opens the order on that step (`?step=`), which the
  order page also writes to the address as the step filter changes.
- The order chosen on the unit label station and for a new pallet on the
  packing station is kept in the address (`?work_order=`), so a reload or a
  shared link comes back to it.
- Packing station, fewer clicks per box: with the bench on "auto" and no
  carton open, the first scan of an order that packs into cartons opens one
  (the operator's own open carton is reused), so "New carton" is no longer a
  step between boxes and no unit lands loose on the pallet by mistake. A packing
  step can turn off the per-unit label ("Print a label for each unit when it
  is scanned", on by default for a box label read off the unit's serial); off,
  the label dialog shows only for a unit that has no label yet (`label_needed`
  in the scan response).
- The packing station has an operator address, `/operator/packaging`, beside
  the other operator screens; an operator opening `/packaging/station` is
  redirected there with the same query. Supervisors and admins keep
  `/packaging/station` in the sidebar. The operator view drops the
  shift / logged-in line under the title (the header already shows both).
- The colour stripe at the left edge of rows and cards (operator queue and
  workstation view, machine monitor tiles, module cards) is gone; the status
  stays in the row tint, the badge or the switch.
- Label templates show "Default for its type" in words with a yes/no filter
  instead of a bare star.
- User administration validates through Form Requests. The rule set lived inline in the
  controller in two near-identical copies, one per action, which the project's own conventions
  forbid and which is how the two copies drifted apart. Behaviour is unchanged with one
  deliberate exception: editing somebody whose crew or wage group has since been deactivated
  now saves, where before their own stored value was refused because the pickers no longer
  offered it. The same fix the worker screen already carries.
- The reader capture moved out of the packing station into `useScanBuffer`, unchanged in
  behaviour and now covered by unit tests, so the pages that need it next do not each grow
  their own copy.

## [0.24.3] - 2026-09-25

### Changed

- **Telemetry is off until you turn it on.** It shipped in 0.24.0 as opt-out: a migration
  seeded the setting to true, and an absent row meant the same, which put every installation
  on the reporting side of a question nobody had been asked. Reporting is now opt-in, and this
  release turns it off once for everybody — there is no way to tell a deliberate yes from the
  seeded one, and between those two mistakes the safe one is asking again. Nothing about what
  is collected changes: the payload describes the software and never anything entered into it,
  and that boundary is held by tests rather than by convention. `OPENMES_TELEMETRY` still
  overrides in both directions and is read before the database exists.
- A stop drawn with no downtime record behind it is now recorded in the log, once an hour per
  station. It is harmless to the screen and always has been, which is exactly why nobody could
  say how often it happens or what produces it.

### Fixed

- **A stop with no downtime record no longer offers a cause picker that cannot work.** The
  shift monitor draws a stop for every DOWN slice on the state timeline, but the downtime
  record behind it is a separate row and can be missing. The drawer decided what to show
  from the segment's kind alone, so such a stop got the full cause picker and the escalate
  button — and clicking either sent the missing id as the literal string `null`, which
  PostgreSQL refuses with a type error rather than a refusal. The segment keeps its place,
  because the machine really was down, and loses only what it cannot carry out. Two smaller
  lies in the same panel go with it: the drawer opened with no heading at all, and the status
  chip said the stop was classified when there was no record to have classified.
- **A malformed id in a stop's URL is refused before it reaches the database.** Constraining
  the route parameter closes the whole class of input rather than the one string that was
  reported, on both the supervisor and admin trees and on the operator's own stop endpoint,
  which took the same parameter and had the same hole.
- **Screens and endpoints that reach into the optional workforce module no longer fail on an
  installation without it** (#308). The worker edit form returned a server error, and so did
  the team-day activity feed and the production cost report over the API; saving a worker, a
  line or a process segment with a crew, division or skill answered with a server error
  instead of a validation message. The worker detail page also offered to add and remove
  certifications through endpoints that are not installed. Everything degrades the way the
  rest of the module boundary already did: the fields are simply absent, and what cannot be
  offered cannot be submitted.
- **Sample data loaded before the first shift is usable straight away.** The demo seeders
  marked orders as running while planning their start for later the same day — a row that
  contradicts itself, which the work-order rules rightly refuse to save again. Loading an
  example company early in the morning produced orders nobody could start until the shift
  they were nominally already working in, and reseeding failed outright. One generated
  order was worse still: in progress, planned to start tomorrow.
- **Loading the sample data can no longer collide with replacing it.** A demo install
  deadlocked when one administrator was seeding an example company while another was
  replacing it — the replacement empties the tables and then runs `migrate`, and the two met
  in the middle. Onboarding, Settings → Data and the nightly demo refresh now take one lock
  between them, and the "already loaded" check happens while it is held, so it cannot go
  stale between being read and being acted on. A second request is told to wait rather than
  failing.

## [0.24.2] - 2026-09-21

### Security

- **Enforce a required password change on every request, not once at login.** An administrator who
  ticked "require password change at next login" got a control that looked like it worked: the user
  was redirected to the form once, then typed any other address and carried on. The session was
  already authenticated, so nothing stopped them. Reported privately by Maxwell Jones.
- **Restrict the API token issued to an account that owes a password change.** Login handed out a
  full-scope token regardless and merely reported the flag in the response body, leaving enforcement
  to the client's good manners — a mobile app, an integration or curl had no reason to honour it.
  Such a login now yields a token that can do one thing: change the password.
- **End sessions and revoke tokens whenever a password changes**, including when an administrator
  sets one on a user's behalf. Previously neither happened outside the API's own reset endpoint, so
  resetting a compromised account left the attacker's session and token working — the remediation
  looked complete and changed nothing. Found while checking whether administrators had a working
  alternative to the forced change; it is the more dangerous of the two, because unlike the bypass
  no procedure worked around it.

### Changed

- Loading a different example company no longer rebuilds the database schema. It was dropping every
  table and replaying 249 migrations in order to delete rows from a schema that was already correct;
  it now empties the tables instead. The cost of the old approach grew with the size of the database,
  which is why it was felt most on large installations. Emptying tables is also transaction-safe, so
  the tests covering this path now exercise it for real rather than mocking it away.

## [0.24.1] - 2026-09-20

> **Read before upgrading.** This release introduces outbound network traffic.
> OpenMES now reports on itself once a day to `getopenmes.com` — software only,
> never your data. It is on by default. Switch it off in **Settings → System →
> Usage reporting**, or set `OPENMES_TELEMETRY=false` before starting. Full
> detail in [docs/telemetry.md](docs/telemetry.md).

### Added

- Usage reporting. OpenMES now reports on **itself** once a day — versions, which features are
  switched on, rough size bands, and where errors occur (class, file and line) — so we can see
  which releases break and which features matter without waiting for somebody to email us.
  It never sends anything entered into OpenMES: no material or product codes, no lot numbers, no
  order data, no recipes, no personal data, and no error message text. Error *messages* are
  excluded entirely rather than redacted, because redaction cannot be made reliable here:
  `InsufficientStockException` names the material and its code, and a `QueryException` carries the
  SQL together with its bound values. The boundary is enforced by a test that builds the real
  payload from a seeded database and fails if any value from it appears.
  On by default and switchable off in Settings → System, or with `OPENMES_TELEMETRY=false` before
  the database exists. The installer says so plainly and offers the choice up front, and the
  settings page will print the exact payload on request. An installation with no route out behaves
  exactly like a connected one: nothing fails, nothing slows down, nothing reaches `failed_jobs`,
  and only the first failure in a run is logged — at debug level.

### Fixed

- Stop `storage/installed` and the new `storage/telemetry-id` from being committable. Neither was
  ignored; a committed installation id would have made every clone of the repository report as the
  same installation.
- Do not treat a missing telemetry endpoint as a blocked network. An upgrade whose config cache
  predates this feature resolves the endpoint to an empty string; that was being counted as a
  failed delivery and backed the installation off for weeks over a missing setting.
- Stop the Android APK build asking the SDK for `tools`, a package Google has withdrawn. The
  action's v3 default requested it and the step died on something we never needed, which is why
  v0.24.0 shipped without an APK.

## [0.24.0] - 2026-09-20

### Fixed

- Pin every GitHub Action to a commit SHA. The repository requires it, so since 14 September each
  workflow was rejected before it ran — which is why v0.23.0 and v0.23.1 were published with no
  downloadable assets and no container image was pushed for either.
- Answer, rather than crash, when an inspection cannot be completed. Completing one with no
  recorded criteria — or completing it twice — is correctly refused, but the refusal reached the
  user as a 500. It now renders as a 422 for API clients and a flash message on the web. An
  inspection started without a plan has no criteria and never will, so the screen no longer offers
  a Complete button it cannot honour.
- Say where the stock went when a material shortage is caused by reservations. Availability is
  on-hand minus what other batches have reserved, so a full store could report "have 0" — which
  reads as the system having lost the stock. The shortage line now carries on-hand and reserved
  alongside it, and names them when there is a reservation to explain.
- Explain an order that has no production steps instead of rendering nothing. A work order keeps
  the process configuration it was created with, so steps added to the template afterwards never
  reach an order that predates them — previously the operator screen simply showed no step list at
  all, which reads as a broken page rather than as the consequence it is.
- File process-template checklist items and operator outputs against the step that is actually
  open. The step card was reused across steps rather than remounted, so both forms kept the step
  they were first rendered with — normally step 1 — and everything added from any later step was
  filed there instead. Work-instruction media and step photos were unaffected; they already read
  the step at submit time.
- Ship the root `modules/` and `packages/` directories in the release ZIP. The Dockerfile copies
  both out of the build context, and `packages/ui` is what `backend/package.json` resolves
  `file:../packages/ui` to, so the published package could not run the `docker compose up -d`
  its own release notes prescribe — the build failed on every machine. Releases now also fail
  if any path the Dockerfile copies is absent from the package, so this cannot recur unnoticed.
- Prune expired demo tenants on PostgreSQL without conflicting checklist/user cascades; retain atomic rollback when production audit records prevent deletion.
- Make installer and sample-data tests database-independent, and verify real sample-data replacement with admin recreation and module preservation.

- Preserve omitted production flow settings, guard reverse transitions while routed work is open, and exclude flow changes from settings imports. Validate API workflow modes and tolerate machine orders without a line.
- Require cumulative registers for built-in Modbus polling, preserve counter-only configuration on rollback, and respect cross-line routing settings on operator details.
- Add reason-required, audited corrections to good totals on running manual transfer steps, with stale-value and downstream-consumption protection.

- Restore step-aware +1 counting and show station-scoped routing with overall step numbers and the next destination.

- Disable operator step start while upstream prerequisites are unmet and show start failures beside the affected step.

- Link REST demo connections to their own counters instead of nonexistent protocol detail and edit pages.

- Use shared UI dropdowns throughout machine counter configuration and reading review, the shared reading-history table, and styled header, filter and pagination buttons.
- Preserve legacy machine counting after upgrades: MQTT, Modbus and OPC UA channels opt into
  explicit counting individually. Opening a counter does not change its behaviour. Add an
  audited return to legacy mode and transfer compatibility checks in web/API settings, including
  protection against losing existing machine-order totals when switching to step-ledger output.
- Persist raw machine baselines independently of order output. Counter resets and late readings
  no longer invent production; explicit MQTT and gateway counters use saved step assignments.
- Preflight step-ledger schema rollback before any changes: refuse downgrades that would discard
  scrap, fractional/out-of-range counters, or unclassified reasons (including deleted audit rows).
  Compatible data still supports rollback and re-upgrade; used ledgers require roll-forward or
  the documented backup recovery procedure.
- Protect transfer quantity ledgers from legacy workstation, shift correction, board completion
  and generic scrap writes. Machine counts use the same ownership rule. Recorded step scrap
  can be classified later, but cannot be moved, resized or deleted independently of the ledger.
- Reject output while production is stopped or blocked by issues/QC; serialize transfer
  transitions per order. Reject routing changes after output/scrap, and correctly roll up and
  consume materials when the final optional step is skipped. Scrapped batches with a production
  shortfall leave the order in progress; skipped steps have no waiting quantity.
- Synchronize operator pages through authorized, data-free private line events. Keep form errors
  local to the submitted form across live refreshes, correct READY step labels in the queue,
  and fit operator navigation and step controls on mobile screens.

### Added

- Units can start on their process serial alone. The first station starts the
  unit ("Start unit on PSN": the PSN scanned off a label, or the next one from
  the product's sequence, with its PSN label) or issues a PSN-only batch;
  components bind to the unit by its PSN; the product label later puts the
  serial number onto that same unit, and a tester run carrying both numbers
  does the same. Units without an SN yet are shown and labelled by their PSN.
- Holding a non-conforming unit with an error code (the plant's scrap reasons):
  "Block" on the label station (unit list and component view) and
  `POST /api/v1/serial-units/{id}/block`. A held unit is not packed and fails its
  pallet's quality gate; a passing retest no longer lifts a hold put on by hand
  (it still lifts the tests' own hold). Supervisors and admins release it with a
  reason ("Release", `/unblock`).
- Weight check at packing: a packing step can set an expected weight and a
  tolerance (grams). The station then asks for the unit's weight after the scan
  (a keyboard-wedge scale types it), refuses a reading outside the tolerance
  (kept on the unit's history) and records the weight on the "packed" event.
  A held or scrapped unit is refused before it is weighed.
- Traceability shows timings. A batch's steps carry start → end, the run time
  and how long the batch waited since the previous step, plus a lead time for
  the batch. A serialised unit's history shows how long after the previous
  record each event came, a test's own run time (from the tester's start/end
  stamps) and the unit's lead time from its first record to shipping (or so
  far). Presentation of stamps already stored; nothing new is recorded.

- Packaging comes from the BOM. A BOM line on a packing step can be counted
  per carton or per pallet ("1 carton per carton"); the packing step's own
  capacities convert it to a per-unit figure when the order freezes, so
  planning, reservation and backflush stay correct. The packing station lists
  the packaging each packing step takes with what the batch needs, what is
  reserved (and from which lots) and what has been used; with lot tracking on,
  the operator picks the packaging lots before the first unit goes into the
  box - a scan before that is refused and opens the pick. Closing a carton
  books one of every per-carton line, a closing pallet one of every
  per-pallet line.
- Label templates have a preview on sample data: an action on the list, a
  button in the drawer, and a live preview under the form that follows the
  fields. Each template type offers only the fields its layout prints, the
  unit and carton layouts respect what is ticked, the carton label is always
  one page (units beyond the space are counted as "+N more"), and a barcode
  format that cannot encode the value (EAN-13 for an order number) falls back
  to CODE 128 instead of failing the print.
- A material lot's own trace lists the serialised units it was scanned into
  as a component (with the ones it was taken out of), so a recall on a lot
  that never went through batch consumption still finds every unit.
- Packing list per pallet: a PDF with every carton and the serial numbers in
  it (and units packed loose), totals, quality and signature lines - from the
  pallets list, the packing station's active pallet and the pallet's trace.
- Numbers issued in batches ahead of the line: "Issue batch…" at the label
  station registers N units on the order with their serial and process
  serial and prints all their labels in one file; the pre-printed label is
  then applied by scanning it.
- A component can be taken out of a unit at the label station (a repair, a
  wrong scan), with a reason kept on the unit's history; the lot or
  sub-assembly is free to go into another unit.
- Testers post their results to the API: `POST /api/v1/test-runs` takes the
  station's own JSONL log (the lines it writes to file), OpenMES's native JSON
  shape, or the decoded records, and records the run the way the file import
  does - unit registered on first sight, fail policy applied, pallet quality
  re-read, duplicate runs ignored. `GET /api/v1/serial-units` looks units up by
  exact serial number or process serial. Documented in `docs/API_DOCUMENTATION.md`.
- An end-to-end walkthrough of the serialised-unit flow
  (`tests/e2e/traceability-flow/`): a Playwright spec that drives configuration,
  label station, component binding, packing and shipping through the real UI
  with a screenshot of every step, and an `index.html` that describes the
  process step by step around those screenshots.
- Pallets are reachable from the menu (Warehouses → Pallets); the page existed
  but no menu entry led to it. The list's label column opens the same label
  preview (print, ZPL, template choice) the stations use instead of PDF and ZPL
  links that left the page, and no longer shows a pointless filter box.
- Label templates are reachable from the menu (Production → Label Templates) and
  are created and edited in a drawer on the list, like the other admin lists;
  the old create/edit pages redirect into it. The type, size, barcode format and
  field names in the form and the list are translated instead of shown in
  English, and a new template starts with the usual fields for its type.
- Packing is a routing step. A process-template step has a kind (production or
  packing); a packing step carries what it packs into (unit, carton or pallet),
  units per carton, cartons per pallet and an optional label template. The kind
  and its config are frozen into the work order's snapshot and copied onto the
  batch steps, so the packing station lists each order's packing step with its
  progress, starts it on the first scanned unit and counts every packed unit on
  it. A carton closes itself (and prints its list) when it reaches the
  configured size, and a pallet closes itself (and prints its label) when it
  holds the configured number of closed cartons, or of units when the step packs
  straight onto pallets; a closed pallet takes nothing more. The label template
  a packing step names is the one the station prints for that level (unit, carton
  or pallet). Each scan can be aimed at a target: the operator's carton or
  pallet, another open carton or pallet, or none.
- Plan work-order availability with a plant-local start date and time in creation,
  editing and scheduling. Preserve delivery deadlines when moving orders; keep
  undated orders available and guard early production and postponement of started
  orders across manual, API and machine entry paths.
- **Machine counter channels** — persistent cumulative, increment and pulse tracking, stable event-ID
  deduplication, explicit batch-step assignment, timestamp validation, reset review and retained
  unassigned/blocked readings with audited reconciliation. One good-count channel per step avoids
  duplicate sources. Admins/supervisors manage channels under Connectivity → Machine counters.
  Isolated CLI-created demo sources support browser simulation without enabling it for real channels.
- **Per-step quantity ledger and a "transfer" production flow** — every batch step now counts what
  left it as good (`passed_qty`, the same counter break-beam sensors already feed) and as scrap
  (`scrap_qty`); what arrives at a step is what the previous non-skipped step passed, so each step
  knows how many pieces are still waiting at its station. Operators log these with a new
  `POST /operator/batch-step/{step}/quantity` (good / scrap / notes, validated by
  `RecordStepQuantityRequest`); scrap logged this way becomes a scrap entry without a reason, to be
  classified later (`scrap_entries.scrap_reason_id` is now nullable). A new system setting,
  **Production Flow** (`production_flow_mode`), picks how pieces move: *Whole batch* (default —
  unchanged behaviour: the next station opens when the previous step is finished, and finishing
  passes along everything not scrapped) or *Transfer* — the next station opens as soon as pieces
  are logged as good, so stations on a routing work at the same time; a step can only be finished
  once its feeding step is closed and nothing is left waiting (a step nothing reached opens once its
  feeder closes, so a batch scrapped upstream can still be closed); the batch and work order produced
  quantity follow the last step live, and the order closes with its last batch rather than the
  moment the count is reached. In transfer flow machine counts go through the ledger too: a
  break-beam pulse is capped at what is waiting at its step and opens the next station, and a
  machine good-count lands on its explicitly assigned batch step. Only final-step output rolls
  up to the order. Whole-batch flow retains completion at the planned order quantity; configured
  machine channels also cap their accepted quantity at the step's available input. The migration
  backfills `passed_qty` of steps finished before it, so batches already in flight can continue
  after switching to transfer flow.
- **Operator work-order page is station-scoped** — consecutive steps bound to the same workstation
  form one "station operation". With a workstation selected in the queue, that station's steps stay
  open (marked *Your station*) and every other station's run of steps folds into one summary row
  (station, step range, done count, and in transfer flow its waiting/passed counts), with *Show all
  steps* to unfold them. In transfer flow each step shows its ledger (incoming, waiting, passed,
  scrap), a running step gets a quick *Log* form (good / scrap), a station owning several steps gets
  *Log through station* (the good pieces pass through all of its steps in one go; scrap stays at the
  first — `through_station` on the quantity route), and *Complete* is disabled with the reason while
  pieces can still arrive or are waiting. The station queue lists an order at every station that has
  a running step or pieces waiting, not only at its current step.

## [0.23.1] - 2026-09-14

### Changed
- **Admin → Modules → Install uses the shared drag-and-drop file picker** — the ZIP box only opened a
  file chooser on click; it now takes a dropped file too (`FileDropZone`, as in the importer), posts
  through Inertia so a rejected file shows its error under the drop zone, and shows upload progress.
  The upload is validated by a Form Request (`InstallModuleRequest`) instead of inline.
- **Operator Workstation view follows the selected workstation** — switching from Queue to
  Workstation with a workstation picked (e.g. `?workstation=10`) now shows only the orders whose
  current step runs there — plus not-yet-started orders whose first step is there, so they can be
  started from that station — and only that workstation's machine state, with an "All workstations"
  link back to the whole line. `per_line` tracking keeps the whole-line view, and a workstation
  account's assignment alone doesn't filter it — only an actual selection does. The Queue view shows
  those not-yet-started orders as their own "To start at …" cards below "Ready at …", and its
  polling count includes them.

### Fixed
- Installing a module from a ZIP in Admin → Modules always failed with "Could not open ZIP file": the upload was stored on the `local` disk (`storage/app/private`) but the installer was handed a `storage/app/…` path, so the file was never found and each attempt leaked its archive.
- **Enabling a module did not create the tables it ships**, so every screen it contributes answered
  500 with "relation … does not exist" the moment it was opened. Enabling ran `migrate`, but a
  module's migrations are registered by its service provider, providers are registered at boot, and
  the process doing the enabling booted with the module switched off — so `migrate` only ever saw
  the application's own paths. It is now pointed at the module's own directory explicitly. Together
  with the ZIP fix above this makes Admin → Modules → Install usable end to end; before, an install
  reported success and then failed on first use.
- Sidebar: a group stayed unhighlighted (and collapsed) on pages a module added to it, and a module's own group never highlighted at all — only core pages lit their group up. Module links now extend the group's match list, so the breadcrumb trail finds them too.
- Uploads over PHP's 32 MB `post_max_size` (e.g. a backup archive for restore, which the app accepts up to 500 MB) crashed with a bare `PostTooLargeException` page. The Docker image now allows 512 MB and an oversized body is reported as a flash error (413 for JSON clients) instead.
- Operator Queue: the "All" workstation chip now actually clears the selection (it fell back to
  the workstation remembered in the session).
- **Live lists stopped updating after a create or delete until a browser refresh** — returning to
  the same list (e.g. the redirect after adding a work order in `/admin/work-orders`) mounted a new
  synced collection while the old one was still shutting down, and the old one's `echo.leave()`
  unsubscribed the channel both shared. Collection channels are now reference-counted
  (`lib/sharedChannels.js`): a channel is left only when its last user releases it, which also stops
  an unmounting list from cutting off the app-wide `work_orders_active` / `issues_open` feeds.
- **Phantom rows in live lists after a rolled-back write** — collection deltas were broadcast from
  model events mid-transaction, so a write that failed later in the same transaction still pushed
  its row into every open list, where it stayed until a refresh. Deltas are now sent after the
  transaction commits and dropped on rollback.
- Operator Workstation view: the machine-state picker uses the shared `Dropdown` instead of a
  native `<select>`, and structured extra-data values render as readable text instead of
  `[object Object]`.

## [0.23.0] - 2026-09-14

### Added
- **Example companies are now a choice, not a fixture.** Settings → Data offers a picker of
  whole demo plants — each one its own lines, products, routings, bill of materials, orders,
  customers, tooling, reported problems and shift history. Four are available: a garment print
  shop, a precision machine shop, a craft bakery and a panel furniture factory. Picking a
  different one replaces the current data, and the admin is signed back in afterwards.
- **Panel furniture factory dataset** — flat-pack wardrobes, chests, desks and kitchen units.
  The deepest bill of materials of the four: board becomes a blank, a blank becomes an edged
  panel, edged panels become a carcase, and only then a product. The edged panel is drawn by
  eight parents, so net requirements has to sum them before it knows what to build.

- **Workers and Shifts are back in the menu.** Both pages still existed and still
  worked, but nothing linked to them — and shift definitions feed OEE, downtime, scrap
  and the shift monitor, so a system with no way to edit them silently ran on a fixed
  06:00/18:00 split. Workers sits next to Users & Accounts, Shifts under Production.
- **A module can now ship its own screens.** Pages are looked up in the app first and
  then in any module installed under `modules/`, so a module is no longer limited to
  server-rendered views. An installation with no modules behaves exactly as before.
- **A plant board for the shop floor** *(Production → Plant Board)* — every active
  workstation in the building as one tile, flat, with no grouping by line: a scoreboard
  rather than a structure tree, with the line printed on the tile where it matters once
  you have spotted a red one. A tile carries the machine state, the cause of the stop it
  is on and how long that stop has been running, the order and product, the assigned
  operators, and availability, performance and quality read from the same minutes as the
  OEE report. The clock measures downtime, not time-in-state, and counts from when the
  stop really began rather than from the start of the shift — a stop in its fifth hour
  would otherwise be announced as being in its second. A station nothing has ever been
  heard from is drawn differently from an idle one, because a dead collector reading as a
  quiet machine is what stops anyone investigating it. `?kiosk=1` strips the app chrome
  for a wall display and `?lines=` narrows it to chosen lines; the board says so when it
  has stopped refreshing, since a frozen board is indistinguishable from a calm plant.
- **Downtime reasons can be managed** *(Production → Downtime Reasons)* — operators have
  always picked from this dictionary, but nothing could edit it: there was no screen and
  no route, so a plant was stuck with the seeded reasons unless somebody opened the
  database, and the OEE figures they feed could never be adapted to how that shop
  actually loses time. Reasons are soft-deleted, so a stop already recorded against one
  keeps its history, and the unique index on the code is partial — a retired code can be
  used again. The form states what each kind does to availability rather than listing the
  options, because that field quietly moves every OEE figure it touches.
- **Extension points a module attaches to.** Tabs, synced collections, broadcasts and
  trash types now pass through a filter before they are read, the menu registry takes an
  explicit order and a badge a module can tag its own entries with, and models can carry
  relations that point at module tables. An installed module registers itself through
  these instead of being listed in application files.

### Changed
- **A page the build does not contain no longer white-screens.** Rendering an unknown
  screen — a link that outlived its page, or a feature that is not installed — used to
  throw, leaving a blank window with the reason only in the browser console. It now
  shows a card that says the screen is unavailable.
- **Release archives no longer carry locally installed modules.** Modules are by
  definition not part of this repository, so a release built from it must not ship
  them; the three bundled examples are unaffected.
- **Extended plant administration now ships as a module.** ISA-95 structure (sites, areas,
  factories, divisions), workforce (crews, skills, wage groups, absences, personnel
  classes), warehousing, packaging, quality plans and inbound inspections leave the
  application and become installable. What stays is what a plant needs to run production
  on its own. **An installation that uses any of those screens must install the module to
  keep them** — the migrations adopt the existing tables rather than recreating them, so
  the data is kept either way. Workers stay in the application: a plant still hires
  people, so that one screen remains and the module fills out the rest of the HR menu.
  Menu entries a module contributes are tagged so it is clear at a glance which screens
  come from where.
- **The OEE report's reason ranking is now a Pareto.** The bars already said which reason
  was worst; the running cumulative share says how far down the list is worth the effort.

### Removed
- **Area is no longer asked for on a production line.** The ISA-95 area dictionary left the
  menu, so the line form was asking about something the user could no longer look up or
  create. Nothing read the value — no report, no scheduling rule, no service — so the column
  and the picker are gone from the list and both forms. Existing values stay in the database
  untouched.

### Fixed
- **A line created from the list drawer can now be given its stock location.** The drawer
  offered the area picker and not the warehouse one, so lines added without leaving the list
  had nothing to consume material from until someone opened the full edit form.
- **Enabling or disabling a module takes effect on the running server.** Toggling one
  wrote the setting and flashed success while changing nothing: the screens kept
  answering and the menu entries stayed put until somebody restarted the server by hand.
  Whether it appeared to work at all came down to whether the worker happened to be
  recycled for an unrelated reason, which is why it looked intermittent rather than
  broken. A reload that cannot happen is now logged rather than swallowed.
- **Upgrading no longer aborts on installations that never had certain foreign keys.**
  `migrate` died with `constraint "lines_area_id_foreign" ... does not exist`. The case
  was meant to be handled, but the guard could not work where it sat, and on PostgreSQL a
  failed statement aborts the surrounding transaction regardless of what catches it.

## [0.22.0] - 2026-09-08

### Added
- **A shortage of a manufactured subassembly is now reported as such** — previously nothing
  said "not enough pleat packs to build this order". The net-requirements report exploded
  straight through a subassembly to the raw materials it is made from, so the subassembly
  never appeared and the stock of it already on the shelf was ignored; the per-order check
  that did cover it was an API endpoint no screen called.
  - MRP now nets level by level: a subassembly's gross demand is met from its own stock
    first and only the shortfall explodes downwards, so packs on the shelf pull no media and
    a subassembly that runs out is listed by name.
  - The planner marks any order stock cannot cover, naming the missing components on hover,
    so it is visible while scheduling rather than when an operator tries to start.
  - The operator's work-order screen leads with the same warning, listing what is needed,
    what is free and what is missing.
- **Every demo product now has a process template, and work orders carry it** — only the
  HEPA-13 Standard had a routing, so the other four products showed "0 templates" and their
  work orders had no steps for an operator to work through. Each product type now gets its
  own routing (slim assembly, pre-filter and carbon production, HVAC cassette), and the
  seeder snapshots it onto the work order with `toSnapshot()` instead of a hand-rolled
  header — so the snapshot carries the steps and the BOM the way the application writes it.
- **Demo data now spans a fortnight either side of the day it is seeded** — it used to be a
  single-day snapshot, so the planner emptied out after tomorrow and the shift monitor had
  only the shift in progress. The planner now gets two weeks of scheduled orders and
  maintenance ahead of today, and `ShiftMonitorDemoSeeder` lays down two weeks of finished
  shifts behind the live one, so paging back through the monitor keeps finding real shifts.
  History only goes backwards on purpose: the monitor draws what machines actually did, and
  a shift that has not run yet has no counters to show.
- **Demo data now includes shifts, maintenance and a live shift monitor** — the demo had no
  shifts at all, so the planner and the shift monitor both fell back to a synthetic window;
  it now seeds round-the-clock morning/afternoon/night cover. The planner board gains
  maintenance to show: tools, three recurring schedules for its "Add maintenance" modal, and
  five events across the current week — a completed job, one in progress (the maintenance
  side of the seeded carbon-press issue) and three upcoming. `ShiftMonitorDemoSeeder` now
  also knows the air-filter stations, and `DemoDataSeeder` runs it last, so the monitor opens
  on a shift in progress with a state timeline, a per-minute counter feed and a couple of
  stops left unclassified for the "needs a cause" flow.
- **Demo data now includes received material lots** — `AirFilterDemoSeeder` seeds fifteen
  lots across the demo materials, covering every lot status: stock on hand, a delivery still
  in quarantine awaiting inbound QC, one rejected by it, one consumed down to zero, and a
  time-expired adhesive beside its live replacement. Chemicals carry manufacturing and expiry
  dates, and every lot carries a supplier lot reference, so the Material Lots list, the lot
  pickers and traceability search have real data instead of an empty state.
- **Demo data now includes a bill of materials for every product** — `AirFilterDemoSeeder`
  seeds the purchased parts (media grades, frame profiles, resin, carbon, seals, cartons)
  and a BOM for each routing: HEPA-13 Standard and Slim, pre-filter, carbon and the HVAC
  cassette. The HEPA-13 Standard BOM is two-level — it consumes a manufactured sub-assembly,
  the pleat pack, which has its own routing and BOM — so exploding it reaches raw media with
  scrap cascading between levels. The BOM screens, the net-requirements report and
  `BomExplosionService` all have a realistic structure to work on instead of an empty one.

- **Validate an import before running it** *(admin)* — the column-mapping step gains a **Validate only** button beside Run Import. It reads, maps and feeds the file to the importer exactly as a real run — inside a transaction that always rolls back — so the result reports what the import *would* do, including what only the database can answer (unique collisions, missing foreign keys), and writes nothing. The run appears in the history labelled **Validation only**, with "Would create" / "Would update" counters and the same per-row error list. Live-sync deltas are suppressed for the duration, so a validation never pushes rows to open browsers that no later delta takes back.
- **Unified data importer** *(Admin → Import)* — one PrestaShop-style screen loads
  **product types, materials, work orders and bills of materials** from CSV / XLS / XLSX:
  pick the entity, see its available fields (required ones starred) and download a sample
  file, upload with a chosen separator and encoding (UTF-8, ISO-8859-1, Windows-1250), set
  the run options (strategy, external system, category filter, default material type,
  target line and planning period, replace/merge for recipes), map columns (auto-detected
  from English and Polish headers, saved as reusable per-entity profiles), and run. The run
  is **queued** and its progress bar, counters and history list update **live** through the
  `data_imports` synced collection; finished runs list every failed row with its file line,
  field and reason, downloadable as CSV. Supervisors get the same screen for work orders
  under Supervisor → Orders. Behind it, each entity is an `EntityImporter` adapter in
  `app/Import` over the existing ERP import services, one `SpreadsheetReader` replaces the
  three parsers the old importers carried, and a new `import` tab gates the admin mount.
  The tab is granted to Admin only — it loads master data and can replace recipes, so
  roles that used the old work-order importer get it deliberately in Settings → Access.
- **Consumption is deducted from the workshop location it came off** — stock levels per storage location now reflect what production actually used. Allocation already moved the plant-wide quantity and the picked lot, but nothing said *where* the material physically was, so a plant running several stores could not tell which one had emptied.
  - **Each line names its stock location.** A production line gains a **Stock location** (Admin → Lines), picked from the raw-material warehouses. Optional: a plant that doesn't track stock per location leaves it unset and nothing changes.
  - **The location is resolved most-specific-first.** The **picked lot's** warehouse wins (it knows exactly where it sits), then the **line's** stock location, then the plant's **default raw-material** warehouse. Once a deduction has been made the location is **frozen on the allocation**, so a later correction always credits back the location that actually gave the material up — even if the lot has since been moved or the line re-pointed.
  - **Split across the stores it really came from.** Lot picking is FEFO across the material's lots and knows nothing about stores, so one allocation can draw from two — each pick's share is booked against its own lot's warehouse, **frozen on the pick at its first deduction** so a lot moved afterwards still credits back the store that gave the material up. A picked lot the location cannot cover is refused on its own account: a healthy material total is not the same answer as the lot being there. **Scrap counts as consumed** for this: it left the store too, unlike the leftover that is returned.
  - **Booked by difference, never twice.** Consumption is recorded more than once for the same allocation (an operator's entry, a correction, then batch completion finalising the rest), so the balance moves by the **difference** each time. A downward correction credits the location back, and cancelling a batch returns everything it had taken.
  - **Auditable per deduction.** Every deduction writes a `stock_movements` row carrying the **warehouse**, the batch/step it came from and the quantity — the plant-wide quantity is deliberately *not* moved again, since allocation already booked it.
  - **Stock cannot silently go negative.** The balance row is **locked before it is read**, so two concurrent bookings cannot both pass the same check; posting a warehouse document now honours the **location's** balance as well as the plant-wide one. Consumption exceeding the location's balance is **refused** when the system-wide **"block negative stock"** setting is on (the same switch warehouse documents respect) — and when it's off, production is not stopped but the movement records the **shortfall** explicitly, so an overdraw stays findable.
  - **Part of the optional Warehouses module.** With the module off, consumption moves no location balance and refuses nothing — a plant that does not run per-location stock is unaffected. Rollout steps are in [`docs/warehouse-erp-rollout.md`](docs/warehouse-erp-rollout.md).
  - New `lines.warehouse_id` and `material_allocations.consumption_warehouse_id` / `location_deducted_qty` columns, `App\Services\Material\ConsumptionLocationService`, and a shared `App\Services\Warehouse\WarehouseStockService` that the stock-document posting path now uses too, so both routes into a location balance share one race-safe implementation.
- **Count production from MQTT machines onto a line/step** *(admin / connectivity)* — a machine/MQTT device can be **assigned to a production line**, and a new **"Count at Station / Step"** topic-mapping action turns each sensor pulse (e.g. a break-beam sensor: one unit leaving a station) into `+1` on the addressed step of the line's **currently running** work order — no per-order configuration. The per-step throughput is tracked in a new `passed_qty` counter; a mapping flagged as the finished-goods counting point also feeds the work order's `produced_qty` (through the shared machine-count path, so `counting_source` and auto start/complete are honoured — no double counting). `update_work_order_qty` can now also target a line directly (the running order) instead of a fixed order number. The device form gains an **Assigned line** picker and the topic-mapping editor a guided **Line + Station/Step** form for the count action (no more hand-written JSON).
- **Traceability when editing an in-use process template** *(admin)* — editing a template's steps (add / rename / delete / reorder) still mutates the current template in place, and running work orders correctly keep their frozen snapshot — but that used to happen silently. Now the template page shows a **warning banner** when the template backs active (non-finished) work orders, destructive step edits ask for confirmation while it's in use, and **every step change is written to the immutable audit log** (before/after shape) so the previous version is never lost. No change to how orders resolve their steps.
- **Add maintenance to the planner** *(admin)* — a new **+ Maintenance** button on the schedule planner opens a modal to place a **defined maintenance** (a maintenance schedule, which pre-fills its title / type / line) or an ad-hoc one onto a line at a chosen date, time and duration. It lands as a **distinct yellow tile** in the line's maintenance strip (maintenance tiles are now yellow instead of purple, so they stand out from work orders). Backed by `POST /admin/schedule/maintenance`.
- **Plant timezone is changeable after installation** *(admin)* — Settings → System → General now carries a timezone picker (region + zone), writing the same `system_settings` row the installer's step does; the wizard already promised this was possible. The chosen zone is re-applied per request and before each queued job, so on Octane a change reaches every worker immediately instead of waiting for a container restart. Saving reloads the page so every displayed time switches over at once.
- **Product types as Bill-of-Materials components** *(admin)* — a BOM line can now be a manufactured **product type** (a sub-assembly), not only a material. In the BOM editor a Material / Product type switch picks the component kind; product-type lines carry the same quantity-per-unit, step, scrap %, consumption timing and notes as materials. A product type can't be a component of itself, and each appears once per template. Lines are captured in the work-order snapshot as sub-assembly references; they're a simple component reference (they don't explode into their own BOM) and are skipped by the material stock/consumption engine. Additive — existing material BOMs are unaffected.

### Changed
- **BOM page rebuilt on the standard admin list** — the Bill of Materials
  (Product type → Process template → BOM) now renders through `ResourceTable`, so it
  matches the work-order list: full-bleed table with the trail in the app header, a
  toolbar carrying search, column visibility and Add Component, and per-row actions as
  an Edit button plus a ⋯ menu holding Remove. Adding and editing a line happens in a
  right-hand drawer instead of a card that pushed the table down.
  - `ResourceTable` accepts a `rows` prop as an alternative to a synced `shape`, for a
    list whose records aren't broadcast (a BOM belongs to one process template). Rows
    come from the page's Inertia props and are pushed into the same TanStack DB
    collection the live query reads, so such a list gets the full list chrome.
  - The BOM "item updated" and "material removed" flash messages were never wrapped in
    `__()`, so they showed in English on a Polish UI.
- **The two old importers redirect into the unified importer** — Orders → CSV Import
  (`/admin/csv-import`, `/supervisor/csv-import`) and Materials → Import
  (`/admin/materials-import`) now land on Admin → Import with the entity preselected; their
  pages and controllers are gone. The mobile app's `/api/v1/csv-imports/*` flow is
  unchanged. `csv_imports` gains the entity, per-outcome counters, run options and a tenant;
  `csv_import_mappings` profiles are per entity. The database queue's `retry_after` is
  raised (`DB_QUEUE_RETRY_AFTER`, 660 s) so a long import is not handed to a second worker
  mid-run, and the `queue-worker` compose service now carries the Reverb settings so a
  job's live-sync broadcasts reach the browser.
- **Process template page redesigned as a master–detail rail** — header bar with
  status/version/duration summary, a compact drag-to-reorder step rail (now @dnd-kit —
  the old SortableJS wiring had been dead since the React migration and posted to a
  wrong URL), the routing graph as a read-only strip showing the step sequence, the
  selected step's full editor beside it (selection syncs with the graph), and reference
  photos + engineering documents side by side underneath. The step forms and per-step
  media/checklist/output controls use the design-system components.
  - All three writes now open a right-hand drawer, matching the rest of Admin: Add Step
    no longer pushes the whole rail down, the template Edit no longer navigates away to
    `/…/edit`, and a step's own Edit no longer replaces the detail pane with a form —
    the step stays readable behind the drawer while you change it. The standalone
    `/…/edit` page still works as before.
- **36 admin lists create and edit in place** *(most of Admin)* — New… and the row's Edit
  open a right-hand drawer over the table instead of navigating to a form page, so your
  search, column filters, page and scroll survive the write and the saved row live-syncs
  back into the table underneath. Areas, scrap reasons, skills, sites, shifts, tools,
  materials, material lots, lines, crews, divisions, factories, companies, customers,
  warehouses, webhooks, product types, maintenance events and schedules, material types,
  LOT sequences, personnel classes, pallets, and the rest of the config lists.
  - Resources whose form can't be a field config (the LOT-sequence pattern builder, the
    personnel-class skills matrix, the pallet's dependent work-order → batch pickers)
    mount their own form in the same drawer through a new `render` escape hatch on
    `ResourceFormDrawer`.
  - Editing reads the record out of the synced row the table already holds, so the drawer
    opens filled in with no round-trip. Each form's option lists and custom-field config
    are `Inertia::optional()` — fetched the first time the drawer opens, not on every
    visit to the list.
  - Every `/…/create` and `/…/{id}/edit` route still renders the same form standalone; the
    drawer is a second door onto the same controller actions, not a replacement. Each
    resource now has one `xInitial(record)` builder shared by all three, so a blank field
    and a loaded one can't drift apart.
  - Shared pieces: `ResourceFormDrawer` + `useResourceDrawer()`, a `bare` mode on
    `ResourceForm` (no card chrome, actions pinned to the bottom of the scroll), and the
    `StaysOnList` controller concern.
  - A webhook's secret is still never sent to the browser — the drawer can set a new one,
    not show the current one.
- **Fixed: a new area could not be created from `/admin/areas/create`** — the page posted to
  `POST /admin/areas`, which had no route (areas were only creatable under a site). Added
  the flat route the page always assumed was there.
- **New Work Order opens in a right drawer** *(Admin → Orders → All Orders)* — the create
  form was a centered card whose body scrolled inside the page's own scroll, so on a long
  order you lost sight of both the list you came from and the form's own actions. It now
  slides in from the right edge, full height, with the list still readable beside it.
  - The shared `Modal` grew a `side` prop (`'center'` — unchanged default — `'right'`,
    `'left'`). Same shell either way: header, scrolling body, optional footer, focus trap,
    `keepMounted`. Any page that wants the drawer shape opts in with one prop.
  - The slide honours `prefers-reduced-motion`. The native twin accepts `side` for API
    parity and ignores it — an edge panel on a phone is `BottomSheet`/`Drawer`, not a
    variant of the form modal.
- **Deactivated rows read as deactivated** *(every admin list)* — a switched-off record
  looked exactly like a live one apart from its status pill, and the two toggles that flip
  that state were both the same muted grey, so the only cue for which way the switch went
  was the glyph.
  - Activate is now green, deactivate red, reusing the running/blocked tokens the
    Active/Inactive pills already use.
  - The row itself fades (`is_active` false → 50% on the data cells). The actions cell
    keeps full contrast: reactivating the record is usually why you went looking for it.
    `ResourceTable` takes a `rowClassName` prop for lists that want a different rule,
    on the shared `DataTable`'s new per-row class hook.
  - The native `DataTable` twin does both, so the mobile lists match.
- **Line statuses is a normal list now** *(Admin → Production → Line Statuses)* — it was the
  one admin list that wasn't: a hand-rolled `<table>` of live inputs with a Save button per
  row, no search, no filters, no sorting, no paging, and an add row whose validation was
  written separately from the edit row's, so the two could disagree about what a status is.
  It's now `ResourceTable` over the same synced collection, with create and edit through
  `ResourceForm` and a single `fields.js` describing a status once.
  - The colour cell shows the swatch **and** its hex, because the hex is the part you can
    search for and paste; the Default column marks only the one status that holds it rather
    than printing "No" on every other row.
  - Validation moved out of the controller into `LineStatusRequest` and
    `StoreLineStatusForLineRequest`, per the project's Form Request rule. A line-scoped
    status still can't claim the global default — "where a new work order starts" is a
    decision for the global set, and a per-line status taking it would silently override
    every other line.
  - **Order is set by dragging**, with a grip handle at the head of each row (`onReorder` on
    the shared `DataTable`, so any list can opt in). The handle stays visible but goes inert
    while the table is sorted or filtered, saying why: a drop "above" another row means
    nothing about the stored order when what you're looking at was arranged by something
    else, and the row you dropped past may not even be its neighbour.
  - Dragging runs on **`@dnd-kit/react`** (new dependency, ~1 package + its internals).
    The first cut used native HTML5 drag-and-drop, which fires **no events at all on touch
    devices** — this app ships an operator touch shell and tablet layouts, so reordering was
    simply impossible there. It also drags a browser-generated ghost image rather than the
    row, never reflows the rows behind it, and offers nothing to the keyboard. dnd-kit moves
    the real row, slides its neighbours apart as you go, and brings pointer, touch and
    keyboard sensors. Lists without `onReorder` render a plain row and register nothing, so
    they pay for none of it.
    Dropping confirms with a toast rather than the page's flash bar, which would push the
    table down on every drop. The reorder POST returns 204 instead of redirecting: these
    rows are a synced collection, so the new order arrives over the websocket by itself —
    an Inertia visit would re-render a list that is already correct and remount the toast
    provider mid-confirmation, which is why the first attempt showed no toast at all.
  - `sort_order` is now a **position, not a label**. Setting it to a number another status
    already holds moves the status there and slides the rest over; the set is renumbered
    1..n on every write, so ties and gaps stop being representable — deleting the middle
    status closes the gap behind it. Previously two statuses could both claim position 2 and
    the board silently fell back to id order.
  - Trade-off worth knowing: renaming a status now costs a page load, where the old inline
    editor did it in place. That's the cost of the list behaving like every other list.

- **Line detail redesigned** *(Admin → Production Lines → a line)* — the last of the admin
  detail screens on the old look moves to Geist White. A three-up stat strip, then a
  1.5 / 1 split: the left column is what the line *is* (kanban statuses, its workstations),
  the right is what operators see when they stand at it. Recent work orders run full width
  underneath.
  - **Workstations is now a table with live state and operator**, not a grid of name/code
    tiles. The state comes from the open `workstation_states` slice — the same "latest slice
    that hasn't ended" rule the machine monitor uses — in one batched query, so the page says
    which machine is running without opening the monitor. Rows sort by code.
  - **The work-order panel is the work-order list**, not a lookalike: it renders
    `woColumns()` — the same definitions `/admin/work-orders` uses — so an order shows its
    produced meter, status badge, due countdown, age and batch count here too, with the
    search box, filter row, column picker, pager and footer totals that come with them.
    `ResourceTable`'s column builder moved to `components/resourceColumns.jsx` so a list
    embedded in a card and a list on its own page render from one definition.
  - Configured workstation-view columns became chips carrying their key and source, with the
    reorder arrows inside the chip; the whole product-type row is clickable now, where before
    only the 18px checkbox was.
  - Icons come from Lucide via `@openmes/ui`'s `Icon` instead of ~20 hand-inlined `<svg>`
    paths, and every colour is an `om-*` token, so dark mode needs no per-element handling.

- **A list row's name links to its record** — the identity cell is now the way in, the way an
  order number already opened its order. Every list hands `ResourceTable` a `detailHref` (it
  powers double-click-to-open), but a plain-text cell gave no sign of it, so the only
  discoverable route in was the ⋯ menu. A column marks itself with `link: true` and
  `components/resourceColumns.jsx` renders it through the shared `DetailLink` — one
  definition of that hover treatment, which the work-order list now uses too. Applied to
  every list that already knew its detail URL: Production Lines, Sites, Areas, Factories,
  Materials, Material Lots (lot number), Workers, Personnel Classes and Process Segments.

- **Range presets on the date filter** — the column date filter's calendar now carries the
  usual period chips under the grid, where a "Date range" caption used to sit: Today,
  Yesterday, This week, Last week, Last 7 days, This month, Last month, Last 30 days, This
  quarter, Last quarter, Last 4 quarters, This year, Last year, Last 12 months. Filtering a
  list to this month took eleven clicks through two month grids; it takes one now.
  - Every preset resolves to a **whole** period, not a period-to-date — this filter mostly
    runs over due dates and expiries, which sit in the future, so "This week" meaning
    Monday→today would hide the rows the reader opened the filter to find. The day-counted
    ones ("Last 7 days", "Last 30 days") are backward-looking, as their names say.
  - The chip matching the current selection reads as active, so a range picked by hand that
    happens to be exactly this month lights that chip too.
  - `RANGE_PRESETS` lives in `@openmes/ui` with English defaults and the app passes
    translations through, keeping the package locale-free. Range mode is web-only (the
    native twin never ported it), so there's no native counterpart to keep in step.
  - The arithmetic sits in `packages/ui/src/lib/rangePresets.js` — plain JS, no React — and
    is covered by 33 vitest cases pinning the anchors a manual check never lands on: a
    Sunday, the 31st of a month whose predecessor has 28 days, a leap February, Q1 reaching
    back into the previous year, New Year's Eve. Quarter edges and week starts are the parts
    that fail silently and only in the quarter nobody clicked.

- **The date picker is operable from the keyboard, and reads as a calendar to a screen
  reader** *(`@openmes/ui` `DatePicker`/`Calendar`, so every date field and date column
  filter in the app)*. It was neither. The panel is portaled to `document.body`, so Tab
  from the trigger skipped straight past it into the rest of the page — the calendar could
  be opened but never reached — and the grid it skipped was a flat run of 31 buttons named
  after their ISO string, which a screen reader reads out as digits.
  It now follows the [APG date-picker dialog pattern](https://www.w3.org/WAI/ARIA/apg/patterns/dialog-modal/examples/datepicker-dialog/):
  - **A real grid.** `role="grid"` → `row` → `gridcell`, seven cells to a row, weekday
    headers as `columnheader`s carrying the spelled-out day name behind the two-letter
    abbreviation. The selected day (the whole band, in range mode) is `aria-selected`,
    today is `aria-current="date"` rather than only a coloured dot, and each day is named
    by `Intl` — "Saturday, 22 August 2026", not "2026-08-22".
  - **One tab stop, arrows to move.** Arrows step a day and a week, Home/End reach the ends
    of the Monday-first week, PageUp/PageDown change month and Shift+PageUp/PageDown change
    year, each keeping the day number where the target month is long enough. The month and
    year quick-pick bodies get the same treatment (±1 across, ±3 down).
  - **Focus is managed.** Opening puts focus on the selected day, Tab cycles inside the
    dialog instead of escaping into the page behind it, and closing — by Escape or by
    picking — hands focus back to the trigger. The dialog is `aria-modal`.
  - Out-of-range days are `aria-disabled` rather than `disabled`, so the arrows can still
    travel across a gap in `min`/`max` instead of stopping dead at it.
  - However a `DatePicker` is named — a visible `label` or an `aria-label` from the table's
    filter row — the name now keeps the value with it: "DUE DATE, 13 Jul 2026" rather than
    the caption alone (an `aria-label` used to replace the value outright) or the bare date.
  - The grid's arithmetic (`shiftDays`, `shiftMonths`, `isoWeekStart`/`isoWeekEnd`,
    `withYearMonth`) lives in `lib/rangePresets.js` with the rest of the date maths and is
    covered by vitest cases for the edges that break silently — PageUp from 31 March landing
    on 28 February rather than 3 March, leap days, year rollovers.
  - **Paging the month is announced.** A polite live region in the panel speaks the new
    month — 42 cells repaint and, without it, nothing is said at all — and says which
    half of a range is still wanted. The finished range needs no announcement of its
    own: closing returns focus to the trigger, whose name now carries it.
  - The **Today** shortcut renders disabled when `min`/`max` exclude today, instead of
    looking live and doing nothing.
- **The date picker speaks the language the rest of the app is in** — it never did.
  `@openmes/ui` stays locale-free, so every string, the month names and the BCP-47 tag
  behind the spoken day names arrive as props; the new `components/AppDatePicker.jsx`
  applies them once, the way `AppDataTable` already does for tables, and all 18 call
  sites now go through it. Month and weekday names come from `Intl` rather than 31 new
  lang keys per locale — except in English, where the package's own defaults are kept so
  nothing shifts (`en` maps to `en-GB`, which abbreviates September as "Sept" where the
  design says "Sep"). The trigger spells its value with the same month names as the
  panel, so a translated calendar can't sit under an English date.
  The native twin gets the platform's equivalents: `Intl`-spoken day names,
  `accessibilityViewIsModal` on the popover, the month announced on paging, expanded and
  selected state on the chips, and the same copy props.

- **The rest of the design system now meets the APG patterns it claims.** Auditing the
  package against [the ARIA patterns](https://www.w3.org/WAI/ARIA/apg/patterns/) turned up
  the same shape of gap the date picker had — the right roles, none of the keyboard or
  focus behaviour that makes them mean anything.
  - **Dialogs** (`Modal`, `ConfirmDialog`) had `role`/`aria-modal` but no accessible name
    (the heading was a bare div), and never moved, trapped or returned focus. A shared
    `lib/dialogFocus.web.js` now does all four for every overlay in the package, and
    `DatePicker` was moved onto it. `ConfirmDialog` also describes itself with the
    consequence text, and opens focus on **Cancel** — the answer that changes nothing.
    Escape is answered at the panel, so an overlay inside another no longer closes both.
  - **`ActionMenu`** put `aria-haspopup`/`aria-expanded` on a wrapper `<span>` rather than
    the button that takes focus, and its items — portaled to the end of the body — could
    not be reached by keyboard at all. The trigger is now cloned rather than wrapped, and
    the menu follows the pattern: Down/Up open onto the first or last item, arrows and
    Home/End move within one tab stop, Escape closes and hands focus back.
  - **`Dropdown`** (60 call sites) tracked the arrow-key highlight in React state and told
    no one: focus stays on the trigger, so without `aria-activedescendant` a screen reader
    heard nothing while arrowing the list. The trigger is now a `combobox` pointing at the
    active option.
  - **`RadioGroup`, `SegmentedControl`, `Tabs`** were each N tab stops with no arrow keys —
    which is also what told a reader the options were unrelated. A shared
    `lib/rovingFocus.web.js` gives them one tab stop, arrows, Home/End and wrapping. Tabs
    additionally link to their panel (`panels`, opt-in so `aria-controls` never names a
    region that isn't there), and all three take a `label` naming the group.
  - **`QuantityStepper`** had no ARIA whatsoever: the value was an inert `<span>` between
    two unlabelled glyph buttons. It is a `spinbutton` now, focusable, with its value and
    bounds exposed and Arrow/Home/End/PageUp/PageDown wired.
  - **`TextField`** and the config-driven **`ResourceForm`** captioned their inputs with a
    `<label>` carrying no `htmlFor` — so every field in every admin create/edit form
    reached a screen reader as an unlabelled edit box, with its help text and validation
    error floating unattached beside it. Captions are tied to their control, `help`/`error`
    arrive through `aria-describedby`, and a rejected field sets `aria-invalid` and
    announces its error.

- **Every form control in the app now has a name.** The design-system fixes above only
  reached the components; the pages had reinvented "caption + control" ~40 times over, with
  a `<label>` carrying no `htmlFor` — an element that, with nothing attached to it, names
  nothing at all. 220 of them meant most inputs, selects and dropdowns outside `ResourceForm`
  reached a screen reader as an unlabelled edit box.
  Fixed by sweep: where the caption sits directly above its control the control is given the
  name; the ~13 shared `Field`/`Filter`/`MiniField` wrappers hand it to whatever child they
  wrap; and a caption that names a *group* rather than one control — a `<label>` can never
  point at a Dropdown, a radio group or a grid of cards — is now plain text instead of a
  label with nothing on the other end. Two checkboxes whose only name was in a neighbouring
  `<span>` got it directly. **No unassociated `<label>` is left in the codebase**: all 37
  remaining either carry `htmlFor` or wrap their own control.
  Also caught on the way through: `DataTable`'s search box and the sidebar's menu search
  were named only by their placeholder, which is not a name; the CSV import's file input is
  hidden behind the drop zone but still announced; and a Dropdown named purely by the word
  inside it ("Columns") lost that name when the trigger became a `combobox`, since — unlike
  a button — a combobox does not take its name from its own content.

- **Stock documents are created in a modal now** *(Admin → Warehouse → Stock Documents)* —
  "New Document" opened a full page, so you came back to a list that had forgotten its
  filters, sort and scroll. It now opens over the list, the way "New Work Order" does.
  - The form moved into `StockDocumentForm`, rendered by both the modal and
    `/admin/stock-documents/create` — the standalone page still works (deep links, and the
    line grid has more room there), and a field added once shows up in both.
  - The modal posts `stay`, which the controller answers with `back()` instead of
    redirecting to the new draft; the row then arrives on its own through the synced
    collection. A validation failure comes back to the open modal with its errors.
  - Closing by a stray click on the scrim keeps what you typed (`keepMounted`); a finished
    create and an explicit Cancel both reset it.
  - Type, Warehouse and the per-line Material/Product picker were the last native
    `<select>`s on the page — browser-chrome grey next to the app's own fields. They are
    `Dropdown` now, like every other select in the system. The menu is portaled, so it
    escapes the modal rather than being clipped by it.
  - The list's option props now come from the same `createFormOptions()` the create page
    uses, so the two can't drift apart. Its warehouse column reads a `warehouseCodes` map
    (every warehouse, deactivated ones included) rather than the selectable-warehouse list,
    which only offers what you may still pick.

### Fixed
- **A fresh install came up missing most of its reference data** — both install paths (the
  container entrypoint and the web installer) seeded a hand-picked subset of `DatabaseSeeder`
  rather than running it, so a new install had no scrap reasons, no downtime reasons, no
  material types and no label templates. The operator's "report scrap" picker was an empty
  dropdown out of the box. Both paths now run `DatabaseSeeder`; every seeder in it upserts,
  so it stays safe to repeat on each container start.

- **Demo seeder could resurrect deleted process-template steps** — it wrote steps with a
  query-builder `updateOrInsert()` keyed on template + step number, which runs without the
  model's soft-delete scope. On a database where a step had been deleted the match hit the
  deleted row, so a re-run updated that instead of inserting a live one, leaving the template
  short a step. The match now requires `deleted_at IS NULL`.
- **Demo data now includes operator-reported issues** — `AirFilterDemoSeeder` seeds five
  issues against the demo work orders, one per lifecycle state (open, acknowledged,
  resolved, closed), reported by the demo operators and assigned to the demo supervisor.
  The operator's work-order view, the admin Issues list and the history screens all have
  something to show instead of an empty state. Upsert-safe like the rest of the seeder.

- **New stock document → "Create Draft" did nothing** *(Admin → Stock Documents)* — the
  form chained `form.transform(...).post(...)`, but Inertia v3's `transform()` returns void,
  so `.post` was read off `undefined` and the submit threw before any request
  (`can't access property "post", u.transform(...) is undefined`, #282). Set the transform
  and post in separate statements, matching every other form in the app.
- **A drawer no longer forgets what you typed when you close it** — dismissing a create or
  edit drawer (the ×, Escape, Cancel, or a stray click on the scrim) reset the form, so a
  half-filled record was gone on the way back in. Only a finished save clears it now.
  Applies to every drawer: the shared `ResourceFormDrawer` behind the admin lists, New
  Work Order, the BOM line form, and the process template's Add Step, template Edit and
  step Edit. Forms keyed per record still reset when you open a different row — that is
  what stops one record's draft appearing under another.
- **Materials → Import posted to a URL that did not exist** — the page sent its upload and
  process forms to `/admin/materials/import/*` while the routes lived at
  `/admin/materials-import/*`, so every material file import 404'd. Superseded by the
  unified importer.
- **New stock document → "Create Draft" did nothing** *(Admin → Stock Documents)* — the
  form chained `form.transform(...).post(...)`, but Inertia v3's `transform()` returns void,
  so `.post` was read off `undefined` and the submit threw before any request
  (`can't access property "post", u.transform(...) is undefined`, #282). Set the transform
  and post in separate statements, matching every other form in the app.
- **Doubled plus on three "new" buttons** *(Admin → Warehouses, Stock Documents, Inspection
  Plans)* — `ResourceTable` already draws a plus icon in the create button, and these three
  labels carried a literal `+ ` of their own, so they rendered as "+ + New Warehouse". The
  prefix is gone from the labels (and from `ResourceTable`'s own `'+ New'` default, which
  had the same problem).
  - The same `+ ` was swept out of every other add/create control that still spelled its
    plus as text — Workstations, Stock Document lines, Custom Fields, Modules, Sites →
    Areas, Process Template parameters, Definition options, `RepeatableRows` (so
    inspection-plan criteria and view-template columns follow), onboarding steps, the
    packaging station, operator batches and the planner's "New order". Each now renders the
    shared plus **icon** beside its label, so one glyph is drawn by one component instead of
    two conventions disagreeing per page. The three cases inside a `<select>`/Dropdown
    ("Add lot…", "Add line") can't hold an icon, so they simply lost the character.
  - Translation keys moved with the labels across all five catalogs (en, pl, vi, de, tr),
    folding into the already-translated plain key where one existed; 39 orphaned `"+ …"`
    keys with no call site left were dropped.
- **Escape inside a date picker closed the surrounding modal too.** Both listened on
  `document`, so one press dismissed the picker and the form behind it — losing whatever had
  been typed into it. The picker's key handling is bound to its own panel and stops there.
- **A column that opted out of filtering could get its filter back.** `normalizeFilter`
  mapped `false` to `undefined`, which on a second pass is indistinguishable from "never
  said" — i.e. `'auto'`. Any column config normalised twice (built by `buildColumnDefs`,
  then passed through `AppDataTable`'s `withFilters`) grew a filter control on a column
  whose cell shows something other than what the value holds — a date picker under an
  elapsed-time column, filtering on a timestamp the reader can't see. "Off" is now `false`
  all the way through, so normalising is idempotent.
- **Removing an operator from a line 404'd.** The detail page posted to
  `/admin/lines/{id}/operators/{user}`; the route is `…/unassign-operator/{user}`.
- Activating or deactivating a line from its detail page no longer bounces you to the line
  list — it returns to the page the button was pressed on.
- **Onboarding: the module-preset choice now precedes the setup wizard** *(admin)* — picking Lightweight / Advanced / Custom is an **independent screen shown before** the wizard, not its first step. The wizard's stepper is hidden on that screen and now counts **4 steps** (Line → Product → Process → Work Order) instead of five. You choose the feature set first, then the wizard walks you through the rest. No change to what each preset enables.
- **Saving system settings crashed on PostgreSQL** *(admin)* — the plant-timezone save wrote the raw identifier (e.g. `Europe/Warsaw`) into the JSON `system_settings.value` column, which PostgreSQL rejects (`invalid input syntax for type json`), 500-ing the whole Settings → System save; SQLite tolerated it, so tests missed it. The value is now JSON-encoded (and decoded on read, tolerating legacy raw values).
- **Header clock ignored the configured timezone** *(all users)* — the live clock top-right was hardcoded to `Europe/Warsaw`, so on any install with a different timezone it was the one timestamp in the UI that disagreed with all the others. It now goes through the same `formatDate`/`formatTime` helpers as the rest of the app.
- **Settings language picker showed the wrong language** *(admin)* — the Settings → System language dropdown always showed the stored *system default*, so after switching the UI language with the per-session switcher the picker contradicted the language actually on screen (#271). It now reflects the currently effective locale (the session override if set, else the system default).

- **Saving system settings crashed on PostgreSQL** *(admin)* — the plant-timezone save wrote the raw identifier (e.g. `Europe/Warsaw`) into the JSON `system_settings.value` column, which PostgreSQL rejects (`invalid input syntax for type json`), 500-ing the whole Settings → System save; SQLite tolerated it, so tests missed it. The value is now JSON-encoded (and decoded on read, tolerating legacy raw values).
- **Header clock ignored the configured timezone** *(all users)* — the live clock top-right was hardcoded to `Europe/Warsaw`, so on any install with a different timezone it was the one timestamp in the UI that disagreed with all the others. It now goes through the same `formatDate`/`formatTime` helpers as the rest of the app.

- **Add maintenance to the planner** *(admin)* — a new **+ Maintenance** button on the schedule planner opens a modal to place a **defined maintenance** (a maintenance schedule, which pre-fills its title / type / line) or an ad-hoc one onto a line at a chosen date, time and duration. It lands as a **distinct yellow tile** in the line's maintenance strip (maintenance tiles are now yellow instead of purple, so they stand out from work orders). Backed by `POST /admin/schedule/maintenance`.

- **Plant timezone is changeable after installation** *(admin)* — Settings → System → General now carries a timezone picker (region + zone), writing the same `system_settings` row the installer's step does; the wizard already promised this was possible. The chosen zone is re-applied per request and before each queued job, so on Octane a change reaches every worker immediately instead of waiting for a container restart. Saving reloads the page so every displayed time switches over at once.
- **Product types as Bill-of-Materials components** *(admin)* — a BOM line can now be a manufactured **product type** (a sub-assembly), not only a material. In the BOM editor a Material / Product type switch picks the component kind; product-type lines carry the same quantity-per-unit, step, scrap %, consumption timing and notes as materials. A product type can't be a component of itself, and each appears once per template. Lines are captured in the work-order snapshot as sub-assembly references; they're a simple component reference (they don't explode into their own BOM) and are skipped by the material stock/consumption engine. Additive — existing material BOMs are unaffected.

### Security
- **Upgraded `league/commonmark` 2.8.3 → 2.10.1**, clearing ten advisories (several high) on
  the copy pulled in through `laravel/framework`. OpenMES does not render Markdown itself, so
  exposure was limited to Laravel's own mail templates — but `composer audit` is a merge gate
  and it now reports clean.

## [0.21.0] - 2026-08-21

### Added
- **Typed operator outputs on process-template steps** *(admin / operator / API)* — a step can define what the operator must **record** at execution: a `key`, a label and a **value type** — `text`, `number` (with unit), `boolean`, `select` (with options), `date`, or **`picture`** (e.g. a QC photo, `output_qcpic`). Admins add these in the step editor (beside the checklist). At the workstation the operator fills each one — typing a value, picking an option, or **capturing/uploading a photo** — and the MES records it with who/when. Any output marked **required blocks step completion** until it's recorded (same gate family as checklists and mandatory documents). Photos are decoded + re-encoded through the image sanitiser and stored on the private disk, served only through an authenticated endpoint. Recorded values (and picture URLs) are exposed to external systems over `GET /api/v1/work-orders/{id}/step-outputs`. Additive — existing steps and workflows are unaffected.
- **Equipment parameters on process-template steps** *(admin / API)* — each step can now carry a free-form `key:value` recipe (temperature, humidity, pressure, sample size…) that an external client reads to drive equipment. Set them in the step editor (a key/value row editor beside the ISA-95 fields). A linked Process Segment supplies defaults; the step's own values override them key by key (`effectiveParameters()`). The values are frozen onto a work order's `process_snapshot` (so `GET /api/v1/work-orders/{id}` exposes the exact recipe each order was built with) **and** readable live from the current template (`GET /api/v1/process-templates/{id}`). Nullable and additive — existing steps and workflows are unaffected.

### Fixed
- **Assigning product types to a production line 404'd** *(admin)* — the line-detail page posts the assignment to `/admin/lines/{line}/product-types/sync`, but the route was registered at `/admin/lines/{line}/product-types` (no `/sync`), so every save hit a non-existent URL and silently failed. The route path now matches the frontend (and its own `lines.product-types.sync` name); a feature test pins the literal URL so it can't drift again.

## [0.20.0] - 2026-08-16

### Added
- **Simulated machines, so the shift monitor can be driven without hardware** *(dev / demo)* — three Modbus TCP machines and their pollers, on an opt-in compose profile:

  ```
  php artisan db:seed --class=MachineSimulatorSeeder
  docker compose --profile simulator up -d      # add -f docker-compose.dev.yml in dev
  ```

  This drives the **real** ingest path — `modbus:simulate` → `modbus:poll` → `MachineSignalIngestor` → the state machine and counter events → the Reverb nudge → the live screen — rather than writing rows behind it, so what you watch is what a physical PLC would produce. No new image and no new dependency: the simulator is an artisan command, so the containers run the app image and stay in step with the code they exercise.
  - `modbus:simulate` gained `--rate` (parts per hour) and `--seed`, and its scripted timeline now includes **running below nameplate** as well as running, idle and faulted. Without that phase nothing ever exercises the monitor's speed-loss detection, which is half the screen. `--seed` decorrelates the stations so they don't all stop on the same second.
  - `modbus:poll --connection=` now accepts a **name** as well as an id, because a compose service can't know the id a seeder will hand out.
  - `MachineSimulatorSeeder` wires a connection, a Modbus endpoint and the four register tags per station, and writes each station's nameplate rate onto the workstation so the monitor's targets and speed-loss threshold are measured against what the simulator actually produces. The temperature tag is seeded **inactive**: `handleTelemetry()` writes a machine event and updates the open state slice on every read, which is ~28k rows per station per shift for a signal nothing on the monitor consumes.
  - **The MES half of the shift, not just the machine half** — `demo:simulate-workflow` (one more container on the same profile) opens and closes **batches** on the simulated stations, signs off **quality checks** on them, and raises an **issue** when one fails, so the batch strip and the event pins move too instead of sitting frozen under a live timeline. Batch counts are read back out of the counter events the poller recorded — never invented — and recomputed each tick rather than accumulated, so a restart mid-batch neither loses nor doubles a shift's counting. Work-order progress needs no special path: these are ordinary machine-counted orders, so `MachineProductionService` drives `produced_qty` exactly as it does for a real PLC.
  - It works on **its own `SIM-…` work orders** and refuses to touch a batch it did not open, skipping the station with a warning instead. A demo order planned for 25 pieces would be finished and closed inside two minutes at nameplate rate, and overwriting an operator's open batch with simulated counts is indistinguishable from a data-corruption bug. Clearing a leftover batch off a station is the seeder's job, where it happens once, on purpose, and prints what it closed.
  - The simulator containers now carry the same **broadcast settings** as the backend. They are the processes that write machine data, so they are the ones that push the live nudges — without those variables every push resolved to the null driver and the screen only moved on its 30 s fallback poll.
  - Batches and quality checks nudge the monitor's channel too. Both are on the screen and both move on their own schedule: a check signed off while the line is stopped produces no counter event to ride along with.

- **Line overview — every machine on a line, side by side** *(new screen)* — **Supervisor → Line Overview** (also `/admin/shift-overview`). The shift monitor explains one machine's shift; this answers the question asked before it, *which machine needs explaining*. A line picker on top, one row per station under it, each row the running shift end to end with its state timeline, output against target, OEE and how many stops are still unexplained. Clicking a row opens that station in the monitor.
  - **A row is the shift, not the day.** A 24-hour axis squeezed into a screen width leaves a two-minute stop two pixels wide — too small to see and far too small to click — and targets, OEE and the handover balance are all per shift, so a day-long row would carry numbers with no single meaning. Segments here are deliberately not clickable: classifying stays on the detail screen, where a stop is fifty pixels wide.
  - **Stations that report nothing are shown, not hidden.** Every active workstation on the line appears, and one with no collector reads as hatched "no data recorded" for the whole shift — which is the reading this screen exists to surface. Leaving it out would answer "all good" for a machine nobody is hearing from.
  - Live over the same sockets as the monitor: each station pushes on its own channel and a burst across the line coalesces into one re-fetch. The fleet is read in **three queries for the whole line** rather than three per station — the counter feed alone is thousands of rows a shift, and this page shows every machine at once.
  - Reachable under the existing `tab:shift_monitor` access tab: one feature, two views of it, so nothing new to grant.

- **An optional photo on a product type** *(admin → product types)* — the create and edit forms take a JPEG/PNG/WebP up to 5 MB, with a preview, a *Remove image* toggle and no image required at any point; the detail page shows it beside the product name. Operators recognise a part by sight long before they recognise its code, and until now the only way to attach one was to define a custom field for it.
  - The upload goes through the same security gate as work-instruction photos: every file is **decoded and re-encoded from raw pixels** (`ImageSanitizer`), so payloads smuggled into a valid image, malicious EXIF/ICC chunks and embedded GPS never reach the disk. SVG is refused by design. Files are stored on the **private** disk under a server-generated random name and served only through an authenticated endpoint — nothing is web-reachable.
  - Replacing a photo deletes the file it replaced, and removing one deletes the file; a soft-deleted product type keeps its image so a restore from Trash comes back whole.
  - `ProductTypeManagementController` validation moved into `StoreProductTypeRequest` / `UpdateProductTypeRequest` (the convention it was predating), and `ResourceForm` gained a reusable `image` field type, so the next entity that needs a photo is a two-line change.

### Fixed
- **Shift monitor: ten defects found by review, before any of them reached a plant** *(shift monitor / connectivity)*
  - **A stop left open never closed could be attached to every later stop.** A collector killed mid-fault leaves a `production_downtime` with no `ended_at`; read literally it is still running, so it overlapped every stop in every subsequent shift and — matched first-wins — handed them all the same id. Classifying today's stop wrote the cause onto one from days ago while today's stayed unexplained. An open stop is now clipped at the first non-down state slice that follows it (the machine was demonstrably no longer stopped by then, whatever the row says), and where several stops still overlap, the one that *started* nearest the slice wins. A stop genuinely still running from before the shift opened is unaffected.
  - **`MachineSimulatorSeeder` was manufacturing exactly those orphans**: it closed stale open state slices but not the downtimes the state machine had opened alongside them. The next transition then found no current slice, so it never closed the downtime either.
  - **Two supervisors could silently overwrite each other's cause.** The page stops refreshing while a drawer is open, so both hold a snapshot saying the stop is unexplained; last click won, with nothing recorded that the cause had ever changed. The drawer now echoes back what it saw and the request refuses a decision made against a stale view. A stop with no workstation — a line-level record from elsewhere in the app — is refused outright.
  - **Escalating twice filed two tickets.** Issues gained `production_downtime_id`, so the stop an escalation came from is a link rather than a sentence in the description, and a second click on a stop with an issue still open returns that issue instead of opening another.
  - **A date and the current clock time were being mixed.** `?date=` is the day the shift *opened*, but it was combined with now's time-of-day, which made `occurrence()` roll back a day whenever the request arrived before the shift's start time: at 03:00, asking for the 27th's night shift returned the 26th's, and every press of ‹ then skipped a shift. Uses `startingOn()` now, and a new `startingOnDate()` resolves a date with no explicit shift.
  - **A day with no shift scheduled jumped to today.** The fallback resolved against `now()` and discarded the requested date, so paging back into a weekend on a Mon–Fri line showed the live shift under the weekend's date and left the arrows apparently dead. The fallback window is now anchored to the date asked for.
  - **"Lost pcs" reported the whole expected output for healthy time.** One formula served every segment kind, so a 60-minute run at nameplate opened a drawer titled *Running interval* reading `LOST PCS 600`, and a slow stretch showed the full expectation rather than the shortfall. A stop now reports what it could have made, a slow run the shortfall, and a run at rate reports what it produced instead. The interval detail gained actual output next to expected.
  - **Hour rows were labelled by clock hour but cut on shift-relative offsets.** For a shift starting at 06:30, the row labelled `06` covered 06:30–07:30 and the :15/:30/:45 ruler was half an hour out, so a stop read off the timeline was reported to maintenance at the wrong time. Rows are now anchored to real clock hours; a shift that starts mid-hour opens partway into its first row. Shifts starting on the hour are unaffected, which is every shift in the shipped seeds.
  - **The date stepper round-tripped through UTC**, so east of UTC+12 the ‹ › buttons could land on the day already displayed.
  - **A running poller ignored its connection being switched off.** Last release's 60-second refresh re-read the tag list but not the connection row, so a machine taken down for maintenance kept ingesting states and counters and went on drawing RUNNING. The refresh now re-reads both and stops when the connection is deactivated; starting against an inactive connection is refused outright.
- **"No data" and "idle" were the same colour on the shift timeline** *(shift monitor)* — minutes no state slice covered were left as bare track, which is exactly how idle time is drawn. A collector that dies mid-shift therefore read on screen as a quiet machine, and a station with no connection at all showed an empty row all day — the one reading that stops anyone investigating. Unrecorded time is now its own hatched kind with a legend entry, ending at the now-marker so the part of the hour that hasn't happened yet is not mistaken for missing data. It counts towards nothing: those minutes are unknown, not planned and not lost, and folding them into any bucket would put a guess into the OEE arithmetic.
- **A running poller never noticed a tag being switched off** *(connectivity)* — `modbus:poll` read its tag list once at startup, so deactivating a tag in **Admin → Connectivity** did nothing until somebody restarted the container, with no indication that the setting hadn't taken. The loop now re-reads which tags are active every 60 seconds and logs the change. This is what made the shift-monitor simulator's inactive telemetry tag keep writing ~28k rows a shift despite being off in the database.
- **The event pins showed two tooltips at once** *(UI)* — hovering a balloon opened its card *and* the browser's own `title` tooltip on top of it, saying the same thing. The native tooltip is gone; the label it carried moved to `aria-label`, so the pin is still reachable without a mouse.
- **The stop drawer's cause picker was English inside a Polish page** *(i18n)* — the ten shipped downtime reasons are seeded English source strings, and the shift monitor printed them raw, so "Machine Breakdown" sat under a heading reading *WYBIERZ PRZYCZYNĘ*. Reason names now go through the translation catalogs like any other source string, wherever the monitor shows them — the picker, the stop title, the Pareto rows and the classified-stop pins — and the picker is sorted on the **translated** name, since an A–Z that only holds in English reads as no order at all. A reason an admin typed in themselves has no catalog key and comes back unchanged, which is the right answer for it. The raw machine state in the drawer (`FAULT`) and an escalation pin's issue status (`OPEN`) were showing untranslated for the same reason and are now covered. Adds 16 keys to both catalogs — the nine seeded reasons that had none, and the seven `WorkstationState` constants.

### Changed
- **Alerts is a set of real tables now** *(UI)* — **Admin → Alerts** drew its own cards and mini-tables, so the one screen that regularly holds fifty rows was the one screen you could not sort, filter or search: 48 open issues arrived as 48 stacked cards to scroll past. Every panel is the shared `DataTable` the rest of the app's lists use — sortable headers, a filter row (issue type, line and work-order status as dropdowns built from the rows themselves), search and a pager — laid out as **blocking issues** beside **overdue orders**, with *other open issues* and *blocked orders* appearing underneath only when there are any. Each row states its own status with a dot that pulses until somebody has acknowledged it, and carries **Ack** / **Resolve** where the reader is already looking; "Overdue by" keeps the countdown, and the panel links through to the work-order list **filtered to the overdue orders** (`?overdue=1`) rather than dropping you in the full list.
  - **The sidebar's alert badge answers itself on hover** — a number tells you something is wrong but not what. Hovering **Alerts** opens a panel with the five newest open issues (time since reported, and the work order they came from while it is still live), the overdue/blocked counts the badge also includes, and a link through to the page. It reads the *same shared collections the badge counts*, so it opens no connection and fetches nothing — the rows are already in the browser — and it mounts only while open. Works in the collapsed rail too, where a nav item has no label to read.
  - A row's **title opens the full report** — the description is the sentence that says what actually happened, and a table cell can only show its first line. The panel dot and status chip now read the status enum (`OTWARTE` / `POTWIERDZONE`); they had been rendering `__('Open')`, whose Polish value is the verb *Otwórz* — a chip that read as a button sitting inside the title.
  - **`bodyMaxHeight="fill"` stopped raising a scrollbar on the container it was sizing to fit** *(shared DataTable, affects every list)*. Two causes: the available height was rounded up rather than down, and a table wide enough to scroll sideways draws that scrollbar *inside* the body being measured, so a body sized to the exact space left over ended 15px past the floor. Both accounted for now.
  - **"Acknowledge all"** acts on the whole list in one request — `POST /admin/issues/bulk` (and the `/supervisor` twin), mirroring the work-order bulk endpoint: a Form Request validates the action and the id set in a single query, issues the action doesn't apply to are skipped and counted rather than failing the request, and rows are updated one at a time so the model events that broadcast them to every open browser still fire. Resolving in bulk unblocks a work order whose last blocking issue just went away, exactly as resolving one does.
- **The work-order detail page, rebuilt** *(UI)* — **Admin → Work Orders → an order** follows the design: the order's identity, state and next verb in one header row, then two columns — details and its batches on the left, what it adds up to on the right (progress, problems, activity). Fields are labelled in the system's mono caption idiom rather than as sentence-case prose, an overdue order says how overdue in the header as well as beside its date, and the "problems" panel states *"no problems reported"* in a dashed box instead of leaving an empty card.
  - **A batch's routing can now be driven from here.** Each step in the stepper carries its own **Start** / **Complete**, going through the same endpoint the operator station uses — the rules (order state, sequence, quality gates) stay the service's, and a refused transition surfaces the server's own message. Before this, an admin looking at a stalled order could see which step it was sitting on and do nothing about it without walking to the station.
  - **An activity panel**, assembled from the timestamps the records already carry — order created, batch started/completed, each step completed and by whom, issues reported, order completed. Deliberately *not* a new event log: nothing here is inferred, so an entry is missing rather than approximate when a timestamp was never recorded.
  - **`Stepper` grew an `action` slot** and now keeps the step **number** in the indicator in every state, done included. "Step 4 of 6" is how a routing is discussed on the floor, and a column of ticks loses exactly the thing that lets someone say which step they mean — done-ness is carried by the fill and the connector. The step's state moved into the caption line under its name, in the same mono letterspaced idiom as every other status label. Native twin updated to match.
- **The order number in the work-order lists opens the order** *(UI)* — it is the row's identity, so it is what a reader aims at, but opening a record was only ever double-clicking the row or the `⋯` menu's *Open*, neither of which announces itself. Admin and supervisor both, from the one shared column definition. Double-click still works.
- **Every deadline says how long is left, not just when** *(UI)* — a date printed as `2026-08-12` makes every reader do the same subtraction on every row to find what needs attention today. Deadlines across the app now carry a countdown: **days + hours** while it is further out, **hours + minutes** once it is inside the last day, and the size of the overrun once it has passed — coloured muted / amber / red, so the rows in trouble are findable without reading a single date. A deadline stored at midnight is a *date*, not an instant (the form only offers a day), so it falls due at the **end** of that day — counting to 00:00 would have branded every order due today as already late. An order that is done, rejected or cancelled keeps its figure muted: its deadline is a fact about the past, not an open problem.
  - Applied to the **work-order lists** (admin + supervisor, under the date, ticking on the table's existing 30 s clock), the **work-order detail** pages, the **schedule list**, the **planner** (backlog cards, and the reschedule sheet — where it reads the date *being picked*, so you see what a move leaves you), the **capacity drill-down**, the **operator workstation** queue and its order details, the **alerts** page (whose "Overdue" column said "2 days ago" — an event's phrasing, not a deadline's), **issue actions** (which said only *whether* an action was late, never by how much), and **maintenance schedules**' Next Due.
  - One `countdown()` in `lib/i18n.js` next to `elapsed()` does the arithmetic, one `<DueCountdown>` component does the tone, so the eleven call sites can't drift into three different opinions about what "overdue" looks like. Unit-tested, including the end-of-day rule.
- **The supervisor work-order list caught up with the admin one** *(UI)* — the two pages render the same table from the same live collection, but the supervisor copy had been left on the older `ResourceTable` feature set: classic paging instead of infinite scroll, and a variable-length row of buttons whose width jumped from row to row instead of the fixed rail. **Supervisor → Orders → Work Orders** now matches: infinite scroll, the one action the row is waiting for as a labelled button, everything else behind the `…` menu, the bulk-transition toolbar over the checkbox selection (`POST /supervisor/work-orders/bulk`), and **"+ New Work Order"** opening the same modal form rather than navigating away. Its create page and modal now also offer the **BOM / product-revision pickers** the admin form has — the supervisor controller had never been passing those options. Deleting stays gated on the `delete work orders` ability, which the shipped **Supervisor** role does not hold: the item appears only for a user who actually has it (an admin browsing this tree), rather than showing a menu entry that always 403s. Behind it, the skip-the-ineligible bulk rules moved into `WorkOrderService::applyBulkTransition()` and the form's picker data into a `BuildsWorkOrderFormOptions` trait, so both sections call one implementation and can't drift apart again.
- **Supervisors get their own section** *(navigation / access)* — a supervisor's sidebar used to be the admin sidebar with most of it hidden, so the few entries they could see (Orders, Customers, Priority Settings, CSV Import) sent them into `/admin/...`, while a whole `/supervisor` route tree sat there unlinked. The two roles now have genuinely separate trees: **supervisors work entirely under `/supervisor`, and `/admin` is the admin's**.
  - New supervisor menu covering what the role actually does — Dashboard, Shift Monitor, Orders (all orders, customers, priority settings, CSV import), Production (issues, quality tasks, shift handover) and Reports — every entry resolving to a `/supervisor` route. The admin menu is unchanged.
  - **Customers, Priority Settings, CSV Import and Reports** are now reachable at `/supervisor/...` too. These are the *same* controller and the same React page mounted under both prefixes rather than a second copy: a new `ServesBothSections` trait resolves which section served the request, so redirects land back in that section and the page builds its links from a `basePath` prop instead of hardcoding `/admin`. One implementation, two URL trees, nothing to drift.
  - **Supervisors no longer hold `tab:orders` by default**, so `/admin` refuses them. The per-tab access matrix (**Settings → Access**) still governs `/admin` exactly as before, and a plant that wants a supervisor in a specific admin page can still grant that tab. *Existing installs: a migration retires that grant, but only where the Supervisor role still holds exactly it and nothing else — that is the untouched shipped default. An install whose supervisor tabs have been adjusted by hand is deliberately left alone, because the seeder's keep-tabs rule exists precisely so nobody's configuration is overwritten; revoke it in Settings → Access there.*
  - **Overnight shifts are attributed to the night they began.** A stop at 01:30 belongs to the shift that opened at 22:00 the evening before, but the per-shift OEE queries filtered on the calendar date, so it was charged to the *next* day's record — and a night with several faults could clamp that day's availability to zero while the night it happened read clean. `DowntimeService` now scopes to the shift occurrence's real start and end. This also fixes the same misattribution for hand-reported stops, which predates the shift monitor. *Applies from this release onward: existing `oee_records` are left as they were reported rather than silently restated — re-run `php artisan oee:calculate --date=YYYY-MM-DD` for any past day you want corrected.*
  - Fixed along the way: saving the **priority band thresholds** never worked — the handler chained `.post()` off Inertia's `transform()`, which returns void in v3, so the button threw instead of saving. And `TabAccessTest` leaked a permission grant between tests, because Spatie caches the permission map outside the database and it does not roll back with the test transaction.

### Added
- **Live shift monitor** *(new screen)* — the shift as it is running, on one page: **Supervisor → Shift Monitor** (also `/admin/shift-monitor`). One row per clock hour shows what the machine was doing minute by minute, with the hour's output printed against its target beside it, and a pulse strip underneath showing when pieces actually came off.
  - **Updates are pushed over the existing Reverb socket**, not polled. Each station has a private channel (`shift-monitor.{id}`, Admin/Supervisor only) carrying a nudge whenever its machine state, counters or stops move, and the page re-fetches its snapshot. The nudge is hooked on the three models the monitor derives from rather than called from the services that write them — the state machine, the signal ingestor, the classify endpoint and the seeder all reach the same tables and none of them needs to know a UI channel exists, mirroring how `CollectionBroadcaster` works for synced collections. Nudges carry no data: the payload is a derived aggregate, not a row, so recomputing it per broadcast would do that work for every station whether or not anyone had it open. Bursts are coalesced into one fetch (a busy line emits several nudges a second), every re-subscribe re-fetches so a dropped socket can't lose changes, telemetry is filtered out as the highest-frequency signal that changes nothing on screen, and a slow 30 s interval remains as a safety net for a socket that dies without saying so.
  - **Every stop has to be explained.** When a machine stops on its own, the placeholder reason it gets keeps the OEE arithmetic honest but says nothing about *why* — so those stops are now flagged and drawn in alarm red with a blinking **?**. Clicking one opens the cause picker (the existing `downtime_reasons`, grouped planned / unplanned / changeover), and choosing a cause records who decided and when. A classified stop turns deep red and wears its reason. The header keeps a running count of what is still unexplained, and **Escalate** raises an issue against the work order the station was running.
  - **Reduced speed is a state the machine never reports.** A RUNNING stretch producing below its station's nameplate rate is now shown as a speed loss in its own colour, derived by comparing the counter feed against the rate minute by minute and merging the result into runs. This is what turns "the machine was on for eight hours" into an honest performance figure.
  - **Analysis tab** on the same snapshot — OEE and its three factors, downtime Pareto by cause, a time-loss waterfall from elapsed shift time down to effective run time, and good/scrap/produced. It regroups the numbers the live view is already showing rather than re-querying, so the two can't disagree.
  - Also on the page: current and previous batches with lot, scrap and progress; a rolling pcs/min (or OEE) chart over the last 56 minutes; and event balloons on the timeline built from real records — batches starting and finishing, issues raised, QC checks, and notes left when a stop was classified.
  - Reachable by **Supervisor and Admin** through a new `tab:shift_monitor` access tab, so it can be granted or revoked from **Settings → Access** like every other area.
  - Also corrected during review: overnight shifts resolved against the wrong weekday (a Friday night went unrecognised after midnight, and an unscheduled Sunday night resolved as live); a counter pulse landing exactly on a shift boundary was counted in both shifts and in neither hour row; one stop crossing an hour was reported as several things to classify; Performance was a step function of the speed threshold (a line holding 84% of rate read 0%) and is now output against expected output; escalating a stop could file the issue against an order that finished weeks ago; a rolled-back transaction could permanently silence a station's live push; and overlapping machine-state rows could silently multiply every hourly target.
  - New: `production_downtimes.needs_reason` / `classified_at` / `classified_by_id`, `workstations.ideal_rate_per_hour` (nameplate pcs/hour — a station without one shows no target and never reports a speed loss, rather than guessing), design tokens `--om-track` / `--om-deep` / `--om-planned`, and `ShiftMonitorDemoSeeder` for a shift's worth of demo machine data.
- **Partial consumption, returns to stock & material reclassification** *([#99](https://github.com/Mes-Open/OpenMes/issues/99))* — the shop floor rarely uses exactly what was issued, so a work order's pulled materials can now be reconciled against reality, every change booked to the stock-movement ledger. **Declare actual (partial) consumption** per material — recording what was really used leaves the over-issued surplus to be handed back. **Return unused quantity to stock** at any point before completion: the return raises on-hand, releases the reservation and restores the picked lots, and — critically — shrinks the allocation so batch completion never returns the same quantity twice. **Reclassify material** either between **classes** (regrade a quantity from one material to another, booking a correlated pair of movements) or by **lot status** (release / quarantine / reject — a rejected lot's remaining quantity is scrapped out of stock). Available on the admin work-order page (a **Materials reconciliation** panel) and over the API (`/api/v1/material-allocations/{id}/consume` & `/return`, `/api/v1/material-reclassifications/class`, `/api/v1/material-lots/{id}/reclassify-status`); reclassification is gated to Supervisor/Admin. A new append-only `material_reclassifications` audit table correlates the movement legs. All quantities/columns are additive — existing consumption at batch completion is unchanged.
- **Controlled production stops and work-order change requests** *([#182](https://github.com/Mes-Open/OpenMes/issues/182))* — pause a running order, change what it builds under review, and resume on the new configuration **without ever overwriting what the shop floor already did**.
  - **A stop is a record, not just a status.** `POST /api/v1/work-orders/{id}/stop` captures a **typed reason** (`OPERATIONAL`, `MATERIAL_SHORTAGE`, `MACHINE_FAILURE`, `QUALITY_HOLD`, `ENGINEERING_CHANGE`, `OTHER`), who stopped production and when, and a **photograph of the state at that moment**: produced quantity, active/completed batches, in-progress steps, allocated and consumed material, and the configuration version in force. Only **one stop is open at a time**, so downtime totals can't double-count. Supplying a downtime reason also opens a **linked `production_downtimes` record** — a stop and a downtime stay separate concepts (why production stopped vs. how long a resource was idle), linked rather than merged, and closed together on resume. Duration is materialised on resume for reporting and reported as a **running total** while the stop is still open.
  - **A new `CHANGE_HOLD` status.** A stop raised with `requires_change` puts the order on **CHANGE_HOLD** instead of PAUSED — the board distinguishes "back after the break" from "nobody may build this until a change is approved" — and **resume is refused** until an approved change request has actually been **applied**. Plain pause/resume is untouched: an order paused the old way still resumes on an empty request body, with no change request and no stop record.
  - **Changes go through review, not through the edit form.** `POST /work-orders/{id}/change-requests` raises a **`CR/YYYY/NNNN`** request carrying a title, reason, the **proposed fields** and the **disposition** of partially produced items and material. Only an allowlist may be proposed — **product revision, planned quantity, line, BOM selection, due date, description, production notes** — anything else is refused. The lifecycle is deliberately narrow (**DRAFT → SUBMITTED → APPROVED → APPLIED**, or REJECTED / CANCELLED): only a draft can be edited, only a submitted request approved, only an approved one applied, and rejection needs a written reason. Nothing is ever deleted; a withdrawn request is CANCELLED and stays readable.
  - **Impact analysis before anyone approves.** Every request carries the picture the approver saw — produced vs. remaining quantity, completed/active/pending batches, completed vs. not-yet-started steps, allocated and consumed material, the **revision change**, the **engineering documents being replaced** — plus **warnings** where the proposal conflicts with completed work. `GET /work-order-change-requests/{id}/impact` recomputes it live for the review screen.
  - **Applying appends a version; it never rewrites one.** An approved change may only be applied to a **stopped** order. Applying freezes the **before-state** as a diff, rebuilds the configuration and writes it as the **next `work_order_snapshots` version** — version 1 is what the order was released with, and every earlier version stays readable exactly as the shop floor received it. New batches are stamped with the version they were generated from, so **production before and after a change stays distinguishable** and revisions stay traceable per batch. The **remaining material requirements** are recalculated onto the record; existing allocations and consumption are left alone. Quantity cannot be set below what was already produced, and `IMMEDIATE` is **refused once anything has been executed** (use `NEXT_BATCH` or `REMAINING_QUANTITY`) — only batches with no started step are ever regenerated.
  - **In the admin panel.** The work-order page gains a **Stop production** action (typed reason, affected batch, optional linked downtime, and the "a configuration change is required" tick that commits the order to review), a **Request change** action that proposes only the fields you tick, a **stop history** with durations and the produced quantity at each stop, and a list of the order's change requests. An order on `CHANGE_HOLD` shows a banner and a **disabled Resume** until a change has been applied — then Resume carries it automatically. A dedicated **change-review page** lays out the field-by-field diff, the **live impact analysis** (quantities, batches, steps, material, revision change, replaced documents, conflicts with completed work, recalculated remaining requirements) and the Approve / Reject / Apply controls the current user is actually allowed to use. `CHANGE_HOLD` renders as a real status everywhere it can appear — work-order lists, supervisor screens, the dashboard and the schedule planner — and **every** resume path (API, admin, supervisor) goes through the same service, so no screen can flip the status while leaving a production stop open.
  - **Approving is a separate right.** A new **`approve work order changes`** permission gates approve/reject/apply, held by Admin and Supervisor, so a plant can let a planner raise a change while only a reviewer signs it off. Ten REST endpoints (stop, stops, change-requests CRUD, submit/approve/reject/cancel/apply/impact) plus the extended `resume`; new `work_order_snapshots`, `work_order_change_requests` and `work_order_stops` tables, `work_orders.snapshot_version` and `batches.snapshot_version` (both backfilled to 1), `App\Services\WorkOrder\{WorkOrderStopService, ChangeRequestService, WorkOrderSnapshotService}`, and `work_order_stops` / `work_order_change_requests` live-sync shapes.
- **Step workstation types, ISA-95 standard/actual times & pool dispatch** *([#52](https://github.com/Mes-Open/OpenMes/issues/52))* — process steps can now carry an ISA-95 **Equipment Class** (workstation type) and **standard times** (setup + run-per-unit) alongside the existing estimate, so ERP BOM operations map cleanly onto OpenMES. Admins set these on the template step editor. When a work order is created the fields are frozen onto its batch steps, and the work-order view exposes a computed **standard production total** (`Σ setup + run × qty`). A **supervisor** can now **assign a specific workstation** to a pending step that only carries a type (pool dispatch) — validated to the required type; once assigned, the existing workstation-routing guard enforces access. At completion, steps with standard times prompt the **operator** to confirm **actual** setup/run/elapsed times (ISA-95 L3), stored separately from the system-recorded wall-clock value for planned-vs-actual reporting. All columns are nullable — existing workflows are unaffected.
- **Engineering CAD documents** *([#179](https://github.com/Mes-Open/OpenMes/issues/179))* — attach engineering drawings and CAD files to the parts, products and processes they belong to, so the shop floor always works from the right revision.
  - **Attach where it matters.** Link files to a **material, product type, product revision, subassembly, or process template/step**. Supported formats: native & neutral CAD (**STEP / IGES**), **eDrawings** (`.eprt` / `.easm` / `.edrw`), **PDF** drawings, **images**, and self-contained **interactive-HTML** packages. Every file is stored on private storage with a **SHA-256 checksum**; the 100 MB size cap and the allowed formats are configurable.
  - **Revisions with real traceability.** Documents move through a **Draft → Released → Obsolete** lifecycle, and a released document is **immutable**. When a work order is created, the documents released at that moment are **frozen onto it** — publishing a newer revision later never rewrites what a past order was built against.
  - **Inspect interactive 3D/HTML packages safely in the browser.** Interactive packages open in a **sandboxed viewer** served over short-lived **signed URLs**, isolated from the app (its own strict Content-Security-Policy, no cookies, no outbound network). Uploaded archives are validated and extracted with **zip-slip and file-type protection**, and a bad archive is rejected cleanly.
  - **Right where you already work.** An **Engineering documents** panel now lives on the **Material, Product type, Product revision, Subassembly and Process template** detail pages, and on each **process step** (behind a per-step toggle). A complete assembly keeps its documents on its product type / product revision. Authorized users get upload, download and lifecycle controls; everyone else sees a read-only list.
  - **On the shop floor.** Operators see the engineering documents **frozen onto their work order** directly in the operator screen — download the native file, or open an interactive package in the sandboxed viewer — without a CAD application on the terminal.
  - Access is permission-gated (**view** vs **manage engineering documents**), documents are **soft-deletable** with full audit + Trash, and the feature ships with backend and frontend test coverage.
- **Create a work order without leaving the list** *(UI)*: **"+ New Work Order"** on **Admin → Work Orders** now opens the create form in a **modal** instead of navigating away, so you keep your filters, page and selection — and the new order simply live-syncs into the table behind it. It renders `WorkOrderForm`, the *same* component the standalone create page and the planner's "+ New order" already use, so the three can't drift apart: a field added to `woFields` appears in all of them. The standalone **`/admin/work-orders/create` route is unchanged** and still works for deep links and bookmarks. `ResourceTable` gained an `onCreate` prop for this (pass it alongside `createHref` and the button opens the modal while the route stays reachable), and the shared `Modal` now caps itself to the viewport and scrolls only its body, so a long form keeps its header and actions in reach. The list controller and the create page share one `createFormOptions()` helper for the picker data.
- **202 untranslated UI strings filled in** *(i18n)*: an audit of every literal `__()` call across the React pages and PHP backend (2571 keys) found **202 that had no catalog entry at all**, so they rendered English regardless of locale — concentrated in the operator work-order detail (35), the process-template editor (16), the user form (9) and the CSV import wizard (15). All 202 are now in **both** `lang/en.json` and `lang/pl.json` with Polish translations, keeping the two catalogs at parity (5207 keys each); placeholder tokens (`:count`, `:name`, …) were checked to survive translation. The ~38 remaining entries whose Polish equals the English are deliberate — protocol and unit names that don't translate (Modbus, OPC UA, EAN, PIN, PDF, Port, Host, Pareto).
- **Column filters on the report and detail lists that were missing them** *(UI)*: `ResourceTable` declares "every column is filterable by default", but `DataTable` — which a page can render directly, without that wrapper — defaults the other way, with filters opt-in per column. Nothing but the dev gallery had opted in, so **every directly-rendered table shipped without a filter row**, the OEE report among them. Thirteen tables across eleven full-grid pages (OEE report & detail, custom fields, non-conformance, net requirements, production anomalies, Trash, inspections, MQTT connections, packaging admin & station, shift handover) now filter per column, with the control picked from the column's own data as everywhere else. Short detail tables (dashboards, `…/Show` panels, the operator queue) are deliberately left alone — a filter row over three rows is noise.
- **Untranslated table chrome** *(i18n)*: 26 label props across 14 pages were **hardcoded English literals** passed straight to `DataTable` (`searchPlaceholder="Search records…"`, `columnsLabel="Columns"`, `emptyLabel="No areas defined yet."`), so they bypassed the translation catalogs entirely and rendered English inside an otherwise Polish page — a class the earlier `__()` audit could not see, because it looks for *keys* and these strings were never wrapped at all. Generic ones are gone in favour of the shared bundle; the page-specific empty states kept their wording and are now wrapped (7 of the 10 already had translations sitting unused in the catalogs). Both conventions now live in one place — `resources/js/components/AppDataTable.jsx`, which applies the translated chrome and the filter defaults for any table fed from `usePage().props`, over shared helpers in `resources/js/lib/tableLabels.js` that `ResourceTable` also consumes. A page imports one component instead of remembering two steps, so a new call site can't ship English chrome or a missing filter row.
- **Sidebar runs on the shared icon set** *(UI)*: every nav entry now carries a Lucide glyph — 12 group headers, 73 child entries (which previously showed an anonymous dot), plus the chrome (menu, search, help, collapse, theme, logout). A `lucide` field on the nav config takes precedence over the legacy hand-drawn path map, and an `ICON_LUCIDE` lookup covers entries that only had a legacy key, so `AppLayout` no longer renders a single inline `<svg>`.
- **"New record" buttons use a real plus icon** *(UI/i18n)*: the `+` was a literal character baked into 34 translated labels (`'+ New Work Order'`), so every catalog carried punctuation as part of its copy and a translator could reword it away. The button now renders a Lucide `plus` glyph and the labels lost their `+` across all five catalogs (128 stale keys removed). Three call sites were also passing `createLabel` as a raw unwrapped string — untranslated in any language — and are now wrapped. The header clock's hand-drawn SVG became Lucide `clock` too.
- **The progress meter reads values between its own steps** *(UI)*: eight bars can only land on eight values, so a work order at **1 / 3** rounded down to two lit bars (25%) and stayed there until 37% — the meter disagreed with the number printed under it. The bar the value falls *inside* is now filled by the remainder, so 1/3 lights two bars and two-thirds of the third. Work that has started but not yet earned a visible sliver still gets a minimum one: an untouched meter means "nobody has begun", which is a different fact from "3 of 5000 produced". Both twins.
- **Row menu actions carry their icons** *(UI)*: the overflow menu's entries were text-only while the same verbs showed a glyph in the action rail. They now share one mapping, so Pause is the same shape wherever it appears, and the Score column — zero on every row until priority rules are configured — starts hidden rather than spending width on a column of zeros.
- **Work-order status badges rebuilt on one palette rule** *(UI)*: the eight statuses spent green three times over — emerald for *In progress*, green for *Done*, and a green-ish accepted — so a list of running orders read, at a glance, as a list of finished ones. Green is now spent exactly once, on **Done**; *In progress* takes purple (active, with no success/warning convention to be misread as), *Accepted* blue (approved, not a result), *Paused* amber, *Blocked* red, *Rejected* a deeper red (a decision, not an obstacle), and *Cancelled* an outlined ghost chip — since *Pending* and *Cancelled* are both semantically grey, that one varies the treatment instead of inventing a ninth hue, and a hollow chip reads as "this row is inert". Every status keeps a distinct Lucide glyph (clock, thumbs-up, play, pause, triangle-alert, circle-check, ×, slash), so none of it rests on hue alone. A new shared **`StatusBadge`** in `@openmes/ui` (web + native twins) renders the chip from a generic `tone`, with a `StatusDot` companion for lists where most rows share one status and full chips would bury the exceptions; the work-order mapping lives in `admin/work-orders/fields.js` (`WO_STATUS_META`), replacing the old raw-Tailwind colour map. Adds one design token, `--om-rejected`, and mirrors the existing `--om-maint` purple into the TypeScript tokens so the native twins can reach it.
- **Work-order list scrolls instead of paging** *(UI)*: the pager sat directly under the new totals row — two footers arguing about which one ends the table. `DataTable` gained an `infinite` mode: rows are already in the browser (the list is a synced collection), so this is a growing render window rather than a fetch — it starts at the page size and adds another slice each time the end of the list scrolls into view, via an IntersectionObserver whose root follows the layout (the capped body in `fill` mode, the page otherwise). The summary row is now the table's bottom edge, and it inherited the row count the pager used to show — it takes the first summary cell without a total of its own. Narrowing the list resets the window, so a filter matching 12 rows doesn't render the 300 you had scrolled to. Opt-in per list (`infinite` on `ResourceTable`) and enabled on **Admin → Work Orders**, the reference list; every other list keeps its pager until it is redone.
- **One action per row, the rest behind a menu** *(UI)*: the work-order Actions column mixed two visual languages — icon-only Edit and Delete buttons that named themselves only on hover, either side of a black-filled **Complete**. The black read as "the most important thing on this screen" on every in-progress row, competing with the page's own *New Work Order* button, and hover labels say nothing at all on a shop-floor tablet. The column now shows **the one action the row is waiting for**, labelled, as a bordered secondary button — *Accept* when pending, *Complete* when running, *Resume* when paused, *Reopen* when terminal, nothing for accepted (that order starts on the floor) — with everything else, Open/Edit and the remaining transitions, behind a `⋯` menu. **Delete moved into that menu** behind a divider, in red with a word next to it: it had been sitting one misclick from Edit with no label. Both slots keep fixed widths so the controls line up down the column whatever each row allows. `ResourceTable`'s action rail learned to render a menu slot, and `ActionMenu` now portals its card (like `Dropdown` and `DatePicker` already did) — an `absolute` menu opened from a table row was clipped by the scroll container it lived in; `useAnchoredPopover` gained `estWidth` so a narrow trigger with a wide card clamps to the viewport on its first frame instead of hanging off the edge.
- **Totals row under the list** *(UI)*: `DataTable` gained an opt-in summary footer — a column declares `summary: 'sum' | 'avg' | fn(rows)` and its aggregate appears in a row pinned to the bottom of the scroll body, the way the header is pinned to the top. On work orders it totals **produced / planned** (both, since either alone isn't the shop's progress) and **batches**, with packed qty summing and unit price averaging when those columns are switched on — a sum of per-unit rates would be a meaningless number. Aggregates run over the **filtered** rows, not the page: a total that changed as you paged would be describing the pager rather than the data, while filtering is a question the reader asked and the footer answers it for the whole result set.
- **"Prio" column reads "Priority"** *(UI/i18n)*: the abbreviation saved a few pixels in a header that had room, and the full word was already in every catalog.
- **Every work-order field is available as a column** *(UI)*: the list showed 11 of the 36 columns on `work_orders`, and the other 25 had no way to be seen short of opening each order. All 19 display-worthy ones are now in the **Columns** menu — customer order no, description, revision, unit price, counting source, packed qty, planned start/end, end date, completed, updated, shift & end shift, week/month/year, line status, customer-totals-counted, and custom fields rendered as a count with the raw value on hover. **All start switched off**, so the default list is unchanged; `DataTable` gained a `meta.hidden` flag (read once on mount, so a reader's own toggling always wins) and `ResourceTable` passes it through as `hidden`. Twelve of the fields also had to be added to the `work_orders_all` sync shape — a column the collection doesn't send can never be shown, whatever the menu says. Infrastructure columns (`tenant_id`, `deleted_at`, `deleted_by_id`) stay out, and so do the two JSON blobs — the frozen routing averages ~2KB per order and `work_orders_all` also feeds the alerts list, the supervisor list and the planner, so every subscriber would carry it on every delta to render a key count in a hidden column.
- **Produced quantity shows a progress meter** *(UI)*: the Produced column on the work-order lists now carries an eight-segment bar above the count, filled against the planned quantity. The colour is the *state*, not the position — every filled segment shares one colour, warm early, amber past the midpoint, green at the finish — so the hue means something at a glance instead of reading as a rainbow. The count stays: "0 / 186" is a different thing to know than "not started". New shared **`SegmentedProgress`** in `@openmes/ui` with web and native twins.
- **Half-filled create forms survive a stray click** *(UI)*: closing the "New work order" or "New customer" modal — including by clicking the scrim — discarded everything typed into it, because the modal unmounted its children. Those two modals now keep their form mounted (hidden) after first open, so reopening returns you to what you were typing; the form is reset only after a successful create, so a saved record never lingers in the next one. Opt-in per modal (`keepMounted`), deliberately: the per-row modals reuse a single instance across rows, where retained state would carry one record's input onto another. The modal's close **×** is also a real Lucide glyph now, in the danger tone.

- **Routing steps render as a stepper** *(UI)*: a batch's steps were six unrelated rows, each with its own numbered pip — nothing said they were a *sequence*. They now draw as a vertical stepper: a connector runs between the indicators, coloured by the step it leaves, so the work behind you is visible at a glance. Ticks replace the ordinal on completed steps and durations align in their own column instead of wrapping under each name. New shared **`Stepper`** in `@openmes/ui` with web and native twins, used by both the admin and supervisor work-order detail pages. Written against our tokens rather than lifted from a component kit — those build on their own primitives and ship a compound API for wizards you click through, and a routing is a read-only record of what happened.
- **Every page shows its trail in the header** *(UI)*: breadcrumbs had reached the list pages only — the other ~180 screens either printed a heading inside the content area or showed nothing, and the work-order detail page hand-rolled its own `<nav>` under a header bar that was already reserving room for one. The trail is now **derived from the sidebar nav**: the menu already knows where every route lives, so a page can't disagree with the thing that got you there, and moving an entry in the nav moves its breadcrumb with it. Verified across all 64 admin routes plus the packaging, logistics and inspection screens — including create/edit sub-pages, which inherit their parent's trail. A page that knows something the menu can't (which record you opened) still renders `PageTitle` and takes precedence; `ResourceTable` now inherits the nav's ancestors instead of each list restating them. Matching resolves on the prefixes that actually matched — a group lists every child's path, so scoring the whole array let a section outrank the child it matched through — and repeated labels are collapsed, since the nav legitimately nests a landing page inside a section of the same name.
- **Breadcrumbs in the app header** *(UI)*: list pages show their position as a trail (`Panel / Zlecenia`) instead of a bare heading, rendered by a new shared **`Breadcrumbs`** component in `@openmes/ui` with web and native twins. The last entry is the current page and never a link (`aria-current="page"`), separators are decorative, and the web twin takes a `linkAs` prop so the design system stays router-agnostic while the app hands it Inertia's `Link`. `ResourceTable` takes a `breadcrumbs` prop listing ancestors only — the page title is appended as the current entry. **Admin → Work Orders is the reference implementation**; the remaining pages follow later.
- **List pages gained a row of vertical space** *(UI)*: the page heading and its "new record" button had a bar of their own above the list. The heading now portals into a slot in the app header — sharing that bar with the clock on desktop, sitting beside the logo below `lg` — and the button moved into the search/columns bar, right-aligned. That bar is boxed in the same hairline card as the table below it, and the column menu leads with a Lucide `columns-3` glyph. New `components/PageTitle.jsx` renders into every `[data-page-title-slot]`, so CSS picks the visible one per breakpoint and a layout without a slot still falls back to an inline heading; `DataTable` gained `toolbarStart`/`toolbarEnd`, and `Dropdown` a `leftIcon` prop.
- **Cell borders on list tables** *(UI)*: rows were separated horizontally but columns ran together, so on a wide list it was hard to tell which value belonged to which column. Every cell now carries a vertical rule in the same `om-line2` token the row separators use — continuous through the header, the filter row and the body — with the last column left clean so it doesn't double against the card's own border. Free of alignment artefacts because the table already moved to the separated-borders model, where each cell draws its own edges.
- **Shared icon set (Lucide)** *(UI)*: icons were hand-inlined `<svg>` across ~70 files, with the paths copied out of the legacy Blade tables into a private `ICON_PATH` map — no shared vocabulary between web and native, and no way to restyle a glyph in one place. `@openmes/ui` now exposes an **`Icon`** component in the same web/native twin pattern as `DatePicker`/`Dropdown`: the web twin renders `lucide-react`, the native twin `lucide-react-native` (through the `react-native-svg` the app already had), so `<Icon name="trash-2" />` works on both. Colour comes from `currentColor` so dark mode needs no per-icon branching, and the glyph is `aria-hidden` unless given its own label, keeping icon-only buttons from being announced twice. Lucide's 24px grid and stroke-2 default match the icons it replaces, so nothing rescaled. The work-order/admin list action rail is converted as the first consumer; the remaining inline `<svg>` call sites still work and can move over incrementally.
- **Create a customer without leaving the list** *(UI)*: **"+ New Customer"** on **Admin → Customers** now opens the create form in a **modal** instead of navigating away, matching the work-order list — filters, paging and scroll survive, and the new row live-syncs into the table behind it. It renders the same `customerFields()` config the standalone page uses (with the blank-customer defaults now shared as `CUSTOMER_INITIAL`, so the two can't drift), and posts the same `stay` flag the planner's new-order modal uses, which the controller answers with `back()`. The **`/admin/customers/create` route is unchanged** and still redirects to the list, so deep links and bookmarks keep working.
- **Clear-filters control carries an icon** *(UI)*: the toolbar's "Clear filters" link now leads with the same **×** glyph the selection bar clears with, so "drop this state" reads the same wherever it appears, and picks up a hover surface and an `aria-label`/`title` to match.
- **List tables fill the screen** *(UI)*: a list's scroll body now grows into whatever vertical space is left below it, so the table ends at the bottom of the viewport instead of stopping short and leaving a dead band under the pager — several more rows per screen at no cost. The height is **measured** (`DataTable`'s `bodyMaxHeight="fill"`, the new `ResourceTable` default) rather than guessed with a `calc(100vh - Xpx)` constant, because what sits above the body differs per page (subtitle, filter row, selection toolbar) and one constant is wrong on most of them; it re-measures on window resize and on layout changes via a `ResizeObserver`. It stops at the scroll container's **content** edge rather than its border box — sizing into the container's bottom padding pushed the page past its own scroll height and raised a second scrollbar beside the table's own — and backs off entirely when there isn't room worth capping (a report page with charts stacked above the table), so a nested scrollbar never appears inside a page that has to scroll anyway. A page can still pass an explicit CSS length to cap the body at something fixed.
- **Bulk status changes on the work-order list** *(UI)*: the **Admin → Work Orders** list gains **row-selection checkboxes** and a selection toolbar that can **accept or cancel every selected order in one request** (`POST /admin/work-orders/bulk`), instead of clicking through them one at a time. A selection spanning **mixed statuses is expected, not an error**: orders the action is illegal for (accepting something already DONE) are **skipped rather than failing the batch**, and the result reports how many were skipped. The whole batch runs in **one transaction**, and orders are updated individually rather than by a mass `UPDATE` so model events still fire — priority re-scoring and the live sync that pushes each changed row to the browser both hang off them. The endpoint accepts all six transitions (accept / reject / pause / resume / cancel / reopen) and is validated by a Form Request (known action, 1–500 existing, non-deleted ids); the list currently surfaces accept and cancel. The status-transition rules that used to be copy-pasted across the six single-order controller methods now live in **one table** that bulk and single actions share, so the two cannot drift.

### Fixed
- **The web and mobile planners shared one copy of their scheduling maths** *(refactor)*: the mobile planner shipped a 539-line TypeScript port of the web planner's `helpers.js` — 17 functions with the same names, signatures and bodies, plus the row shapes they work on. Its own header warned that letting the two drift would put "the same order in different cells on tablet and desktop", which is exactly what a copy guarantees eventually. Both now import `@openmes/ui/planner`: one implementation of the day/shift placement, staircase chaining, lane packing and line-load rules, with `PlannerOrder`/`PlannerPlacement` living beside the code that consumes them. The web helpers drop 289 → 82 lines and the mobile ones 539 → 186, each keeping only what is genuinely platform-specific (CSS-variable tokens on web; connector geometry and column snapping on mobile). Verified by fingerprinting every rendered block's position across the weekly and daily boards before and after — byte-identical.
- **Eleven synced collections never broadcast their changes** *(live sync)*: `customers`, `product_revisions`, `priority_rules`, `scrap_reasons`, `quality_control_triggers`, `quality_control_tasks_due`, `issue_actions`, `webhooks`, `webhook_deliveries` and `workstation_devices` were declared in `ShapeRegistry` — so their lists loaded an initial snapshot — but were missing from `CollectionBroadcaster`'s model map, which is what registers the create/update/delete listeners. Their rows therefore only ever changed on a page reload: creating a customer left the list looking empty until you refreshed. All are now mapped (the task collection with the membership test its `where` clause implies, so a row leaving `due`/`in_progress` broadcasts as a delete). Caught while adding the customer modal — the new row not appearing was the symptom.
- **`WorkOrderScheduled` only fired from the planner** *(module hooks)*: the hook was dispatched from `SchedulePlannerService`, so a placement written anywhere else — the admin work-order edit form, the ERP import — never fired it, and a module listening for "this order moved" silently missed those. It now dispatches from `WorkOrderEventObserver` when a write touches any of the new `WorkOrder::PLACEMENT_FIELDS`, matching how every other work-order domain event is raised ("from the model lifecycle so they fire on EVERY save path without each caller remembering to"). Two things come free: the observer's guarded `fire()` means a throwing module listener can no longer break a planner drag — previously the one write path without that protection — and the placement field list is now shared with the planner's undo snapshot instead of being spelled out twice.
- **Planner board queried the same rows twice** *(performance)*: `board()` loaded the active lines once for the line filter and again for the full list — identical result sets on the default unfiltered board. It loads once and filters in PHP. The undo-log snapshot also re-queried a work order's extra placements on every call and after every `fresh()`; it now reuses the loaded relation, taking a few queries out of each planner drag.
- **Scrolled rows tore through the sticky table header** *(UI)*: on any list, scrolling the table intermittently showed row content through the header and filter rows. Two causes, both from painting the table at the *row* level under `border-collapse: collapse`. The backgrounds sat on the `<tr>` while the `<th>`/`<td>` cells were transparent, so the sticky header had nothing opaque of its own to paint; and collapsed borders force the whole table onto the main-thread paint path, so the sticky `<thead>` lagged compositor-driven scrolling and the rows underneath tore through it mid-scroll. The table now uses the **separated** borders model (`border-separate`, zero spacing) with backgrounds and separators on the **cells** — `tr` borders are ignored in that model, so the row separator moved to the cells via `[&>td]:border-b`, keeping the last row flush. Verified by capturing the header band across ten mid-scroll frames: byte size went from a 1400-byte spread (bleed frames) to a 12-byte one.
- **Warehouse management + ERP master-data and stock sync** *([#212](https://github.com/orgs/Mes-Open/discussions/212))* — the two halves of "stop retyping what the ERP already knows": warehousing inside OpenMES, and an ERP-agnostic API to keep it in step with the ERP.
  - **Warehouses and stock on hand.** A new **Warehouses** area (optional module — **Settings → Modules → "Warehouses"**) manages named stock locations, each typed as **raw materials**, **finished goods** or **mixed**, with an optional **ERP code** so both sides can match documents up, and a **default per kind** used whenever an import or a generated document names no warehouse. A **Stock On Hand** page shows live balances per (warehouse, item), where a material's warehouse **total** and its **per-lot breakdown** are separate rows — so a lot-tracked material reads correctly without summing anything twice.
  - **Material releases and product receipts.** Warehouse documents (`material_issue`, `material_receipt`, `product_receipt`, `product_issue`) carry positive line quantities and take their sign from the type. **Completing a work order generates the paperwork it implies** — a release for what it consumed (from the **actual recorded lot consumption** when the shop floor booked it, otherwise from the order's **BOM × produced quantity**, scrap included) and a receipt for what it produced. Generation is **idempotent** and always produces **drafts**: nothing moves stock until someone posts it. **Posting** is the single path that moves stock — it updates the per-warehouse balance, the global `materials.stock_quantity` and the **`stock_movements` ledger** (now carrying `warehouse_id`), and follows the lot's remaining quantity and status. **Cancelling a posted document reverses all of it** as a second booked movement, so a mis-posted release is undone without hand-editing balances, and the system-wide **"block negative stock"** setting is honoured. Documents are soft-deletable with audit + Trash; a posted document must be cancelled before it can be deleted. Automatic generation can be switched off (`WAREHOUSE_AUTO_DOCUMENTS=false`) and does nothing at all when the module is off or no warehouse exists — existing installs are unaffected either way.
  - **ERP master data — products, materials, lots, recipes.** New endpoints under the existing `/api/v1/erp/*` tree (scope **`erp:masterdata:write`**): `POST /erp/products/import`, `/erp/materials/import`, `/erp/material-lots/import`, `/erp/boms/import`. Because ERPs keep finished products **and** raw materials in one item table told apart by a classification code (Pantheon's `acClassif`), the product and material imports accept an **`only_categories` allowlist** — send the whole item dump and let OpenMES filter it (case-insensitive; filtered rows report as `skipped`, not as errors). Product types gain **`category`**, **`external_code`** and **`external_system`** columns. Lot import carries **available quantities** and **replaces** them rather than adding, so a nightly re-sync converges instead of inflating stock. Recipe import takes component quantities **per one unit** of finished product (exactly how ERPs store them, and what `bom_items.quantity_per_unit` means) and in the default `replace` mode makes the payload the template's complete component list, so components the ERP dropped are removed; a recipe with one unknown material is reported as a single failed row and applied **not at all**.
  - **ERP stock sync, both directions.** `POST /erp/stock/import` (**`erp:stock:write`**) takes a balance snapshot per (warehouse, item) — warehouses resolve by `code` **or** `erp_code` — and `GET /erp/stock` (**`erp:stock:read`**) hands OpenMES's own view back for reconciliation. Anything that sets balances from outside **re-derives the global per-material quantity** and books the difference as an audited `adjustment`, so allocation, MRP and the shortage reports never see an unexplained jump — and the two views of the same stock cannot drift apart. `GET /erp/stock-documents?unsynced_only=1` (**`erp:stock:read`**) is the backlog of posted documents the ERP has not booked yet; `POST /erp/stock-documents/{id}/ack` (**`erp:stock:write`**) records the ERP's own document number and takes it off that backlog. Both are cursor-paginated with `since` for incremental polling, and every row stays tenant-isolated through the API key.
  - Every import answers with the same **per-row report** the work-order importer established (`imported` / `updated` / `skipped` / `errors[{row, field, message}]`, `207` when some rows failed, `422` only for a malformed payload) — one stale code never fails a batch. New `warehouses`, `warehouse_stocks`, `stock_documents` and `stock_document_lines` tables, `App\Services\Warehouse\*` (`StockDocumentService`, `WorkOrderStockDocumentService`, `MaterialStockReconciler`), `App\Services\Erp\*` importers, three new `ApiScope` cases, and `warehouses` / `warehouse_stocks` / `stock_documents` live-sync shapes. **The vendor-specific connector (Pantheon/PAWS, SAP, …) that maps an ERP's own tables onto this contract stays a per-client integration** — what ships here are the open building blocks it targets. Full API reference in [`docs/API_DOCUMENTATION.md`](docs/API_DOCUMENTATION.md#erp-integration-api); the deployment runbook (rollout order, opening-stock load, acceptance test, rollback) is [`docs/warehouse-erp-rollout.md`](docs/warehouse-erp-rollout.md).

### Added
- **The plant timezone is chosen in the install wizard** — step 1 (*Basic Configuration*) now asks for it alongside the site name and URL, preselecting whatever the deployment already resolves to. The answer is stored in `system_settings` and **takes precedence over `APP_TIMEZONE`**, which is what makes it settable at all on Docker: compose sets that variable in every container, and a real environment variable overrides `.env`, so the value a user typed there was read and then silently ignored. Installs that never ran the wizard, and bare-metal deployments, keep using `APP_TIMEZONE` exactly as before. Changing it needs no compose edit and no restart.

### Fixed
- **A Docker install could not be set to the plant's timezone** — every rendered timestamp, report boundary and scheduled job stayed on **UTC**. `config/app.php` reads `APP_TIMEZONE`, but `docker-compose.yml` never passed it into the containers, so setting it in `.env` did nothing and the only workaround was editing an in-image env file. It is now passed to the app, the WebSocket server, the connectivity daemons and the queue worker (defaulting to `UTC`, so nothing changes for installs that never set it), and `.env.example` documents it. A plant in UTC+2 was reading shop-floor timestamps two hours behind reality.

- **Datalab Pantheon connector** *([#212](https://github.com/orgs/Mes-Open/discussions/212))* — connects OpenMES to **Datalab Pantheon** over its **PAWS** REST API, reading master data out of Pantheon's own views through the canonical ERP contract and pushing posted warehouse documents back as Pantheon **Move** documents. **Ships as a separate, optional install** from [`Mes-Open/openmes-pantheon`](https://github.com/Mes-Open/openmes-pantheon) — clone it into `backend/modules/Pantheon` and enable it under **Admin → Modules**. It is not part of core: an install without Pantheon carries no connector code, no migration, no schedule entry and no menu item, and core keeps no Pantheon vocabulary (view names, `acClassif` codes, document types, column mapping) of its own. What core provides are the **ERP-agnostic building blocks** the connector targets: the `/api/v1/erp/*` import services, the warehouse/stock-document model and the `integration_configs` row (`system_type = 'pantheon'`) whose `api_config` is an encrypted array.

## [0.19.0] - 2026-08-01

### Fixed
- **Module event hooks never fired (and new CRUD / scheduling hooks added)**: the module extension system defined nine domain events, but **seven were never dispatched** — a module listening for `WorkOrderCreated`, `WorkOrderUpdated`, `WorkOrderCompleted`, `BatchCreated`, `StepStarted`, `StepCompleted` or `UserAssignedToLine` would silently never run (only `WorkstationStateChanged` and `MachineMessageReceived` actually fired; outbound webhooks use a separate `WebhookDispatcher` path). These are now wired to the model lifecycle so they fire on **every** save path (admin UI, CSV import, ERP API, services): `WorkOrder` gets a `WorkOrderEventObserver` (created/updated, plus `WorkOrderCompleted` on the first transition into `DONE`), `Batch` dispatches `BatchCreated` via `$dispatchesEvents`, and `BatchStep` gets a `BatchStepEventObserver` (`StepStarted`/`StepCompleted` on status transitions). Two new hooks broaden coverage: a **generic CRUD hook** `Resource\ResourceChanged($model, $action)` — one wildcard Eloquent listener re-dispatches it for every curated resource (`SoftDeleteRegistry::MODELS`: work orders, customers, materials, lines, … on `created`/`updated`/`deleted`), so a module can react to any resource save without wiring each model; and `Schedule\WorkOrderScheduled($workOrder, $changes)` fired from the planner when a work order is assigned, moved, resized or unassigned. The typed events remain for a specific entity; `ResourceChanged` is the "any resource" catch-all. `ExampleShowcase` demonstrates both new hooks.
- **Module menu hooks stopped appearing after the React migration**: modules extend the navigation by calling `MenuRegistry::addItem()` / `addGroup()` / `addGroupItem()` in their service provider (the PrestaShop-style "hook a tab into the menu" mechanism). The old Blade sidebar read that registry directly via `View::share('menuRegistry')`, but when the sidebar moved to React/Inertia (`resources/js/layouts/adminNav.js`) nothing consumed it anymore — so an enabled module could register a menu item or a whole dropdown and **it silently rendered nowhere** in the SPA. `MenuRegistry` is now bridged to the frontend as the **`moduleNav`** Inertia prop (`HandleInertiaRequests`), and `AppLayout` merges those entries into the sidebar: items inject into the matching built-in dropdown (`orders` / `production` / `structure` / `hr` / `maintenance` / `admin`, the last aliased to the React `adminGroup`), and custom groups render as their own top-level dropdowns. Module pages are legacy server-rendered, so their links do a **full navigation** (not an Inertia visit, which would fetch JSON and fail) and also surface in the menu search. Only **enabled** modules populate the registry (their providers boot via `ModuleManager::loadEnabled`), so the bridge is self-gating. **`WidgetRegistry` (dashboard widget hooks) is bridged the same way**: its Blade-view contract — dead since the Blade dashboard was deleted — is replaced with **structured widget data** (`title` / `metric` / `body` / `href`, no raw HTML), surfaced as the **`moduleWidgets`** Inertia prop (`DashboardController`) and rendered by the React dashboard as standard cards across the `kpi` / `main` / `sidebar` zones (React escapes every field — consistent with the no-`dangerouslySetInnerHTML` rule). Shipped alongside a new reference module **`modules/ExampleShowcase`** (disabled by default) that exercises **every** extension point — all nine domain events (one handler method per hook), all three `MenuRegistry` APIs and all three `WidgetRegistry` zones — purely additively, as a copy-me starting point for real modules.
- **Deleting an already-removed record dumped a bare 404 instead of a message**: deleting an admin CRUD record that was already gone — soft-deleted in another tab, a stale list, or a double submit — hit route-model binding, which excludes soft-deleted rows, and returned a raw 404 with no feedback. A `DELETE` to `/admin/*` whose record no longer exists now bounces back to the list with an informational flash ("That item was already removed.") instead — the delete's intent is already satisfied. Handled centrally in `bootstrap/app.php` for **every** admin resource in one place; a normal single delete still shows "deleted successfully".

## [0.18.0] - 2026-07-25

### Added
- **ERP integration REST API — import work orders, export production & quality** *([#ERP](https://github.com/Mes-Open/OpenMes/issues))*: a standardized, ERP-agnostic REST surface under **`/api/v1/erp/*`** for synchronizing with external ERPs (SAP, Comarch, enova365, Microsoft Dynamics / Business Central). Ships as an **optional feature module** (**Settings → Modules → "ERP integration"**): switching it off **404s the whole ERP API and its key management**, exactly like the other optional modules — so an installation that doesn't integrate with an ERP carries no extra attack surface. (Installations that have already customized their enabled-modules set get it **off by default** until an admin enables it; fresh installs have it on.) **Import** (`POST /erp/work-orders/import`) bulk-creates/updates work orders from a canonical JSON payload — orders resolve their line and product type by code, a malformed payload is rejected wholesale (`422`) while a bad reference in one order does **not** fail the batch (a well-formed batch always returns a per-order report; `207` when some rows errored, each carrying `{row, field, message}`). It reuses the existing `WorkOrderImportService` (one create/validate path for CSV and ERP). **Export** (`GET /erp/production/completions`, `GET /erp/quality/issues`, `GET /erp/work-orders/{id}`) streams produced quantities + completion timestamps and non-conformance / issue reports back, **cursor-paginated** with a `since` filter for incremental polling. Authentication is by a new, **user-independent API key** (`X-Api-Key` or `Authorization: Bearer`) with **configurable per-endpoint scopes** (`erp:orders:import`, `erp:production:read`, `erp:quality:read`), an optional **IP allowlist** and **expiry**; only the SHA-256 hash of the secret is stored and the plaintext is shown **once** at creation. Keys are managed under **Admin → API keys** (`role:Admin`), rate limits are per-key (import throttled tighter than reads), and per-ERP field-mapping connectors are a documented follow-up. Because these requests are headless (no logged-in user), a new request-scoped **`TenantContext`** feeds the existing `TenantScope` / `HasTenant` so every ERP query stays correctly tenant-isolated (issues, which have no `tenant_id`, are isolated through their work order). New `api_keys` table (soft-deletable, partial-unique hash), `App\Models\ApiKey`, `App\Enums\ApiScope`, `App\Support\TenantContext`, `AuthenticateApiKey` + `EnsureApiScope` middleware, `ApiKeyController` and the `Api\V1\Erp\*` controllers/requests.
- **Pallet status, location & destination for logistics tracking** *([#101](https://github.com/Mes-Open/OpenMes/issues/101))*: a pallet now carries not just **where it is** but **where it should go**. Alongside the existing status (open / closed / shipped) and current **location**, pallets gain a **destination** and an **arrival stamp**, so logistics can tell an idle pallet from one that is **in transit** and one that has **reached its target**. The destination is **cleared on arrival**: moving a pallet onto its destination completes the run and stamps `arrived_at`, and moving on afterwards (or re-routing it) voids the stale arrival — so transit state is a property of the row, not a string comparison the UI has to redo. A new tablet-friendly **Pallet Logistics** view (Packaging → Pallet Logistics, `Operator`/`Supervisor`/`Admin`) lists every pallet live with **status, location, destination, transit state and arrival**, filterable by status and searchable by location/destination, plus a **"Set destination"** card that re-routes a pallet **without moving it** (or clears its target). The **Move Pallet** terminal gains an optional **new destination** field so a re-route can be booked with the move, and flags when the entered location will complete the pallet's assigned destination. **Destination changes share the existing append-only `pallet_movements` ledger** (new `from_destination` / `to_destination` columns), so one timeline answers who moved a pallet *and* who redirected it — a row whose from/to locations match reads as a re-route or an unassignment rather than a physical move, and a move landing on the pending destination reads as an arrival (an emptied destination on its own doesn't prove one — `pallets.arrived_at` is authoritative); the admin **Pallet Movements** history surfaces both. Every mutation goes through `PalletMovementService` under a row lock, so concurrent terminals can't interleave a stale "from" snapshot. Existing pallets are unaffected (both new columns are nullable, destination defaults to unset). New `pallets.destination` + `pallets.arrived_at` and `pallet_movements.from_destination` + `to_destination` columns, `PalletMovementService::assignDestination()`, `AssignPalletDestinationRequest`, `Pallet::isInTransit()`; `destination`/`arrived_at` added to the `pallets` Electric shape and the destination pair to `PalletMovementsRecentShape`.
- **Multi-level (hierarchical) BOMs** *([#178](https://github.com/Mes-Open/OpenMes/issues/178))*: a bill of materials can now contain **internally manufactured subassemblies**, not just purchased components, and requirement calculations **explode recursively through every level**. A material gains a **make-or-buy flag** (`materials.is_manufactured`) and a **producing process template** (`producing_process_template_id`); a BOM line pointing at such a material expands into that material's own BOM, to any depth. Quantities and scrap **compound down the tree** — `quantity_per_unit x parent requirement x (1 + scrap%)` at each level — so scrap on a subassembly correctly inflates demand for everything beneath it, and a component reached by several paths is summed into one line. **MRP** (`NetRequirementsService`) now plans against the exploded leaf materials instead of stopping at level one. **Circular references are rejected** at both entry points: adding/switching a BOM line that would make a template a component of itself (directly or through intermediates), and pointing a material's producing template at a template that already consumes it — each answered as a 422 with a translated message, plus a depth backstop so pre-existing bad data can't hang a request. **Fully backward compatible**: `bom_items` is unchanged, so existing single-level BOMs and API clients carry on working, and a BOM without manufactured components explodes to exactly the numbers the flat calculation produced (asserted in tests). New `App\Services\Material\BomExplosionService` (`tree()` for the nested structure, `leafRequirements()` for accumulated leaves); `Material::isExplodable()` plus `manufactured()`/`purchased()` scopes. UI tree view, REST endpoints for the hierarchy, work-order snapshotting of the structure and cross-level genealogy are follow-ups; this lands the model, the recursion and the safety rails.
- **Module selection at first-login onboarding (Lightweight / Advanced / Custom)**: the setup wizard now opens with a **"Choose your modules"** step so a new admin turns on only the feature areas they need instead of getting the full menu. Three one-click choices over the existing module system: **Lightweight** (core production tracking + the **Work-Order History** report only — recommended for small shops), **Advanced** (adds reporting, materials & tracing, product engineering, companies, quality, maintenance, connectivity and packaging — the shop-floor operations set), or **Custom** (tick exactly which optional modules to enable). Core areas (Dashboard, Orders, Production essentials, Admin) are always on. The choice writes to the existing `system_settings.enabled_modules` via `ModuleRegistry`, so disabled areas are hidden from the nav and their routes 404 — and it's **changeable anytime** in Settings → System → Modules. New onboarding **Modules** step (now step 1 of 5) with `ModuleRegistry::PRESETS` + `modulesForPreset()`; reuses `TabRegistry`/`TabAccessMiddleware`.
  The optional-module catalog is now **fine-grained** so an install can keep, say, **Materials** without **Companies**, or the **Work-Order History** report without the **cost/scrap/non-conformance analytics**. Twelve independent toggles — **Reports**, **Advanced reports**, **Materials & tracing**, **Product engineering**, **Companies**, **Issues & reasons**, **Company structure**, **HR** (incl. employee scheduling), **Maintenance & QC**, **Connectivity**, **Packaging**, **Webhooks** — each maps to its own `TabRegistry` tab and role-access-matrix row, even when its pages render under the (core) Production or Reports nav groups. Existing installs that had explicitly customised their module set are backfilled on upgrade so previously-core areas stay visible (`2026_07_23_120000_expand_enabled_modules_for_granular_split`); installs that never customised default to all-on and are unaffected.
- **Machine counter signals drive work-order progress** *([#46](https://github.com/Mes-Open/OpenMes/issues/46))*: a work order now carries a **counting source** — **Operator (manual)**, **Machine (automatic)** or **Both** — chosen on the admin/supervisor create & edit form (default **Operator**, so existing orders are unchanged). On a **machine-counted** order, good-count deltas from the Modbus / OPC UA / MQTT **signal pipeline** now flow through to `work_orders.produced_qty`: the count is attributed to the order via the **batch step currently in progress at the reporting workstation** (`MachineTag → workstation → in-progress `BatchStep` → batch → work order`), and the same **auto-start / auto-complete** side effects fire as for operator entry. The legacy MQTT topic-mapping path (`ActionExecutor::updateWorkOrderQty`) and the new pipeline now funnel through one shared `MachineProductionService`, which **honours the counting source** — so a machine mapping and operator entry can no longer both add to the same order (the **double-count** #46 described). On a machine-counted order the operator's manual **complete / shift-entry** is blocked (the machine is the single source of truth), and the operator queue shows a **"Machine" badge**; reject counts stay in the event log for now (scrap wiring is a follow-up). New `work_orders.counting_source` column (nullable, defaults to `operator`); `App\Services\WorkOrder\MachineProductionService`; `counting_source` added to the work-order Electric shapes.
- **Product revision management** *([#180](https://github.com/Mes-Open/OpenMes/issues/180))*: product types now carry formal, versioned **revisions** (e.g. `PART-1000` rev A/B/C) under **Admin → Production → Product Revisions**. Each revision has a **lifecycle** — **Draft** (editable, not for production) → **Released** (immutable, selectable) → **Obsolete** (kept for history) — and points at the released **process template** (its BOM + steps). The `(product type, revision code)` pair is unique among live rows (partial index, so a code frees up after a soft delete). Work orders can reference a **released** revision on the admin/supervisor create & edit form (scoped to the order's product type); the chosen revision is **snapshotted immutably** into `process_snapshot.revision` at creation, so releasing or obsoleting a revision later never rewrites historical orders. A revision may be re-selected **before** production, but is **locked once batches exist** (that path is the controlled change workflow, [#182](https://github.com/Mes-Open/OpenMes/issues/182)). Everything is optional and backward-compatible — existing/revision-less orders are unchanged (`product_revision_id` is nullable). New `product_revisions` table + `work_orders.product_revision_id`, `App\Models\ProductRevision`, `App\Enums\RevisionLifecycle`, `ProductRevisionController`; soft-deletable (Trash + audit) and live-synced via a new `product_revisions` Electric shape. `ResourceForm` selects now support `filterByField` for dependent dropdowns.
- **Identification of logistics operators on physical movements** *([#103](https://github.com/Mes-Open/OpenMes/issues/103))*: every **physical pallet movement** is now **attributable to the logistics operator / forklift driver** who performed it. Workers gain an **"Logistics operator"** flag (worker form); flagged, active workers appear on a new tablet-friendly **Move Pallet** terminal (Packaging → Move Pallet, `Operator`/`Supervisor`/`Admin`) where an operator **identifies themselves with a badge-style tap**, picks a movable (not-shipped) pallet, enters its new location and confirms. The move is written to an **append-only `pallet_movements` ledger** capturing **who moved it, from → to, when, and optional notes** (plus the terminal account that recorded it, distinct from the credited operator); the pallet's live location follows the move, snapshotted atomically under a row lock so concurrent moves stay consistent. An admin **Pallet Movements** history (Packaging → Pallet Movements) surfaces the trail live via a new Electric shape. To keep the append-only ledger from growing the synced payload without bound, the live history and its label lookups are bounded to a **rolling 90-day window** (older movements are historical). New `pallet_movements` table, `workers.is_logistics` column, `App\Services\Logistics\PalletMovementService`, `App\Sync\Shapes\PalletMovementsRecentShape`.
- **Multiple BOMs per work order** *([#104](https://github.com/Mes-Open/OpenMes/issues/104))*: a work order can now reference **more than one bill of materials** (variant / alternative BOMs) instead of a single fixed one. On the admin create/edit form a new **"Bills of Materials"** picker lets you select **one or more process templates (BOMs)** for the order; the order's requirements and consumption then follow the **union of the selected BOMs**. Overlapping materials are **summed** (a material listed in several BOMs contributes its combined requirement exactly once - so the allocation engine, which keys consumption per material, never silently drops a line); process structure (steps) comes from the first selected BOM. The selection is recorded on a new `work_order_boms` pivot (`is_active` per link) and can be **switched later** from the edit form - but is **locked once production starts** (batches exist), keeping the frozen snapshot consistent with what was already allocated. **Leaving the picker empty is unchanged single-BOM behaviour**: the order auto-uses the single active template for its product type. New `work_order_boms` table, `WorkOrder::bomTemplates()`, `WorkOrderService::buildProcessSnapshot()` + `updateBomSelection()`; no change to the downstream requirements/consumption engines (they read the same flat, now-merged snapshot `bom`).
- **Elapsed-time ("Age") column on the work-order list** *([#100](https://github.com/Mes-Open/OpenMes/issues/100))*: the admin and supervisor **Work Orders** lists gain an **"Age"** column showing how long each order has been open (now - created_at) as a compact human-readable duration (**"just now", "5m", "3h", "2d", "1y"**), with the exact creation timestamp on hover. It is **sortable** (sorts by `created_at`, which is monotonic with age) and **ticks live** - a shared 30s clock refreshes the value without needing a data change. Implemented as a reusable `elapsed()` formatter in `resources/js/lib/i18n.js` and an opt-in **`live: true`** column flag on the shared `ResourceTable` (a single per-table interval feeds the cells via context, so other tables schedule no timer). `created_at` was already synced on the work-order Electric shapes, so no schema/shape change. Adds a minimal **Vitest** setup (`npm test`) covering the duration formatting.
- **Read-confirmation on critical instructions** *([#95](https://github.com/Mes-Open/OpenMes/issues/95))*: a process step can now be flagged as carrying **critical instructions the operator must explicitly acknowledge having read** before the step can be completed. The flag is set once on the **template step** (Admin → Process Templates editor — "Require operator to confirm they read the instructions"), snapshotted onto the work order and **mirrored onto the runtime batch step**, so it only applies **where configured**. At the operator station a flagged step shows a blocked banner and an **"I have read the instructions"** action under its instructions; **Complete stays disabled until acknowledged**, and the acknowledgement **records who confirmed and when** (idempotent and race-safe — the first acknowledger is kept). The gate lives in `BatchService::completeStep` alongside the existing document/checklist gates, so it applies on every surface. Steps not flagged are unaffected. Reuses the existing `template_steps.requires_confirmation` + `batch_steps.confirmed_at`/`confirmed_by` columns; one additive `batch_steps.requires_confirmation` column, no breaking change. Acknowledge from the operator panel (`POST /operator/batch-step/{step}/confirm-instructions`) or the API (`POST /api/v1/batch-steps/{step}/confirm-instructions`), so API-driven clients can clear the gate the shared service enforces.
- **Planner integration for customers & priority** *(phase 4)*: the production planner is now customer- and priority-aware. The **backlog is ranked by the computed priority score** (not just the coarse 1–5 priority), each **backlog card shows its customer and tier badge**, and the backlog can be **filtered by tier** (and searched by customer name). In the weekly Gantt, scheduled orders carry a small **tier dot** (customer name/tier in the tooltip). A red **banner warns when high-tier (Gold/VIP) customer orders are overdue**, linking straight to them. Backlog ordering, the overdue-banner data and the tier metadata are computed in `SchedulePlannerController`; no schema change.
- **Customer auto-scoring — order counts, revenue & tier promotion** *(phase 3)*: completing a work order now rolls its value into the customer's aggregate metrics. Work orders gain an optional **unit price**; when an order first reaches **DONE**, its **produced qty × unit price** is added to the customer's **total revenue** and its **completed-order count** ticks up (idempotently — a reopen/re-complete never double-counts). Customers are then **auto-promoted** by completed-order count (**≥5 → Silver, ≥20 → Gold, ≥50 → VIP**, upgrade-only; thresholds stored in settings), and because a tier change feeds the phase-2 scoring, the customer's other active orders are re-prioritised automatically. A new **Top Customers** admin-dashboard widget shows the highest-revenue customers (with tier badges) and total revenue. `payment_score` remains a manual 0–100 rating for now (no invoicing module yet). New `work_orders.unit_price` + `customer_totals_counted` columns, `App\Services\Customer\CustomerMetricsService`, `App\Support\TierPromotionRegistry`, and the `top_customers` dashboard widget.
- **Automatic work-order priority scoring** *(phase 2)*: a new **Admin → Orders → Priority Settings** page lets you build **scoring rules** that add (or subtract) points based on the customer or the order — sources are **customer tier**, **payment score**, **total orders**, **planned quantity** and **hours until due**, compared with *equals / greater-than / less-than / between / is-true*. Each order's points are summed into a **priority score** and mapped to a **1–5 priority** via a configurable **score→priority band** table (defaults ≤20→P1 … >80→P5). Scoring is **opt-in and non-destructive**: with no active rule, manual priorities are left untouched; once rules exist the score is recomputed on every work-order **create/update**, when a **customer's tier/payment/order-count changes** (re-scores that customer's active orders), and **hourly** via a scheduled `priority:recalculate` command (so "hours until due" rules stay current). The score shows on the work-order list and detail, and the planner/backlog ranks by it. New `priority_rules` table (soft-deletable), `work_orders.priority_score` column, `App\Services\WorkOrder\PriorityScoringService`, `App\Support\PriorityBandRegistry` (bands stored in `system_settings.priority_bands`), `PriorityRuleController` and the `PriorityRuleSource` / `PriorityCondition` enums. Builds on the phase-1 customer entity.
- **Customers — master data for work orders** *(phase 1)*: work orders can now be attached to a **customer**. A new **Admin → Orders → Customers** section provides full CRUD (list, create, edit, soft-delete, activate/deactivate) for customers carrying a **name**, optional **code**, a loyalty **tier** (bronze / silver / gold / VIP), a manual **payment score** (0–100), and app-maintained **total orders** / **total revenue** aggregates plus free-text notes. Work orders gain a nullable **customer** selector on the admin and supervisor create/edit forms; the customer name shows on the work-order list and detail (with a tier badge) and in the production **planner tooltip**. Deleting a customer never removes its work orders. Customers are soft-deletable (Trash + audit) and live-synced via a new `customers` collection. New `customers` table, `work_orders.customer_id` FK (null-on-delete), `App\Models\Customer`, `App\Enums\Tier`, `CustomerController`. This is the foundation for automatic priority scoring (phase 2).
### Fixed
- **Icon-only buttons now have styled hover labels** *(UI)*: icon controls across the app (row actions on every list, the collapsed sidebar, the planner, operator screens) relied on the **native browser `title=` tooltip** — a slow, unstyled OS box that ignored the app's design language — and in the collapsed sidebar the hover label was rendered *inside* the scrolling nav (`overflow-x: hidden`), so it was clipped away and **never appeared at all**. Hover labels now come from a **reusable `Tooltip` component** (`resources/js/components/Tooltip.jsx`) that renders into a portal with fixed positioning: it escapes any `overflow: hidden` ancestor, clamps itself to the viewport, supports `top`/`right`/`bottom`/`left` placement, appears on **keyboard focus** as well as hover, and dismisses on Escape, scroll or resize. Applied centrally in `ResourceTable`'s row actions (so every config-driven list page is covered at once) and to the ~30 pages that hand-roll their own icon buttons. Because a tooltip is *not* an accessible name, every converted control keeps or gains an `aria-label` — several icon buttons that previously had neither are now named for screen readers.
- **Sidebar groups with a landing page couldn't be collapsed** *(UI)*: clicking **Harmonogram** (Schedule) or **Zlecenia** (Orders) in the admin sidebar always re-navigated and forced the group back open, so unlike Production/Reports they could never be closed. The group header now only collapses an already-open group (no re-navigation) and keeps navigating to its landing page when opening it.

### Changed
- **Double-click a row to open its record** *(UI)*: on every list whose records have a detail page — work orders (admin + supervisor), materials, material lots, lines, areas, sites, factories, workers, personnel classes and process segments — **double-clicking a row opens that record**, the shortcut people expect from a data grid. Single click is untouched, so selecting text and ticking checkboxes still behave; double-clicks landing on a checkbox, link or row action are ignored, and the double-clicked word is deselected so it isn't left highlighted behind the page that opens. Lists whose records have no detail page simply don't opt in (`detailHref` on `ResourceTable`).
- **Value prompts use a real form modal instead of the browser's prompt box** *(UI)*: completing a work order asked for the produced quantity through **`window.prompt()`** — an OS text box with no label, no number input, no validation and no styling. Those now open the design's **form modal** (§09) with a proper labelled field (§04): the quantity gets a numeric input with a `min`, the issue-resolution and action-completion prompts get a multiline notes field. The prefilled value arrives **focused and selected**, and Enter submits, so it stays as fast to use as the native box; the confirm button is disabled while a required field is empty, and cancelling or closing runs nothing. Available anywhere via the new `usePrompt()` hook.
- **Error messages use the design's toast instead of the browser's alert** *(UI)*: the remaining `window.alert()` calls — delete failures on two lists and eight backup/restore/reset paths in **System settings** — froze the tab behind an OS dialog showing the raw origin. They now raise the design's **toast** (§09): severity-coloured left border, title, mono detail line, auto-dismissing top-right, several stackable. `ToastProvider` is mounted app-wide in `AppLayout`, so `useToast()` works from any admin page.
- **Destructive actions confirm in-app instead of via the browser's alert** *(UI)*: cancelling, deleting or resetting something popped the **native `window.confirm()`** — an OS dialog that renders in the browser's own language regardless of the app locale, ignores the design system entirely, shows the raw `localhost:8080 says` origin, and blocks the whole tab while open. Those now use the design's **confirm modal** (§09 Overlays): danger icon square, title, a sentence of consequence, and a right-aligned Cancel + destructive action, dismissable with Escape or a click outside. A row action declares it declaratively — `confirm: { title, body, confirmLabel }` alongside its `onClick` — and `ResourceTable` renders **one shared dialog per table** rather than one per row; `bulkActions` receives the same `confirm` as a third argument. Pages outside the config-driven lists use the new `useConfirm()` hook directly.
- **Numeric columns centre themselves** *(UI)*: counts, quantities, scores and priorities were flush left, so ragged-width numbers (`0`, `14`, `1231`) never lined up and read as noise beside the text columns. A column whose values are numbers is now **centred — header, cells and its filter box** — using the same signal that already picks the filter control, so it needs no per-page configuration. Text stays left, `align: 'right'` still wins where a page asks for it, and `align` gained `'center'` for columns whose display is numeric but whose underlying value isn't (the "Age" column rendering `14d` from a timestamp). This also fixes the reason it *couldn't* have worked before: `ResourceTable` normalised every column to `'left'`/`'right'`, so `align` was never unset and an explicit `'center'` was silently downgraded to `'left'`.
- **List tables use the full window and stop hiding their scrollbar** *(UI)*: admin lists were capped at `max-w-7xl` (1280px), so on a 1900px screen a wide table scrolled sideways inside a box while ~600px of the window sat empty — and because the table's only horizontal scrollbar sat *below the last row*, moving left/right meant scrolling to the bottom of the page first. List pages are now **full width** (form pages keep their reading-width cap), which on a 1920px screen lets the work-order table render all 13 columns at 1775px with **no horizontal scrolling at all**. The row area is also capped to the height left in the viewport, so the column headers and filter row stay pinned while rows scroll, and the pager — plus the horizontal scrollbar, when a narrow window still needs one — stay on screen instead of below the fold. It is a *max* height, so short lists are unaffected.
- **Date picker gains a month/year selector** *(UI, design sync)*: the shared `DatePicker`/`Calendar` header no longer shows the month as static text between ‹ › arrows — **month and year are now chips that swap the panel body** for a 3-column month grid or a year grid spanning `year-6 … year+5` (clicking the chip of the view you are already in returns to the days grid). Jumping to next March is one click instead of ten taps on ›. Picking either returns to the day grid on the newly selected month. This lands everywhere the picker is already used: every `ResourceForm` date field, custom fields, and the report/log/OEE date pickers. `Calendar` also gains a **`range` mode** — first click sets the start, second the end (clicking before the start re-anchors it), the days between are washed in accent-bg and the endpoints keep only their outer corners so the selection reads as one continuous band — plus a compact **`size="sm"`** trigger. Footer copy is now translatable via props instead of hardcoded English. Ported from the updated `OpenMES Components.dc.html` §13 (the design's date pickers were added after the copy checked into `design/` was taken).
- **Date columns are filterable by range** *(UI)*: list tables gain a **`filter: 'date'`** control — the shared `DatePicker` in range mode, so filtering a due date means picking from→to on a real calendar rather than typing a string. Applied to **Termin/Due** on both work-order lists and to every other date column across the lists (expiry, next service, scheduled, next due, last login, last seen, last triggered, reported, fired, delivery created). Rows whose date is empty fall outside every range. `filter: true` auto-detects date columns too, alongside numeric ones.
- **Reusable column filters & row selection on list tables** *(UI)*: the design system's data table (§12) has always specified a **per-column filter row** and **row-selection checkboxes**, but every admin list shipped without them — only the component gallery ever opted in, because each column had to hand-declare its filter control *and* a matching option list. Both are now first-class on the shared `ResourceTable`: **every column is filterable by default** — no per-column opt-in, so a list never has arbitrary gaps in its filter row — and the table decides *what kind* of control to show from the data itself: a **numeric column gets a comparison box** accepting `12`, `>10`, `<=5` or the range `3-8`; a small closed value set gets a **dropdown whose choices are derived from the rows currently loaded** (so options can't drift from reality on a live-synced list); anything wider gets a search box. A column with nothing to enumerate yet — or one holding free text like a description, where a dropdown of sentences would be unreadable — falls back to a search box rather than a dropdown. Pass a kind string to pin the control, `options` + `optionLabel` to pin an enum's order and labels, or `filter: false` to opt a column out — needed only where the cell shows something other than its value, e.g. the "Age" column that renders elapsed time from a timestamp. The dropdown is the app's shared **`Dropdown`** component — not a native `<select>` — in a new compact `size="sm"`, so the filter row gets the same portaled menu, hover/keyboard behaviour and styling as every other picker in the app. The **"Columns" menu** is now that same component too (in multi-select mode), replacing its hand-rolled panel, static `▾` and private outside-click handler: it gains the rotating accent chevron, focus ring, fade/scale-in and ↑/↓ keyboard navigation the app's other dropdowns already had, and its menu is portaled so it can't be clipped by the table's scroll container. `Dropdown` grew a `header` prop for the menu's mono caption (the design's §13 "menu anatomy" specimen). Likewise the row checkboxes now use the shared **`Checkbox`**, which gained an **`indeterminate`** state (and a `size`) rather than the table keeping its own copy. Rows are also **zebra-striped** (phpMyAdmin style) so the eye tracks one record across a wide table, with **hover** and **selection** layered above the stripe: the two stripes alternate white/`bg`, hover steps one shade past both, and selection stays a warm wash rather than another grey — so all four states remain distinguishable whichever stripe a row sits on. Turn it off per table with `striped={false}`. **Row-selection checkboxes are on for every list**, not just ones that happen to define bulk actions — picking rows is useful on its own (counting a subset, holding your place while scanning), so the toolbar shows the live "N of M selected" count with a Clear action whether or not there is anything to run against the selection; pages add `bulkActions` when they have one, and `enableSelection={false}` opts a list out. A **"Filters: N · Clear filters"** control appears in the toolbar while any column filter is active, since the filter row itself scrolls out of sight on a long table. Rolled out across **all 42 config-driven list pages** (work orders, materials, material lots, workers, lines, areas, sites, users, tools, issues, maintenance, webhooks, …) — every column on every one of them is filterable, with the control picked per column from its data. Three latent bugs fixed along the way: columns rendered from a lookup (Line, Product, Customer) had **no value behind them**, so they were invisible to global search and could not be sorted or filtered — they now declare a **`value`** accessor; row selection was keyed by **row index**, so a live update handed a ticked checkbox to whichever row slid into that slot (now keyed by row id); and every incoming Reverb delta **reset the pager back to page 1** (paging now resets on filter change, as designed, not on data change).
- **More interactive dropdowns** *(UI)*: the shared `Dropdown` (line filter on the schedule planner, and every other call site) replaces the static `▾` glyph with a **chevron that rotates 180° as the menu opens and closes**, highlights the trigger with an accent border + ring while open, fades/scales the menu in (skipped under `prefers-reduced-motion`), and adds **keyboard navigation** — ↑/↓/Home/End move the highlight, Enter/Space picks, Escape closes and returns focus to the trigger. Hover and keyboard now share one highlight state.

## [0.17.2] - 2026-07-24

### Fixed
- **Data saved but admin lists show nothing** *([#193](https://github.com/orgs/Mes-Open/discussions/193))*: on some deployments the admin list pages (work orders, lines, product types, …) rendered **empty even though the data existed** — you could pick a line in the work-order form and save, the planner showed sample data, but the lists stayed blank. The lists are fed by a live-sync snapshot (`GET /api/collections/{name}`) that lived in the **api route group** and authenticated via Sanctum **stateful-domain matching** (Origin/Referer vs the app host). Behind a reverse proxy, or when `APP_URL` didn't cover the host the app was actually served on, that check failed → the snapshot returned **401** → the frontend **silently swallowed the error into an empty list** while the rest of the SPA (which uses the session cookie directly) kept working. The snapshot now lives in the **web route group**, so it authenticates with the **plain session cookie** exactly like every Inertia page — host-independent, no `SANCTUM_STATEFUL_DOMAINS` tuning required. The client also now **logs a console warning** when a snapshot fails instead of failing silently. No API contract or URL change (`GET /api/collections/{name}` is unchanged); mobile/token clients are unaffected (they use `/api/v1/*`).
- **Desktop (Windows) and Android release builds** *(CI)*: the v0.17.1 release shipped without the Windows `.exe`/`.msi` and the Android `.apk`. The desktop bundle step used `rsync`, which is not installed on the Windows git-bash runner (`rsync: command not found`), and the Android job's `npm ci` failed on an out-of-sync `mobile/package-lock.json` (missing `@emnapi/*`). The bundle script now uses a **portable `cp`-based copy** (works on Linux, macOS and Windows git-bash), and the mobile lock file is **regenerated in sync** — so v0.17.2 produces the full artifact set (web ZIP + desktop win/mac/linux + apk). Both fixes verified locally.

### Changed
- **Sample data now fills the production planner** *(demo)*: the "Load sample data" seeder used to scatter ~46 work orders one-every-two-days across a 3-month horizon, so any single week of the planner looked nearly empty (~9 orders spread over 5 lines × 7 days × 3 shifts). It now **densely packs the current week** — an order in most (line, day, shift) slots, anchored to `now()->startOfWeek()` so the visible week is always the busy one — with a lighter taper over the neighbouring weeks and last week's work marked DONE. The current week stays **active end-to-end** (in-progress / accepted / pending) so every day renders blocks, including days already behind "today". A freshly seeded demo now opens on a realistic, almost-full weekly board instead of a sparse one. `PrintShopDemoSeeder` only; no schema or app-logic change.

## [0.17.1] - 2026-07-23

### Fixed
- **Login, 2FA and registration errors were never translated**: messages such as "The provided credentials are incorrect.", "Invalid username or PIN." and the registration validation errors stayed English on a Polish (or any non-English) UI. They were **hardcoded English literals** in the auth controllers rather than translation calls, so no `lang/*.json` entry could ever match them — adding a translation had no effect. All 29 user-facing strings across `AuthController`, `AuthService`, `TwoFactorController`, `TwoFactorChallengeController`, `RegisterController` and `RegisterRequest` now go through `__()`, with 24 new keys added to `lang/en.json` and `lang/pl.json`. The login screen is covered because `SetLocale` runs in the `web` group, so a guest request already resolves the configured locale.
- **Planner poll hammered the server with 401s after a session expired** *(telemetry: `http_error` was ~57% one endpoint)*: the production planner short-polls `/admin/schedule/check-updates` every 5-10s to sync across tabs. When the session expired on a left-open planner tab, each poll returned **401** and the client silently retried forever, quietly generating hundreds of error events per stale tab. Both pollers (`LiveRefresh` and the planner's tracking poll) now **stop on a 401/419** (session gone) instead of retrying indefinitely — a real navigation still bounces the user to login.
- **Customers and Priority Settings links 403'd for non-admin roles** *(telemetry)*: `/admin/customers` and `/admin/priority-rules` sat outside every `TabRegistry` tab, so `TabAccessMiddleware` treated them as **Admin-only (403)** — yet the sidebar showed them under the **Orders** group to anyone holding the `orders` tab, so a Supervisor/Operator with Orders access saw the links and got a 403 on click. They now resolve to the **Orders tab**, matching where the nav places them, so access and visibility agree.
- **New MQTT connections weren't picked up until a manual listener restart** *([#174](https://github.com/Mes-Open/OpenMes/issues/174))*: `mqtt:listen` was a single-connection process pinned to one `--connection=<id>` at startup, so creating a connection in **Admin → Connectivity → MQTT** left it stuck at `disconnected` — the DB row existed but nothing was subscribed against it until you restarted the listener with that ID. It is now a **supervisor**: one process services **all** active MQTT connections at once (non-blocking `loopOnce()` per client) and **reconciles against the database every few seconds** — a newly created/activated connection is connected + subscribed automatically, a deactivated/deleted one is disconnected, and a connection whose broker settings or topics changed is reconnected with the new config. The `mqtt-listener` container now runs `mqtt:listen` with no pinned ID by default (pass `--connection=<id>` to supervise just one).
- **MQTT connection detail — Live Message Log went blank after the first message** *([#174](https://github.com/Mes-Open/OpenMes/issues/174))*: the message log's time formatter was a local `formatTime` that shadowed the imported i18n helper and **recursed into itself**, so the panel rendered fine while empty ("Waiting for messages…") but blew the call stack the moment a message arrived — blanking the log. Renamed the local helper so it calls the imported formatter instead of itself.

## [0.17.0] - 2026-07-19

### Added
- **OpenMES Desktop app — Windows, macOS & Linux**: a **Tauri** (Rust + system webview) shell that bundles PHP + the backend and runs OpenMES as a **local desktop app / LAN MES server** — no separate PHP/Postgres install. First launch runs an **unattended install** (a new backend `INSTALLER_PRESET` mode drives the wizard straight to admin creation), the window minimises to the tray, and shop-floor clients on the LAN reach it by IP. Includes an **in-app self-updater** (staged atomic swap of the managed backend copy against a self-contained release ZIP — no composer/npm on the client — with SHA-256 verify, DB snapshot + rollback). New `desktop/` Tauri project with build scripts producing self-contained installers per OS.
- **Shop-floor workstation device registration + live admin roster** *([#175](https://github.com/Mes-Open/OpenMes/issues/175))*: shop-floor PCs self-register against the app by IP and heartbeat; **Admin → Structure → Workstation Devices** shows them live (online/offline from `last_seen_at`) via an Electric shape. Public, rate-limited `POST /api/workstations/register` + `/heartbeat`; new soft-deletable `workstation_devices` table + a "forget" action.
- **OpenMES mobile app (Android)**: a new **Expo / React Native** client (`mobile/`, `com.openmes.mobile`) that talks to an OpenMES server's API — shop-floor operations on a phone/tablet.
- **Multi-platform release pipeline** *(CI)*: the release workflow now builds and attaches, to each tagged GitHub Release, the self-contained web ZIP **plus desktop installers** (Windows `.exe`, macOS `.dmg`, Linux `.deb`/`.rpm`) and the **Android `.apk`** — desktop jobs fan out across a win/mac/linux matrix, mobile via Expo prebuild + Gradle.

## [0.16.2] - 2026-07-13

### Fixed
- **Maintenance schedule install/upgrade could fail on a database with duplicate generated events** *(migrations)*: the migration that adds the unique `(schedule_id, scheduled_at)` guard to `maintenance_events` de-duplicated existing rows with `pluck(DB::raw('MIN(id)'))`. That looks up a row property literally named `MIN(id)`, which only SQLite produces - PostgreSQL names the aggregate column `min`, so the lookup returned `null`, the de-dup deleted nothing, and creating the unique index then aborted with a duplicate-key error on any database that already held duplicate auto-generated maintenance events. The de-dup now selects the aggregate under an explicit `id` alias (`selectRaw('MIN(id) AS id')`), so it works the same on PostgreSQL and SQLite.

## [0.16.1] - 2026-06-30

### Fixed
- **Release workflow couldn't build the distributable ZIP** *(CI)*: the GitHub release workflow inlined the commit log into a shell assignment (`LOG="${{ … }}"`), so a commit message containing double quotes broke out of the string and bash ran part of it as a command (`serials: command not found`, exit 127) — failing the release before any `openmmes-*.zip` was attached. The release-notes variables (`VERSION`, `CUSTOM`, `LOG`) now pass through `env:` instead of `${{ }}` interpolation, so commit text is read verbatim.

## [0.16.0] - 2026-06-30

### Added
- **Keep a long-running demo's OEE report fresh** *(demo-only)*: the OEE report recomputes today/yesterday from real DONE production, so once a demo's seeded "today" ages, OEE decays into **N/A**. A new scheduled `demo:refresh-oee` command rolls the (fully idempotent) demo production/OEE data forward to the current day. It is **off by default** and **no-ops on real installs** — gated behind a new `DEMO_MODE` flag (`config('openmmes.demo_mode')`); pass `--force` to run regardless. Wired into the scheduler at 00:30 (just before `oee:calculate`). New `App\Console\Commands\RefreshDemoOeeCommand`; no schema change (reuses `OeeAndDowntimeDemoSeeder`).
- **Backup, restore & system reset** *(Settings → System → Data, admin-only)*: create a **full backup** (database + uploaded files) or a **data-only backup**, both streamed to a `.zip` to keep memory low; **download**, **delete**, **upload** and **restore** from a backup; and a destructive **Reset System** (wipe → re-migrate → re-seed → recreate the admin) gated behind a typed `RESET` confirmation. The reset recreates the administrator from `config('openmmes.admin.*')` (read via config so it survives `config:cache`) and refuses to run unless those are configured — no predictable default account. Backups/restore use pure PHP (no shell-out); download/delete paths are realpath-guarded; backup/reset/upload endpoints are admin-only at both the route and Form-Request layers. New `BackupController`, `ResetSystemRequest`, `UploadBackupRequest`. (The DB restore/backup SQL is PostgreSQL-specific.)
- **Vietnamese (vi) UI localization**: the interface can be switched to **Vietnamese** — a full `lang/vi.json` translation plus i18n wrapping (`__()`) of previously-hardcoded strings across the admin, onboarding, packaging, work-order and inspection pages. English/Polish are unaffected.
- **Rich work instructions on a process step - media & checklists**: a process step can now carry **images, PDFs, videos and checklist items** beyond the plain-text instruction. They are defined once on the **template step** (Admin -> Process Templates editor, per step) and resolved **live** at the operator workstation - like reference photos - so updates reach in-flight work orders without re-snapshotting. At the operator station (tablet-friendly) each step shows its media inline: images tap-to-zoom, PDFs embedded with an "Open" link, videos with native controls; files stream through an **authenticated, Range-enabled** endpoint (videos seek, large PDFs load progressively) with `X-Content-Type-Options: nosniff` and a private cache - never a public URL, and images are re-encoded by the existing sanitizer. **Checklists** render as large tap targets the operator ticks off; each tick **records who and when** and can be un-ticked. **Plain-text instructions keep working** unchanged, and steps without rich content are untouched. New `template_step_media`, `template_step_checklist_items` and `batch_step_checklist_completions` tables; `TemplateStepMediaController` (upload/stream/delete) + `TemplateStepChecklistController`; operator toggle endpoint. Strict per-type upload validation (image/pdf/video), IDOR-scoped routes.
- **Milestone backflush - declare consumption on pallet creation**: a configurable milestone that books component consumption **when a packing pallet is created** instead of continuously through the step flow. When the **"Backflush on pallet creation"** toggle (Settings -> System) is on, creating a pallet computes the BOM consumption implied by the **produced quantity** (`quantity_per_unit x qty x (1 + scrap%)` per component, from the work order's BOM snapshot) and **deducts it from stock** in one shot. Each deduction is a plain `StockMovement` (type `consume`) **linked to the pallet** (`source_type=pallet`), so it stays auditable and traceable - reachable via `Pallet::stockMovements()`. The produced quantity can be passed explicitly at pallet creation (`produced_qty`); without one the batch's BOM is booked **once, at its first pallet** (so splitting a batch across several pallets doesn't double-deduct). A pallet whose work order has no BOM consumes nothing. **Off by default** and independent of the allocation engine, so existing continuous-consumption behaviour is unchanged unless enabled. New `App\Services\Production\PalletBackflushService`; no schema change (reuses `stock_movements` + the settings table).
- **Mandatory document control on the shop floor**: a production step can now carry **documents** (SOP, drawing, work instruction, certificate) marked **mandatory** and **validatable**, and the step **cannot be completed until the operator validates them**. The completion gate lives in `BatchService::completeStep` (alongside the existing quality and routing gates), so the block applies to every surface - the operator panel, the web route and the API all refuse with a clear message naming the outstanding document(s). On the operator step view each document is listed with its status and a **Validate** button; an unvalidated mandatory document **disables Complete** and shows a blocked banner explaining why. Validating **records who validated it and when**. Documents are attached and flagged by Supervisor/Admin via `POST /api/v1/batch-steps/{step}/documents`; validation via `POST /api/v1/batch-step-documents/{doc}/validate` (API) or the operator route. New `batch_step_documents` table (soft-deletable, cascades from its step). No change to steps without documents.
- **Operator production rate per machine**: the system now tracks how fast each worker performs on each workstation, in **units/hour**, to feed proficiency context and scheduling. It is derived **live** from existing production events (no new table): every completed batch step records who ran it, on which machine and for how long, so the rate for a worker x machine pair is the units that flowed through their steps divided by the time spent - and it reflects new production the moment a step completes. A new **"Operator production rate (units/h)"** panel on the **Supervisor dashboard** lists the fastest operator x machine pairs (line-filterable), and the metric is queryable via `GET /api/v1/analytics/operator-rates` (Supervisor/Admin) - the list of all pairs with history, or a single `operator_id` + `workstation_id` lookup that returns an explicit **no-data state** for a machine the worker has never run. Optional time window (`days`, or `date_from`/`date_to`; omitted = all history). New `App\Services\Production\OperatorProductionRateService`. No schema change.
- **Outgoing webhooks — HTTP notifications on events** *([#20](https://github.com/Mes-Open/OpenMes/issues/20))*: OpenMES can now POST to external systems (Slack, an ERP, a monitor) when key events occur. Configure endpoints under **Admin → Webhooks** (an optional module, toggleable in Settings → System → Modules): each endpoint has a **URL**, a **signing secret** and a set of **subscribed events** — currently **work-order status changed**, **issue created** and **batch completed** (the catalog is an extensible registry, so more events are a one-line addition). Every delivery is an HTTP POST carrying `{event, data, timestamp}` and an **`X-OpenMES-Signature: sha256=…` HMAC** header (the secret is stored encrypted and never leaves the server — excluded from the live-sync read-path). Failed deliveries are **retried with exponential backoff** (5 attempts: 10s/30s/1m/5m/15m) by a queued job, and every attempt is recorded in a per-endpoint **delivery log** (status, HTTP code, error) viewable in the UI; a **"Send test"** button verifies an endpoint. Outbound URLs are **SSRF-guarded** (loopback/private/reserved/cloud-metadata addresses are rejected at save time and re-checked at delivery). The Docker entrypoint now runs a background **queue worker** on the primary so deliveries work out of the box. New `webhooks` + `webhook_deliveries` tables (the former soft-deletable); `App\Support\WebhookEventRegistry`, `WebhookDispatcher`, `DeliverWebhookJob` and model observers on WorkOrder/Issue/Batch.
- **Select required modules at installation** *([#144](https://github.com/Mes-Open/OpenMes/issues/144))*: installations can now switch off whole feature areas they don't need, to stay lean. A new **"Select modules"** step in the installer (between Database and Admin) lets you enable/disable **Reports, Company structure, HR, Maintenance & Quality, Connectivity and Packaging** (core areas — Dashboard, Orders, Production, Admin — are always on); the choice is editable later in **Settings → System → Modules**. A disabled module is **hidden from the sidebar** for everyone *and* its routes **return 404** (a deep link behaves as if the area doesn't exist). Persisted system-wide in `system_settings.enabled_modules`; when unset every module is enabled, so existing installs are unaffected. As a bonus, the admin sidebar now also respects the per-role tab-access matrix (previously tabs a role couldn't open still showed in the menu). New `App\Support\ModuleRegistry`; enforced in `TabAccessMiddleware` + `HandleInertiaRequests`. No schema change (reuses the settings table).
- **Trace by pallet number or customer order**: work orders now carry a **customer order number** (the customer's own PO/order reference - editable on the admin/supervisor work-order forms, searchable, synced live), and each **pallet is linked to the batch it holds** (set at the packaging station - auto when the work order has a single batch, otherwise picked - and editable in the admin pallet form). The Admin → Traceability console can now resolve a **pallet number** into the full chain **pallet → batch → consumed lots → machine/line → operator → quality controls**, and a **customer order number** into every matching work order with its pallets and batches (each linking into the deeper trace). Pallet labels can now also print the linked batch's LOT. Built on the existing genealogy (`batch_step_lot_consumption`); two additive columns (`work_orders.customer_order_no`, `pallets.batch_id`), no breaking change. Lots/batches only - serialized-component picking is unchanged.
- **Genealogy extended to the output pallet and customer order**: the traceability chain no longer dead-ends at the finished-goods LOT. Searching a **finished-goods lot** in Admin -> Traceability now shows a **"Forward trace - packed & shipped"** panel with the **output pallet(s)** it was packed onto and the **customer order(s)** it fulfils (each linking into the deeper trace); a finished lot not yet packed onto a pallet is handled gracefully. Tracing a **customer order** now reaches all the way down - every matching work order's batches list both their **output lots** (the finished LOTs produced) and the **components used** (the consumed ingredient lots). The link is derived through the existing pallet/batch genealogy (a pallet pins to one batch, a finished lot to the same batch) - **no schema change**. Read-only, admin-only.
- **WO-time lot picking (ERP-aligned "suggest + override")**: when lot tracking is enabled and an operator starts a batch step that consumes lot-tracked materials, OpenMES now proposes which lots to consume (by the configured FEFO/FIFO/LIFO strategy) and lets the operator **override the selection - split or reassign quantities across the available lots** - before the step starts. Tapping **Start** opens a picking modal seeded with the system's proposal (skipped automatically when there's nothing to pick, so the existing flow is unchanged); the chosen lots are validated server-side (belong to the material, released/available, sum to the required quantity) under row locks, so a bad pick rolls back the whole start. The picked lots are bridged into the `batch_step_lot_consumption` genealogy at batch completion, so forward/backward traceability and recall now reflect **what was actually consumed**, not just an automatic guess. No schema change - built on the existing allocation, lot-pick and genealogy tables; auto FEFO/FIFO/LIFO picking is unchanged when the operator supplies no override. Serial-tracked components are out of scope (phase 2).
- **Reverse traceability for recall — "Recall impact" in the traceability console**: Admin → Traceability now answers the recall question directly. Searching a **material lot, supplier LOT or source container** (a component "version") - or a **serial number** - shows a **Recall impact** panel listing every affected work order, its product, the quantity consumed, the batches involved and the **finished serialized units to pull** (each linking back into the console). The walk is **transitive**: a consuming batch's own output lots are followed downstream, so multi-stage builds surface every affected level (bounded by max depth). A typed serial is resolved through the output lots its batch produced - i.e. where that component ended up. Read-only, admin-only; built on the existing `batch_step_lot_consumption` genealogy, no schema change.
- **Reverse traceability for recall - component line journeys on a finished unit**: searching a **serial number** in Admin → Traceability now shows a **Components & production lines** panel - for every component (material lot) consumed to build that finished piece, the **lines and workstations the component itself passed through** during its own production (the steps of the batch that produced it), with the step, operator and completion time. Raw supplied lots are flagged as having no internal line. The per-unit **process history** now also labels each step with its production line. This answers the diagnostic recall question: a finished piece is defective - which component, and on which line, was at fault? Read-only, admin-only; no schema change.
- **Product overview - "Components & serials used"**: the Admin → Product Types detail page now shows, below the process templates and work orders, what actually went into making this product. **Components consumed** aggregates every material lot consumed across all of the product's (non-deleted) work orders → batches → steps, grouped by material with the total quantity and the number of lots (real genealogy from `batch_step_lot_consumption`, not the planned BOM); each row links to the material. **Serialized units** lists the serial numbers produced under the product's work orders with a status breakdown (in production / completed / scrapped / shipped), each linking into the traceability console. Read-only, admin-only.
- **MRP — net requirements & shortage report** *([#90](https://github.com/Mes-Open/OpenMes/issues/90))*: a basic MRP (Admin → Reports → Net requirements) explodes **planned work orders** (PENDING/ACCEPTED) against their BOMs to gross component requirements, nets them against **on-hand stock** (`Material.stock_quantity`) and produces a **shortage list** — component, required, available, shortfall and the **work orders driving the demand** — filterable by period (work-order due date, default next 30 days) and line. Started orders are excluded from demand (their materials are already pulled from stock, so they're reflected in the lower on-hand — no double-counting). Requirement math reuses the allocation engine's formula (`qty_per_unit × planned_qty × (1 + scrap%)`); single-level BOM. New `NetRequirementsService`, web page, and API `GET /api/v1/reports/net-requirements`. Read-only — no schema changes.
- **Additional machine states — waiting, cleaning, maintenance** *([#87](https://github.com/Mes-Open/OpenMes/issues/87))*: machine state tracking gains three states beyond running/idle/stopped/fault/setup so downtime is categorised more accurately. Operators set a workstation's state from the operator panel and supervisors/admins from the Machine Monitor (recorded with `source=manual` in the state history). Each state is treated correctly in OEE/availability: **maintenance** and **cleaning** open a **planned** downtime (scheduled — reduces planned time, not an availability loss), while **waiting** (machine idle waiting for material/operator) opens an **unplanned** downtime that counts as an availability loss. Entering a downtime state auto-opens a `ProductionDowntime` with the right `DowntimeKind`; leaving it closes it — so the new states flow through downtime reporting and OEE without manual entry. Existing states and historical data are unchanged (`workstation_states.state` is a free-text column — no schema migration). New endpoints `POST /admin/machine-monitor/{workstation}/state` and `POST /operator/workstation/machine-state/{workstation}`.
- **Non-conformance management — disposition workflow & root-cause tracking** *([#11](https://github.com/Mes-Open/OpenMes/issues/11))*: an issue (the non-conformance record) can now carry a **disposition decision** — *pending → scrap / rework / return to supplier / use as is* — set from a confirmation modal on the Issues page alongside the **non-conforming quantity**, **root cause**, **containment action** and a responsibility **source** (internal / external / supplier, a separate axis from the existing origin `source`). The disposition is filterable and badged in the issues list. Corrective/preventive actions gain a third **containment** type, and outstanding actions past their due date are flagged **overdue** (a derived flag — the open → in-progress → done → verified lifecycle and the "all actions verified before close" gate from [#107](https://github.com/Mes-Open/OpenMes/issues/107) are unchanged). A new **Non-conformance report** (Admin → Reports) shows a **Pareto by issue type** and a **disposition summary**, an **admin-dashboard widget** surfaces open NCRs by type plus the overdue-action count, and a scheduled `quality:notify-overdue-actions` command logs overdue actions daily. New columns on `issues` (`disposition`, `non_conforming_qty`, `root_cause`, `containment_action`, `nc_source`, `disposition_by_id`, `disposition_at`); API endpoints `PUT /issues/{id}/disposition`, `GET|POST /issues/{id}/actions`, `PUT /issue-actions/{id}`, `GET /reports/non-conformance-pareto`.
- **Quality results linked to a pallet** *([#106](https://github.com/Mes-Open/OpenMes/issues/106))*: a quality check can now be **linked to the output pallet** it concerns (the pallet must belong to the check's work order). Each pallet derives a **quality status** — *pending* (no check yet), *passed* (every linked check passed) or *failed* (any linked check failed) — shown as a badge on Admin → Pallets and **filterable** there. A pallet **can't be shipped until its quality status is passed** (the closed→shipped transition is gated, mirroring the batch-release gate). Link a check from the Quality Controls queue (optional pallet picker), the operator batch check, or the API (`pallet_id` on `POST /batches/{batch}/quality-checks`). New `quality_checks.pallet_id` FK + denormalized `pallets.quality_status`.
- **Quality control triggers — in-production, frequency, after downtime/setup, roaming** *([#105](https://github.com/Mes-Open/OpenMes/issues/105))*: quality controls can now fire **automatically during production**, beyond the manual inbound inspection and ad-hoc per-batch check. Configure **triggers** (Admin → Quality Control Triggers) of six types — **in production** (batch enters production), **every N units**, **every N minutes**, **after downtime**, **after setup/changeover**, and **roaming** (manual ad-hoc) — each optionally scoped to a line, workstation or product type and pointing at a quality-check template. When a trigger fires it raises a **due control** that surfaces in the live **Quality Controls** queue (supervisor/admin); performing it records a `QualityCheck` against the **work order / machine** and, on failure, raises a non-conformance `Issue`. Triggers marked **blocking** hard-gate production — the next step can't start and the batch can't be released until the control is done. Time-based triggers fire via a scheduled `quality:fire-due-triggers` command; the rest fire synchronously from the production lifecycle (`BatchService`, `DowntimeService`). New `quality_control_triggers` + `quality_control_tasks` tables follow the soft-delete-with-audit pattern. Existing inbound inspection and per-batch checks are unchanged.
- **Non-conformity workflow — material hold/release + batch-release quality gate** *(part 2 of [#107](https://github.com/Mes-Open/OpenMes/issues/107))*: quality can now put **any material lot on hold** (→ quarantine, with a reason and an optional link to the triggering issue) and **release** it later, straight from Admin → Material Lots — not just via an inbound-inspection disposition. Held lots stay out of the allocation engine. A new **quality gate on batch release** refuses to release a batch whose work order is blocked by an open non-conformance, or that consumed a held (quarantined/rejected) lot. Implemented in `MaterialHoldService` + `BatchReleaseService`.
- **Non-conformity workflow — corrective/preventive actions (CAPA) on issues** *(part 1 of [#107](https://github.com/Mes-Open/OpenMes/issues/107))*: an issue (the non-conformance record) can now carry **corrective and preventive actions**, each with an assignee, due date and lifecycle **Open → In progress → Done → Verified**. The issue **can only be CLOSED once every action is Verified** (enforced server-side in `IssueService::closeIssue` for both the admin/supervisor UI and the API). Manage actions from a panel on the Issues page (Admin → Issues / Supervisor → Issues). New `issue_actions` table follows the soft-delete-with-audit pattern and cascades when its issue is deleted.

### Changed
- **Background jobs run asynchronously on the Docker stack** (`QUEUE_CONNECTION=database` + a built-in queue worker): real queued jobs — webhook delivery, CSV import, MQTT message processing, auto-update — now run on a worker with retries instead of inline on the request thread, so a slow/failing job no longer blocks the HTTP response. The backend entrypoint runs a self-restarting `queue:work` on the primary, so a plain `docker compose up` processes jobs out of the box (the standalone `queue-worker` service, profile `workers`, can still scale this out). Live-sync is unaffected — its broadcasts are `ShouldBroadcastNow` and never used the queue. **Existing installs keep their current `.env`** (no surprise switch); only the Docker stack and fresh installs default to `database`. Non-Docker installs that opt into `database` must run a worker themselves, otherwise jobs queue and never execute.

### Fixed
- **Blank page on `/admin/schedule` and two other pages (missing `__` import)**: the localization work wrapped UI strings in `__()` on the **schedule planner**, **supervisor work-order detail** and **label-template form** without importing the helper, so they threw `ReferenceError: __ is not defined` and rendered a blank white page (Vite can't catch a runtime ReferenceError, so the production build was affected too). Added the missing import on all three; a repo-wide sweep confirms they were the only affected pages.
- **Error-handling hardening from production telemetry (schedule 500 / sample-data 409 / dashboard 403)**: three failures observed via `http_error` session telemetry are fixed. (1) **Dragging a work order on the schedule planner could 500** — `PUT /admin/schedule/{wo}` runs auto-snapshot + auto-batch side-effects, and a failure there (e.g. incomplete BOM/material data) crashed the whole request and discarded the placement; the side-effects are now wrapped so the **schedule placement always saves** and a batch-prep failure degrades to a warning. (2) **"Load Sample Data" could 409** — re-running the demo seeder against an already-populated database raced on unique keys; it's now **guarded by a `sample_data_loaded` flag** (idempotent, friendly "already loaded" message) and any seeder error is reported instead of bubbling up. (3) **`/admin/dashboard` hard-403'd** users who couldn't open the dashboard tab but could open others — a dead end; the admin home now **redirects them to their first accessible tab** (specific resource tabs and API requests still return a real 403, preserving the access-matrix contract).
- **BOM items could be added and removed but not edited**: the process-template Bill of Materials page only exposed *Add* and *Remove*, so correcting a quantity, step, scrap %, consumed-at or notes meant deleting the line and re-adding it. The `PUT .../bom/{bom_item}` endpoint already existed (`BomManagementController::update`) but no UI was wired to it. Each BOM row now has an **Edit** action that opens the form pre-filled (the material itself stays fixed - it's the line's identity); saving issues the `PUT`. The controller now also exposes `template_step_id` on each item so the edit form can pre-select the current step.
- **Operator couldn't start the first step of a batch**: a newly created batch promotes its first step to `READY` (the "next in line" state), but the operator Work Order detail only rendered a **Start** button for `PENDING` steps — so the first step showed no action and production couldn't begin. The button now appears for `READY` and `PENDING` alike (the backend already accepted both). Found driving a full production run through the UI.
- **Creating a work order failed when a BOM component had no material type**: since material type became optional, a BOM line could reference a material without a type, but `ProcessTemplate::toSnapshot()` (and `BomService::calculateRequirements()`) dereferenced `material->materialType->code` — the resulting "Attempt to read property on null" rolled the work-order create transaction back with *"Failed to create work order"*. Both now use the null-safe `materialType?->code`. Found building a computer-production configuration whose components had no material type.
- **Performing a quality control crashed the page (white screen)**: the *Perform quality control* modal passed `tone="info"` to `InlineAlert`, but the component reads the `severity` prop — so it dereferenced an undefined severity (`Cannot read properties of undefined (reading 'bg')`) and the React tree threw, making it impossible to record any quality control from the queue. Corrected to `severity="info"`.
- **Supervisors can now create & manage work orders (as the role docs state)** *([#122](https://github.com/Mes-Open/OpenMes/issues/122))*: the Supervisor role already held the `create work orders` ability and `WorkOrderPolicy::create` allowed it, but there was no way to use it — no supervisor create route/controller/button, and the role lacked the `tab:orders` permission needed to reach the admin order pages. Supervisor now gets `tab:orders` (seeder) **and** a native create flow: `GET/POST /supervisor/work-orders` (authorized via `WorkOrderPolicy`) with a **"+ New Work Order"** button on the supervisor Orders list. Operators and guests remain blocked.
- **Live-sync lists 401 / appear empty when the app host isn't `APP_URL`**: creating a record returned `200` but the list stayed empty because the live-sync read (`GET /api/collections/{name}`, guarded by `auth:web,sanctum`) was only treated as a stateful session request when the host matched `localhost`/`127.0.0.1`/`APP_URL`. Served on any other host (LAN IP, custom domain, a port `APP_URL` doesn't cover, behind Caddy) the request wasn't stateful → no session → `401` → empty lists. `config/sanctum.php` now includes `Sanctum::currentRequestHost()`, so the app's own host is stateful for **same-origin** requests on any deployment (cross-origin requests stay non-stateful, so CSRF protection is unchanged). `SANCTUM_STATEFUL_DOMAINS` still overrides.
- **Production Docker image build broken by the `@openmes/ui` workspace package**: the image's `npm run build` failed with `Rollup failed to resolve import "@openmes/ui"` because `backend/package.json` depends on it via `file:../packages/ui`, but `backend/Dockerfile` never copied `packages/` into the build. The Dockerfile now copies `packages/` to `/var/www/packages/` before `npm ci` (and removes it after the build to keep the image lean); the dev-overlay frontend watcher gains a `./packages` bind mount so its runtime `npm ci` resolves the dependency and edits to `@openmes/ui` rebuild live. Only the image build was affected — PR CI runs the PHP suite, not the Docker build.

---

## [0.15.5] - 2026-06-21

### Fixed
- **German locale terminology**: "Work Order" now translates as **Fertigungsauftrag** (production order) instead of the generic *Arbeitsauftrag*, matching the MES domain — applied across all singular/plural/compound occurrences in `backend/lang/de.json`.

---

## [0.15.4] - 2026-06-19

### Added
- **German (de) locale**: OpenMES is now available in German — a complete `backend/lang/de.json` (full key-parity with English, MES terminology) plus registration as a selectable language, so German can be chosen from the language switcher (login screen, Settings → System) exactly like English / Polski / Türkçe.

### Changed
- **Material type is now optional**: a material no longer has to belong to a material type. The `materials.material_type_id` column is nullable, the create/edit form offers a "— None —" option, and the web + API validation accepts a missing type (an invalid/non-existent type is still rejected). The foreign key (restrict-on-delete) is unchanged and still applies when a type is set.

### Fixed
- **Web-shell/XSS test fixtures defanged**: the upload-sanitizer security tests embedded literal `<?php system($_GET[...])` / `<script>` payloads (used to prove the sanitizer destroys them), which matched antivirus signatures (`Backdoor:PHP/Perhetshell.A`) and got the files quarantined on checkout. The payloads are now assembled from fragments at runtime — identical test behaviour, no literal payload left in source.

---

## [0.15.3] - 2026-06-16

### Added
- **Windows installer (`install.ps1`)**: a PowerShell port of `install.sh` with the same behaviour — auto-selects a free host port (80 → 8080/8443+), generates `.env` with secure random credentials (written LF/no-BOM so values aren't corrupted), builds + starts production, waits until the app actually serves, and prints the URL + login. Run `.\install.ps1` in PowerShell with Docker Desktop (`-Interactive` to customise, `-Dev` for the watch overlay). A `.gitattributes` keeps shell scripts LF-only so a Windows checkout doesn't break the `#!/bin/bash` shebang.
- **"Ready to start" batch-step status**: a new step state between **Pending** and **In Progress**. A step is **Pending** while it's still blocked (its predecessor isn't done), becomes **Ready to start** once its prerequisites are met (first step, predecessor done/skipped, or non-sequential mode) — i.e. it's next in line and waiting for an operator — and then **In Progress** once started. Operators only see the **Start** button on Ready steps; Pending steps show as blocked. The next step is promoted to Ready automatically when the current one is completed or skipped. No schema change (the status column is a free string); existing in-flight batches are backfilled by migration, and the value syncs to live views like any other status. _(Refs [discussion #69](https://github.com/orgs/Mes-Open/discussions/69))_

---

## [0.15.2] - 2026-06-16

### Changed
- **Smoother first-run install**: `install.sh` now **auto-selects a free host port** — it prefers 80/443 and falls back to the next free port (e.g. 8080/8443) when those are taken, then wires `APP_URL` and `SANCTUM_STATEFUL_DOMAINS` to match, so `git clone && ./install.sh` works even when port 80 is occupied. It runs a **real production build** by default (Octane + the frontend baked into the image) instead of the vite-watch dev overlay (use `./install.sh --dev` for that). Container names are now **prefixable** (`${OPENMES_NAME_PREFIX:-openmmes}-<service>`) and `install.sh` derives a unique prefix from the install directory, so **several local instances can run at once without clashing on container names** (a single deployment still gets the familiar `openmmes-*` names; docs use `docker compose exec <service>` so they work regardless of the prefix). Prompts are now **non-blocking**: it runs unattended when there's no terminal (piped / CI) and treats Enter as "proceed" (`--yes` to force it) — previously a no-input run aborted with exit 1 before writing `.env` or starting anything, because a `read` under `set -e` failed on EOF. It also **reuses the existing DB/admin passwords on re-run** so they keep matching the already-initialised postgres volume (previously a re-run regenerated the password and broke DB auth). `docker-compose.yml` now defaults to `pull_policy: build`, so a plain `docker compose up` builds from the cloned source (layer-cached → instant when unchanged) rather than failing on the private image or serving a stale one; deployers pulling a published tag can set `OPENMES_PULL_POLICY=missing`. `install.sh` is also **macOS/BSD-safe** now: port detection uses a portable bash `/dev/tcp` probe (no Linux-only `ss`/`netstat` flags) and password generation runs `tr` under `LC_ALL=C` (BSD `tr` otherwise aborts on `/dev/urandom` bytes with "Illegal byte sequence").

---

## [0.15.1] - 2026-06-15

### Fixed
- **Sidecar containers raced the database migrations**: the `reverb` (and `queue`/`mqtt`/`modbus`) containers share the app image and ran the full entrypoint, so on a fresh `docker compose up` every sidecar ran `migrate`/`db:seed` concurrently with the backend — flooding the logs with `duplicate key "pg_type_typname_nsp_index"`, `relation … already exists` and `column "deleted_at" … already exists`, and crash-looping reverb. The entrypoint now runs migrations/seeders/admin-creation/scheduler **only on the primary (Octane) container**; sidecars log "skipping migrations/seeders" and start straight away.
- **Creating a division without a factory returned a 500**: `divisions.factory_id` is `NOT NULL`, but the controller validated it as `nullable`, so submitting the form without a factory (e.g. on a fresh install with none created yet) hit a Postgres NOT NULL violation. It's now `required`, returning a normal 422. Regression test added.
- **Stale caches surviving a Docker upgrade**: `bootstrap/cache` is a persisted volume, so after `git pull` + rebuild the previous release's compiled **route cache** could keep serving old middleware (e.g. the pre-0.15 `role:Admin` `/admin` group instead of `tab.access`), surfacing as a bogus **403 "user does not have the right roles"** — even for the admin. The entrypoint now wipes the route cache alongside the config/package caches before rebuilding, and resets the Spatie permission cache after seeding so the freshly-seeded roles/permissions are authoritative on every boot.

---

## [0.15.0] - 2026-06-14

### Added
- **Per-role tab access (Settings → Access)**: a new admin-only settings page with a **role × tab matrix** of checkboxes that grants each role access to individual admin-panel tabs (Orders, Production, HR, Maintenance, …). Enforced server-side by a single `TabAccessMiddleware` on the `/admin` group (each path resolves to a tab via `TabRegistry` and checks a `tab:<key>` permission), and reflected in the sidebar (tabs a role can't access are hidden). The **Admin** role is locked to full access and can never be revoked (`Gate::before` safety net), so you can't lock yourself out. Backed by Spatie permissions — no new tables; existing installs get the `tab:*` permissions (and Admin grant) via migration.
- **Optional & variant steps in process templates**: a template step can be marked **Optional** (operators may skip it during a batch) or assigned to a **variant group** — steps sharing a group are mutually-exclusive alternatives (e.g. *Matte* vs *Gloss finish*). One step per group is the **default variant** for that product (the template is product-type specific); it is pre-selected when a batch is created and its siblings start skipped, but the operator can switch with **Choose**, or skip an optional step with an optional reason. A batch can't be completed while a variant group has nothing executed (exactly one variant must run). Authored from the process-template step editor; runtime actions on the operator work-order screen.
- **Soft deletes with deletion audit (all domain entities)**: deleting anything (work orders, lots, workers, users, structure, connectivity configs, …) no longer removes the row — it is marked deleted together with **who** deleted it and when. Deletes cascade to dependent records exactly like the old DB cascades (e.g. work order → batches → steps), and the new **Admin → Trash** page lists everything deleted (item, type, user, time) with one-click restore that also brings back the records deleted along with it. Unique codes/numbers can be re-used after deletion (validation and DB unique indexes ignore trashed rows), and deleted rows never reach live-synced lists.
- **Source container on material lots**: new `source_container_no` field (scanned identifier of the physical container/pallet/drum a delivery arrived in). Scan inputs on the admin material-lot registration form and on the inbound-inspection start screen — the value entered at receiving is carried onto the material lot the inspection creates. Shown in the traceability console (lot header, ingredient-lot table, backward-trace tree) and resolvable in the genealogy search alongside lot number / supplier LOT / serial number.
- **Pallets**: new shippable-unit entity. Each pallet gets a unique `pallet_no` drawn from a dedicated Postgres sequence (format `PAL-000001`), and tracks `work_order_id`, `qty`, `status` (open / closed / shipped), `location` and `erp_reference`. Full admin CRUD under **Packaging → Pallets** (`/admin/pallets`), live-synced list.
- **Pallet labels**: new `pallet` label-template type wired into the existing template/label system. Prints QR + 1D barcode (both encoding the pallet number) plus pallet no., product, quantity and location, as PDF or ZPL. A default *Standard Pallet* template (100×100 mm) is seeded.
- **Packing-station create-pallet action**: operators can open a pallet for a work order at the scanning station; subsequent scans of that order's pieces are assigned to the open pallet (incrementing its `qty`), with a close action and one-click label print. A scan whose EAN belongs to a different work order than the open pallet is rejected.
- **Resume open pallets across shifts**: open pallets persist with their running `qty`, so a pallet started on one shift can be continued on the next. The scanning station now shows a list of all open pallets grouped by production line (derived from each pallet's work order, filterable via `GET /packaging/pallets?line_id=`), each with a **Resume** action that makes it the active pallet so further scans keep filling it instead of opening a new one.
- **Friendly in-app error page**: in production, error statuses (500/503/404/403/429) now render an Inertia `Error` page that keeps the user's chrome (sidebar) — admins/supervisors get the admin sidebar, operators their touch layout — so they can navigate away instead of landing on a bare error screen. API/JSON clients keep their normal JSON error; local/testing keep the debug page.
- **Sidebar menu search**: a search box at the top of the sidebar filters all navigation entries (including items nested in groups/subgroups) and shows a flat result list with the group path; matches both English labels and the active locale's translations. Enter opens the first result, Escape clears; on a collapsed sidebar the search icon expands it and focuses the input.
- **Shift handover screen** (Supervisor): per-line balance reconciling **produced** (operator shift entries) − **scrap** = **good**, vs **packed** (station scans), vs **WIP** (open pallets' qty + still-unpacked good output), vs **shipped** (dispatched pallets), all scoped to the active shift window. Flags discrepancies (unpacked output, awaiting shipment, over-packed). Requires supervisor confirmation to **close the shift**, which writes an immutable audit snapshot (figures + who/when + open-pallet breakdown). New `shift_handovers` table; audit history on the same screen.
- **Worker absences / availability**: record per-worker absences (vacation / sick / personal / training / other) over a date range (full-day or partial), with status (approved / pending / rejected). New admin CRUD under **HR → Absences** (`/admin/worker-absences`), live-synced list, overlap-validated. A `WorkerAvailabilityService` exposes `isAvailable()` / `isAbsentOn()` / `absentWorkerIds()` as the seam for assignment warnings and capacity planning.
- **Crew-level break windows**: define recurring intra-day breaks (e.g. lunch 12:00–12:30) that apply to a whole crew on selected weekdays. New admin CRUD under **HR → Break Windows** (`/admin/crew-break-windows`), live-synced list, overlap-validated per crew. `WorkerAvailabilityService` gains `isOnBreak()` and `crewBreakWindowsOn()` — a worker is "on break" whenever their crew is — extending the same availability seam used by absences.
- **Scrap Overview dashboard widget**: the admin dashboard gains a *Scrap (30 days)* widget showing total scrap quantity, scrap-entry count and the top scrap reason for the trailing 30 days (reuses `ScrapReportService::pareto()`, so the figures match the Scrap Reports page). Registered as the `scrap_overview` widget (enabled by default, toggleable like the other dashboard widgets) with a link through to the full scrap report.

### Changed
- **Operators granted admin tabs can reach them without leaving line selection**: an operator still lands on the line-selection screen (their primary screen) after login. When they've been granted any tab in the **Settings → Access** matrix, the operator screen shows the **same sidebar as the admin panel**, with **Lines** (back to line selection) added at the top, so they can open the granted panel pages directly with identical chrome; the panel's own sidebar likewise lists **Lines** first, so navigation is consistent both ways. Operators with no granted tab keep the plain full-screen operator view.
- **Packing station now follows the configured Shifts**: the station's "this shift" window (packed-count / history / stats) is derived from `Shift::current()` (admin → **Shifts**) instead of a hard-coded 06:00–18:00 / 18:00–06:00 split — including overnight shifts — falling back to the fixed split only when no shift is configured. The station header shows the active shift's name and window.

### Fixed
- **Demo seeder crash (#73)**: `OeeAndDowntimeDemoSeeder` still inserted downtime reasons with the removed `is_planned` column (replaced by `kind`), so `DemoDataSeeder` aborted with a PostgreSQL "undefined column" error and demo OEE/downtime data was never created. It now writes `kind` (`planned` / `unplanned` / `changeover`). Regression test added.

### Security
- **Patched dependency advisories**: updated `laravel/framework`, `phpoffice/phpspreadsheet`, `guzzlehttp/psr7`, and several Symfony components (`routing`, `http-foundation`, `http-kernel`, `mailer`, `mime`, `polyfill-intl-idn`) to their fixed releases, clearing 17 advisories — including two critical PhpSpreadsheet SSRF/RCE issues (CVE-2026-34084, CVE-2026-45034) and high-severity email-header/SMTP injection in `symfony/mime`. `composer audit` is now clean; no version constraints changed (lockfile-only update).

---

## [0.14.5] - 2026-06-12

### Fixed
- Creating/updating a maintenance schedule with an empty **Lead time (days)** crashed with a NOT NULL violation (23502): the field is validated as nullable but the column is `NOT NULL default 0`, and submitting `null` overrode the default. The controller now falls back to `0` ("generate on the due date"). Regression test added.

---

## [0.14.4] - 2026-06-09

### Fixed
- Demo tenant pruning (`tenants:prune`) crashed every minute with a 23503 foreign-key violation: deleting a tenant cascades to its users, but `packaging_checklists.checked_by`, `quality_checks.checked_by` and `process_confirmations.confirmed_by` referenced users with `restrictOnDelete`, blocking the cascade. These audit references are now `nullOnDelete` (migration), matching every other user FK. The command also isolates each tenant in its own transaction/try-catch so one bad delete can't abort the whole scheduled run.
- System Settings page no longer 500s on a fresh tenant: `showSystemSettings()` read `$rows['key']->value` which threw "Attempt to read property 'value' on null" when a `system_settings` key had not been written yet. All ~24 reads are now null-safe (`?->value`), so the page renders with defaults until settings are saved. Regression test added (renders with an empty settings table).

### Changed
- Sidebar: nav groups that have their own landing page (e.g. **Modules**) now navigate there on click instead of only expanding — previously clicking the group header did nothing visible.
- Forms (all config-driven CRUD via `ResourceForm`): a failed submit now scrolls to and focuses the first invalid field and shows an error summary at the top — the main cause of form abandonment (e.g. Material Lot registration). Required Material Lot fields gained clearer placeholders/hints.

---

## [0.14.3] - 2026-06-09

### Fixed
- Process template steps: Save / Add / Delete / Move on the step editor hit a 404 (popup) because the React page posted to the route *names* (`/update-step/{id}` etc.) instead of the actual RESTful paths (`/steps/{id}`). Corrected all five step-action URLs; added a web test pinning the literal paths.
- Live sync no longer breaks writes: a failing Reverb broadcast (e.g. server unreachable) is now caught so the originating create/update/delete still succeeds — fixes work-order actions (Accept etc.) erroring out when the broadcaster is down. Clients fall back to polling.
- Structure deletions (workstation type, workstation, site, factory, division) surface a friendly "still referenced — deactivate instead" message instead of a 500 when a foreign-key constraint is hit.

### Changed
- Work order detail: issue cards are now clickable links to the filtered issues list (previously they looked interactive but did nothing).
- BOM material picker: the unit of measure is shown in the material dropdown and next to "Quantity per Unit", quantity has a helper hint, and an auto-filled default scrap % is now labelled.
- Form guidance: the user form's worker-profile section is now a collapsible block (collapsed by default, auto-expanded when editing an account that already has one); the tool and material forms gained helper hints clarifying optional/ERP fields and tracking modes.

---

## [0.14.2] - 2026-06-09

### Fixed
- Bare-hosting install wizard could not render (HTTP 500 / blank page): the shipped `.env` defaults to database-backed sessions (correct for the Docker stack, whose entrypoint marks the app installed before serving), so on a plain PHP host every request — including the installer itself — queried a database that does not exist yet. The app now forces file-based session/cache drivers while the `storage/installed` flag is absent, so the wizard boots without a database; once installed, the configured drivers and the migrated `sessions` table take over. No effect on Docker (already installed at boot) or the test suite (`runningUnitTests` guard).
- A finished bare-hosting install no longer goes live as `APP_ENV=local` / `APP_DEBUG=true`: completing the wizard now writes `APP_ENV=production` and `APP_DEBUG=false` (the environment step is otherwise skipped because `public/index.php` auto-generates `APP_KEY`).

---

## [0.14.1] - 2026-06-09

### Fixed
- Inertia page resolution on case-sensitive filesystems: published `config/inertia.php` pinned to `resources/js/Pages` (the package default points to lowercase `js/pages`, which never resolves on Linux/CI and broke `assertInertia()->component()` page-existence checks).

### Changed
- Release packaging: the `Release` GitHub Actions workflow no longer attempts to push the version bump to the protected `main` branch (which aborted the run before any artifact was built). It now builds a **self-contained** distributable ZIP — source plus bundled `vendor/` and `backend/public/build/` — so the package installs with no `composer install`/`npm build` step, going straight into the browser-based setup wizard.

---

## [0.14.0] - 2026-06-08

### Added
- Scrap reason codes - categorized defect tracking per work order: `scrap_reasons` with a 5M Ishikawa category (material/machine/method/man/environment), admin CRUD + activate/deactivate, and 5 seeded default reasons (#13)
- Operator scrap reporting on the work order detail page (reason, quantity, notes); `scrap_entries` link to the work order and optionally to a batch step and shift, with a per-work-order total scrap quantity and a derived quality % metric (#13)
- Scrap reports: Pareto by reason, scrap rate per line, and scrap trend over time (Chart.js), plus REST API endpoints `reports/scrap-pareto`, `reports/scrap-rate`, scrap-reason read/CRUD and scrap-entry report/list (#13)
- Work Order History: relocated Reports into its own nav group (between Production and Structure) and turned it into a read-only historical analysis view over finished orders (DONE / CANCELLED / REJECTED). Filter by status, line, product type, full-text (order no. / LOT) and date — with day presets (today, yesterday, last 7/30 days, this/last month, custom range, all time). Summary aggregates (orders, produced, planned, avg execution time, on-time %), CSV export, and a deep per-order drill-down: execution timeline, batches with assigned LOTs, steps with start/end times, duration and operator, material genealogy (consumed lots), quality checks and issues raised. All execution data is retained indefinitely.
- Production Cost report: per-work-order costing that sums material + labor + additional costs into a total and a cost-per-unit, with a detailed per-line breakdown (each material qty x unit price, each worker's hours/pieces x rate, each additional cost). Material cost uses actual recorded consumption (price snapshotted at consumption time for stable history) and falls back to the BOM recipe; labor cost is driven by per-worker pay mode. Filterable list (line, product, date presets) with summary cards and CSV export, under the Reports nav group.
- Per-worker compensation: pay type (hourly / weekly / piece rate) and rate set on the worker edit form. Hourly bills rate x hours on the order; weekly converts the salary to an effective hourly rate via a configurable `standard_weekly_hours`; piece rate bills rate x pieces, splitting a work order's output across piece-rate workers proportionally to their logged hours. The wage group remains a fallback when no per-worker rate is set.
- LOT number pattern generation: build LOT identifiers from composable tokens (e.g. `prefix-[date]-[numeric]-[hourly]`) — operators define the parameter set once and the system renders consistent, collision-safe LOT numbers per work order (#55)
- Process template photos: attach reference photos to a process template, with a hardened upload path — every image is fully decoded and re-encoded server-side (`ImageSanitizer`, GD) to strip EXIF/polyglot payloads, accepting only JPEG/PNG/WebP (#56)
- Per-step process photos: one reference photo per production step (rather than a single photo for the whole template), shown inline on the operator's work order view so each step carries its own visual instruction (#63)
- Operators on the line can view the full process-build photos for the product they are working on, read-only (#58)
- Inspection plan versioning: plans carry a version number and `published_at`; editing a published plan creates a new immutable version, and recorded inspection results store the exact plan version used, so historical results stay reproducible (#62)

### Changed
- i18n: the UI-language whitelist is now single-sourced from `config('app.available_locales')`; date/time and number formatting is locale-aware (BCP-47 mapping) instead of a hardcoded clock locale, and `APP_TIMEZONE` is honoured across the app (#57)
- Login screen is fully translated (#54)
- Reports nav entry moved out of the Admin group into a dedicated Reports group (Scrap Reports moved alongside it); the previous aggregate KPI dashboard was replaced by the Work Order History view.
- Worker create/update validation moved into dedicated Form Requests (`StoreWorkerRequest` / `UpdateWorkerRequest`).

---

## [0.13.0] - 2026-05-31

### Added
- Two-Factor Authentication (2FA): TOTP with QR setup, 8 one-time recovery codes (encrypted/bcrypt), login challenge, rate limiting, enable/disable with password (#41)
- Workstation routing: optional mode restricting each operator to steps assigned to their own workstation, enforced by a single server-side guard in `BatchService` (covers both the Livewire UI and the REST API)
- Machine connectivity — protocol-agnostic signal pipeline: machine tags, workstation state machine, automatic downtime from machine state, per-workstation OEE, Live Machine Monitor
- Modbus TCP connector: poller daemon (`modbus:poll`), in-PHP simulator (`modbus:simulate`), tag editor and CRUD (#24)
- OPC UA connector: gateway sidecar (`opcua-gateway/`, Node.js node-opcua) bridging to a protocol-agnostic ingest API, node editor and CRUD (#23)
- Runtime health awareness: connection pages show whether the required daemon/container is running, with copy-paste start commands (bare metal + Docker)
- Material traceability / genealogy: formal batch-output -> input-lot link (`material_lots.source_batch_id`), traceability console (forward/backward trace by finished LOT / material lot / supplier LOT / serial number), per-unit serial tracking (`serial_units`, `unit_step_history`) with parameter snapshots and API
- Turkish (Turkce) as a third UI language (1253 strings, English-first preserved) (#44)
- Real-time polling for operator queue and workstation views (work flows between stations automatically)
- Alerts: show all open issues (not just blocking), with real-time polling and alert sound
- Maintenance reminder popup with sound for supervisors and operators
- Maintenance events on the schedule planner (weekly + hourly Gantt), recurring blocks across the full visible range, `scheduled_end_at` (start + end time)
- Production quantity correction with a configurable edit policy (none / timed / full)
- Full configuration export/import (JSON): lines, products, templates, materials, shifts, ISA-95 and more, upsert-based to preserve FK relations, with a forbidden-keys whitelist
- Import buttons and example CSV downloads on Materials, Product Types and Lines
- Opt-in `docker-compose` services: `modbus-poller`, `opcua-gateway` (connectivity profile), `queue-worker` (workers profile)
- `docs/machine-connectivity.md`: signal pipeline, protocols, how to add a new protocol, and intentionally-deferred items (Reverb, write-back, real-server OPC UA test) with rationale

### Fixed
- Schedule planner: overlapping work orders stacked in lanes on the hourly Gantt; drag-and-drop no longer drops a work order when moved to another line; maintenance block position corrected (diffInMinutes argument order)
- Config import: upsert instead of truncate to preserve FK relations with production data; PostgreSQL savepoints for per-row error recovery
- Carbon 3 signed-`diffInSeconds` fixes in machine state durations and availability calculations
- Restore Polish packaging/label translations dropped in an earlier merge conflict (#47)

### Security
- CORS defaults are now fail-closed: empty allowed-origins blocks all, GET/POST only, no preflight cache
- Ownership check on production quantity corrections; hardened settings import

### Changed
- Packaging module views: hardcoded Polish strings replaced with `__()` translations (#43)
- License switched from MIT to AGPL-3.0

## [0.12.0] - 2026-05-24

### Added
- ISA-95 / IEC 62264 foundations (equipment hierarchy, material lots, process segments, personnel classes, quality disposition)
- Minute-level production planning with hourly Gantt view (drag, resize, cross-line moves)
- Material allocation hardening (lot picking, stock movements, reservation system)
- Activity Logs and System Logs with live tail and detail modal
- Maintenance overhaul: recurring schedules, redesigned forms and index
- Updater hardening (8/8): snapshot/rollback, SHA256 checksum, background job, maintenance mode, audit trail
- Inbound quality inspection workflow with dashboard widget
- OEE dashboard: one-click PDF download, shift breakdown, per-line trend
- Extended demo seeder: shifts, materials, lots, ISA-95 hierarchy, skills, segments, maintenance, OEE records
- Packaging moved from module to core: label templates, PDF label generation
- Security Policy (SECURITY.md) and Code of Conduct
- Screenshots in README (dashboard, planner weekly/hourly, operator queue/workstation)

### Fixed
- Sidebar "Orders" group: label now navigates to Work Orders, chevron toggles submenu
- Schedule planner: prev/next preserves view mode, correct step per mode (daily=1 day, weekly=1 week, monthly=1 month)
- Unassign clears planned_start_at/planned_end_at
- Max validation (99999999) on planned_qty across all controllers
- SQL errors hidden from users in production (generic message + report())
- CSV formula injection neutralization in all exports
- PR review fixes: __() translations, raw SQL replaced with Query Builder, hardcoded URL moved to config


## [v0.13.0] - 2026-05-30

### Added
- OPC UA gateway + runtime health awareness
- Modbus TCP + protocol-agnostic machine signal pipeline
- material genealogy — lot-link, console, serial units
- add Turkish (Türkçe) as a third UI language
- workstation routing — restrict operators to their own station
- Two-Factor Authentication with TOTP and recovery codes (#41)
- add real-time polling for workstation queue and production view
- maintenance reminder popup with sound for all users (supervisors, operators, admins)
- generate recurring maintenance blocks for entire visible range (weekly shows every week, not just next_due)
- show upcoming recurring maintenance on planner from schedules (not just existing events)
- add scheduled_end_at — maintenance events have start and end time on planner
- show maintenance events on planner (weekly, hourly views)
- show ALL open issues (not just blocking), add real-time polling with alert sound
- full config export/import — lines, products, templates, materials, shifts, ISA-95, and more
- add settings import (JSON upload) with security whitelist
- add Import button + example CSV download on Materials, Product Types, Lines; add Settings export
- stack overlapping WOs in lanes on hourly Gantt view instead of overlapping
- production quantity correction — configurable edit policy (none/timed/full)

### Fixed
- restore Polish packaging/label translations dropped in merge conflict
- replace hardcoded Polish strings with __() translations
- security review
- correct maintenance block position — diffInMinutes argument order was reversed
- maintenance blocks top-aligned and more visible on hourly Gantt (bg-purple-200, shadow, top instead of bottom)
- pass maintenanceEvents to hourly partial (was missing from include)
- increase maintenance event block size on hourly Gantt (24px→36px, bolder text)
- reported issue with packing
- config import — use savepoints for PostgreSQL error recovery, add unique keys for more tables
- config import uses upsert instead of truncate to preserve FK relations with production data
- restrict CORS defaults — empty origins (block all), GET/POST only, no preflight cache
- ownership check on production corrections, harden settings import
- update planned_start_at/planned_end_at on drag & drop to prevent WO disappearing on line change

## [0.11.1] - 2026-05-19

### Fixed
- Version file not updated for v0.11.0 release (caused "Update available" banner)
- Alerts page 500 error (Carbon diffForHumans() invalid argument)

## [0.11.0] - 2026-05-19

### Added
- Production planner with Gantt shift grid, weekly/daily/monthly views
- Drag & drop work order scheduling with shift-precise placement
- Real-time schedule updates with polling + WebSocket support
- Live order tracking panel + overdue visual on schedule planner
- Tabbed system settings (General, Production, Schedule, Security, Data)
- Overdue work order highlighting (red rows in admin/supervisor views)
- Download-based updater replacing exec git pull

### Fixed
- Security hardening: CRITICAL (C1-C3) + MEDIUM (M2-M6) vulnerabilities
- CORS admin settings, WorkOrder authorization
- CheckInstallation removed from global middleware
- Sidebar cleanup (removed duplicate Shifts link, Integrations link)

## [0.9.0] - 2026-05-14

### Added
- Full i18n system with language selector (EN/PL)
- 1178 translation keys covering all views
- Dashboard widget system (enable/disable/reorder from Settings)
- OEE overview section on dashboard with A/P/Q gauges
- Favicon from getopenmes.com
- Workstation view improvements (info button, report issues, stronger row colors)
- Optional marketing consent checkbox on registration

### Fixed
- Session expired (419) redirect to login instead of blank error
- Removed Microsoft Clarity tracking script
- Default to light mode (ignore system dark preference)

## [0.8.0] - 2026-05-12

### Added
- Onboarding wizard (4-step setup guide for first-time admins)
- Welcome popup on first admin login
- Help icon linking to onboarding wizard

## [0.7.0] - 2026-05-10

### Added
- Bill of Materials (BOM) module
- LOT tracking, workstation assignment, batch release workflow
- Operator production controls UI + supervisor dashboard
- Process confirmations, quality checks, packaging checklist

## [0.6.0] - 2026-05-07

### Added
- PIN login, workstation view, shifts, view templates
- Mobile API with Sanctum authentication
- OpenAPI documentation (Scramble)

## [0.5.0] - 2026-05-03

### Added
- User self-registration (Operator role, disabled by default)
- Multi-tenant registration (isolated Admin workspaces)
- Demo account expiry (3h countdown)
- Registration log

### Fixed
- Bug fixes, UX improvements, module support

## [0.4.1] - 2026-04-30

### Fixed
- Critical and high security vulnerabilities

## [0.4.0] - 2026-04-28

### Added
- MQTT machine connectivity module
- Barcode scanning (Packaging module)

## [0.3.0] - 2026-04-20

### Added
- Plug-and-play ZIP release with vendor and assets
- WordPress-style browser-based installation wizard
- Auto-setup on Docker Compose (migrations + seed + admin)
- MariaDB, MySQL, SQLite support alongside PostgreSQL
- Update check and apply (banner for Admin)

---

[Unreleased]: https://github.com/Mes-Open/OpenMes/compare/v0.15.5...develop
[0.15.5]: https://github.com/Mes-Open/OpenMes/compare/v0.15.4...v0.15.5
[0.15.4]: https://github.com/Mes-Open/OpenMes/compare/v0.15.3...v0.15.4
[0.15.3]: https://github.com/Mes-Open/OpenMes/compare/v0.15.2...v0.15.3
[0.15.2]: https://github.com/Mes-Open/OpenMes/compare/v0.15.1...v0.15.2
[0.15.1]: https://github.com/Mes-Open/OpenMes/compare/v0.15.0...v0.15.1
[0.15.0]: https://github.com/Mes-Open/OpenMes/compare/v0.14.5...v0.15.0
[0.14.5]: https://github.com/Mes-Open/OpenMes/compare/v0.14.4...v0.14.5
[0.14.4]: https://github.com/Mes-Open/OpenMes/compare/v0.14.3...v0.14.4
[0.14.3]: https://github.com/Mes-Open/OpenMes/compare/v0.14.2...v0.14.3
[0.14.2]: https://github.com/Mes-Open/OpenMes/compare/v0.14.1...v0.14.2
[0.14.1]: https://github.com/Mes-Open/OpenMes/compare/v0.14.0...v0.14.1
[0.14.0]: https://github.com/Mes-Open/OpenMes/compare/v0.13.0...v0.14.0
[0.11.1]: https://github.com/Mes-Open/OpenMes/compare/v0.11.0...v0.11.1
[0.11.0]: https://github.com/Mes-Open/OpenMes/compare/v0.9.0...v0.11.0
[0.9.0]: https://github.com/Mes-Open/OpenMes/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/Mes-Open/OpenMes/compare/v0.7.0...v0.8.0
[0.7.0]: https://github.com/Mes-Open/OpenMes/compare/v0.6.0...v0.7.0
[0.6.0]: https://github.com/Mes-Open/OpenMes/compare/v0.5.0...v0.6.0
[0.5.0]: https://github.com/Mes-Open/OpenMes/compare/v0.4.1...v0.5.0
[0.4.1]: https://github.com/Mes-Open/OpenMes/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/Mes-Open/OpenMes/compare/v0.3.0...v0.4.0
[0.3.0]: https://github.com/Mes-Open/OpenMes/releases/tag/v0.3.0
