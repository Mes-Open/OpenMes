<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keep lot genealogy through a reclassification (#99).
 *
 * Reclassifying a quantity out of a lot used to take it off the source lot and
 * add it to the target material's stock with no lot at all, so a regraded
 * quantity lost its supplier, dates and quality status, could not be picked by
 * lot, and dropped out of recall and backward traces. The quantity now lands in
 * a new lot of the target material; these columns record where it came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_lots', function (Blueprint $table) {
            $table->foreignId('reclassified_from_lot_id')->nullable()->after('source_batch_id')
                ->constrained('material_lots')->nullOnDelete();
            $table->index('reclassified_from_lot_id');
        });

        Schema::table('material_reclassifications', function (Blueprint $table) {
            $table->foreignId('target_lot_id')->nullable()->after('source_lot_id')
                ->constrained('material_lots')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('material_reclassifications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('target_lot_id');
        });

        Schema::table('material_lots', function (Blueprint $table) {
            $table->dropIndex(['reclassified_from_lot_id']);
            $table->dropConstrainedForeignId('reclassified_from_lot_id');
        });
    }
};
