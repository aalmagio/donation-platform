<?php

namespace App\Services;

use App\Enums\DonationStatus;
use App\Enums\Frequency;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PlanStatus;
use App\Exceptions\GatewayException;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\Donor;
use App\Models\Payment;
use App\Models\RecurringPlan;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Registra una nuova donazione e apre il pagamento presso il gateway. */
class StartDonation
{
    public function __construct(private Integrations $integrations) {}

    /** @param array<string, mixed> $data dati già validati da StoreDonationRequest */
    public function __invoke(Campaign $campaign, array $data, ?string $idempotencyKey = null, ?string $requestHash = null): Donation
    {
        $method = PaymentMethod::from($data['method']);
        $gatewayKey = $this->integrations->gatewayKeyFor($method);
        $gateway = $this->integrations->gateway($gatewayKey);

        $payment = DB::transaction(
            fn () => $this->store($campaign, $data, $method, $gatewayKey, $idempotencyKey, $requestHash)
        );

        // Fuori dalla transazione: se il gateway è lento non teniamo bloccato il database.
        try {
            $start = $gateway->start(
                $payment,
                route('donations.return', $payment->donation),
                route('webhooks.handle', $gatewayKey),
            );
        } catch (Throwable $e) {
            $payment->update(['status' => PaymentStatus::Failed, 'error' => 'gateway_unavailable']);
            $payment->donation->update(['status' => DonationStatus::Failed]);

            throw new GatewayException("Avvio del pagamento non riuscito su [$gatewayKey].", previous: $e);
        }

        $payment->update(['reference' => $start->reference, 'redirect_url' => $start->redirectUrl, 'card_form' => $start->cardForm]);

        return $payment->donation->setRelation('latestPayment', $payment);
    }

    /** @param array<string, mixed> $data */
    private function store(Campaign $campaign, array $data, PaymentMethod $method, string $gatewayKey, ?string $idempotencyKey, ?string $requestHash): Payment
    {
        // Sempre un nuovo donatore: il modulo è pubblico e non deve poter modificare
        // l'anagrafica di chi ha già donato. A riconciliare pensa il CRM.
        $donor = Donor::create($data['donor']);

        foreach (array_keys(config('donations.consents')) as $purpose) {
            $donor->consents()->create([
                'purpose' => $purpose,
                'granted' => (bool) ($data['consents'][$purpose] ?? false),
                'policy_version' => config('donations.privacy_version'),
            ]);
        }

        $frequency = Frequency::from($data['frequency']);

        $common = [
            'donor_id' => $donor->id,
            'campaign_id' => $campaign->id,
            'amount' => $data['amount'],
            'currency' => config('donations.currency'),
        ];

        $plan = $frequency->isRecurring()
            ? RecurringPlan::create($common + [
                'frequency' => $frequency,
                'status' => PlanStatus::Pending,
                'method' => $method,
                'gateway' => $gatewayKey,
            ])
            : null;

        $donation = Donation::create($common + [
            'recurring_plan_id' => $plan?->id,
            'installment' => $plan ? 0 : null,
            'status' => DonationStatus::Pending,
            'note' => $data['note'] ?? null,
            'return_url' => $data['return_url'] ?? null,
            'idempotency_key' => $idempotencyKey,
            'request_hash' => $requestHash,
        ]);

        return $donation->payments()->create([
            'method' => $method,
            'gateway' => $gatewayKey,
            'status' => PaymentStatus::Pending,
            'amount' => $donation->amount,
            'currency' => $donation->currency,
        ])->setRelation('donation', $donation);
    }
}
