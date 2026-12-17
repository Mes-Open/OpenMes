<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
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
        $groups = DB::table('allocation_lot_picks')
            ->select('material_allocation_id', 'material_lot_id')
            ->groupBy('material_allocation_id', 'material_lot_id')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->map(fn ($lot) => DB::table('allocation_lot_picks')
                ->where('material_allocation_id', $lot->material_allocation_id)
                ->where('material_lot_id', $lot->material_lot_id)
                ->orderBy('id')->get());

        // One pick is charged to one warehouse. Picks of a lot charged in two
        // cannot become one without losing where the usage was booked, so stop
        // before changing anything.
        $split = $groups->filter(fn ($picks) => $this->chargedWarehouses($picks)->count() > 1);
        if ($split->isNotEmpty()) {
            throw new \RuntimeException(sprintf(
                'Cannot undo this migration: allocations %s have a lot charged in more than one warehouse, '
                .'which one pick per lot cannot record. No rows or schema were changed.',
                $split->map(fn ($picks) => $picks->first()->material_allocation_id)->unique()->implode(', '),
            ));
        }

        $groups->each(function ($picks) {
            // Where the usage was booked, if anywhere.
            $warehouse = $this->chargedWarehouses($picks)->first();
            $first = $picks->shift();

            DB::table('allocation_lot_picks')->where('id', $first->id)->update([
                'picked_qty' => round($first->picked_qty + $picks->sum('picked_qty'), 4),
                'location_deducted_qty' => round($first->location_deducted_qty + $picks->sum('location_deducted_qty'), 3),
                'consumption_warehouse_id' => $warehouse ?? $first->consumption_warehouse_id,
            ]);
            DB::table('allocation_lot_picks')->whereIn('id', $picks->pluck('id'))->delete();
        });

        Schema::table('allocation_lot_picks', function (Blueprint $table) {
            $table->unique(['material_allocation_id', 'material_lot_id'], 'allocation_lot_picks_unique');
            $table->dropIndex('allocation_lot_picks_lot_index');
        });
    }

    /** The warehouses these picks have been charged in. */
    private function chargedWarehouses(Collection $picks): Collection
    {
        return $picks->filter(fn ($pick) => (float) $pick->location_deducted_qty > 0)
            ->pluck('consumption_warehouse_id')->unique()->values();
    }
};
