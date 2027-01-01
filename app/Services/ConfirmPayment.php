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
        if ($payment->status === PaymentStatus::Paid || $payment->reference === null) {
            return $payment;
        }

        return $this->apply($payment, $this->integrations->gateway($payment->gateway)->result($payment));
    }

    public function apply(Payment $payment, PaymentResult $result): Payment
    {
        return DB::transaction(function () use ($payment, $result) {
            // Ritorno del donatore e notifica possono arrivare insieme: il blocco li mette in fila.
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->status === PaymentStatus::Paid || $result->status === PaymentStatus::Pending) {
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
            $donation->update([
                'status' => $paid ? DonationStatus::Paid : DonationStatus::Failed,
                'paid_at' => $payment->paid_at,
            ]);

            if ($paid) {
                $this->activatePlan($donation, $result);
                $this->queueCrm($donation);
            }

            return $payment;
        });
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

    private function queueCrm(Donation $donation): void
    {
        if (! $crm = config('donations.crm')) {
            return;
        }

        $sync = $donation->crmSyncs()->firstOrCreate(['crm' => $crm], ['status' => CrmSyncStatus::Pending]);

        SendDonationToCrm::dispatch($sync)->afterCommit();
    }
}
