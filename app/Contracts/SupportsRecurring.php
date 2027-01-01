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
    public function charge(Payment $payment, RecurringPlan $plan): PaymentResult;
}
