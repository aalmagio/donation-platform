<?php

namespace App\Services;

use App\Data\PaymentResult;
use App\Enums\PaymentStatus;
use App\Enums\PlanStatus;
use App\Enums\RefundStatus;
use App\Models\Payment;
use App\Models\Refund;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Chiude i pagamenti rimasti in sospeso, per esempio perché la notifica non è mai arrivata. */
class ReconcilePayments
{
    public function __construct(private Integrations $integrations, private ConfirmPayment $confirm, private RefundDonation $refund) {}

    /** @return int pagamenti chiusi */
    public function __invoke(): int
    {
        $closed = 0;

        // I primi minuti li lasciamo al donatore, che potrebbe ancora pagare.
        $pending = Payment::query()
            ->where('status', PaymentStatus::Pending)
            ->where('created_at', '<', now()->subMinutes(15))
            ->lazyById(100);

        foreach ($pending as $payment) {
            try {
                $result = $this->resultOf($payment);
            } catch (Throwable $e) {
                report($e);

                continue;
            }

            if ($this->confirm->apply($payment, $result)->status !== PaymentStatus::Pending) {
                $closed++;
            } elseif ($payment->created_at->isBefore(now()->subDays(7))) {
                Log::warning('Pagamento in sospeso da oltre una settimana', ['payment' => $payment->id]);
            }
        }

        $this->findMissingTokens();
        $this->finishRefunds();

        return $closed;
    }

    /** Prime rate incassate per cui il gateway non ha ancora dato il token. */
    private function findMissingTokens(): void
    {
        $payments = Payment::query()
            ->where('status', PaymentStatus::Paid)
            ->where('paid_at', '>', now()->subDays(7))
            ->whereHas('donation.recurringPlan', fn ($plan) => $plan->where('status', PlanStatus::Pending))
            ->lazyById(100);

        foreach ($payments as $payment) {
            try {
                ($this->confirm)($payment);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function finishRefunds(): void
    {
        $pending = Refund::query()->where('status', RefundStatus::Pending)
            ->where('created_at', '<', now()->subMinutes(15))
            ->lazyById(100);

        foreach ($pending as $refund) {
            if ($this->refund->process($refund)->status === RefundStatus::Pending && $refund->created_at->isBefore(now()->subDays(7))) {
                Log::warning('Rimborso in sospeso da oltre una settimana', ['refund' => $refund->id]);
            }
        }
    }

    private function resultOf(Payment $payment): PaymentResult
    {
        // Interrotto prima di arrivare al gateway: nessun addebito può essere partito.
        if ($payment->reference === null) {
            return new PaymentResult(PaymentStatus::Failed, error: 'gateway_unavailable');
        }

        $result = $this->integrations->gateway($payment->gateway)->result($payment);

        // Dopo tre giorni nessuno torna più a pagare, e la pagina di Fabrick scade dopo due.
        return $result->status === PaymentStatus::Pending && $result->notStarted && $payment->created_at->isBefore(now()->subDays(3))
            ? new PaymentResult(PaymentStatus::Failed, error: 'expired')
            : $result;
    }
}
