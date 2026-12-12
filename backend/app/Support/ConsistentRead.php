<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Several reads that have to see the database as it was at one moment, such
 * as stock and what orders have already taken of it. On PostgreSQL each
 * statement otherwise sees what was committed when it ran, so a batch that
 * starts in between would be counted in one read and not in the other.
 *
 * Inside a transaction that is already open the isolation can no longer be
 * set, so the reads join it as they are. Other drivers run them as they are.
 */
final class ConsistentRead
{
    /**
     * @template T
     *
     * @param  callable(): T  $reads
     * @return T
     */
    public static function run(callable $reads): mixed
    {
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() > 0) {
            return $reads();
        }

        return DB::transaction(function () use ($reads) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

            return $reads();
        });
    }
}
