<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many of the pieces that finishing a step passed on no machine has counted
 * yet. A machine's later pulses for those are not counted again; once they are
 * used up, or when finishing passed nothing on, its pulses count as usual.
 * For steps finished before this, none is counted beyond the pieces that
 * reached the step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('batch_steps', function (Blueprint $table) {
            // Null for steps finished before: how many that was is not known.
            $table->decimal('finish_credit_qty', 12, 2)->nullable()->after('rework_held_qty')
                ->comment('Pieces finishing the step passed on that no machine pulse has counted yet');
        });
    }

    public function down(): void
    {
        Schema::table('batch_steps', function (Blueprint $table) {
            $table->dropColumn('finish_credit_qty');
        });
    }
};
