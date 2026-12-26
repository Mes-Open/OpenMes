<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Planned step times accept fractions of a minute (three decimal places), so a
 * step that takes 2.75 min or 0.125 min per unit can be entered as it is instead
 * of being rounded to whole minutes. Covers the routing step, the batch step it
 * is copied to, and the process segment a step can be pre-filled from.
 *
 * Measured times (duration_minutes, actual_*) stay whole minutes.
 *
 * On SQLite a column change rebuilds the table, which recreates unique indexes
 * without their `WHERE deleted_at IS NULL` clause (see 2026_08_11_120002), so
 * the partial indexes are re-asserted afterwards. PostgreSQL keeps them.
 */
return new class extends Migration
{
    private const TABLES = ['template_steps', 'batch_steps', 'process_segments'];

    public function up(): void
    {
        foreach (['template_steps', 'batch_steps'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->decimal('estimated_duration_minutes', 10, 3)->nullable()->change();
                $t->decimal('setup_time_minutes', 10, 3)->nullable()->change();
                $t->decimal('run_time_per_unit_minutes', 10, 3)->nullable()->change();
            });
        }

        Schema::table('process_segments', function (Blueprint $t) {
            $t->decimal('estimated_duration_minutes', 10, 3)->nullable()->change();
        });

        $this->restorePartialUniqueIndexes();
    }

    public function down(): void
    {
        foreach (['template_steps', 'batch_steps'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                $estimate = $t->integer('estimated_duration_minutes')->nullable();
                if ($table === 'batch_steps') {
                    $estimate->unsigned();
                }
                $estimate->change();
                $t->unsignedInteger('setup_time_minutes')->nullable()->change();
                $t->decimal('run_time_per_unit_minutes', 8, 2)->nullable()->change();
            });
        }

        Schema::table('process_segments', function (Blueprint $t) {
            $t->unsignedInteger('estimated_duration_minutes')->nullable()->change();
        });

        $this->restorePartialUniqueIndexes();
    }

    /**
     * Put `WHERE deleted_at IS NULL` back on unique indexes that a SQLite table
     * rebuild stripped. Idempotent; nothing to do on other drivers.
     */
    private function restorePartialUniqueIndexes(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        foreach (self::TABLES as $table) {
            $indexes = DB::select(
                "SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql LIKE 'CREATE UNIQUE INDEX%'",
                [$table],
            );

            foreach ($indexes as $index) {
                if (stripos($index->sql, ' where ') !== false) {
                    continue;
                }

                DB::statement(sprintf('DROP INDEX "%s"', $index->name));
                DB::statement($index->sql.' where "deleted_at" is null');
            }
        }
    }
};
