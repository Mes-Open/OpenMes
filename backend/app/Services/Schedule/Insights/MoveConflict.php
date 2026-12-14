<?php

namespace App\Services\Schedule\Insights;

/**
 * The planner refused an insight's move because the target would run more
 * orders on the line at once than it can take; carries its message out of the
 * transaction so it rolls back.
 */
class MoveConflict extends \RuntimeException {}
