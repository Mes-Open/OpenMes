<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many work orders a line can run at the same time.
 *
 * The planner flags an overlap (and asks before saving one) only once more
 * orders share a moment than this. A line with several parallel stations can
 * then carry concurrent orders without a false conflict. The default of 1
 * keeps every existing line on the previous rule: any overlap is a conflict.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lines', function (Blueprint $table) {
            $table->unsignedSmallInteger('max_parallel_orders')->default(1)->after('planning_efficiency_pct');
        });
    }

    public function down(): void
    {
        Schema::table('lines', function (Blueprint $table) {
            $table->dropColumn('max_parallel_orders');
        });
    }
};
