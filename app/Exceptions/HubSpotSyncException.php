<?php

namespace App\Exceptions;

use RuntimeException;

class HubSpotSyncException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly bool $retryable = false,
        public readonly ?string $contactId = null,
    ) {
        parent::__construct($message);
    }
}
