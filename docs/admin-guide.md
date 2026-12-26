# Admin Guide

This guide covers installation, configuration, and administration of OpenMES.

---

## Table of Contents

- [Installation](#installation)
- [First Steps After Installation](#first-steps-after-installation)
- [User Management](#user-management)
- [Production Structure](#production-structure)
  - [Factories and Divisions](#factories-and-divisions)
  - [Lines](#lines)
  - [Workstations](#workstations)
- [Product Configuration](#product-configuration)
  - [Product Types](#product-types)
  - [Process Templates](#process-templates)
- [Work Orders](#work-orders)
  - [Creating Orders Manually](#creating-orders-manually)
  - [Cancelling and reopening](#cancelling-and-reopening)
  - [Importing data (Admin → Import)](#importing-data-admin--import)
- [HR Management](#hr-management)
- [System Settings](#system-settings)
  - [Production Period](#production-period)
  - [Overproduction](#overproduction)
  - [Sequential Steps](#sequential-steps)
  - [Configuration and Scenario Files (Settings → System → Data)](#configuration-and-scenario-files-settings--system--data)
- [Warehouses](#warehouses)
  - [Setting Up Warehouses](#setting-up-warehouses)
  - [Stock Documents](#stock-documents)
  - [Syncing Stock With an ERP](#syncing-stock-with-an-erp)
- [Modules](#modules)
  - [Enabling and Disabling Modules](#enabling-and-disabling-modules)
  - [Installing a Module from ZIP](#installing-a-module-from-zip)
- [API Keys](#api-keys)
- [Shifts](#shifts)
- [Dashboard: Production Flow](#dashboard-production-flow)
- [Audit Logs](#audit-logs)
- [Maintenance](#maintenance)
- [Updates](#updates)

---

## Installation

> Deploying OpenMES in a plant for the first time? This chapter covers the software.
> The [Implementation Runbook](implementation-runbook.md) covers the whole procedure
> around it — infrastructure, configuration order, master data, pilot, go-live and
> handover.

### Prerequisites

- Docker 20.10+ and Docker Compose
- Git

### Steps

```bash
# 1. Clone the repository
git clone https://github.com/Mes-Open/OpenMes.git
cd OpenMes

# 2. Start containers
docker-compose up -d

# 3. Open browser
# Navigate to http://localhost
```

The web installer will guide you through three steps:
1. **Basic Configuration** — site name, URL and the **plant timezone**
2. **Database Configuration** — PostgreSQL connection details
3. **Admin Account** — your admin username, email, and password

After completing the wizard, the system is ready.

> **Plant timezone.** Pick the timezone of the *plant*, not of the server: every
> timestamp, report boundary and shift edge is expressed in it, so a mismatch makes
> a day's report cover different hours than the shift that was worked. The wizard
> stores it in the database, and that value takes precedence over `APP_TIMEZONE` —
> on Docker the environment variable comes from `docker-compose.yml` and cannot be
> changed from inside the application.

### Production Deployment

For production use, see the deployment notes in the main README. Ensure:
- `APP_DEBUG=false` in your `.env`
- HTTPS is configured (use a reverse proxy like Caddy or Nginx)
- The `.env` file is secured and not committed to version control

---

## First Steps After Installation

After installing, complete this checklist:

1. **Create production lines** — at least one line is required before operators can work
2. **Add users** — create accounts for supervisors and operators
3. **Assign users to lines** — operators must be assigned to see their queue
4. **Create product types** — categories for your products
5. **Create process templates** — step-by-step workflows for each product
6. **Import or create work orders** — orders to be produced
7. **Load sample data** (optional) — Settings → Sample Data loads realistic test data

---

## User Management

Go to **Admin → Users** to manage accounts.

### Roles

| Role | Access |
|---|---|
| `Admin` | Full system access: settings, all data, user management |
| `Supervisor` | Accept/reject orders, manage issues, view reports |
| `Operator` | View assigned line queue, execute steps, report issues |

### Creating a User

1. Click **New User**
2. Fill in username, email, password, and select a role
3. For Operator/Supervisor roles, assign them to one or more lines
4. Click **Save**

### Quality Permissions (Inbound Inspections)

Two permissions control inbound inspections, in the API and on the operator tablet alike:

| Permission | Allows |
|---|---|
| **Quality inspector** (`inspections.perform`) | Start an inspection, record results, complete it |
| **Quality disposition** (`inspections.disposition`) | Decide on the inspected lot (accept, quarantine, scrap, …). Includes the inspector permission |

Completing an inspection puts the lot into stock only when the person completing it also holds
**Quality disposition**; otherwise the lot is created when somebody with that permission applies the
disposition.

- **One person:** Admin → Users → open the account → **Quality permissions** → tick the permission → **Save Changes**.
- **A whole role:** Settings → Access → **Quality** table.

Supervisors get both permissions the first time an installation is upgraded to this version; after that,
the roles keep whatever Settings → Access says. Admins always have both. An operator with either
permission sees an **Inspections** tab in the operator interface.

### Tab Access (Settings → Access)

The table grants each role the tabs of the admin panel (`/admin/...`). Admin always has every tab.
Keep in mind:

- **The tab table does not touch the Supervisor and Operator screens.** Those come with the role.
  Taking the *Import* or *Customers & order data* tab from Supervisor removes the admin-panel pages
  only; a supervisor still imports orders and edits customers on their own screens (`/supervisor/...`).
- **A tab is not read-only.** A role with a tab can do on its pages everything the role is otherwise
  allowed to do — create, edit, delete — not only look. There is no view-only level.
- **Creating and editing work orders needs a permission on top of the *Orders* tab.** Those come with
  the role and are listed read-only below the table.

The **Quality** table on the same page is different: it is not tied to any tab. The
[quality permissions](#quality-permissions-inbound-inspections) open the operator's **Inspections**
view, and with **Quality disposition** a person decides on inspected lots there — with no admin tab at
all. Removing tabs does not restrict them; untick them in the Quality table.

### Assigning Lines

Operators see only the lines they are assigned to. Assign lines:
1. Open the user's profile
2. In the **Lines** section, select lines from the list
3. Save changes

---

## Production Structure

### Factories and Divisions

Use **Factories** and **Divisions** to organise your physical locations:
- Factory → Division → Line → Workstation

Navigate to **Admin → Structure → Factories** and **Admin → Structure → Divisions**.

### Lines

Lines are the core production units. Each work order is assigned to a line.

1. Go to **Admin → Production → Lines**
2. Click **New Line**
3. Enter name, code, and optionally assign a division
4. Set `Active` to true for the line to appear in operator selection
5. Save

### Workstations

Workstations are individual machines or work positions within a line.

1. Go to **Admin → Structure → Workstations** (or from within a Line's detail page)
2. Assign a workstation type, line, and optionally a division

---

## Product Configuration

### Product Types

Product types are categories that group similar products.

1. Go to **Admin → Production → Product Types**
2. Create types (e.g. "Wooden Chair", "Metal Frame", "Assembly Kit")

### Process Templates

Process templates define the step-by-step production workflow for a product.

1. Go to **Admin → Production → Process Templates**
2. Click **New Template**
3. Add steps with:
   - **Name** — e.g. "Cut", "Drill", "Paint", "Assembly", "Quality Check"
   - **Order** — sequence number
   - **Required role** — optional, restrict step to a specific role
4. Assign the template to one or more product types

When creating work orders, selecting a product type automatically selects the associated process template.

---

## Work Orders

### Creating Orders Manually

1. Go to **Admin → Work Orders → New**
2. Fill in:
   - **Order number** (unique)
   - **Product name**
   - **Quantity**
   - **Line** (production line)
   - **Product type** and **Process template**
   - **Due date** and **Priority** (1–5)
   - Week/month/year numbers (if production period is configured)
3. Save — the order is created with status **Pending**

A supervisor must accept the order before operators can work on it.

### Cancelling and reopening

Cancelling or rejecting an order keeps what its unfinished batches have used and returns
the rest to stock and to its lots. It works the same from the order page, the status in
the edit form, the bulk actions, the API, the ERP and machine messages. Finished batches do not change.

- **Recorded usage** (**Materials → Record consumption**) is kept as it is, including
  scrap. Record it before you cancel the order: it cannot be changed afterwards.
- **Without a record,** material counts as used for the pieces that its step has passed
  on, scrapped or holds for rework, and for pieces reported on the order itself. Material issued at the start of a batch belongs to the first step
  started, so once that step is finished, all of it counts as used.
- **Lots:** each picked lot keeps what its warehouse was charged for it or, if nothing
  was charged, its share of what was used. It stays traceable.

No step of a cancelled or rejected order can be started, finished or skipped.

Cancelling a single batch (through the API) follows the same rules, but for good: a
cancelled batch cannot be reopened. What it used is included in the order's release
document.

Reopening the order takes the returned material again, from the same lots where they
still have it. It is refused when there is not enough material and negative stock is
blocked, when the released lots cannot cover it, or when the material has been deleted.

Orders and batches cancelled before this version are not changed. Any material those
orders still hold stays reserved.

### Importing data (Admin → Import)

One importer loads master data and orders from spreadsheets — the same screen for
every entity, in the style of a shop-system import page:

1. Go to **Admin → Import** (supervisors: **Supervisor → Orders → Import**, work orders only).
   The page sits on its own `import` tab in Settings → Access; after an upgrade only
   Admin holds it.
2. Pick **what to import**: product types, materials, work orders or bills of materials.
   The right-hand panel lists the **available fields** for that entity (required ones
   starred) and offers a **sample CSV** per entity.
3. Upload a `.csv`, `.txt`, `.xls` or `.xlsx` file (max 32 MB). For CSV you can pin the
   **field separator** (auto-detected by default: `;`, `,` or tab) and the **encoding**
   (UTF-8, ISO-8859-1, Windows-1250 for older Polish exports).
4. Set the run options for the entity — the **strategy** (insert or update / insert only /
   update only / error on duplicates), and per entity: the external system and category
   filter (product types, materials), a default material type, a target line and planning
   period (work orders), replace vs merge (recipes).
5. **Map columns**: each file column is assigned to a field. Columns are auto-detected from
   common English and Polish headers; work orders also accept `custom:<key>` targets that
   are kept as extra data on the order. Mappings can be saved as **profiles** and reused.
6. **Run**: the import is queued and processed in the background. The run page shows a
   live progress bar and, when done, per-row errors with the file line, the field and the
   reason — downloadable as CSV. The **Recent imports** list on the import page updates
   live as well.

Rows are processed independently: one bad reference never fails the whole file. The
older addresses (`/admin/csv-import`, `/admin/materials-import`) redirect here.

Sample files for every entity, matched to the demo data, live in
[`docs/import-samples/`](import-samples/README.md).

---

## HR Management

OpenMES includes basic HR tracking linked to production:

- **Workers** — Shop floor workers (separate from system users)
- **Crews** — Work groups assigned to shifts
- **Skills** — Competency tracking
- **Wage Groups** — Pay classification (for reporting)

Navigate to **Admin → HR** to manage these.

---

## System Settings

Go to **Settings → System** (Admin only).

### Production Period

Controls whether work orders must specify a week or month number:

| Value | Behavior |
|---|---|
| `none` | No period required |
| `weekly` | Week number required on all orders |
| `monthly` | Month number required on all orders |

### Overproduction

`allow_overproduction`: if enabled, operators can produce more units than planned on a work order. If disabled, the batch completion form enforces the planned quantity as a ceiling.

### Sequential Steps

`force_sequential_steps`: if enabled, operators must complete steps in defined order. If disabled, steps can be completed in any order.

### Currency

**General → Currency** sets the one currency (ISO 4217 code) of the installation. New
installations start on PLN. Every pay rate (HR → Workers, form and detail page) and every
amount in the Production Cost Report (list, detail and CSV export) is shown in it. Changing
it relabels amounts; it does not convert them — there is no exchange-rate conversion.

Material prices, additional costs and cost sources keep the currency they were recorded
in (new materials get the installation currency). When such an amount is in a different
currency — for example sample-data materials priced in PLN on an EUR installation — the
cost report highlights those lines, names the currency in its warning and adds them to the
totals without conversion. Update the prices to the installation currency to clear it.

Only the codes listed in the dropdown are accepted (the same list applies to
`PUT /api/v1/system/settings/default_currency`). To support another code, add it to
`App\Support\CurrencyRegistry::CURRENCIES`.

### Configuration and Scenario Files (Settings → System → Data)

**Import** on the Data tab (Admin only) takes a JSON file with a plant's configuration,
an example production history, or both. The file is applied in one transaction: if
anything in its `scenario` fails, nothing from the file is saved and the message names
the entry that failed. **Export** writes the configuration in the same shape.

A clean start for testing a file is **Reset system** on the same tab, then the
configuration file, then the production flow mode the scenario needs (Settings →
Production), then the scenario file.

**Configuration.** One array per table (`warehouses`, `lines`, `workstations`, `material_types`,
`materials`, `product_types`, `line_product_type`, `process_templates`, `template_steps`,
`bom_items`, `lot_sequences`, `label_templates`, `scrap_reasons`, `shifts`, …) plus
`system_settings` as `key: value`.

- A row's `id` is the file's own reference. Foreign keys point at those ids, for
  example a workstation's `line_id` or a BOM item's `template_step_id`. They are
  remapped to the ids the rows get in this database, so the file never depends on the
  database's numbering.
- Rows are matched on their natural key: a code, a name, or a combination such as a
  routing's product and name, or a step's routing and number. Importing the same file
  again updates rows instead of duplicating them.
- Tables are applied in dependency order, whatever order the file uses. Unknown columns
  are ignored.
- `workers` are matched on their code and keep their workstation. With the Enterprise
  module installed, `skills` and `worker_skills` (`worker_id`, `skill_id`, `level` and
  the certification dates `certified_from` / `certified_until`) come in too. Pay
  (`pay_type`, `pay_rate`, `pay_currency`, wage group) is never read from a file and
  never exported: a configuration file gets passed around, payroll does not.
- Settings take the settings form's own keys. Infrastructure and security keys are
  never read from a file, and neither is the production flow mode: switch it under
  **Settings → Production**, where its checks run. A timezone is taken only when it is a
  valid zone.

```json
{
  "system_settings": { "language": "pl", "app_timezone": "Europe/Warsaw" },
  "lines": [{ "id": 1, "code": "L1", "name": "Line 1" }],
  "workstations": [{ "id": 1, "code": "ST-A", "name": "Assembly", "line_id": 1,
                     "operator_screens": ["queue", "workstation", "unit_labels"] }],
  "product_types": [{ "id": 1, "code": "PRD-A", "name": "Product A" }],
  "process_templates": [{ "id": 1, "product_type_id": 1, "name": "Routing A", "is_active": true }],
  "template_steps": [{ "id": 1, "process_template_id": 1, "step_number": 1,
                       "name": "Assemble", "workstation_id": 1 }]
}
```

**Production scenario.** A `scenario` section replays shop-floor work on top of the
configuration. Each event goes through the same service the operator screens use, so
statuses, quantities, consumption and unit history come out as the line would produce
them. The clock is set to each event's time, so durations and waiting times look like a
real shift.

- `requires.production_flow_mode` makes the import refuse to run under the other
  flow mode.
- `users` creates accounts: `username`, `name`, `role`, `lines`, `workstation` and
  `password`; `"account_type": "workstation"` makes a bench's own terminal login, locked
  to its `workstation`. An existing account is used as it is and never changed.
- `material_lots` adds lots: `material` is the code, plus `lot_number`, `quantity`,
  `received`, `supplier_lot_no` and `extra_data` — an object kept on the lot as it is,
  for example a material certificate's heat number, steel grade, standard and
  certificate number. A lot number that already exists is left as it is.
- `events` is the timeline. Each event has `do` and `at`. The acting user is `by`, and
  the importing admin acts when `by` is left out. Configuration is referenced by code.

Event times are relative to the import and must be in time order:

| `at` | Meaning |
|---|---|
| `-2d 07:30` | two days before the import, at 07:30 |
| `-3h20m` | 3 h 20 min before the import |
| `+4m` | 4 minutes after the previous event |
| *(omitted)* | 10 seconds after the previous event |

Events happen in the past. Only a schedule window and a due date may lie ahead, for
example `+1d 06:00`.

| `do` | Fields | Does what the screen does |
|---|---|---|
| `work_order` | `order_no`, `product`, `line`, `quantity`, `due`, `customer_order_no`, `description`, `bom` | creates the order; `bom` names the routing(s) it is made with — one name or a list, newest version of each name — and without it the order takes the product's newest active routing |
| `schedule` | `order`, `start`, `end`, `line`, `shift`, `force` | places it on the planner; an overlap on the line is refused unless `force` |
| `batch` | `order`, `quantity`, `lot` (`auto` draws one), `workstation` | issues a batch |
| `step_start` / `step_log` / `step_complete` | `order`, `batch` (default 1), `step`; `good`, `scrap`, `note` for a log | starts, logs and closes a step |
| `unit_start` | `order`, `ref`, `psn` (`auto` draws one), `workstation` | starts a unit on its PSN |
| `subassembly` | `order`, `material`, `sn`, `ref`, `workstation` | registers a sub-assembly by its own serial where it is made |
| `unit_serial` | `unit`, `sn` (`auto`), `workstation` | binds the SN label to the unit |
| `component` | `unit`, `identifier`, `material`, `step`, `workstation` | scans a component into the unit |
| `test` | `unit`, `workstation`, `result`, `steps` (`name`, `value`, `unit`, `low`, `high`, `verdict`), `duration_s` | files a tester's run; the failed-test policy applies |
| `block` / `unblock` / `scrap` | `unit`, `reason` (an error code for `block`), `note`, `workstation` | holds, releases or scraps a unit |
| `pack` | `unit`, `workstation`, `weight_g`, `pallet` | scans the unit at the packing bench; a carton opens by itself |
| `carton_close` | `order`, `pallet`, `workstation` | closes the open carton and puts it on the pallet |
| `pallet_open` / `pallet_close` / `pallet_ship` | `order`, `ref`, `pallet`, `workstation` | creates, closes or ships a pallet |

`unit` and `pallet` take the `ref` given when the unit or pallet was created, or its
real number.

A scenario is history, not configuration: it is not matched and updated like the
tables above. Importing the same scenario a second time stops at its first
`work_order` event, because that order number already exists, and nothing from the
file is saved. To replay a scenario, start from **Reset system** or change the order
numbers.

```json
{
  "scenario": {
    "requires": { "production_flow_mode": "transfer" },
    "users": [{ "username": "op-a", "name": "Operator A", "role": "Operator", "lines": ["L1"], "password": "…" }],
    "events": [
      { "at": "-1d 07:00", "do": "work_order", "order_no": "WO-1", "product": "PRD-A", "line": "L1", "quantity": 2 },
      { "at": "+1m", "do": "batch", "order": "WO-1", "quantity": 2 },
      { "at": "+2m", "do": "step_start", "order": "WO-1", "step": 1, "by": "op-a" },
      { "at": "+1m", "do": "unit_start", "order": "WO-1", "ref": "u1", "workstation": "ST-A", "by": "op-a" },
      { "at": "+5m", "do": "step_log", "order": "WO-1", "step": 1, "good": 1, "by": "op-a" },
      { "do": "schedule", "order": "WO-1", "start": "-1d 07:00", "end": "-1d 15:00" }
    ]
  }
}
```

---

## Warehouses

Warehousing is an optional module — enable **Warehouses** under
**Settings → System → Modules** (see [Modules](#modules)). With it off, the pages
below are hidden and nothing in this section applies.

> Rolling this out on an existing production install? Follow the
> [Warehouses & ERP Sync rollout runbook](warehouse-erp-rollout.md) — it covers the
> deployment order, loading opening stock, the acceptance test and the rollback path.

### Setting Up Warehouses

1. Go to **Admin → Production → Warehouses → All Warehouses**
2. Click **+ New Warehouse** and give it a **code**, a **name** and a **kind**:
   - **Raw materials** — materials are issued out of it
   - **Finished goods** — product is received into it
   - **Mixed** — both
3. Optionally set an **ERP code** — the identifier of the same warehouse in your
   ERP, so stock syncs and documents can be matched up on both sides
4. Tick **Default for its kind** on the warehouse that should be used whenever an
   import or an automatically generated document names no warehouse

Set one default for raw materials and one for finished goods before you rely on
automatic document generation — without them, nothing is generated.

**Admin → Production → Warehouses → Stock On Hand** shows live balances. A row with
an empty **Lot** column (shown as *total*) is the item's total in that warehouse;
rows carrying a lot are its breakdown — don't add the two together.

A warehouse that still holds stock or carries documents cannot be deleted;
deactivate it instead.

### Stock Documents

**Admin → Production → Warehouses → Stock Documents** lists the warehouse paperwork:

| Type | Meaning |
|---|---|
| **Material release** | Raw material leaving a warehouse for production |
| **Material receipt** | Raw material arriving (ERP receipt, return from the floor) |
| **Product receipt** | Finished product arriving when an order is concluded |
| **Product release** | Finished product leaving (shipment, correction) |

Every document is a **draft** until posted, and **posting is what moves stock** — it
updates the warehouse balance, the material's stock quantity and the stock-movement
ledger. **Cancelling a posted document reverses all of it**, so a mistake is undone
without editing balances by hand. A posted document must be cancelled before it can
be deleted.

**Completing a work order creates its paperwork automatically** (drafts): a material
release for what it consumed — from the lots the shop floor actually booked, or from
the order's BOM × produced quantity when it didn't — and a product receipt for what it
produced. Review and post them from this page. To turn generation off, set
`WAREHOUSE_AUTO_DOCUMENTS=false` in `.env`.

An order for a **semi-finished part** gets a **material receipt** into the raw-material
warehouse instead of a product receipt, so the part is in stock where the next level of
the BOM, the net requirements report and lot picking look for it. A product is a
semi-finished part when it makes a manufactured material (the material's *producing
routing* belongs to that product) and at least one of these is true:

- the material's type is *Semi-Finished Product*;
- a BOM, active or not, lists the material, or a BOM of another product lists the
  product. The BOM an open order was created with counts too;
- operators registered it as a sub-assembly on the label station for this order, or a
  unit now contains a piece of it or of its lot, added by scan.

If none of these applies yet, or the scans can't tell (a piece with no material, scanned
with none or the wrong one picked), set the material's type to *Semi-Finished Product*.

With lot tracking on, each batch that produced something becomes a released lot of that
material, linked to the batch, so traceability runs from the finished product down
through every level. The lot holds nothing until the receipt is posted. When two
manufactured materials are made by the same product, there is no telling which one the
order made, and it keeps the product receipt.

A **product for sale** can make a material too, to trace its lots. It keeps the product
receipt into the finished-goods warehouse. With lot tracking on, its batches still become lots of that material. These
lots are for tracing only and stay empty, as the pieces are in stock as the product.

Create a document by hand with **+ New Document**: pick the type, the warehouse, and
add one line per item. The item picker follows the type — material documents list
materials, product documents list products.

### Syncing Stock With an ERP

With both the **Warehouses** and **ERP integration** modules enabled, an ERP can keep
OpenMES in step over the REST API:

- **push balances** — a quantity snapshot per warehouse and item; the ERP owns the
  warehouse, so a synced quantity replaces the OpenMES figure and re-running the sync
  converges instead of drifting
- **push lots** — lot numbers with their available quantities
- **pull documents** — the backlog of posted releases and receipts the ERP has not
  booked yet, then acknowledge each one with the ERP's own document number so it
  leaves the backlog

Create a key under **Admin → API keys** with the `erp:stock:read` /
`erp:stock:write` scopes (and `erp:masterdata:write` for products, materials, lots and
recipes). Endpoints, payloads and scopes:
[API documentation → ERP Integration API](API_DOCUMENTATION.md#erp-integration-api).

---

## Modules

Modules are optional extensions that add functionality to OpenMES without modifying core code.

### Enabling and Disabling Modules

1. Go to **Admin → Modules → Installed**
2. Each module shows its status (enabled/disabled)
3. Click **Enable** or **Disable** as needed
4. A server restart may be required for full effect

### Installing a Module from ZIP

1. Go to **Admin → Modules → Install**
2. Upload a `.zip` file containing the module
3. The module is extracted and appears in the installed list
4. Enable it to activate

Module ZIP structure:
```
MyModule.zip
└── MyModule/
    ├── module.json        (required: name, display_name, version)
    ├── Providers/
    │   └── MyModuleServiceProvider.php
    ├── Controllers/
    ├── Models/
    ├── views/
    └── migrations/
```

See [HOOKS.md](../HOOKS.md) and [development.md](development.md) for how to build modules.

---

## API Keys

OpenMES provides a REST API for ERP integration, custom dashboards, and automation. Every
system that calls it gets its own API key, with only the access it needs.

1. Go to **Settings → API Keys** and click **Create key**
2. Enter a name (e.g. "ERP Integration")
3. Pick the **Access** the key gets (see below)
4. Click **Create**
5. Copy and store the key immediately — it is not shown again
6. Send it in the `Authorization: Bearer <key>` header

| Access | Can do | Use it for |
|---|---|---|
| **Selected permissions** (default) | Only the permissions you tick. They are grouped: *ERP integration*, plus a group for each installed module that adds its own | ERP systems, terminals, payroll and other machine clients |
| **Read-only** | Read what you can see; every request other than GET/HEAD/OPTIONS gets `403 This token is read-only.` | Reporting tools, BI dashboards, AI assistants (MCP) that should look but not touch |
| **Full API access** | Read and change data as you | Shop integrations and automation that need the whole API |
| **Machine gateway (OPC UA)** | Only the machine-gateway endpoints | The OPC UA gateway container — see [Machine connectivity](machine-connectivity.md) |

A key with **selected permissions** belongs to no user account. It opens only the endpoints
its permissions cover. The *ERP integration* permissions are offered while that module is on;
switch the module off and they stop working, but the keys stay.

The other three **act as the user who created them**, and never get more than that user's
role allows. They are listed only for that user. A client can ask which access such a key
has with `GET /api/auth/me` (`token.scope`).

A key with selected permissions can be paused with **Deactivate**. To remove any key for
good, click **Delete** next to it.

See [API Documentation](API_DOCUMENTATION.md) for full endpoint reference.

---

## Shifts

Shifts define working hours for automatic shift-based reporting and module features.

1. Go to **Admin → Schedule → Shifts**
2. Create shifts with start time, end time, and name (e.g. "Day Shift", "Night Shift")
3. Shifts are used by modules (e.g. Packaging) and reports

---

## Dashboard: Production Flow

The **Production Flow** card on the dashboard (under *Last 30 days*) reads four numbers as one set. It counts active lines, the ones the line filter above the card lists, and that filter narrows all four. The card refreshes every minute with the plant overview. Switch it on or off in **Settings → Dashboard Setup**.

| Number | What it counts | Agrees with |
|---|---|---|
| **Work in progress** (now) | Orders underway, and batches in progress, each at its stage: the step being worked on, or the step it waits for. *No open step* means every step is done but the batch has not been closed. | The order and operator screens |
| **Quality yield** | (produced − scrap) ÷ produced: logged scrap over the output of batches completed in the window. Scrap is dated when it was logged and output when the batch closed, so in a window scrap can exceed output; yield then goes below zero and the card says so. | Scrap Reports and the *Scrap rate* tile: yield and scrap rate add up to 100 % |
| **Output per shift** | Output per plant shift, from the order output record. A night shift belongs to the day it started. Shifts that overlap (a line's own shift over a plant-wide one) each get their whole bar, so output in the overlap counts in both. The average and pcs/h count finished shifts only. Output logged while no shift was scheduled is listed apart. | *Output per hour* for the running shift |
| **Downtime** | Lost line time: stops clipped to the window, overlapping stops of one line counted once, planned stops left out. The total including planned stops is shown under it. | The *Downtime* section of the plant overview |

Quality yield is not **plan attainment** (produced ÷ planned, shown on the work order report) and not **mass yield** (kg of product per kg of raw material).

---

## Audit Logs

Every data-changing action in OpenMES is logged with the user, timestamp, entity type, and old/new values.

1. Go to **Admin → Audit Logs**
2. Filter by date, user, or entity type
3. Export logs as CSV for compliance reporting

Audit logs are **immutable** — enforced at the database level. They cannot be edited or deleted through the application.

---

## Maintenance

The **Maintenance** section tracks equipment and tooling:

- **Maintenance Events** — scheduled and unscheduled maintenance with costs and duration
- **Tools** — inventory of tools with last-service dates
- **Cost Sources** — categories for maintenance cost classification

Navigate to **Admin → Maintenance**.

---

## Updates

OpenMES can check for and apply updates:

1. Go to **Admin → System → Updates**
2. Click **Check for Updates**
3. If an update is available, click **Apply Update**

The update process pulls the latest release ZIP and applies it. A changelog is shown before applying.

> **Backup first.** Always back up your database and `.env` before applying updates in production.

```bash
# Manual backup
docker compose exec postgres pg_dump -U openmmes_user openmmes > backup_$(date +%Y%m%d).sql
```
