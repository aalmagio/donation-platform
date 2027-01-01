<?php

namespace App\Gateways;

use App\Contracts\PaymentGateway;
use App\Contracts\SupportsRecurring;
use App\Contracts\SupportsRefunds;
use App\Data\PaymentResult;
use App\Data\PaymentStart;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Exceptions\GatewayException;
use App\Models\Payment;
use App\Models\RecurringPlan;
use App\Models\Refund;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Satispay. Una donazione singola è un pagamento MATCH_CODE.
 *
 * Per una regolare il donatore concede un'autorizzazione, che non muove soldi;
 * appena la concede incassiamo la prima rata, e con la stessa autorizzazione le altre.
 *
 * Satispay crea e addebita con una chiamata sola, quindi prima di averne
 * l'identificativo il riferimento del pagamento dice a che punto siamo:
 *   auth:{id}     aspettiamo che il donatore conceda l'autorizzazione
 *   charge:{id}   addebito chiesto, risposta non ancora ricevuta
 *   {id}          pagamento presso Satispay
 *
 * @see https://developers.satispay.com/reference/create-a-payment
 * @see https://developers.satispay.com/docs/web-redirect-auth
 */
class SatispayGateway implements PaymentGateway, SupportsRecurring, SupportsRefunds
{
    private const AUTHORIZATION = 'auth:';

    private const CHARGE = 'charge:';

    /** Per quanto ci fidiamo della Idempotency-Key: Satispay non dichiara quanto dura. */
    private const REPEAT_HOURS = 24;

    public function __construct(private SatispayClient $client) {}

    public function start(Payment $payment, string $returnUrl, string $notificationUrl): PaymentStart
    {
        if ($payment->donation->recurringPlan) {
            $created = $this->client->post('pre_authorized_payment_tokens', [
                'reason' => Str::limit($payment->donation->campaign->name, 100, ''),
                'callback_url' => "$notificationUrl?authorization_id={uuid}",
                'redirect_url' => $returnUrl,
            ], $this->transactionId($payment).'-auth');
            $prefix = self::AUTHORIZATION;
        } else {
            $created = $this->client->post('payments', [
                'flow' => 'MATCH_CODE',
                'callback_url' => "$notificationUrl?payment_id={uuid}",
                'redirect_url' => $returnUrl,
            ] + $this->paymentData($payment), $this->transactionId($payment));
            $prefix = '';
        }

        $url = $created['redirect_url'] ?? null;

        if (empty($created['id']) || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new GatewayException('Satispay: risposta senza pagina di pagamento.');
        }

        return new PaymentStart($prefix.$created['id'], $url);
    }

    public function result(Payment $payment): PaymentResult
    {
        $reference = $payment->reference;

        if (str_starts_with($reference, self::AUTHORIZATION)) {
            return $this->afterAuthorization($payment, substr($reference, strlen(self::AUTHORIZATION)));
        }

        if (str_starts_with($reference, self::CHARGE)) {
            // Con la stessa chiave Satispay restituisce la risposta persa, senza un secondo addebito.
            // Passato troppo tempo non rischiamo: resta in sospeso e lo segnala il controllo periodico.
            return $payment->updated_at->isAfter(now()->subHours(self::REPEAT_HOURS))
                ? $this->requestCharge($payment, $payment->donation->recurringPlan)
                : new PaymentResult(PaymentStatus::Pending);
        }

        return $this->toResult($payment, $this->client->get('payments/'.rawurlencode($reference)));
    }

    public function referenceFromNotification(Request $request): ?string
    {
        foreach (['payment_id' => '', 'authorization_id' => self::AUTHORIZATION] as $key => $prefix) {
            $id = $request->query($key);

            if (is_string($id) && preg_match('/^[A-Za-z0-9-]{1,64}$/', $id)) {
                return $prefix.$id;
            }
        }

        return null;
    }

    public function charge(Payment $payment, RecurringPlan $plan): PaymentResult
    {
        $payment->update(['reference' => self::CHARGE.$payment->id]);

        return $this->requestCharge($payment, $plan);
    }

