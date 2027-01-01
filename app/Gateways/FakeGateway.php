<?php

namespace App\Gateways;

use App\Contracts\PaymentGateway;
use App\Contracts\SupportsRecurring;
use App\Contracts\SupportsRefunds;
use App\Data\PaymentResult;
use App\Data\PaymentStart;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\RecurringPlan;
use App\Models\Refund;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Gateway finto per sviluppo e test. Non è disponibile in produzione. */
class FakeGateway implements PaymentGateway, SupportsRecurring, SupportsRefunds
{
    public function start(Payment $payment, string $returnUrl, string $notificationUrl): PaymentStart
    {
        $reference = 'fake_'.Str::random(24);

        Cache::put("fake-gateway:$reference", [
            'status' => PaymentStatus::Pending->value,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'return_url' => $returnUrl,
        ], now()->addDay());

        return new PaymentStart($reference, route('fake-gateway.show', $reference));
    }

    public function result(Payment $payment): PaymentResult
    {
        $state = Cache::get("fake-gateway:{$payment->reference}");
        $status = PaymentStatus::from($state['status'] ?? 'failed');
        $paid = $status === PaymentStatus::Paid;

        return new PaymentResult(
            status: $status,
            amount: $state['amount'] ?? null,
            currency: $state['currency'] ?? null,
            error: $status === PaymentStatus::Failed ? 'fake_declined' : null,
            token: $paid && $payment->donation->recurring_plan_id ? 'fake_token_'.$payment->reference : null,
        );
    }

    public function referenceFromNotification(Request $request): ?string
    {
        $reference = $request->input('reference');

        return is_string($reference) ? $reference : null;
    }

    public function charge(Payment $payment, RecurringPlan $plan): PaymentResult
    {
        $payment->update(['reference' => 'fake_'.Str::random(24)]);

        return new PaymentResult(PaymentStatus::Paid, $payment->amount, $payment->currency);
    }

    public function refund(Refund $refund): RefundStatus
    {
        return RefundStatus::Completed;
    }
}
