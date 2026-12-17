<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Room for an ideal cycle longer than 9,999 minutes (not quite seven days).
 *
 * A line whose fastest piece takes longer than that, a machine built over weeks say,
 * gave OEE a value the column could not hold. The dashboard works OEE out on every
 * load, so it answered with a server error from the moment the first piece was done.
 * The four decimals stay: fast lines count in fractions of a minute.
 */
return new class extends Migration
{
    private const TABLES = ['oee_records', 'process_templates'];

    public function up(): void
    {
        $this->precision(12);
    }

    /** PostgreSQL refuses this while a longer cycle is stored, and leaves the table as it was. */
    public function down(): void
    {
        $this->precision(8);
    }

    private function precision(int $digits): void
    {
        // SQLite puts no limit on a decimal column, so there is nothing to change, and
        // changing one there rebuilds the table.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->decimal('ideal_cycle_minutes', $digits, 4)->nullable()->change());
        }
    }
};
