<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A production counter can follow the step in progress on its workstation
 * instead of being pinned to one batch step, so it does not have to be
 * reassigned by hand for every order. Existing counters keep their pinned step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machine_counters', function (Blueprint $table) {
            $table->boolean('follows_active_step')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('machine_counters', function (Blueprint $table) {
            $table->dropColumn('follows_active_step');
        });
    }
};
