<?php

namespace Tests\Feature;

use App\Enums\PlanStatus;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\RecurringPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Le risposte ricalcano le specifiche OpenAPI pubblicate da PayPal. */
class PayPalGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api-m.sandbox.paypal.com/';

    /** Risposte finte per indirizzo: i test le cambiano strada facendo. */
    private array $paypal = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-15 10:00');
        config([
            'donations.methods.paypal' => 'paypal',
            'donations.paypal' => ['sandbox' => true, 'client_id' => 'utente', 'client_secret' => 'prova'],
        ]);
        Campaign::factory()->create(['slug' => 'demo']);

        $this->paypal = [
            'v1/oauth2/token' => ['access_token' => 'accesso', 'expires_in' => 32400],
            'v2/checkout/orders' => ['id' => 'ORDINE1', 'status' => 'PAYER_ACTION_REQUIRED', 'links' => [
                ['rel' => 'self', 'href' => self::API.'v2/checkout/orders/ORDINE1'],
                ['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORDINE1'],
            ]],
        ];
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $answer = $this->paypal[substr($request->url(), strlen(self::API))] ?? $this->fail('Chiamata inattesa: '.$request->url());

            return match (true) {
                $answer === 'down' => Http::failedConnection()($request),
                isset($answer['issue']) => Http::response(['name' => 'UNPROCESSABLE_ENTITY', 'details' => [$answer]], 422),
                default => Http::response($answer),
            };
        });
    }

    private function captured(string $status = 'COMPLETED', string $amount = '25.00', array $vault = []): array
    {
        return [
            'id' => 'ORDINE1',
            'status' => 'COMPLETED',
            'payment_source' => ['paypal' => ['attributes' => ['vault' => $vault]]],
            'purchase_units' => [['payments' => ['captures' => [
                ['id' => 'INCASSO1', 'status' => $status, 'amount' => ['currency_code' => 'EUR', 'value' => $amount]],
            ]]]],
        ];
    }

    private function donate(string $frequency = 'once'): Donation
    {
        $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData(['frequency' => $frequency, 'method' => 'paypal']))
            ->assertCreated();

        return Donation::query()->latest('id')->first();
    }

    private function activePlan(): RecurringPlan
    {
        $donation = $this->donate('month');
        $this->paypal['v2/checkout/orders/ORDINE1'] = ['id' => 'ORDINE1', 'status' => 'APPROVED'];
        $this->paypal['v2/checkout/orders/ORDINE1/capture'] = $this->captured(vault: ['id' => 'conto-salvato', 'status' => 'VAULTED']);
        $this->get(route('donations.return', $donation))->assertOk();

        $this->travelTo('2027-02-15 10:00');
        $this->paypal['v2/checkout/orders'] = ['id' => 'ORDINE2', 'status' => 'CREATED'];

        return $donation->recurringPlan->refresh();
    }

    private function sent(string $path): Request
    {
        return Http::recorded(fn (Request $r) => $r->url() === self::API.$path)->last()[0];
    }

    public function test_payment_is_opened_and_captured_when_the_donor_returns(): void
    {
        $donation = $this->donate();
        $this->assertStringContainsString('checkoutnow', $donation->latestPayment->redirect_url);
        $this->assertSame('25.00', $this->sent('v2/checkout/orders')['purchase_units'][0]['amount']['value']);
        $this->assertArrayNotHasKey('attributes', $this->sent('v2/checkout/orders')['payment_source']['paypal']);

        $this->paypal['v2/checkout/orders/ORDINE1'] = ['id' => 'ORDINE1', 'status' => 'APPROVED'];
        $this->paypal['v2/checkout/orders/ORDINE1/capture'] = $this->captured();
        $this->get(route('donations.return', $donation))->assertOk();

        $this->assertSame('paid', $donation->refresh()->status->value);
        $capture = $this->sent('v2/checkout/orders/ORDINE1/capture');
        $this->assertSame('{}', $capture->body());
        $this->assertTrue($capture->hasHeader('PayPal-Request-Id') && $capture->hasHeader('Authorization', 'Bearer accesso'));
        // Il token di accesso si chiede una volta sola.
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), 'oauth2/token')));
    }

    public function test_webhook_captures_if_the_donor_never_returns(): void
    {
        $donation = $this->donate();
        $this->paypal['v2/checkout/orders/ORDINE1'] = ['id' => 'ORDINE1', 'status' => 'APPROVED'];
        $this->paypal['v2/checkout/orders/ORDINE1/capture'] = $this->captured();

        $this->postJson('/api/v1/webhooks/paypal', ['event_type' => 'CHECKOUT.ORDER.APPROVED', 'resource' => ['id' => 'ORDINE1']])->assertOk();

        $this->assertSame('paid', $donation->refresh()->status->value);
    }

    #[DataProvider('outcomes')]
    public function test_outcome_comes_from_the_order(array $capture, string $expected): void
    {
        $donation = $this->donate();
        $this->paypal['v2/checkout/orders/ORDINE1'] = $this->captured(...$capture);

        $this->postJson('/api/v1/webhooks/paypal', [
            'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
            'resource' => ['id' => 'INCASSO1', 'supplementary_data' => ['related_ids' => ['order_id' => 'ORDINE1']]],
        ])->assertOk();

        $this->assertSame($expected, $donation->refresh()->status->value);
    }

    public static function outcomes(): array
    {
        return [
            'incassato' => [['COMPLETED'], 'paid'],
            'in verifica' => [['PENDING'], 'pending'],
            'rifiutato' => [['DECLINED'], 'failed'],
            'rimborsato' => [['REFUNDED'], 'failed'],
            'importo diverso' => [['COMPLETED', '1.00'], 'failed'],
        ];
    }

    public function test_cancelled_by_the_donor_stays_pending(): void
    {
        $donation = $this->donate();
        $this->paypal['v2/checkout/orders/ORDINE1'] = ['id' => 'ORDINE1', 'status' => 'PAYER_ACTION_REQUIRED'];

        $this->get(route('donations.return', $donation))->assertOk();

        $this->assertSame('pending', $donation->refresh()->status->value);
    }

    public function test_declined_and_already_captured_orders(): void
    {
        $donation = $this->donate();
        $this->paypal['v2/checkout/orders/ORDINE1'] = ['id' => 'ORDINE1', 'status' => 'APPROVED'];
        $this->paypal['v2/checkout/orders/ORDINE1/capture'] = ['issue' => 'INSTRUMENT_DECLINED'];
        $this->get(route('donations.return', $donation));
        $this->assertSame('INSTRUMENT_DECLINED', $donation->latestPayment->refresh()->error);

        $this->paypal['v2/checkout/orders/ORDINE1'] = $this->captured();
        $this->get(route('donations.return', $donation));
        $this->assertSame('paid', $donation->refresh()->status->value);
    }

    public function test_installment_is_charged_on_the_saved_account(): void
    {
        $plan = $this->activePlan();
        $this->assertSame(PlanStatus::Active, $plan->status);
        $this->paypal['v2/checkout/orders/ORDINE2/capture'] = $this->captured();

        $this->artisan('donations:charge');
        $this->artisan('donations:charge');

        $this->assertSame('paid', Donation::query()->where('installment', 1)->sole()->status->value);
        $wallet = $this->sent('v2/checkout/orders/ORDINE2/capture')['payment_source']['paypal'];
        $this->assertSame('conto-salvato', $wallet['vault_id']);
        $this->assertSame('MERCHANT', $wallet['stored_credential']['payment_initiator']);
    }

    public function test_lost_capture_is_recovered_from_the_order(): void
    {
        $this->activePlan();
        $this->paypal['v2/checkout/orders/ORDINE2/capture'] = 'down';
        $this->artisan('donations:charge');
        $installment = Donation::query()->where('installment', 1)->sole();
        $this->assertSame('pending', $installment->status->value);

        $this->paypal['v2/checkout/orders/ORDINE2'] = $this->captured();
        $this->travel(1)->hours();
        $this->artisan('donations:reconcile');

        $this->assertSame('paid', $installment->refresh()->status->value);
        $this->assertSame(1, $installment->payments()->count());
    }

    public function test_plan_is_paused_when_paypal_wants_the_donor(): void
    {
        $plan = $this->activePlan();
        $this->paypal['v2/checkout/orders/ORDINE2/capture'] = ['issue' => 'PAYER_ACTION_REQUIRED'];

        $this->artisan('donations:charge');

        $this->assertSame('authentication_required', $plan->refresh()->paused_reason);
    }

    public function test_plan_starts_when_the_saved_account_arrives_late(): void
    {
        $donation = $this->donate('month');
        $this->paypal['v2/checkout/orders/ORDINE1'] = $this->captured(vault: ['status' => 'APPROVED']);
        $this->get(route('donations.return', $donation));
        $this->assertSame(PlanStatus::Pending, $donation->recurringPlan->refresh()->status);

        $this->paypal['v2/checkout/orders/ORDINE1'] = $this->captured(vault: ['id' => 'conto-salvato', 'status' => 'VAULTED']);
        $this->artisan('donations:reconcile');

        $this->assertSame(PlanStatus::Active, $donation->recurringPlan->refresh()->status);
        $this->assertSame('conto-salvato', $donation->recurringPlan->token);
        $this->assertSame(1, $donation->crmSyncs()->count());
    }
}
