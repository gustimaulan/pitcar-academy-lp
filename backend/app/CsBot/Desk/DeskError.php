<?php

namespace App\CsBot\Desk;

use RuntimeException;

/** Something the person at the desk can read and act on. */
class DeskError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422, public readonly string $reason = 'invalid')
    {
        parent::__construct($message);
    }
}
