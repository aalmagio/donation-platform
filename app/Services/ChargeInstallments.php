<?php

namespace App\Services;

use App\Contracts\SupportsRecurring;
use App\Data\PaymentResult;
use App\Enums\DonationStatus;
use App\Enums\PaymentStatus;
use App\Enums\PlanStatus;
use App\Models\Donation;
use App\Models\Payment;
use App\Models\RecurringPlan;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Addebita le rate delle donazioni regolari: quelle in scadenza e quelle da ripetere. */
class ChargeInstallments
{
    public function __construct(private Integrations $integrations, private ConfirmPayment $confirm) {}

    /** @return array<string, int> numero di addebiti per esito */
    public function __invoke(): array
    {
        $totals = ['paid' => 0, 'failed' => 0, 'pending' => 0];

        $retries = Donation::query()->where('retry_on', '<=', today())->pluck('id');
        $due = RecurringPlan::query()
            ->where('status', PlanStatus::Active)
            ->where('next_charge_on', '<=', today())
            ->pluck('id');

        foreach ($due as $id) {
            $this->charge($this->openInstallment($id), $totals);
        }

        foreach ($retries as $id) {
            $this->charge($this->openRetry($id), $totals);
        }

        return $totals;
    }

    /** Registra la rata e sposta la scadenza PRIMA di addebitare: un'interruzione non può far pagare due volte. */
    private function openInstallment(int $planId): ?Payment
    {
        return DB::transaction(function () use ($planId) {
            $plan = RecurringPlan::query()->lockForUpdate()->findOrFail($planId);

            if ($plan->status !== PlanStatus::Active || $plan->next_charge_on->isAfter(today())) {
                return null;
            }

            $number = $plan->donations()->max('installment') + 1;

            $donation = $plan->donations()->create([
                'donor_id' => $plan->donor_id,
                'campaign_id' => $plan->campaign_id,
                'amount' => $plan->amount,
                'currency' => $plan->currency,
                'status' => DonationStatus::Pending,
                'installment' => $number,
            ]);

            // Se il sistema è rimasto fermo a lungo si salta alla prossima data utile:
            // il donatore non deve ricevere più addebiti nello stesso giorno.
            $plan->update(['next_charge_on' => $this->nextDate($plan)]);

            return $this->openPayment($donation, $plan);
        });
    }

    private function openRetry(int $donationId): ?Payment
    {
        return DB::transaction(function () use ($donationId) {
            $donation = Donation::query()->lockForUpdate()->findOrFail($donationId);
            $plan = $donation->recurringPlan;

            if ($donation->retry_on === null || $donation->status !== DonationStatus::Failed) {
                return null;
            }

            $donation->update(['retry_on' => null]);

            // Dopo un guasto lungo la rata vecchia si abbandona: nel frattempo è partita la successiva,
            // e il donatore non deve pagarne due insieme.
            $superseded = $plan->donations()->where('installment', '>', $donation->installment)->exists();

            if ($plan->status !== PlanStatus::Active || $superseded) {
                return null;
            }

            $donation->update(['status' => DonationStatus::Pending]);

            return $this->openPayment($donation, $plan);
        });
    }

    private function openPayment(Donation $donation, RecurringPlan $plan): Payment
    {
        return $donation->payments()->create([
            'method' => $plan->method,
            'gateway' => $plan->gateway,
            'status' => PaymentStatus::Pending,
            'amount' => $donation->amount,
            'currency' => $donation->currency,
        ]);
    }

    private function nextDate(RecurringPlan $plan): mixed
    {
        for ($n = 1; ! $plan->chargeDate($n)->isAfter(today()); $n++);

        return $plan->chargeDate($n);
    }

    /** @param array<string, int> $totals */
    private function charge(?Payment $payment, array &$totals): void
    {
        if ($payment === null) {
            return;
        }

        $plan = $payment->donation->recurringPlan;

        try {
            $gateway = $this->integrations->gateway($plan->gateway);

            if (! $gateway instanceof SupportsRecurring) {
                throw new \LogicException("Il gateway [$plan->gateway] non addebita le rate.");
            }

            $result = $gateway->charge($payment, $plan);
        } catch (Throwable $e) {
            report($e);

            // Con un riferimento l'addebito potrebbe essere partito: se ne occupa il controllo dei sospesi.
            $result = $payment->refresh()->reference === null
                ? new PaymentResult(PaymentStatus::Failed, error: 'gateway_unavailable')
                : new PaymentResult(PaymentStatus::Pending);
        }

        $totals[$this->confirm->apply($payment, $result)->status->value]++;
    }
}
