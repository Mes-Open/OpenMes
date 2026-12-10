<?php

use App\Support\Proportion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How much of each picked lot has been taken off its location.
 *
 * It was worked out from the picked quantities every time, which is only right
 * while they stay the same. Returning part of an allocation changes them, and so
 * does reopening an order that takes its material from other lots. Later
 * bookings then went to the wrong lot and warehouse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('allocation_lot_picks', function (Blueprint $table) {
            $table->decimal('location_deducted_qty', 14, 3)->default(0)->after('consumption_warehouse_id')
                ->comment('How much of this pick has been taken off its location');
        });

        // So far it was always shared out like this.
        DB::table('material_allocations')->where('location_deducted_qty', '>', 0)->select('id', 'location_deducted_qty')
            ->chunkById(500, function ($allocations) {
                $picks = DB::table('allocation_lot_picks')
                    ->whereIn('material_allocation_id', $allocations->pluck('id'))
                    ->orderBy('id')->get(['id', 'material_allocation_id', 'picked_qty'])
                    ->groupBy('material_allocation_id');

                foreach ($allocations as $allocation) {
                    $weights = ($picks[$allocation->id] ?? collect())->mapWithKeys(fn ($pick) => [$pick->id => (float) $pick->picked_qty])->all();

                    foreach (Proportion::split((float) $allocation->location_deducted_qty, $weights, decimals: 3) as $id => $share) {
                        DB::table('allocation_lot_picks')->where('id', $id)->update(['location_deducted_qty' => $share]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('allocation_lot_picks', function (Blueprint $table) {
            $table->dropColumn('location_deducted_qty');
        });
    }
};
