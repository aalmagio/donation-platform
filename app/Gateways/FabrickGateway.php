<?php

namespace App\Gateways;

use App\Contracts\PaymentGateway;
use App\Contracts\SupportsRecurring;
use App\Contracts\SupportsRefunds;
use App\Data\PaymentResult;
use App\Data\PaymentStart;
use App\Enums\Frequency;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Exceptions\GatewayException;
use App\Models\Payment;
use App\Models\RecurringPlan;
use App\Models\Refund;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Carte di credito con Fabrick Payment Orchestra (prima Axerve, prima ancora GestPay).
 *
 * Il donatore scrive la carta nel modulo di donazione, e il suo browser la invia a Fabrick
 * con public/js/card-form.js. In alternativa, con FABRICK_CARD_FORM=false, la scrive sulla
 * Checkout Page di Fabrick. In nessun caso la carta passa da questo server.
 *
 * @see https://docs.fabrick.com/payment-hub-and-orchestra/ecommerce/integration-methods/api-only/
 * @see https://docs.fabrick.com/payment-hub-and-orchestra/ecommerce/integration-methods/checkout-page/
 * @see https://docs.fabrick.com/payment-hub-and-orchestra/ecommerce/features/recurring-payments/
 */
class FabrickGateway implements PaymentGateway, SupportsRecurring, SupportsRefunds
{
    private const SANDBOX = 'https://sandbox.gestpay.net/api/v1/';

    private const PRODUCTION = 'https://ecomms2s.sella.it/api/v1/';

    /** Fabrick vuole una scadenza anche per gli accordi che non ne hanno: è la più lontana che usa anche il suo plugin. */
    private const NO_EXPIRY = '20380119';

    /** La banca chiede al donatore di autenticarsi di nuovo: inutile riprovare. */
    private const SOFT_DECLINE = '8026';

    public function start(Payment $payment, string $returnUrl, string $notificationUrl): PaymentStart
    {
        $body = $this->paymentData($payment) + [
            'buyerName' => Str::limit($this->buyerName($payment), 50, ''),
            'buyerEmail' => $payment->donation->donor->email,
            'paymentType' => ['CREDITCARD'],
            'responseURLs' => [
                'buyerOK' => $returnUrl,
                'buyerKO' => $returnUrl,
                'serverNotificationURL' => $notificationUrl,
            ],
        ];

        $cardForm = config('donations.fabrick.card_form');

        if (! $cardForm) {
            $body['paymentChannel'] = ['channelType' => ['LINK']];
        }

        if ($plan = $payment->donation->recurringPlan) {
            $body['requestToken'] = 'MASKEDPAN';
            $body['transDetails'] = [
                'type' => '01F',
                'authenticationAmount' => $this->formatAmount($plan->amount),
                'recurringTransaction' => [
                    'expiry' => self::NO_EXPIRY,
                    // Giorni minimi tra due addebiti. Meno di un periodo intero, perché
                    // una rata ripetuta in ritardo avvicina la successiva.
                    'frequency' => $plan->frequency === Frequency::Year ? 330 : 15,
                ],
            ];
        }

        $payload = $this->call(fn () => $this->http()->post('payment/create', $body));

        if (empty($payload['paymentID']) || empty($payload['paymentToken'])) {
            throw new GatewayException('Fabrick: risposta senza identificativo del pagamento.');
        }

        if ($cardForm) {
            return new PaymentStart((string) $payload['paymentID'], cardForm: [
                'gateway' => 'fabrick',
                'submit_url' => $this->baseUrl().'payment/submit',
                'shop_login' => $this->shopLogin(),
                'payment_token' => $payload['paymentToken'],
                'return_url' => $returnUrl,
            ]);
        }

        $url = $payload['userRedirect']['href'] ?? null;

        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new GatewayException('Fabrick: risposta senza pagina di pagamento.');
        }

