<?php

namespace Tests\Feature\Logistics;

use App\Enums\PalletStatus;
use App\Models\Batch;
use App\Models\Pallet;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentScan;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Logistics\PalletReleaseGate;
use App\Services\Logistics\ShipmentLoadingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * "Ship only goods released for sale" at the dock: a pallet or carton whose
 * batch is not released for sale is refused when it is scanned, not first at
 * confirm, and a carton loaded on its own (which never saves its pallet) is
 * gated as well.
 */
class ReleasedForSaleShippingTest extends TestCase
{
    use RefreshDatabase;

    private ShipmentLoadingService $loading;

    private User $operator;

    private WorkOrder $workOrder;

    private Batch $batch;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Supervisor', 'Operator'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->operator = User::factory()->create();
        $this->operator->assignRole('Operator');
        $this->loading = app(ShipmentLoadingService::class);

        $this->workOrder = WorkOrder::factory()->create();
        $this->batch = Batch::factory()->create(['work_order_id' => $this->workOrder->id, 'status' => Batch::STATUS_DONE, 'lot_number' => 'LOT-77']);
        $this->gate(true);
    }

    private function gate(bool $on): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => PalletReleaseGate::SETTING], ['value' => json_encode($on)]);
    }

    private function releaseForSale(): void
    {
        $this->batch->update(['released_at' => now(), 'release_type' => Batch::RELEASE_FOR_SALE, 'released_by' => $this->operator->id]);
    }

    private function pallet(): Pallet
    {
        return Pallet::factory()->closed()->create([
            'quality_status' => Pallet::QUALITY_PASS,
            'work_order_id' => $this->workOrder->id,
            'batch_id' => $this->batch->id,
        ]);
    }

    private function shipmentWith(Pallet|UnitCarton $unit): Shipment
    {
        $shipment = Shipment::factory()->create();
        $factory = ShipmentItem::factory()->for($shipment);
        ($unit instanceof Pallet ? $factory->forPallet($unit) : $factory->forCarton($unit))->create();

        return $shipment;
    }

    public function test_an_unreleased_pallet_is_refused_at_the_scan(): void
    {
        $pallet = $this->pallet();
        $shipment = $this->shipmentWith($pallet);

        $scan = $this->loading->scan($shipment, $pallet->pallet_no, $this->operator);

        $this->assertSame(ShipmentScan::RESULT_BLOCKED, $scan->result);
        $this->assertSame(__('Pallet :no cannot ship: batch :lot is not released for sale.', ['no' => $pallet->pallet_no, 'lot' => 'LOT-77']), $scan->message);
        $this->assertNull($shipment->items()->first()->loaded_at);
    }

    public function test_a_released_pallet_loads_and_ships(): void
    {
        $this->releaseForSale();
        $pallet = $this->pallet();
        $shipment = $this->shipmentWith($pallet);

        $this->assertSame(ShipmentScan::RESULT_LOADED, $this->loading->scan($shipment, $pallet->pallet_no, $this->operator)->result);
        $this->loading->confirm($shipment, $this->operator);

        $this->assertSame(PalletStatus::Shipped, $pallet->fresh()->status);
    }

    public function test_a_carton_of_an_unreleased_pallet_is_refused(): void
    {
        $carton = UnitCarton::factory()->closed()->create(['pallet_id' => $this->pallet()->id, 'work_order_id' => $this->workOrder->id]);
        $shipment = $this->shipmentWith($carton);

        $this->assertSame(ShipmentScan::RESULT_BLOCKED, $this->loading->scan($shipment, $carton->carton_no, $this->operator)->result);
    }

    public function test_a_loose_carton_of_an_unreleased_order_is_refused_and_loads_once_released(): void
    {
        $carton = UnitCarton::factory()->closed()->create(['work_order_id' => $this->workOrder->id]);
        $shipment = $this->shipmentWith($carton);

        $scan = $this->loading->scan($shipment, $carton->carton_no, $this->operator);
        $this->assertSame(ShipmentScan::RESULT_BLOCKED, $scan->result);
        $this->assertSame(__('Carton :no cannot ship: batch :lot is not released for sale.', ['no' => $carton->carton_no, 'lot' => 'LOT-77']), $scan->message);

        $this->releaseForSale();
        $this->assertSame(ShipmentScan::RESULT_LOADED, $this->loading->scan($shipment, $carton->carton_no, $this->operator)->result);
        $this->loading->confirm($shipment, $this->operator);
        $this->assertNotNull($carton->fresh()->shipped_at);
    }

    public function test_release_withdrawn_after_loading_stops_the_confirm_of_a_loose_carton(): void
    {
        $this->releaseForSale();
        $carton = UnitCarton::factory()->closed()->create(['work_order_id' => $this->workOrder->id]);
        $shipment = $this->shipmentWith($carton);
        $this->loading->scan($shipment, $carton->carton_no, $this->operator);

        $this->batch->update(['release_type' => Batch::RELEASE_FOR_PRODUCTION]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        try {
            $this->loading->confirm($shipment, $this->operator);
        } finally {
            $this->assertNull($carton->fresh()->shipped_at);
        }
    }

    public function test_with_the_gate_off_an_unreleased_carton_loads(): void
    {
        $this->gate(false);
        $carton = UnitCarton::factory()->closed()->create(['work_order_id' => $this->workOrder->id]);
        $shipment = $this->shipmentWith($carton);

        $this->assertSame(ShipmentScan::RESULT_LOADED, $this->loading->scan($shipment, $carton->carton_no, $this->operator)->result);
    }
}
