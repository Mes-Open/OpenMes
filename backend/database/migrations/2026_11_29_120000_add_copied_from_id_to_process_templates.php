<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A process template made with "New version" remembers the version it was
 * copied from (ProcessTemplateVersioner). Null for templates made from scratch
 * or by the ERP import, and once the source is gone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('process_templates', function (Blueprint $table) {
            $table->foreignId('copied_from_id')->nullable()->after('version')
                ->constrained('process_templates')->nullOnDelete();
        });

        $this->keepUniqueIndexesPartialOnSqlite();
    }

    /**
     * SQLite adds a foreign key by rebuilding the table, which recreates its
     * unique indexes without their `WHERE deleted_at IS NULL` (see
     * 2026_06_15_000002_make_unique_indexes_partial_for_soft_deletes): a version
     * number in the trash could then not be used again. Put the filter back.
     */
    private function keepUniqueIndexesPartialOnSqlite(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        $indexes = DB::select(
            "SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'process_templates' AND sql LIKE 'CREATE UNIQUE INDEX%'",
        );
        foreach ($indexes as $index) {
            if (stripos($index->sql, ' where ') !== false) {
                continue;
            }
            DB::statement(sprintf('DROP INDEX "%s"', $index->name));
            DB::statement($index->sql.' where "deleted_at" is null');
        }
    }

    public function down(): void
    {
        Schema::table('process_templates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('copied_from_id');
        });
    }
};
