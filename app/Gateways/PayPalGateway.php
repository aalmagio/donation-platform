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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * PayPal con le API Orders v2. Per le donazioni regolari il conto del donatore
 * viene salvato presso PayPal ("vault") e riusato per le rate successive.
 *
 * L'approvazione del donatore non muove soldi: l'incasso parte da result(),
 * così riesce anche se il donatore chiude il browser prima di tornare.
 *
 * @see https://github.com/paypal/paypal-rest-api-specifications
 */
class PayPalGateway implements PaymentGateway, SupportsRecurring, SupportsRefunds
{
    private const SANDBOX = 'https://api-m.sandbox.paypal.com/';

    private const PRODUCTION = 'https://api-m.paypal.com/';

    public function start(Payment $payment, string $returnUrl, string $notificationUrl): PaymentStart
    {
        // $notificationUrl non serve: PayPal manda le notifiche all'indirizzo registrato nella sua dashboard.
        $wallet = [
            'email_address' => $payment->donation->donor->email,
            'experience_context' => [
                'return_url' => $returnUrl,
                'cancel_url' => $returnUrl,
                'shipping_preference' => 'NO_SHIPPING',
                'user_action' => 'PAY_NOW',
            ],
        ];

        if ($payment->donation->recurringPlan) {
            $wallet['attributes']['vault'] = [
                'store_in_vault' => 'ON_SUCCESS',
                'usage_type' => 'MERCHANT',
                'usage_pattern' => 'RECURRING_PREPAID',
                // Lo stesso conto può avere più donazioni regolari, ognuna con il suo token.
                'permit_multiple_payment_tokens' => true,
            ];
        }

        $order = $this->createOrder($payment, ['payment_source' => ['paypal' => $wallet]]);
        $url = collect($order['links'] ?? [])->whereIn('rel', ['payer-action', 'approve'])->value('href');

        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new GatewayException('PayPal: risposta senza pagina di pagamento.');
        }