        return new PaymentStart((string) $payload['paymentID'], $url);
    }

    public function result(Payment $payment): PaymentResult
    {
        $payload = $this->call(fn () => $this->http()->get('payment/detail/'.rawurlencode($payment->reference)));

        $result = strtoupper((string) ($payload['transactionResult'] ?? ''));
        // Un pagamento annullato o stornato per intero resta APPROVED, ma i soldi non ci sono.
        $reversed = in_array($payload['transactionState'] ?? null, ['CAN', 'STO'], true);

        return new PaymentResult(
            status: match (true) {
                in_array($result, ['DECLINED', 'KO'], true), $reversed => PaymentStatus::Failed,
                in_array($result, ['APPROVED', 'OK'], true) => PaymentStatus::Paid,
                default => PaymentStatus::Pending,
            },
            amount: $this->authorizedAmount($payload),
            currency: $payload['currency'] ?? null,
            error: $reversed ? 'reversed' : $this->errorOf($payload),
            token: ($payload['token'] ?? '') ?: null,
            tokenExpiresAt: $this->tokenExpiry($payload),
            notStarted: $result === 'UNSUBMITTED',
            needsDonor: ($payload['transactionErrorCode'] ?? null) === self::SOFT_DECLINE,
        );
    }

    public function referenceFromNotification(Request $request): ?string
    {
        $reference = $request->input('paymentID');

        return is_string($reference) && ctype_digit($reference) ? $reference : null;
    }

    public function charge(Payment $payment, RecurringPlan $plan): PaymentResult
    {
        $created = $this->call(fn () => $this->http()->post('payment/create', $this->paymentData($payment) + [
            'transDetails' => [
                'type' => '01N',
                'previousTransDetails' => ['paymentID' => $plan->firstPayment()->reference],
            ],
        ]));

        if (empty($created['paymentID']) || empty($created['paymentToken'])) {
            throw new GatewayException('Fabrick: risposta senza identificativo del pagamento.');
        }

        // Da qui in poi l'addebito può partire: se cade la linea lo ritroviamo con questo riferimento.
        $payment->update(['reference' => (string) $created['paymentID']]);

        try {
            $this->call(fn () => $this->http(['PaymentToken' => $created['paymentToken']])->post('payment/submit', [
                'shopLogin' => $this->shopLogin(),
                'paymentType' => 'CREDITCARD',
                'paymentTypeDetails' => ['creditcard' => ['token' => $plan->token]],
            ]));
        } catch (GatewayException $e) {
            $result = $e->rejected ? $this->result($payment) : throw $e;

            // Per esempio un token che non esiste più.
            return $result->notStarted
                ? new PaymentResult(PaymentStatus::Failed, error: Str::limit($e->getMessage(), 250, ''))
                : $result;
        }

        // La risposta al submit non riporta l'importo: l'esito completo lo dà il dettaglio.
        return $this->result($payment);
    }

    public function refund(Refund $refund): RefundStatus
    {
        $payment = $refund->payment;
        $alreadyRefunded = $this->refundedAmount($payment);

        // Fabrick non riconosce le richieste ripetute. Prima di chiedere ci segniamo quanto
        // risulta già stornato: se la risposta si perde, la differenza dice se è andato a buon fine.
        if ($refund->reference === null) {
            $refund->update(['reference' => "before:$alreadyRefunded"]);
        } elseif ($alreadyRefunded >= (int) Str::after($refund->reference, 'before:') + $refund->amount) {
            return RefundStatus::Completed;
        }

        $payload = $this->call(fn () => $this->http()->post('payment/refund', [
            'shopLogin' => $this->shopLogin(),
            'amount' => $this->formatAmount($refund->amount),
            'currency' => $payment->currency,
            'paymentID' => $payment->reference,
        ]));

        return match ($payload['transactionResult'] ?? null) {
            'OK', 'APPROVED' => RefundStatus::Completed,
            'KO', 'DECLINED' => throw new GatewayException('Fabrick: rimborso rifiutato.', rejected: true),
            default => RefundStatus::Pending,
        };
    }

    private function refundedAmount(Payment $payment): int
    {
        $events = $this->call(fn () => $this->http()->get('payment/detail/'.rawurlencode($payment->reference)))['events'] ?? [];

        return (int) collect($events)->pluck('event')->where('eventtype', 'STO')
            ->sum(fn (array $event) => (int) round($event['eventamount'] * 100));
    }

    /** @return array<string, mixed> */
    private function paymentData(Payment $payment): array
    {
        return [
            'shopLogin' => $this->shopLogin(),
            'amount' => $this->formatAmount($payment->amount),
            'currency' => $payment->currency,
            // Al massimo 50 caratteri, diverso per ogni tentativo.
            'shopTransactionID' => $payment->donation->public_id.'-'.$payment->id,
        ];
    }

    private function buyerName(Payment $payment): string
    {
        $donor = $payment->donation->donor;

        return $donor->company_name ?: trim("$donor->first_name $donor->last_name");
    }

    private function formatAmount(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /** @param array<string, mixed> $payload */
    private function authorizedAmount(array $payload): ?int
    {
        foreach ($payload['events'] ?? [] as $entry) {
            $event = $entry['event'] ?? [];

            if (($event['eventtype'] ?? null) === 'AUT' && is_numeric($event['eventamount'] ?? null)) {
                return (int) round($event['eventamount'] * 100);
            }
        }

        return null;
    }

    /** @param array<string, mixed> $payload */
    private function errorOf(array $payload): ?string
    {
        $code = (string) ($payload['transactionErrorCode'] ?? '');

        return in_array($code, ['', '0'], true)
            ? null
            : Str::limit($code.' '.($payload['transactionErrorDescription'] ?? ''), 250, '');
    }

    /** @param array<string, mixed> $payload */
    private function tokenExpiry(array $payload): ?CarbonImmutable
    {
        $month = (int) ($payload['tokenExpiryMonth'] ?? 0);
        $year = (int) ($payload['tokenExpiryYear'] ?? 0);

        return $month >= 1 && $month <= 12 && $year > 0
            ? CarbonImmutable::create($year < 100 ? 2000 + $year : $year, $month)->endOfMonth()->startOfDay()
            : null;
    }

    private function shopLogin(): string
    {
        return config('donations.fabrick.shop_login') ?: throw new GatewayException('Fabrick: manca FABRICK_SHOP_LOGIN.');
    }

    private function baseUrl(): string
    {
        return config('donations.fabrick.sandbox') ? self::SANDBOX : self::PRODUCTION;
    }

    /** @param array<string, string> $headers */
    private function http(array $headers = []): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->withHeaders($headers ?: ['Authorization' => 'apikey '.config('donations.fabrick.api_key')])
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(30);
    }

    /**
     * @param  callable(): Response  $request
     * @return array<string, mixed>
     */
    private function call(callable $request): array
    {
        try {
            $response = $request();
        } catch (ConnectionException $e) {
            throw new GatewayException('Fabrick non risponde.', previous: $e);
        }

        $code = (string) $response->json('error.code', '');

        if ($code !== '0') {
            throw new GatewayException(Str::limit(
                "Fabrick: errore [$code] {$response->json('error.description')} (HTTP {$response->status()})", 300,
            ), rejected: $code !== '');
        }

        return $response->json('payload') ?? [];
    }
}
