# Machine Connectivity Architecture

This document explains how OpenMES connects to shop-floor machines (MQTT, Modbus
TCP, OPC UA), how readings flow through the system, and what is intentionally
left for later. It is aimed at **contributors** who want to extend connectivity
or add a new protocol.

For day-to-day MQTT setup, see [mqtt-connectivity.md](mqtt-connectivity.md).

---

## The big idea: one signal pipeline, many protocols

Every protocol adapter is "dumb": it only produces raw readings. All meaning is
applied in a single, protocol-agnostic pipeline. This means adding a new
protocol does **not** touch state, downtime, OEE, or UI code — you only write an
adapter that feeds the ingestor.

```
[Machine] ──OPC UA──▶ [OPC UA gateway sidecar] ──HTTP──┐
[Machine] ──Modbus──▶ [modbus:poll daemon (PHP)] ──────┤
[Machine] ──MQTT────▶ [mqtt:listen daemon (PHP)] ──────┤
                                                        ▼
                                   ┌─────────────────────────────────┐
                                   │  MachineTag  (address → signal,  │
                                   │  transform: scale/offset/value-map)│
                                   └─────────────────────────────────┘
                                                        ▼
                                   ┌─────────────────────────────────┐
                                   │  MachineSignalIngestor           │
                                   │  routes by signal_type           │
                                   └─────────────────────────────────┘
                  ┌──────────────────────┼──────────────────────┐
                  ▼                       ▼                      ▼
          MachineEvent            WorkstationState         counter deltas
          (event store)           (state machine)          (good / reject)
                                         ▼                      ▼
                                  auto ProductionDowntime   per-workstation OEE
                                         ▼
                                  Live Machine Monitor
```

### Key building blocks (`app/Services/Machine/`, `app/Models/`)

| Component | Responsibility |
|---|---|
| `MachineTag` | Maps a protocol address (Modbus register, OPC UA node id, MQTT JSONPath) to a `signal_type` and an optional `transform`. |
| `MachineSignalIngestor` | The single entry point. Applies the transform, routes by signal type (`state`, `good_count`, `reject_count`, `cycle_complete`, `telemetry`, `alarm`). |
| `WorkstationStateMachine` | Opens/closes time-sliced `WorkstationState` rows and auto-creates/closes `ProductionDowntime` when entering/leaving `STOPPED`/`FAULT`. |
| `MachineEvent` | Append-only event store (correlation id, microsecond timestamp, `synced_to_cloud` for edge sync). Each event from a workstation carries the work order, batch and step running there when it was reported. |
| `ProductionContextResolver` | Finds the work order, batch and step running on a workstation at a given moment. |
| `MachineMonitorService` | Read model for the live monitor: current state, today's availability, good/reject counts. |
| `RuntimeMonitor` | Tracks whether each connection's background runtime is alive (see below). |

### Signal types

A tag declares what its value *means*:

- `state` → drives the workstation state machine (`RUNNING`/`IDLE`/`STOPPED`/`FAULT`/`SETUP`). Use a `value_map` transform, e.g. `{"1":"RUNNING","2":"IDLE","3":"FAULT"}`.
- `good_count` / `reject_count` → cumulative machine counters; the ingestor stores the last value and emits the **delta**.
- `cycle_complete` → treated as a good-count pulse.
- `telemetry` → numeric value stored on the current state's metadata (temperature, pressure…). Use `scale`/`offset`.
- `alarm` → truthy value records an alarm event.

### Machine data on the work order

A machine is assigned to a workstation, not to an order, and does not need to
know any order IDs. When a machine event is recorded (telemetry, alarm, state
change, counter pulse), OpenMES looks up the batch step that was running on the
event's workstation **at the time the machine reported it** and stores its
`work_order_id`, `batch_id` and `batch_step_id` on the event.

- A step runs from its `started_at` up to (not including) its `completed_at`.
  A step without its own workstation runs on its batch's workstation.
- The reported time decides, not the time of arrival: readings a gateway
  buffered during an outage land on the step that was running when they were
  taken.
- When no step was running (changeover, downtime), or more than one was
  (parallel orders on one station), the event keeps only its workstation. The
  order is never guessed.

