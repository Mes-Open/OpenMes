<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every stock quantity to four decimals, as lots, picks and movements already are.
 *
 * Location balances, the plant-wide stock and what was charged to each pick were
 * kept to three. A recipe quantity like 0.0713 kg a piece, plus a scrap allowance,
 * was then booked up to half a thousandth off on every batch, and those halves
 * added up: the last of a lot was refused as more than its location held, and with
 * negative stock blocked the batch could never end. Each column gets one more digit
 * of precision, so its integer part keeps its size and no balance is cut off.
 */
return new class extends Migration
{
    /**
     * Table => [column => [precision with three decimals, whether it has no default, comment]].
     * A changed column is given its comment again, or PostgreSQL drops it.
     */
    private const COLUMNS = [
        'materials' => ['stock_quantity' => [12, false, null], 'reserved_quantity' => [12, false, null]],
        'warehouse_stocks' => ['quantity' => [14, false, null]],
        'allocation_lot_picks' => ['location_deducted_qty' => [14, false, 'How much of this pick has been taken off its location']],
        'stock_document_lines' => ['quantity' => [14, true, null]],
    ];

    public function up(): void
    {
        $this->scale(4);
    }

    public function down(): void
    {
        $this->scale(3);
    }

    private function scale(int $decimals): void
    {
        // SQLite keeps no scale on a decimal column, so there is nothing to change,
        // and changing a column there rebuilds the table without the partial unique
        // indexes (`WHERE material_lot_id IS NULL`) these tables depend on.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        foreach (self::COLUMNS as $name => $columns) {
            Schema::table($name, function (Blueprint $table) use ($columns, $decimals) {
                foreach ($columns as $column => [$precision, $required, $comment]) {
                    // Four decimals take one more digit, so the integer part keeps its size.
                    $definition = $table->decimal($column, $precision + $decimals - 3, $decimals);

                    if (! $required) {
                        $definition->default(0);
                    }

                    if ($comment !== null) {
                        $definition->comment($comment);
                    }

                    $definition->change();
                }
            });
        }
    }
};
