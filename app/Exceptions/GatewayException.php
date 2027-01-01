<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class GatewayException extends RuntimeException
{
    public function __construct(
        string $message,
        /** Il gateway ha risposto rifiutando la richiesta, quindi non l'ha eseguita. */
        public readonly bool $rejected = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
