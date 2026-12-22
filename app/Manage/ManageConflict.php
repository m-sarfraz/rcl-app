<?php

namespace App\Manage;

use RuntimeException;

/** A change that can't be made in the record's current state → HTTP 409. */
class ManageConflict extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'conflict', public readonly mixed $current = null)
    {
        parent::__construct($message);
    }
}
