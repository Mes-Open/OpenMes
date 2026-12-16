<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Register the "Production flow" admin-dashboard widget (#343): work in
 * progress, yield, throughput per shift and downtime as one set. Fed by
 * App\Services\Dashboard\ProductionFlowService.
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('dashboard_widgets')
            ->where('widget_id', 'production_flow')
            ->exists();

        if (! $exists) {
            DB::table('dashboard_widgets')->insert([
                'widget_id' => 'production_flow',
                'name' => 'Production Flow',
                'zone' => 'main',
                'description' => 'Work in progress, yield, output per shift and downtime (30-day window)',
                'source' => 'builtin',
                'enabled' => true,
                'sort_order' => 22,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('dashboard_widgets')->where('widget_id', 'production_flow')->delete();
    }
};
