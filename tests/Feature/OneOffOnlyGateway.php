<?php

namespace Tests\Feature;

use App\Contracts\PaymentGateway;
use App\Data\PaymentResult;
use App\Data\PaymentStart;
use App\Models\Payment;
use Illuminate\Http\Request;

/** Un gateway che non accetta donazioni regolari. */
class OneOffOnlyGateway implements PaymentGateway
{
    public function start(Payment $payment, string $returnUrl, string $notificationUrl): PaymentStart
    {
        return new PaymentStart('ref', 'https://gateway.example');
    }

    public function result(Payment $payment): PaymentResult
    {
        throw new \LogicException('Non usato nei test.');
    }

    public function referenceFromNotification(Request $request): ?string
    {
        return null;
    }
}
