<?php

namespace App\Services\Lms;

use RuntimeException;

/** A voucher that cannot be used for this basket; code is what the checkout page switches on. */
class VoucherException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