A production counter can **follow the step in progress** instead of being pinned
to one batch step (*Connectivity → Counters*, "Follow the step in progress on
this workstation"). Each reading then counts on the step running when it was
taken, so the counter does not need reassigning for every order. Readings taken
while no step, or more than one, is running wait for review. A workstation has
at most one following good-count channel, and a step with its own pinned
good-count channel is left to that channel.

#### Reading it back in Traceability

*Traceability* shows this data under **Machine data** when you trace a work
order (by its number) or a batch (by its finished LOT):

- **Devices**: each connection and workstation that reported, with the
  connection's link status now, its first and last signal for the order, the
  good and rejected parts it counted, and the **longest silence**: the longest
  stretch with no signal from it while one step was running there. Pauses
  between steps or batches do not count, so a long silence is a gap in the
  record worth checking.
- **Measured values**: one row per telemetry value (temperature, pressure,
  recipe...), with samples, min, max, average and the last reading.
  Non-numeric values show the last reading only.
- **Alarms** and **State changes**, newest first, each with the batch and step
  it happened in. The lists show the latest 100; the heading gives the total.

A trace reads up to 200,000 events; above that the summary says it is partial.
Readings recorded before production context existed, or while no single step
was running, belong to no order and do not appear here.

---

## Supported protocols

### MQTT — `php artisan mqtt:listen --connection=<id>`
Fully implemented (since v0.4.0). Library: `php-mqtt/client`. See
[mqtt-connectivity.md](mqtt-connectivity.md).

### Modbus TCP — `php artisan modbus:poll`
Fully implemented. Library: `aldas/modbus-tcp-client`.

- `modbus:poll` serves every active Modbus connection. It runs one worker
  process per connection (`modbus:poll --connection=<id>`), because Modbus
  reads block: a PLC that is switched off would otherwise hold up every other
  machine for its timeout. Connections added, switched off or deleted in the
  UI get or lose their worker within seconds; a worker that dies is restarted.
- `--connection=<id or name>` polls just that one connection.

- Config in `modbus_connections` (host, port, unit id, poll interval, byte/word
  order). UI: **Admin → Connectivity → Modbus**.
- `ModbusReader` decodes `int16/uint16/int32/uint32/float32/bool`, handles
  endianness and Modicon-style addresses (`40001` → register 0).
- **Simulator for testing without hardware:**
  `php artisan modbus:simulate --port=5020` runs an in-PHP Modbus TCP server that
  cycles a machine through RUNNING/IDLE/FAULT and increments counters. Point a
  `modbus_connections` row at `127.0.0.1:5020` and run the poller to exercise the
  whole pipeline end to end.

### OPC UA — external gateway sidecar
OpenMES **does not speak OPC UA natively** — and intentionally so. OPC UA is a
binary protocol with security policies (Basic256Sha256), X.509 certificates and
a secure-channel/subscription model that is impractical to implement in PHP. The
production-correct approach is a small **gateway sidecar**.

- `opcua-gateway/` (Node.js, `node-opcua`) connects to the OPC UA server,
  subscribes to the configured nodes, and POSTs normalized readings back to
  OpenMES.
- It uses the protocol-agnostic bridge API (`MachineGatewayController`):
  - `GET  /api/v1/machine-connections/{id}/gateway-config` — what to subscribe to
  - `POST /api/v1/machine-connections/{id}/signals` — push readings (ingested)
  - `POST /api/v1/machine-connections/{id}/heartbeat` — keep-alive
- Any external system (a custom REST pusher, an edge box) can use the same API —
  it is not OPC UA-specific.
- Config in `opcua_connections`, UI: **Admin → Connectivity → OPC UA**.

---

## Runtime visibility (a hard project rule)

> **Any feature that needs a background daemon or container MUST surface, in the
> UI, whether that runtime is actually running — because not everyone deploys on
> Docker.**

A configured connection that has no poller/gateway running collects *nothing*,
silently. To prevent that confusion:

- Daemons emit a heartbeat every cycle via `RuntimeMonitor::heartbeat()`; the
  OPC UA gateway heartbeats on every POST.
- The connection page shows a green **"running (last seen Ns ago)"** banner, or
  an amber **"not running"** banner with copy-paste start commands for **both**
  bare metal (`php artisan …`) and Docker (`docker compose --profile … up`).
- Implemented in `RuntimeMonitor` + the
  `resources/views/admin/connectivity/_runtime-status.blade.php` partial.

**When you add a new protocol/daemon:** add a heartbeat call in the daemon loop
and include the `_runtime-status` partial on its connection page.

---

## Running the background services (Docker, all opt-in)

These are defined in `docker-compose.yml` under opt-in profiles, so they never
start by default:

```bash
# Modbus poller for connection 1
MODBUS_CONNECTION_ID=1 docker compose --profile connectivity up -d modbus-poller

# OPC UA gateway for connection 1 (needs a machine gateway token:
# Settings → API Tokens → Access: "Machine gateway (OPC UA)")
OPCUA_CONNECTION_ID=1 OPENMES_API_TOKEN=xxx \
  docker compose --profile connectivity up -d opcua-gateway

# MQTT listener for connection 1
MQTT_CONNECTION_ID=1 docker compose --profile connectivity up -d mqtt-listener

# Extra queue worker for webhooks, imports and other queued jobs. MQTT
# messages are always processed by the single worker in the backend container,
# in the order they arrived.
docker compose --profile workers up -d queue-worker
```

The OPC UA gateway runs in its own container, so an OPC UA server on the
Docker host is `opc.tcp://host.docker.internal:4840`, not `127.0.0.1` — the
connection page warns about a loopback endpoint. On Linux that address is the
Docker bridge, so the server must not listen on `127.0.0.1` only: use the bridge
address (usually `172.17.0.1`), or `0.0.0.0` behind a firewall. A gateway that
is running but cannot reach the server, or loses an established connection,
reports the reason with every heartbeat until the session and subscriptions are
back, and the page shows "Running, but cannot connect to the machine" with that
message.

After changing `OPENMES_API_TOKEN` in `.env`, recreate the container with
`OPCUA_CONNECTION_ID=<id> docker compose --profile connectivity up -d opcua-gateway`;
`docker compose restart` keeps the old token.

A machine gateway token can only call the three gateway endpoints
(`gateway-config`, `signals`, `heartbeat`); every other API route rejects it
with 403. Full-access tokens keep working for the gateway.

Not using Docker? Run the equivalent `php artisan …` command under a process
supervisor (systemd, Supervisor, etc.). The connection page shows the exact
command.

---

## Adding a new protocol — checklist

1. Add a `<protocol>_connections` table + model for transport config.
2. Reuse `machine_tags` for address→signal mapping (no new mapping table).
3. Write an adapter that reads values and calls
   `MachineSignalIngestor::ingest($tag, $rawValue)`.
4. Run it from a daemon command **or** push via the gateway API
   (`MachineGatewayController`).
5. Emit a heartbeat each cycle and add the `_runtime-status` banner to the UI.
6. Add a CRUD controller/views under `Admin → Connectivity` and a sidebar link.
7. Add tests (transform, ingest, state/downtime, address parsing) — see
   `tests/Feature/MachineConnectivityTest.php` and `MachineGatewayTest.php`.

---

## Intentionally deferred (and why)

These are **deliberate non-goals for now**, not missing work. Documented so
contributors know the trade-offs before picking them up.

### 1. Real-time push (Laravel Reverb / WebSockets)
- **Status:** the Live Machine Monitor uses **HTTP polling** (~3s). The
  `realtime_mode` setting (`polling`/`websocket`) already exists as the hook.
- **Why deferred:** polling needs zero extra infrastructure and is fine for
  typical deployments. Reverb only pays off with many simultaneous large Andon
  screens or a hard sub-second reaction requirement.
- **Pick this up when:** you need true Andon boards or many concurrent viewers.
  Add `laravel/reverb`, a `reverb` compose service, broadcast
  `WorkstationStateChanged`, and wire the monitor to Echo with polling fallback.

### 2. Write-back to machines (Modbus/OPC UA write)
- **Status:** everything is **read-only** by design.
- **Why deferred:** writing to a live production machine (set parameters, remote
  stop) is a safety-critical capability — a bug can damage equipment or halt
  production. Read-only is the safe default.
- **Pick this up when:** a concrete use case exists (e.g. push recipe parameters
  from a work order). Gate it behind a dedicated permission, add an audit-log
  entry per write, and default to off.

### 3. Full OPC UA test against a real server
- **Status:** the **ingest path** (gateway → OpenMES → pipeline) is covered by
  tests; the sidecar's actual `node-opcua` connection logic has not been
  exercised against a live OPC UA server in CI.
- **Why deferred:** it needs a real/containerized OPC UA server (security
  policy, certificates, subscriptions) in the test environment.
- **Pick this up when:** preparing the first real OPC UA deployment. Spin up a
  test server (e.g. an `open62541`/Prosys demo container) and validate the
  sidecar end to end. This is verification, not missing code.

---

## Related

- [MQTT Connectivity](mqtt-connectivity.md)
- [OEE Module](oee-module/)
- [ISA-95 Material Lots](isa95.md)
- [Roadmap](roadmap.md)
- OPC UA gateway: [`opcua-gateway/README.md`](../opcua-gateway/README.md)
