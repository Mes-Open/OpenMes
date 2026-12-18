<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Machine events (telemetry, alarms, state changes, counter pulses) carry the
 * work order, batch and step that were running on their workstation when the
 * machine reported them, so an order's machine data can be read without
 * matching timestamps by hand. Existing events stay without context.
 *
 * batch_steps gets an index on (workstation_id, started_at): finding the step
 * running on a workstation at a given moment runs for every recorded event.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machine_events', function (Blueprint $table) {
            $table->foreignId('work_order_id')->nullable()->constrained('work_orders')->nullOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('batches')->nullOnDelete();
            $table->foreignId('batch_step_id')->nullable()->constrained('batch_steps')->nullOnDelete();

            $table->index(['work_order_id', 'event_timestamp']);
            $table->index(['batch_step_id', 'event_timestamp']);
        });

        Schema::table('batch_steps', function (Blueprint $table) {
            $table->index(['workstation_id', 'started_at'], 'batch_steps_workstation_started_index');
        });
    }

    public function down(): void
    {
        Schema::table('batch_steps', function (Blueprint $table) {
            $table->dropIndex('batch_steps_workstation_started_index');
        });

        Schema::table('machine_events', function (Blueprint $table) {
            $table->dropIndex(['work_order_id', 'event_timestamp']);
            $table->dropIndex(['batch_step_id', 'event_timestamp']);
            $table->dropConstrainedForeignId('batch_step_id');
            $table->dropConstrainedForeignId('batch_id');
            $table->dropConstrainedForeignId('work_order_id');
        });
    }
};
