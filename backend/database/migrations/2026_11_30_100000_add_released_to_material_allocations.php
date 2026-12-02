<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What calling off an order put back on stock.
 *
 * A called-off order can be reopened, and its unfinished batches then carry on.
 * They have to take back exactly what they gave up, from the same lots where
 * possible. `returned_qty` cannot say how much that was, as it also counts what
 * operators returned themselves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('material_allocations', function (Blueprint $table) {
            $table->decimal('released_qty', 12, 4)->nullable()->after('returned_qty')
                ->comment('Put back on stock when the order was called off; null while nothing was');
            $table->json('released_lots')->nullable()->after('released_qty')
                ->comment('The lots it went back to, for taking it again on reopening');
        });
    }

    public function down(): void
    {
        Schema::table('material_allocations', function (Blueprint $table) {
            $table->dropColumn(['released_qty', 'released_lots']);
        });
    }
};
