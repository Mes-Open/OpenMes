<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A batch deleted from the operator screen (#478) is not hidden: it is
 * cancelled and marked as deleted, by whom and when, so lists and
 * traceability keep showing it as "Deleted".
 */
return new class extends Migration
{
    public function up(): void
    {
        $partial = $this->dropPartialUniqueIndexesOnSqlite();

        Schema::table('batches', function (Blueprint $table) {
            $table->timestamp('removed_at')->nullable();
            $table->foreignId('removed_by_id')->nullable()->constrained('users')->nullOnDelete();
        });

        $this->restoreOnSqlite($partial);
    }

    /**
     * SQLite adds (and drops) a foreign key by rebuilding the table, which
     * recreates its unique indexes without their WHERE clause (see
     * 2026_11_29_120000_add_copied_from_id_to_process_templates). Copying the
     * rows into such an index fails when a live and a trashed batch share a LOT,
     * so the partial indexes are dropped before the rebuild and put back after.
     *
     * @return array<string, string> index name => CREATE statement
     */
    private function dropPartialUniqueIndexesOnSqlite(): array
    {
        if (DB::getDriverName() !== 'sqlite') {
            return [];
        }

        $partial = collect(DB::select(
            "SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'batches' AND sql LIKE 'CREATE UNIQUE INDEX%'",
        ))
            ->filter(fn ($index) => stripos($index->sql, ' where ') !== false)
            ->mapWithKeys(fn ($index) => [$index->name => $index->sql])
            ->all();

        foreach (array_keys($partial) as $name) {
            DB::statement(sprintf('DROP INDEX IF EXISTS "%s"', $name));
        }

        return $partial;
    }

    /** @param  array<string, string>  $partial */
    private function restoreOnSqlite(array $partial): void
    {
        foreach ($partial as $name => $sql) {
            DB::statement(sprintf('DROP INDEX IF EXISTS "%s"', $name));
            DB::statement($sql);
        }
    }

    public function down(): void
    {
        $partial = $this->dropPartialUniqueIndexesOnSqlite();

        Schema::table('batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('removed_by_id');
            $table->dropColumn('removed_at');
        });

        $this->restoreOnSqlite($partial);
    }
};
