<?php

namespace App\Services\Production;

/** Open time moved to another step while its step's lock was awaited. See StepTimeService. */
class TimeEntryMovedException extends \RuntimeException {}
