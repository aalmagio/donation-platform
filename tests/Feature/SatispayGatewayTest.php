<?php

namespace Tests\Feature;

use App\Enums\PlanStatus;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\RecurringPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Le risposte ricalcano gli esempi di developers.satispay.com. */
class SatispayGatewayTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://staging.authservices.satispay.com/g_business/v1/';

    /** Risposte finte per metodo e indirizzo: i test le cambiano strada facendo. */
    private array $satispay = ['POST authentication_keys' => ['key_id' => 'chiave-di-prova']];

    private string $folder;

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-15 10:00');
        $this->folder = sys_get_temp_dir().'/satispay-'.uniqid();
        config([
            'donations.methods.satispay' => 'satispay',
            'donations.satispay' => ['sandbox' => true, 'credentials_path' => $this->folder],
        ]);
        Campaign::factory()->create(['slug' => 'demo']);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $call = $request->method().' '.substr($request->url(), strlen(self::API));
            $answer = $this->satispay[$call] ?? $this->fail("Chiamata inattesa: $call");

            return match (true) {
                $answer === 'down' => Http::failedConnection()($request),
                isset($answer['code']) => Http::response($answer, 403),
                default => Http::response($answer),
            };
        });

        $this->artisan('satispay:activate')->expectsQuestion('Codice di attivazione, dalla dashboard di Satispay', 'ABC123')->assertSuccessful();
        $this->publicKey = $this->sent('POST', 'authentication_keys')['public_key'];
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->folder);
        parent::tearDown();
    }

    private function payment(string $id, string $status, int $amount = 2500): array
    {
        return ['id' => $id, 'status' => $status, 'amount_unit' => $amount, 'currency' => 'EUR', 'expired' => false];
    }

    private function donate(string $frequency = 'once'): Donation
    {
        $this->satispay['POST payments'] ??= $this->payment('pag-1', 'PENDING') + ['redirect_url' => 'https://staging.online.satispay.com/pay/pag-1'];
        $this->satispay['POST pre_authorized_payment_tokens'] = [
            'id' => 'aut-1', 'status' => 'PENDING', 'redirect_url' => 'https://staging.online.satispay.com/pay/aut-1',
        ];
        $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData(['frequency' => $frequency, 'method' => 'satispay']))
            ->assertCreated();

        return Donation::query()->latest('id')->first();
    }

    private function activePlan(?Donation $donation = null): RecurringPlan
    {
        $donation ??= $this->donate('month');
        $this->satispay['GET pre_authorized_payment_tokens/aut-1'] = ['id' => 'aut-1', 'status' => 'ACCEPTED'];
        $this->satispay['POST payments'] = $this->payment('pag-1', 'ACCEPTED');
        $this->get('/api/v1/webhooks/satispay?authorization_id=aut-1')->assertOk();
        $this->travelTo('2027-02-15 10:00');

        return $donation->recurringPlan->refresh();
    }

    private function sent(string $method, string $path): Request
    {
        return Http::recorded(fn (Request $r) => $r->method() === $method && $r->url() === self::API.$path)->last()[0];
    }

    public function test_requests_are_signed(): void
    {
        $this->donate();

        $request = $this->sent('POST', 'payments');
        $digest = 'SHA-256='.base64_encode(hash('sha256', $request->body(), true));
        $message = "(request-target): post /g_business/v1/payments\nhost: staging.authservices.satispay.com\n"
            ."date: {$request->header('Date')[0]}\ndigest: $digest";

        $this->assertSame('Fri, 15 Jan 2027 10:00:00 +0000', $request->header('Date')[0]);
        $this->assertSame($digest, $request->header('Digest')[0]);
        $this->assertSame(1, preg_match('/keyId="chiave-di-prova".*signature="(.+)"$/', $request->header('Authorization')[0], $match));
        $this->assertSame(1, openssl_verify($message, base64_decode($match[1]), $this->publicKey, OPENSSL_ALGO_SHA256));
    }

    public function test_activation_is_stored_encrypted_and_not_overwritten(): void
    {
        $this->assertStringNotContainsString('PRIVATE KEY', File::get($this->folder.'/satispay-sandbox.key'));
        $this->artisan('satispay:activate')->assertFailed();
    }

    public function test_one_off_payment(): void
    {
        $donation = $this->donate();
        $body = $this->sent('POST', 'payments')->data();
        $this->assertSame(['MATCH_CODE', 2500], [$body['flow'], $body['amount_unit']]);
        $this->assertLessThanOrEqual(50, strlen($body['external_code']));

        $this->satispay['GET payments/pag-1'] = $this->payment('pag-1', 'PENDING');
        $this->get('/api/v1/webhooks/satispay?payment_id=pag-1')->assertOk();
        $this->assertSame('pending', $donation->refresh()->status->value);

        $this->satispay['GET payments/pag-1'] = $this->payment('pag-1', 'ACCEPTED');
        $this->get('/api/v1/webhooks/satispay?payment_id=pag-1')->assertOk();
        $this->assertSame('paid', $donation->refresh()->status->value);
    }

    public function test_cancelled_or_different_amount_is_not_paid(): void
    {
        foreach ([['CANCELED', 2500], ['ACCEPTED', 100]] as $i => $answer) {
            $this->satispay['POST payments'] = $this->payment("pag-$i", 'PENDING') + ['redirect_url' => 'https://staging.online.satispay.com/pay/x'];
            $donation = $this->donate();
            $this->satispay["GET payments/pag-$i"] = $this->payment("pag-$i", ...$answer);
            $this->get("/api/v1/webhooks/satispay?payment_id=pag-$i")->assertOk();
            $this->assertSame('failed', $donation->refresh()->status->value);
        }
    }

    public function test_first_installment_is_charged_once_the_donor_authorizes(): void
    {
        $donation = $this->donate('month');
        $this->satispay['GET pre_authorized_payment_tokens/aut-1'] = ['id' => 'aut-1', 'status' => 'PENDING'];
        $this->get(route('donations.return', $donation))->assertOk();
        $this->assertSame('pending', $donation->refresh()->status->value);

        $plan = $this->activePlan($donation);

        $this->assertSame('paid', $donation->refresh()->status->value);
        $this->assertSame('pag-1', $donation->latestPayment->refresh()->reference);
        $this->assertSame([PlanStatus::Active, 'aut-1'], [$plan->status, $plan->token]);
        $this->assertSame('2027-02-15', $plan->next_charge_on->toDateString());
    }

    public function test_refused_authorization_fails_the_donation(): void
    {
        $donation = $this->donate('month');
        $this->satispay['GET pre_authorized_payment_tokens/aut-1'] = ['id' => 'aut-1', 'status' => 'CANCELED'];

        $this->get(route('donations.return', $donation));

        $this->assertSame('failed', $donation->refresh()->status->value);
    }

    public function test_next_installment_uses_the_authorization(): void
    {
        $this->activePlan();
        $this->satispay['POST payments'] = $this->payment('pag-2', 'ACCEPTED');

        $this->artisan('donations:charge');
        $this->artisan('donations:charge');

        $this->assertSame('paid', Donation::query()->where('installment', 1)->sole()->status->value);
        $this->assertSame('aut-1', $this->sent('POST', 'payments')['token']);
    }

    public function test_lost_answer_is_asked_again_with_the_same_key(): void
    {
        $this->activePlan();
        $this->satispay['POST payments'] = 'down';
        $this->artisan('donations:charge');
        $installment = Donation::query()->where('installment', 1)->sole();
        $this->assertSame('pending', $installment->status->value);

        $this->travel(1)->hours();
        $this->satispay['POST payments'] = $this->payment('pag-2', 'ACCEPTED');
        $this->artisan('donations:reconcile');

        $this->assertSame('paid', $installment->refresh()->status->value);
        $keys = Http::recorded(fn (Request $r) => str_contains($r->body(), $installment->public_id))
            ->map(fn ($pair) => $pair[0]->header('Idempotency-Key')[0]);
        $this->assertCount(2, $keys);
        $this->assertCount(1, $keys->unique());
    }

    public function test_lost_answer_is_not_repeated_after_a_day(): void
    {
        $this->activePlan();
        $this->satispay['POST payments'] = 'down';
        $this->artisan('donations:charge');

        $this->travel(2)->days();
        $before = Http::recorded()->count();
        $this->artisan('donations:reconcile');

        $this->assertSame($before, Http::recorded()->count());
        $this->assertSame('pending', Donation::query()->where('installment', 1)->sole()->status->value);
    }

    public function test_revoked_authorization_pauses_the_plan(): void
    {
        $plan = $this->activePlan();
        $this->satispay['POST payments'] = ['code' => 45, 'message' => 'Unable to fulfill the request'];
        $this->satispay['GET pre_authorized_payment_tokens/aut-1'] = ['id' => 'aut-1', 'status' => 'CANCELED'];

        $this->artisan('donations:charge');

        $this->assertSame('authentication_required', $plan->refresh()->paused_reason);
    }
}
