<?php

namespace App\Services\Ecom;

use RuntimeException;

/**
 * The ERP product changed, but the other system cannot change the one it has.
 * Not a failure to retry: the product is marked sent, with this as its note.
 */
class ProductChangeNotSentException extends RuntimeException
{
    public function __construct(string $message, public readonly string $productId = '')
    {
        parent::__construct($message);
    }
}