    public function refund(Refund $refund): RefundStatus
    {
        $payment = $refund->payment;

        if ($refund->reference !== null) {
            $data = $this->client->get('payments/'.rawurlencode($refund->reference));
        } elseif ($refund->created_at->isBefore(now()->subHours(self::REPEAT_HOURS))) {
            // Come per gli addebiti: troppo tardi per ripetere senza rischi. Va controllato nella dashboard.
            return RefundStatus::Pending;
        } else {
            $data = $this->client->post('payments', [
                'flow' => 'REFUND',
                'parent_payment_uid' => $payment->reference,
                'amount_unit' => $refund->amount,
                'currency' => $payment->currency,
                'external_code' => $this->transactionId($payment),
            ], $this->transactionId($payment)."-refund-$refund->id");

            $refund->update(['reference' => $data['id'] ?? null]);
        }

        return match ($data['status'] ?? null) {
            'ACCEPTED' => RefundStatus::Completed,
            'CANCELED' => throw new GatewayException('Satispay: rimborso rifiutato.', rejected: true),
            default => RefundStatus::Pending,
        };
    }

    private function afterAuthorization(Payment $payment, string $authorization): PaymentResult
    {
        $status = $this->client->get('pre_authorized_payment_tokens/'.rawurlencode($authorization))['status'] ?? null;

        if ($status === 'CANCELED') {
            return new PaymentResult(PaymentStatus::Failed, error: 'authorization_canceled');
        }

        if ($status !== 'ACCEPTED') {
            return new PaymentResult(PaymentStatus::Pending, notStarted: true);
        }

        $plan = $payment->donation->recurringPlan;
        $plan->update(['token' => $authorization]);

        return $this->charge($payment, $plan);
    }

    private function requestCharge(Payment $payment, RecurringPlan $plan): PaymentResult
    {
        try {
            $created = $this->client->post('payments', [
                'flow' => 'PRE_AUTHORIZED',
                'token' => $plan->token,
            ] + $this->paymentData($payment), $this->transactionId($payment));
        } catch (GatewayException $e) {
            if (! $e->rejected) {
                throw $e;
            }

            return new PaymentResult(
                PaymentStatus::Failed,
                error: Str::limit($e->getMessage(), 250, ''),
                needsDonor: $this->isRevoked($plan),
            );
        }

        if (empty($created['id'])) {
            throw new GatewayException('Satispay: risposta senza identificativo del pagamento.');
        }

        $payment->update(['reference' => $created['id']]);

        return $this->toResult($payment, $created);
    }

    /** Il donatore può revocare l'autorizzazione dall'app. */
    private function isRevoked(RecurringPlan $plan): bool
    {
        return ($this->client->get('pre_authorized_payment_tokens/'.rawurlencode($plan->token))['status'] ?? null) === 'CANCELED';
    }

    /** @param array<string, mixed> $data */
    private function toResult(Payment $payment, array $data): PaymentResult
    {
        $status = $data['status'] ?? null;
        $plan = $payment->donation->recurringPlan;

        return new PaymentResult(
            status: match ($status) {
                'ACCEPTED' => PaymentStatus::Paid,
                'CANCELED' => PaymentStatus::Failed,
                default => PaymentStatus::Pending,
            },
            amount: isset($data['amount_unit']) ? (int) $data['amount_unit'] : null,
            currency: $data['currency'] ?? null,
            error: ($data['expired'] ?? false) ? 'expired' : $status,
            token: $plan?->token,
            notStarted: $plan === null,
        );
    }

    /** @return array<string, mixed> */
    private function paymentData(Payment $payment): array
    {
        return [
            'amount_unit' => $payment->amount,
            'currency' => $payment->currency,
            'external_code' => $this->transactionId($payment),
        ];
    }

    private function transactionId(Payment $payment): string
    {
        return $payment->donation->public_id.'-'.$payment->id;
    }
}
