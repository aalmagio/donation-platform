<?php

namespace App\Data;

final readonly class PaymentStart
{
    public function __construct(
        /** Identificativo del pagamento presso il gateway. */
        public string $reference,
        /** Pagina del gateway su cui mandare il donatore. */
        public ?string $redirectUrl = null,
        /**
         * In alternativa, ciò che serve al browser per inviare la carta direttamente al gateway.
         * Lo legge il donatore: nessun segreto.
         *
         * @var array<string, string>|null
         */
        public ?array $cardForm = null,
    ) {}
}
