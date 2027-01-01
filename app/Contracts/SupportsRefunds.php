<?php

namespace App\Contracts;

use App\Enums\RefundStatus;
use App\Models\Refund;

/** Da implementare, oltre a PaymentGateway, se il gateway sa rimborsare via API. */
interface SupportsRefunds
{
    /**
     * Rimborsa il donatore, per intero o in parte, e dice com'è andata.
     *
     * Viene richiamato per lo stesso rimborso finché resta in sospeso, per esempio se
     * la risposta si è persa: non deve mai restituire i soldi due volte.
     * Solleva una GatewayException se il gateway non risponde o rifiuta il rimborso.
     */
    public function refund(Refund $refund): RefundStatus;
}
