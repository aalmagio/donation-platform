<?php

namespace App\Services;

use App\Data\PaymentResult;
use App\Enums\CrmSyncStatus;
use App\Enums\DonationStatus;
use App\Enums\PaymentStatus;
use App\Enums\PlanStatus;
use App\Jobs\SendDonationToCrm;
use App\Models\Donation;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Allinea un pagamento a quanto dichiara il gateway.
 * Si può chiamare più volte: un pagamento riuscito viene registrato una volta sola.
 */
class ConfirmPayment
{
    public function __construct(private Integrations $integrations) {}

    public function __invoke(Payment $payment): Payment
    {
        if ($payment->reference === null || ($payment->status === PaymentStatus::Paid && ! $this->missesToken($payment))) {
            return $payment;
        }

        return $this->apply($payment, $this->integrations->gateway($payment->gateway)->result($payment));
    }

    public function apply(Payment $payment, PaymentResult $result): Payment
    {
        return DB::transaction(function () use ($payment, $result) {
            // Ritorno del donatore e notifica possono arrivare insieme: il blocco li mette in fila.
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            // Il token per le rate può arrivare dopo l'incasso.
            if ($payment->status === PaymentStatus::Paid && $result->status === PaymentStatus::Paid && $this->missesToken($payment)) {
                $this->activatePlan($payment->donation, $result);
            }

            if ($payment->status === PaymentStatus::Paid || $result->status === PaymentStatus::Pending) {
                return $payment;
            }

            // Una notifica ripetuta non deve spostare in avanti il prossimo tentativo.
            if ($payment->status === PaymentStatus::Failed && $result->status === PaymentStatus::Failed) {
                return $payment;
            }

            $status = $result->status;
            $error = $result->error;

            if ($status === PaymentStatus::Paid && ! $this->sameAmount($payment, $result)) {
                Log::critical('Importo incassato diverso da quello atteso', [
                    'payment' => $payment->id,
                    'expected' => $payment->amount.' '.$payment->currency,
                    'received' => $result->amount.' '.$result->currency,
                ]);
                $status = PaymentStatus::Failed;
                $error = 'amount_mismatch';
            }

            $paid = $status === PaymentStatus::Paid;

            $payment->update([
                'status' => $status,
                'error' => $paid ? null : $error,
                'paid_at' => $paid ? now() : null,
            ]);

            $donation = $payment->donation;

            if ($donation->status === DonationStatus::Paid) {
                // Non dovrebbe succedere: se è pagata due volte qualcuno deve rimborsare il donatore.
                if ($paid) {
                    Log::critical('Donazione incassata due volte', ['donation' => $donation->id, 'payment' => $payment->id]);
                }

                return $payment;
            }

            $donation->update([
                'status' => $paid ? DonationStatus::Paid : DonationStatus::Failed,
                'paid_at' => $payment->paid_at,
                'retry_on' => null,
            ]);

            if ($paid) {
                $this->activatePlan($donation, $result);
                $this->queueCrm($donation);
            } elseif ($donation->installment > 0) {
                $this->retryOrPause($donation, $result->needsDonor);
            }

            return $payment;
        });
    }

    /** Prima rata incassata, ma la donazione regolare non è ancora partita. */
    private function missesToken(Payment $payment): bool
    {
        return $payment->donation->recurringPlan?->status === PlanStatus::Pending;
    }

    private function sameAmount(Payment $payment, PaymentResult $result): bool
    {
        return $result->amount === $payment->amount && $result->currency === $payment->currency;
    }

    private function activatePlan(Donation $donation, PaymentResult $result): void
    {
        $plan = $donation->recurringPlan;

        if ($plan?->status !== PlanStatus::Pending) {
            return;
        }

        if ($result->token === null) {
            // La prima rata è incassata ma senza token non possiamo addebitare le altre.
            Log::error('Donazione regolare senza token dal gateway', ['plan' => $plan->id]);

            return;
        }

        $plan->fill([
            'status' => PlanStatus::Active,
            'token' => $result->token,
            'token_expires_at' => $result->tokenExpiresAt,
            'started_on' => today(),
        ]);
        $plan->next_charge_on = $plan->chargeDate(1);
        $plan->save();
    }

    /** Una rata non riuscita si ripete dopo qualche giorno; finiti i tentativi la regolare va in pausa. */
    private function retryOrPause(Donation $donation, bool $needsDonor): void
    {
        // I guasti del gateway non contano come tentativi.
        $failures = $donation->payments()
            ->where('status', PaymentStatus::Failed)
            ->where(fn ($query) => $query->whereNull('error')->orWhereNotIn('error', ['gateway_unavailable', 'expired']))
            ->count();

        $wait = $failures === 0 ? 1 : (config('donations.retry_days')[$failures - 1] ?? null);

        if ($needsDonor || $wait === null) {
            $donation->recurringPlan->update([
                'status' => PlanStatus::Paused,
                'paused_reason' => $needsDonor ? 'authentication_required' : 'payment_failed',
            ]);

            return;
        }

        $donation->update(['retry_on' => today()->addDays($wait)]);
    }

    private function queueCrm(Donation $donation): void
    {
        if (! $crm = config('donations.crm')) {
            return;
        }

        $sync = $donation->crmSyncs()->firstOrCreate(['crm' => $crm], ['status' => CrmSyncStatus::Pending]);

        SendDonationToCrm::dispatch($sync)->afterCommit();
    }
}
