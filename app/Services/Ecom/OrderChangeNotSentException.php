<?php

namespace App\Services\Ecom;

/**
 * An order changed in the ERP after it was sent to a 3PL that cannot edit sent
 * orders. The 3PL copy stays as it was. The order is marked as sent (so this is
 * not reported again) with a note that the change was not passed on.
 */
class OrderChangeNotSentException extends OrderSkippedException
{
}
