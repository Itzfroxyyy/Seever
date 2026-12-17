<?php

namespace DriveBackups\Support;

use RuntimeException;

/** A problem the person can act on. The message is shown to them as it is. */
class DriveBackupException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
