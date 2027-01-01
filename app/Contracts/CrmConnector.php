<?php

namespace App\Contracts;

use App\Data\CrmResult;
use App\Models\Donation;

/** Contratto che ogni CRM deve rispettare. */
interface CrmConnector
{
    /**
     * Invia al CRM una donazione pagata, con il suo donatore.
     *
     * Può essere chiamato più volte per la stessa donazione, per esempio se
     * la risposta precedente è andata persa: il connettore deve cercare
     * Donation::$public_id nel CRM prima di inserire, per non creare doppioni.
     * Solleva un'eccezione se l'invio non riesce; verrà ripetuto in seguito.
     */
    public function push(Donation $donation): CrmResult;
}
