<?php

namespace App\Contracts;

use App\Data\PaymentResult;
use App\Models\Payment;
use App\Models\RecurringPlan;

/**
 * Da implementare, oltre a PaymentGateway, se il gateway sa addebitare
 * le rate successive senza la presenza del donatore.
 *
 * Il primo pagamento passa da PaymentGateway::start(); il suo PaymentResult
 * deve contenere il token da riusare.
 */
interface SupportsRecurring
{
    /**
     * Addebita una rata e ne restituisce l'esito.
     *
     * Prima di far partire l'addebito deve salvare Payment::$reference. Se poi la
     * risposta si perde, l'esito si recupera con result(): non si addebita due volte.
     * Un'eccezione senza riferimento salvato significa che nulla è stato addebitato.
     */
    public function charge(Payment $payment, RecurringPlan $plan): PaymentResult;
}
