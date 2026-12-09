<?php

namespace App\Services\Ecom;

use RuntimeException;

/**
 * An order that is deliberately not sent (for example older than the 3PL start
 * date). Reported as "skipped", not as a failure, and tried again on the next run.
 */
class OrderSkippedException extends RuntimeException
{
}
