<?php

namespace App\CsBot\Tebar;

use RuntimeException;

/**
 * Tebar refused or could not be reached. $temporary is true only when Tebar
 * itself said "try later" (429, 503) before doing anything, so repeating a
 * send is safe. A timeout is not temporary: the reply may already be out.
 */
class TebarError extends RuntimeException
{
    public function __construct(string $message, public readonly bool $temporary = false)
    {
        parent::__construct($message);
    }
}
