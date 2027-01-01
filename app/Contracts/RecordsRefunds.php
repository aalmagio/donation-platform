<?php

namespace App\Contracts;

use App\Models\CrmSync;
use App\Models\Refund;

/** Da implementare, oltre a CrmConnector, se il CRM sa registrare i rimborsi. */
interface RecordsRefunds
{
    /**
     * Registra un rimborso eseguito su una donazione già presente nel CRM.
     *
     * Può essere richiamato per lo stesso rimborso se la risposta si è persa:
     * non deve registrarlo due volte.
     */
    public function pushRefund(Refund $refund, CrmSync $donation): void;
}
