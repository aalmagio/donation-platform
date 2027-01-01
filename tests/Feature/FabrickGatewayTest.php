<?php

namespace Tests\Feature;

use App\Enums\PlanStatus;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\Payment;
use App\Models\RecurringPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Le risposte ricalcano gli esempi di docs.fabrick.com. */
class FabrickGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://sandbox.gestpay.net/api/v1/';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-31 10:00');
        Http::preventStrayRequests();
        config([
            'donations.methods.card' => 'fabrick',
            'donations.fabrick' => ['sandbox' => true, 'shop_login' => 'GESPAY12345', 'api_key' => 'chiave', 'card_form' => false],
        ]);
        Campaign::factory()->create(['slug' => 'demo']);
    }

    private function created(string $id, bool $link = true): array
    {
        return $this->ok([
            'paymentToken' => "token-$id",
            'paymentID' => $id,
            'userRedirect' => $link ? ['href' => "https://sandbox-web.axerve.com/orchestra/checkout/$id"] : null,
        ]);
    }

    private function detail(string $result, array $extra = []): array
    {
        return $this->ok($extra + [
            'transactionResult' => $result,
            'transactionState' => $result === 'UNSUBMITTED' ? '' : 'AUT',
            'transactionErrorCode' => $result === 'DECLINED' ? '74' : '0',
            'transactionErrorDescription' => $result === 'DECLINED' ? 'Autorizzazione negata' : '',
            'currency' => 'EUR',
            'events' => [['event' => ['eventtype' => 'AUT', 'eventamount' => '25.00']]],
            'token' => '',
        ]);
    }

    private function ok(array $payload): array
    {
        return ['error' => ['code' => '0', 'description' => 'request correctly processed'], 'payload' => $payload];
    }

    private function donate(string $frequency = 'once'): Donation
    {
        $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData(['frequency' => $frequency]))->assertCreated();

        return Donation::query()->latest('id')->first();
    }

    /** Una donazione mensile già attiva, con la prima rata pagata il 31 gennaio. */
    private function activePlan(): RecurringPlan
    {
        Http::fake([
            self::API.'payment/create' => Http::response($this->created('100')),
            self::API.'payment/detail/100' => Http::response($this->detail('APPROVED', [
                'token' => 'token-di-prova', 'tokenExpiryMonth' => '05', 'tokenExpiryYear' => '27',
            ])),
        ]);
        $donation = $this->donate('month');
        $this->get('/api/v1/webhooks/fabrick?a=GESPAY12345&Status=OK&paymentID=100')->assertOk();
        // Le risposte finte successive devono avere la precedenza.
        Http::swap(new Factory);
        Http::preventStrayRequests();

        return $donation->recurringPlan->refresh();
    }

    public function test_one_off_payment_sends_the_donor_to_fabrick(): void
    {
        Http::fake([self::API.'payment/create' => Http::response($this->created('100'))]);

        $donation = $this->donate();

        $this->assertSame('100', $donation->latestPayment->reference);
        $this->assertStringStartsWith('https://sandbox-web.axerve.com/', $donation->latestPayment->redirect_url);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'apikey chiave')
            && $r['amount'] === '25.00'
            && $r['paymentType'] === ['CREDITCARD']
            && strlen($r['shopTransactionID']) <= 50
            && $r['responseURLs']['serverNotificationURL'] === route('webhooks.handle', 'fabrick')
            && ! isset($r['requestToken'], $r['transDetails']));
    }

    public function test_card_form_lets_the_browser_pay_without_passing_from_here(): void
    {
        config(['donations.fabrick.card_form' => true]);
        Http::fake([self::API.'payment/create' => Http::response($this->created('100', link: false))]);

        $response = $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData())
            ->assertCreated()
            ->assertJsonPath('data.payment.redirect_url', null)
            ->assertJsonPath('data.payment.card_form.payment_token', 'token-100')
            ->assertJsonPath('data.payment.card_form.submit_url', self::API.'payment/submit');

        $this->assertStringNotContainsString('chiave', $response->content());
        $this->assertStringNotContainsString('token-100', Payment::query()->sole()->getRawOriginal('card_form'));
        Http::assertSent(fn (Request $r) => ! isset($r['paymentChannel']));
    }

    public function test_card_data_sent_here_is_refused(): void
    {
        $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData() + ['card' => ['number' => '4012000000003010']])
            ->assertJsonValidationErrorFor('card');
    }

    #[DataProvider('outcomes')]
    public function test_outcome_comes_from_payment_detail(array $detail, string $expected): void
    {
        Http::fake([
            self::API.'payment/create' => Http::response($this->created('100')),
            self::API.'payment/detail/100' => Http::response($this->detail(...$detail)),
        ]);
        $donation = $this->donate();

        $this->get('/api/v1/webhooks/fabrick?Status=OK&paymentID=100')->assertOk();

        $this->assertSame($expected, $donation->refresh()->status->value);
    }

    public static function outcomes(): array
    {
        return [
            'approvato' => [['APPROVED'], 'paid'],
            'rifiutato' => [['DECLINED'], 'failed'],
            'in attesa' => [['PENDING'], 'pending'],
            'non iniziato' => [['UNSUBMITTED'], 'pending'],
            'annullato' => [['APPROVED', ['transactionState' => 'CAN']], 'failed'],
            'stornato' => [['APPROVED', ['transactionState' => 'STO']], 'failed'],
            'importo diverso' => [['APPROVED', ['events' => [['event' => ['eventtype' => 'AUT', 'eventamount' => '1.00']]]]], 'failed'],
        ];
    }

    public function test_api_error_does_not_open_the_payment(): void
    {
        Http::fake([self::API.'payment/create' => Http::response(['error' => ['code' => '1142', 'description' => 'Invalid IP'], 'payload' => null])]);

        $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData())->assertStatus(502);
    }

    public function test_first_recurring_payment_asks_for_a_token(): void
    {
        $plan = $this->activePlan();

        $this->assertSame(PlanStatus::Active, $plan->status);
        $this->assertSame('token-di-prova', $plan->token);
        $this->assertSame('2027-05-31', $plan->token_expires_at->toDateString());
        $this->assertSame('2027-02-28', $plan->next_charge_on->toDateString());
    }

    public function test_next_installment_is_charged_with_the_token_and_linked_to_the_first(): void
    {
        $plan = $this->activePlan();
        $this->travelTo('2027-02-28 10:00');
        Http::fake([
            self::API.'payment/create' => Http::response($this->created('200', link: false)),
            self::API.'payment/submit' => Http::response($this->ok(['transactionResult' => 'OK'])),
            self::API.'payment/detail/200' => Http::response($this->detail('APPROVED')),
        ]);

        $this->artisan('donations:charge')->assertSuccessful();
        $this->artisan('donations:charge')->assertSuccessful();

        $installment = Donation::query()->where('installment', 1)->sole();
        $this->assertSame('paid', $installment->status->value);
        $this->assertSame('2027-03-31', $plan->refresh()->next_charge_on->toDateString());
        $this->assertDatabaseHas('crm_syncs', ['donation_id' => $installment->id]);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'create')
            && $r['transDetails'] === ['type' => '01N', 'previousTransDetails' => ['paymentID' => '100']]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'submit')
            && $r->hasHeader('PaymentToken', 'token-200')
            && $r['paymentTypeDetails']['creditcard'] === ['token' => 'token-di-prova']);
    }

    public function test_declined_installment_is_repeated_and_then_the_plan_is_paused(): void
    {
        $plan = $this->activePlan();
        $n = 200;
        Http::fake([
            self::API.'payment/create' => function () use (&$n) {
                return Http::response($this->created((string) $n++, link: false));
            },
            self::API.'payment/submit' => Http::response($this->ok(['transactionResult' => 'KO'])),
            self::API.'payment/detail/*' => Http::response($this->detail('DECLINED')),
        ]);

        foreach (['2027-02-28' => 1, '2027-03-02' => 1, '2027-03-03' => 2, '2027-03-09' => 2, '2027-03-10' => 3, '2027-04-30' => 3] as $day => $attempts) {
            $this->travelTo("$day 10:00");
            $this->artisan('donations:charge');
            // Una notifica ripetuta non cambia il calendario.
            $this->get('/api/v1/webhooks/fabrick?paymentID=200');
            $this->assertSame($attempts, Payment::query()->where('reference', '>=', '200')->count(), $day);
        }

        $this->assertSame(PlanStatus::Paused, $plan->refresh()->status);
        $this->assertSame('payment_failed', $plan->paused_reason);
        $this->assertSame(1, Donation::query()->where('installment', '>', 0)->count());
    }

    public function test_soft_decline_pauses_the_plan_at_once(): void
    {
        $plan = $this->activePlan();
        $this->travelTo('2027-02-28 10:00');
        Http::fake([
            self::API.'payment/create' => Http::response($this->created('200', link: false)),
            self::API.'payment/submit' => Http::response($this->ok(['transactionResult' => 'KO'])),
            self::API.'payment/detail/200' => Http::response($this->detail('DECLINED', ['transactionErrorCode' => '8026'])),
        ]);

        $this->artisan('donations:charge');

        $this->assertSame('authentication_required', $plan->refresh()->paused_reason);
        $this->assertNull(Donation::query()->where('installment', 1)->sole()->retry_on);
    }

    public function test_lost_answer_is_recovered_without_charging_twice(): void
    {
        $this->activePlan();
        $this->travelTo('2027-02-28 10:00');
        Http::fake([
            self::API.'payment/create' => Http::response($this->created('200', link: false)),
            self::API.'payment/submit' => Http::failedConnection(),
            self::API.'payment/detail/200' => Http::response($this->detail('APPROVED')),
        ]);

        $this->artisan('donations:charge');
        $installment = Donation::query()->where('installment', 1)->sole();
        $this->assertSame('pending', $installment->status->value);

        $this->travel(1)->hours();
        $this->artisan('donations:charge');
        $this->artisan('donations:reconcile');

        $this->assertSame('paid', $installment->refresh()->status->value);
        $this->assertSame(1, $installment->payments()->count());
    }

    public function test_rejected_token_counts_as_a_failure(): void
    {
        $this->activePlan();
        $this->travelTo('2027-02-28 10:00');
        Http::fake([
            self::API.'payment/create' => Http::response($this->created('200', link: false)),
            self::API.'payment/submit' => Http::response(['error' => ['code' => '1165', 'description' => 'Token not found'], 'payload' => []]),
            self::API.'payment/detail/200' => Http::response($this->detail('UNSUBMITTED')),
        ]);

        $this->artisan('donations:charge');

        $installment = Donation::query()->where('installment', 1)->sole();
        $this->assertSame('2027-03-03', $installment->retry_on->toDateString());
        $this->assertStringContainsString('1165', $installment->latestPayment->error);
    }

    public function test_gateway_down_is_retried_the_next_day_and_is_not_a_failed_attempt(): void
    {
        $plan = $this->activePlan();
        Http::fake([self::API.'payment/create' => Http::failedConnection()]);

        foreach (['2027-02-28', '2027-03-01', '2027-03-02', '2027-03-03', '2027-03-04'] as $day) {
            $this->travelTo("$day 10:00");
            $this->artisan('donations:charge');
        }

        $this->assertSame(PlanStatus::Active, $plan->refresh()->status);
        $this->assertSame('2027-03-05', Donation::query()->where('installment', 1)->sole()->retry_on->toDateString());
    }

    public function test_old_installment_is_dropped_once_the_next_one_is_due(): void
    {
        $this->activePlan();
        $up = false;
        Http::fake([
            self::API.'payment/create' => function () use (&$up) {
                return $up ? Http::response($this->created('200', link: false)) : Http::response(null, 503);
            },
            self::API.'payment/submit' => Http::response($this->ok(['transactionResult' => 'OK'])),
            self::API.'payment/detail/200' => Http::response($this->detail('APPROVED')),
        ]);

        $this->travelTo('2027-02-28 10:00');
        $this->artisan('donations:charge');
        $up = true;
        $this->travelTo('2027-03-31 10:00');
        $this->artisan('donations:charge');
        $this->artisan('donations:charge');

        $this->assertSame(['failed', 'paid'], Donation::query()->where('installment', '>', 0)
            ->orderBy('installment')->get()->map(fn ($d) => $d->status->value)->all());
    }

    public function test_after_a_long_stop_only_one_installment_is_charged(): void
    {
        $plan = $this->activePlan();
        $this->travelTo('2027-06-10 10:00');
        Http::fake([
            self::API.'payment/create' => Http::response($this->created('200', link: false)),
            self::API.'payment/submit' => Http::response($this->ok(['transactionResult' => 'OK'])),
            self::API.'payment/detail/200' => Http::response($this->detail('APPROVED')),
        ]);

        $this->artisan('donations:charge');
        $this->artisan('donations:charge');

        $this->assertSame(1, Donation::query()->where('installment', '>', 0)->count());
        $this->assertSame('2027-06-30', $plan->refresh()->next_charge_on->toDateString());
    }

    public function test_abandoned_payment_expires_after_three_days(): void
    {
        Http::fake([
            self::API.'payment/create' => Http::response($this->created('100')),
            self::API.'payment/detail/100' => Http::response($this->detail('UNSUBMITTED')),
        ]);
        $donation = $this->donate();

        $this->travel(2)->days();
        $this->artisan('donations:reconcile');
        $this->assertSame('pending', $donation->refresh()->status->value);

        $this->travel(2)->days();
        $this->artisan('donations:reconcile');
        $this->assertSame('failed', $donation->refresh()->status->value);
        $this->assertSame('expired', $donation->latestPayment->error);
    }
}
