<?php

namespace App\Data;

use App\Enums\PaymentStatus;
use DateTimeInterface;

final readonly class PaymentResult
{
    public function __construct(
        public PaymentStatus $status,
        /** Importo incassato in centesimi, come dichiarato dal gateway. */
        public ?int $amount = null,
        public ?string $currency = null,
        public ?string $error = null,
        /** Token per gli addebiti successivi, solo per le donazioni regolari. */
        public ?string $token = null,
        public ?DateTimeInterface $tokenExpiresAt = null,
        /** In sospeso perché nessuno ha ancora provato a pagare: si può considerare abbandonato. */
        public bool $notStarted = false,
        /** Rifiutato perché serve di nuovo il donatore: inutile riprovare da soli. */
        public bool $needsDonor = false,
    ) {}
}
