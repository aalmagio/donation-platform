<?php

namespace App\Data;

final readonly class PaymentStart
{
    public function __construct(
        /** Identificativo del pagamento presso il gateway. */
        public string $reference,
        /** Pagina del gateway su cui mandare il donatore. */
        public string $redirectUrl,
    ) {}
}
