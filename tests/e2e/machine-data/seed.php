<?php

/**
 * Foundation for machine-data-traceability.spec.ts: a line with a press and an
 * oven, two machine connections with their tags, one work order with two
 * batches (the first done, the second running), an order nothing ran for, an
 * operator account and a gateway token. No machine readings: the spec sends
 * those through the gateway API, the way a device does.
 *
 * Run with the app's PHP:  php < seed.php  (OPENMES_APP_PATH = the backend
 * directory, default /var/www/html inside the container). The run suffix
 * comes from E2E_TS. Prints one line `SEED_JSON {...}` with the ids and token.
 */

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Line;
use App\Models\MachineConnection;
use App\Models\MachineTag;
use App\Models\ProductType;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

$base = getenv('OPENMES_APP_PATH') ?: '/var/www/html';
require $base.'/vendor/autoload.php';
$app = require $base.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$ts = getenv('E2E_TS') ?: (string) time();

$line = Line::create(['code' => "MD-{$ts}", 'name' => "Machine Data Line {$ts}", 'is_active' => true]);
$press = Workstation::create(['line_id' => $line->id, 'code' => "PRS-{$ts}", 'name' => "Press P-200 {$ts}", 'is_active' => true]);
$oven = Workstation::create(['line_id' => $line->id, 'code' => "OVN-{$ts}", 'name' => "Curing oven K-3 {$ts}", 'is_active' => true]);
$product = ProductType::create(['code' => "MDP-{$ts}", 'name' => "Pressed bracket {$ts}", 'is_active' => true]);

$plc = MachineConnection::create(['name' => "P-200 PLC {$ts}", 'protocol' => 'rest', 'line_id' => $line->id, 'is_active' => true, 'status' => 'disconnected']);
$ovenCtl = MachineConnection::create(['name' => "Oven controller {$ts}", 'protocol' => 'rest', 'line_id' => $line->id, 'is_active' => true, 'status' => 'disconnected']);
$tag = fn ($c, $w, $signal, $name, $address) => MachineTag::create([
    'machine_connection_id' => $c->id, 'workstation_id' => $w->id, 'name' => $name,
    'address' => $address, 'signal_type' => $signal, 'data_type' => 'float', 'is_active' => true,
])->id;
$tags = [
    'pressure' => $tag($plc, $press, 'telemetry', 'Pressure_bar', 'p'),
    'state' => $tag($plc, $press, 'state', 'State', 's'),
    'alarm' => $tag($plc, $press, 'alarm', 'Overpressure', 'a'),
    'hostile' => $tag($plc, $press, 'telemetry', '<img src=x onerror="window.__xss=1">', 'h'),
    'temperature' => $tag($ovenCtl, $oven, 'telemetry', 'Temperature_C', 't'),
];

$order = WorkOrder::create([
    'order_no' => "WO-MD-{$ts}", 'line_id' => $line->id, 'product_type_id' => $product->id,
    'planned_qty' => 200, 'produced_qty' => 0, 'status' => WorkOrder::STATUS_IN_PROGRESS, 'priority' => 1,
]);
$batch = function (int $n, string $status, $start, $end) use ($order, $press, $oven, $ts) {
    $b = Batch::create(['work_order_id' => $order->id, 'batch_number' => $n, 'lot_number' => "FG-MD-{$ts}-{$n}",
        'target_qty' => 100, 'produced_qty' => 0, 'status' => $status, 'started_at' => $start, 'completed_at' => $end]);
    BatchStep::create(['batch_id' => $b->id, 'step_number' => 1, 'name' => 'Pressing', 'workstation_id' => $press->id,
        'status' => $end ? BatchStep::STATUS_DONE : BatchStep::STATUS_IN_PROGRESS, 'started_at' => $start, 'completed_at' => $end,
        'requires_confirmation' => false]);
    BatchStep::create(['batch_id' => $b->id, 'step_number' => 2, 'name' => 'Curing', 'workstation_id' => $oven->id,
        'status' => $end ? BatchStep::STATUS_DONE : BatchStep::STATUS_PENDING, 'started_at' => $end, 'completed_at' => $end ? $end->copy()->addHour() : null,
        'requires_confirmation' => false]);

    return $b->lot_number;
};
$lot1 = $batch(1, Batch::STATUS_DONE, now()->subHours(6), now()->subHours(3));
$lot2 = $batch(2, Batch::STATUS_IN_PROGRESS, now()->subHours(2), null);

$quiet = WorkOrder::create([
    'order_no' => "WO-MD-QUIET-{$ts}", 'line_id' => $line->id, 'product_type_id' => $product->id,
    'planned_qty' => 10, 'produced_qty' => 0, 'status' => WorkOrder::STATUS_PENDING, 'priority' => 1,
]);

$operator = User::create(['username' => "opmd{$ts}", 'name' => "Operator MD {$ts}", 'email' => "opmd{$ts}@example.test",
    'password' => Hash::make('Operator1234!'), 'force_password_change' => false]);
$operator->assignRole(Role::findOrCreate('Operator', 'web'));

$gateway = User::where('username', getenv('E2E_ADMIN') ?: 'admin')->firstOrFail()
    ->createToken("e2e-gateway-{$ts}", [\App\Enums\ApiTokenScope::GATEWAY_ABILITY])->plainTextToken;

echo 'SEED_JSON '.json_encode([
    'order' => $order->order_no, 'quiet' => $quiet->order_no, 'lot1' => $lot1, 'lot2' => $lot2,
    'plc' => $plc->id, 'oven' => $ovenCtl->id, 'tags' => $tags, 'token' => $gateway,
    'operator' => $operator->username, 'plcName' => $plc->name, 'ovenName' => $ovenCtl->name,
    'press' => $press->name,
]).PHP_EOL;