        return new PaymentStart($order['id'], $url);
    }

    public function result(Payment $payment): PaymentResult
    {
        $order = $this->order($payment);

        return ($order['status'] ?? null) === 'APPROVED' && $this->captureOf($order) === []
            ? $this->capture($payment)
            : $this->toResult($order);
    }

    public function referenceFromNotification(Request $request): ?string
    {
        $type = (string) $request->input('event_type');

        $reference = match (true) {
            str_starts_with($type, 'CHECKOUT.ORDER.') => $request->input('resource.id'),
            str_starts_with($type, 'PAYMENT.CAPTURE.') => $request->input('resource.supplementary_data.related_ids.order_id'),
            $type === 'VAULT.PAYMENT-TOKEN.CREATED' => $request->input('resource.metadata.order_id'),
            default => null,
        };

        return is_string($reference) && preg_match('/^[A-Z0-9]{1,36}$/', $reference) ? $reference : null;
    }

    public function charge(Payment $payment, RecurringPlan $plan): PaymentResult
    {
        // Prima l'ordine, che non muove soldi, poi l'incasso: se cade la linea sappiamo cosa cercare.
        $order = $this->createOrder($payment);
        $payment->update(['reference' => $order['id']]);

        return $this->capture($payment, ['payment_source' => ['paypal' => [
            'vault_id' => $plan->token,
            'stored_credential' => [
                'payment_initiator' => 'MERCHANT',
                'usage' => 'SUBSEQUENT',
                'usage_pattern' => 'RECURRING_PREPAID',
            ],
        ]]]);
    }

    public function refund(Refund $refund): RefundStatus
    {
        $payment = $refund->payment;

        if ($refund->reference !== null) {
            $data = $this->json($this->send('get', 'v2/payments/refunds/'.rawurlencode($refund->reference)));
        } else {
            $capture = $this->captureOf($this->order($payment))['id'] ?? throw new GatewayException('PayPal: incasso non trovato.');

            // Con lo stesso identificativo PayPal restituisce il rimborso già fatto.
            $data = $this->json($this->send('post', 'v2/payments/captures/'.rawurlencode($capture).'/refund', [
                'amount' => [
                    'currency_code' => $payment->currency,
                    'value' => number_format($refund->amount / 100, 2, '.', ''),
                ],
            ], $this->transactionId($payment)."-refund-$refund->id"));

            $refund->update(['reference' => $data['id'] ?? null]);
        }

        return match ($data['status'] ?? null) {
            'COMPLETED' => RefundStatus::Completed,
            'FAILED', 'CANCELLED' => throw new GatewayException('PayPal: rimborso rifiutato.', rejected: true),
            default => RefundStatus::Pending,
        };
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function createOrder(Payment $payment, array $extra = []): array
    {
        $id = $this->transactionId($payment);

        $order = $this->json($this->send('post', 'v2/checkout/orders', $extra + [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'custom_id' => $id,
                'invoice_id' => $id,
                'description' => Str::limit($payment->donation->campaign->name, 127, ''),
                'amount' => [
                    'currency_code' => $payment->currency,
                    'value' => number_format($payment->amount / 100, 2, '.', ''),
                ],
            ]],
        ], "$id-create"));

        return empty($order['id']) ? throw new GatewayException('PayPal: risposta senza identificativo.') : $order;
    }

    /** @return array<string, mixed> */
    private function order(Payment $payment): array
    {
        return $this->json($this->send('get', 'v2/checkout/orders/'.rawurlencode($payment->reference)));
    }

    /** @param array<string, mixed> $body */
    private function capture(Payment $payment, array $body = []): PaymentResult
    {
        $response = $this->send(
            'post',
            'v2/checkout/orders/'.rawurlencode($payment->reference).'/capture',
            $body,
            $this->transactionId($payment).'-capture',
        );

        // 422: PayPal ha capito la richiesta e l'ha rifiutata.
        if ($response->status() !== 422) {
            return $this->toResult($this->json($response));
        }

        $issue = (string) $response->json('details.0.issue', 'UNPROCESSABLE_ENTITY');

        // Ritorno del donatore e notifica sono arrivati insieme: l'altro ha già incassato.
        if ($issue === 'ORDER_ALREADY_CAPTURED') {
            return $this->toResult($this->order($payment));
        }

        return new PaymentResult(
            PaymentStatus::Failed,
            error: Str::limit($issue, 250, ''),
            needsDonor: $issue === 'PAYER_ACTION_REQUIRED',
        );
    }

    /** @param array<string, mixed> $order */
    private function toResult(array $order): PaymentResult
    {
        $capture = $this->captureOf($order);
        $status = $capture['status'] ?? null;

        return new PaymentResult(
            status: match (true) {
                in_array($status, ['COMPLETED', 'PARTIALLY_REFUNDED'], true) => PaymentStatus::Paid,
                in_array($status, ['DECLINED', 'FAILED', 'REFUNDED'], true), ($order['status'] ?? null) === 'VOIDED' => PaymentStatus::Failed,
                default => PaymentStatus::Pending,
            },
            amount: is_numeric($capture['amount']['value'] ?? null) ? (int) round($capture['amount']['value'] * 100) : null,
            currency: $capture['amount']['currency_code'] ?? null,
            error: $status === 'REFUNDED' ? 'reversed' : ($capture['status_details']['reason'] ?? $status),
            token: $order['payment_source']['paypal']['attributes']['vault']['id'] ?? null,
            notStarted: $capture === [],
        );
    }

    /**
     * @param  array<string, mixed>  $order
     * @return array<string, mixed>
     */
    private function captureOf(array $order): array
    {
        return $order['purchase_units'][0]['payments']['captures'][0] ?? [];
    }

    private function transactionId(Payment $payment): string
    {
        return $payment->donation->public_id.'-'.$payment->id;
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, string $path, array $body = [], ?string $requestId = null): Response
    {
        $request = Http::baseUrl($this->baseUrl())->withToken($this->accessToken())->acceptJson()->connectTimeout(10)->timeout(30);

        if ($requestId !== null) {
            // Con lo stesso identificativo PayPal non ripete l'operazione.
            $request->withHeaders(['PayPal-Request-Id' => $requestId, 'Prefer' => 'return=representation']);
        }

        try {
            // Un corpo vuoto deve restare un oggetto JSON.
            $response = $method === 'get' ? $request->get($path) : $request->withBody(json_encode((object) $body))->post($path);
        } catch (ConnectionException $e) {
            throw new GatewayException('PayPal non risponde.', previous: $e);
        }

        if ($response->unauthorized()) {
            Cache::forget($this->cacheKey());
        }

        return $response;
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        if ($response->failed()) {
            throw new GatewayException(Str::limit(
                "PayPal: errore {$response->json('name')} {$response->json('details.0.issue')} (HTTP {$response->status()})", 300,
            ), rejected: $response->status() === 422);
        }

        return $response->json() ?? [];
    }

    private function accessToken(): string
    {
        if ($cached = Cache::get($this->cacheKey())) {
            return Crypt::decryptString($cached);
        }

        [$id, $secret] = [config('donations.paypal.client_id'), config('donations.paypal.client_secret')];

        if (! $id || ! $secret) {
            throw new GatewayException('PayPal: mancano PAYPAL_CLIENT_ID o PAYPAL_CLIENT_SECRET.');
        }

        try {
            $data = $this->json(Http::baseUrl($this->baseUrl())->withBasicAuth($id, $secret)->asForm()
                ->connectTimeout(10)->timeout(30)->post('v1/oauth2/token', ['grant_type' => 'client_credentials']));
        } catch (ConnectionException $e) {
            throw new GatewayException('PayPal non risponde.', previous: $e);
        }

        $token = $data['access_token'] ?? throw new GatewayException('PayPal: risposta senza token di accesso.');
        Cache::put($this->cacheKey(), Crypt::encryptString($token), max(0, ($data['expires_in'] ?? 0) - 120));

        return $token;
    }

    private function cacheKey(): string
    {
        return 'paypal-token-'.sha1($this->baseUrl().config('donations.paypal.client_id'));
    }

    private function baseUrl(): string
    {
        return config('donations.paypal.sandbox') ? self::SANDBOX : self::PRODUCTION;
    }
}
