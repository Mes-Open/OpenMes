<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An allocation can pick the same lot in two warehouses.
 *
 * A pick is charged to one warehouse. When a lot moves after part of it was
 * used, and its order is reopened, the rest is picked in the new warehouse. On
 * the same pick, that would be charged to the old one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('allocation_lot_picks', function (Blueprint $table) {
            // Before the unique one goes: the foreign key may rely on it.
            $table->index(['material_allocation_id', 'material_lot_id'], 'allocation_lot_picks_lot_index');
            $table->dropUnique('allocation_lot_picks_unique');
        });
    }

    public function down(): void
    {
        DB::table('allocation_lot_picks')
            ->select('material_allocation_id', 'material_lot_id')
            ->groupBy('material_allocation_id', 'material_lot_id')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->each(function ($lot) {
                $picks = DB::table('allocation_lot_picks')
                    ->where('material_allocation_id', $lot->material_allocation_id)
                    ->where('material_lot_id', $lot->material_lot_id)
                    ->orderBy('id')->get();
                $first = $picks->shift();

                DB::table('allocation_lot_picks')->where('id', $first->id)->update([
                    'picked_qty' => round($first->picked_qty + $picks->sum('picked_qty'), 4),
                    'location_deducted_qty' => round($first->location_deducted_qty + $picks->sum('location_deducted_qty'), 3),
                ]);
                DB::table('allocation_lot_picks')->whereIn('id', $picks->pluck('id'))->delete();
            });

        Schema::table('allocation_lot_picks', function (Blueprint $table) {
            $table->unique(['material_allocation_id', 'material_lot_id'], 'allocation_lot_picks_unique');
            $table->dropIndex('allocation_lot_picks_lot_index');
        });
    }
};
