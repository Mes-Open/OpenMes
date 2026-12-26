<?php

namespace App\Services\Logistics;

use App\Enums\PalletStatus;
use App\Models\Batch;
use App\Models\Pallet;
use App\Models\UnitCarton;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ship only goods released for sale (system setting `ship_requires_release`,
 * off by default). On top of the quality ship-gate, the pallet's batch - or,
 * for a pallet linked only to a work order, every started batch of that order
 * - must be released for sale, and the order must not be blocked by an open
 * non-conformance. Runs on Pallet saving, so a pallet recorded straight as
 * shipped is covered too. The dock asks shipBlocker() / cartonShipBlocker()
 * at scan time, so a unit that may not leave is refused when it is scanned,
 * and a carton loaded on its own (which never saves its pallet) is gated too.
 */
class PalletReleaseGate
{
    public const SETTING = 'ship_requires_release';

    public static function enabled(): bool
    {
        try {
            $value = DB::table('system_settings')->where('key', self::SETTING)->value('value');
        } catch (\Throwable) {
            return false;
        }

        return $value !== null && (bool) json_decode($value, true);
    }

    public function saving(Pallet $pallet): void
    {
        if (! $pallet->isDirty('status') || $pallet->status !== PalletStatus::Shipped || ! self::enabled()) {
            return;
        }

        $problem = $this->problem($pallet);
        if ($problem !== null) {
            throw ValidationException::withMessages(['status' => $problem]);
        }
    }

    /** Why this pallet may not ship yet, with the gate on; null when it may. */
    public function shipBlocker(Pallet $pallet): ?string
    {
        return self::enabled() ? $this->problem($pallet) : null;
    }

    /**
     * Why this carton may not ship on its own yet, with the gate on. A carton on
     * a pallet follows that pallet's batch; a loose one its work order's batches.
     */
    public function cartonShipBlocker(UnitCarton $carton): ?string
    {
        if (! self::enabled()) {
            return null;
        }
        if ($carton->pallet) {
            return $this->problem($carton->pallet);
        }

        return $this->check(null, $carton->work_order_id, $carton->carton_no, carton: true);
    }

    private function problem(Pallet $pallet): ?string
    {
        return $this->check($pallet->batch_id, $pallet->work_order_id, $pallet->pallet_no ?: __('(new)'));
    }

    private function check(?int $batchId, ?int $workOrderId, string $number, bool $carton = false): ?string
    {
        $batches = $batchId
            ? Batch::whereKey($batchId)->get()
            : Batch::where('work_order_id', $workOrderId)
                ->whereNotIn('status', [Batch::STATUS_CANCELLED, Batch::STATUS_PENDING])
                ->get();

        if ($batches->isEmpty()) {
            return $carton
                ? __('Carton :no cannot ship: it is not linked to a produced batch, so its release for sale cannot be checked.', ['no' => $number])
                : __('Pallet :no cannot ship: it is not linked to a produced batch, so its release for sale cannot be checked.', ['no' => $number]);
        }

        $unreleased = $batches->first(fn (Batch $b) => ! $b->isReleased() || $b->release_type !== Batch::RELEASE_FOR_SALE);
        if ($unreleased) {
            $params = ['no' => $number, 'lot' => $unreleased->lot_number ?: '#'.$unreleased->batch_number];

            return $carton
                ? __('Carton :no cannot ship: batch :lot is not released for sale.', $params)
                : __('Pallet :no cannot ship: batch :lot is not released for sale.', $params);
        }

        $workOrder = WorkOrder::find($workOrderId ?? $batches->first()->work_order_id);
        if ($workOrder?->isBlocked()) {
            $params = ['no' => $number, 'order' => $workOrder->order_no];

            return $carton
                ? __('Carton :no cannot ship: work order :order is blocked by an open non-conformance.', $params)
                : __('Pallet :no cannot ship: work order :order is blocked by an open non-conformance.', $params);
        }

        return null;
    }
}
