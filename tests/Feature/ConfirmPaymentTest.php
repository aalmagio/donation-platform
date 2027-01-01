<?php

namespace Tests\Feature;

use App\Crm\FakeCrm;
use App\Data\PaymentResult;
use App\Enums\PaymentStatus;
use App\Enums\PlanStatus;
use App\Gateways\FakeGateway;
use App\Jobs\SendDonationToCrm;
use App\Models\Campaign;
use App\Models\CrmSync;
use App\Models\Donation;
use App\Models\Payment;
use App\Models\RecurringPlan;
use App\Services\ConfirmPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

class ConfirmPaymentTest extends TestCase
{
    use RefreshDatabase;

    private function donate(array $override = []): Donation
    {
        $campaign = Campaign::factory()->create();
        $this->postJson("/api/v1/campaigns/$campaign->slug/donations", $this->donationData($override))->assertCreated();

        return Donation::query()->latest('id')->first();
    }

    private function choose(Donation $donation, string $outcome): void
    {
        $this->post('/fake-gateway/'.$donation->latestPayment->reference, ['outcome' => $outcome])
            ->assertRedirect(route('donations.return', $donation));
    }

    private function outcome(PaymentStatus $status, ?int $amount = 2500, string $currency = 'EUR', ?string $token = null): PaymentResult
    {
        return new PaymentResult($status, $amount, $currency, token: $token);
    }

    public function test_paid_donation_reaches_the_crm_and_returns_to_the_landing_page(): void
    {
        $donation = $this->donate(['return_url' => 'https://landing.example.org/grazie?x=1#top']);
        $this->choose($donation, 'paid');

        $this->get(route('donations.return', $donation))
            ->assertRedirect("https://landing.example.org/grazie?x=1&donation=$donation->public_id&status=paid#top");

        $this->assertNotNull($donation->refresh()->paid_at);
        $this->assertDatabaseHas('crm_syncs', [
            'donation_id' => $donation->id,
            'status' => 'synced',
            'attempts' => 1,
            'external_donation_id' => "donation-$donation->public_id",
        ]);
    }

    public function test_declined_donation_is_not_sent_to_the_crm(): void
    {
        $donation = $this->donate();
        $this->choose($donation, 'failed');

        $this->get(route('donations.return', $donation))->assertOk()->assertSee('Pagamento non riuscito');

        $this->assertDatabaseHas('payments', ['status' => 'failed', 'error' => 'fake_declined']);
        $this->assertDatabaseCount('crm_syncs', 0);
    }

    public function test_coming_back_without_paying_leaves_the_donation_pending(): void
    {
        $donation = $this->donate();

        $this->get(route('donations.return', $donation))->assertOk()->assertSee('in verifica');

        $this->assertSame('pending', $donation->refresh()->status->value);
    }

    public function test_notification_confirms_only_what_the_gateway_says(): void
    {
        $donation = $this->donate();
        $body = ['reference' => $donation->latestPayment->reference, 'status' => 'paid'];

        // Una notifica falsa: presso il gateway il pagamento è ancora aperto.
        $this->postJson('/api/v1/webhooks/fake', $body)->assertOk();
        $this->assertSame('pending', $donation->refresh()->status->value);

        $this->choose($donation, 'paid');
        $this->postJson('/api/v1/webhooks/fake', $body)->assertOk();
        $this->assertSame('paid', $donation->refresh()->status->value);
    }

    public function test_repeated_notifications_send_to_the_crm_once(): void
    {
        Queue::fake();
        $donation = $this->donate();
        $this->choose($donation, 'paid');
        $stale = $donation->latestPayment;

        $this->postJson('/api/v1/webhooks/fake', ['reference' => $stale->reference])->assertOk();
        $this->get(route('donations.return', $donation))->assertOk();
        // Come se due richieste avessero letto il pagamento prima della conferma.
        app(ConfirmPayment::class)->apply($stale, $this->outcome(PaymentStatus::Paid));

        Queue::assertPushedTimes(SendDonationToCrm::class, 1);
    }

    public function test_unknown_notifications_are_not_found(): void
    {
        $this->postJson('/api/v1/webhooks/fake', ['reference' => 'nope'])->assertNotFound();
        $this->postJson('/api/v1/webhooks/fake', ['reference' => ['x']])->assertNotFound();
        $this->postJson('/api/v1/webhooks/stripe')->assertNotFound();
    }

    public function test_wrong_amount_or_currency_is_not_accepted(): void
    {
        foreach ([$this->outcome(PaymentStatus::Paid, 1), $this->outcome(PaymentStatus::Paid, 2500, 'USD'), $this->outcome(PaymentStatus::Paid, null)] as $result) {
            $payment = app(ConfirmPayment::class)->apply($this->donate()->latestPayment, $result);

            $this->assertSame(PaymentStatus::Failed, $payment->status);
            $this->assertSame('amount_mismatch', $payment->error);
        }
        $this->assertDatabaseCount('crm_syncs', 0);
    }

    public function test_late_success_wins_over_failure_but_not_the_opposite(): void
    {
        $payment = $this->donate()->latestPayment;
        $confirm = app(ConfirmPayment::class);

        $confirm->apply($payment, $this->outcome(PaymentStatus::Failed));
        $confirm->apply($payment, $this->outcome(PaymentStatus::Paid));
        $this->assertSame('paid', Donation::sole()->status->value);

        $confirm->apply($payment, $this->outcome(PaymentStatus::Failed));
        $this->assertSame('paid', Donation::sole()->status->value);
    }

    public function test_gateway_down_on_return_shows_pending_and_notification_is_retried(): void
    {
        $donation = $this->donate();
        $this->mock(FakeGateway::class, function ($mock) use ($donation) {
            $mock->shouldReceive('result')->andThrow(new RuntimeException('timeout'));
            $mock->shouldReceive('referenceFromNotification')->andReturn($donation->latestPayment->reference);
        });

        $this->get(route('donations.return', $donation))->assertOk()->assertSee('in verifica');
        $this->postJson('/api/v1/webhooks/fake')->assertServerError();
    }

    public function test_first_recurring_payment_activates_the_plan_and_encrypts_the_token(): void
    {
        $this->travelTo('2027-01-31 10:00');
        $donation = $this->donate(['frequency' => 'month']);
        $this->assertSame(PlanStatus::Pending, $donation->recurringPlan->status);

        $this->choose($donation, 'paid');
        $this->get(route('donations.return', $donation));

        $plan = RecurringPlan::sole();
        $this->assertSame(PlanStatus::Active, $plan->status);
        $this->assertSame('2027-02-28', $plan->next_charge_on->toDateString());
        $this->assertSame('2027-03-31', $plan->chargeDate(2)->toDateString());
        $this->assertStringStartsWith('fake_token_', $plan->token);
        $this->assertStringNotContainsString('fake_token_', DB::table('recurring_plans')->value('token'));
        $this->assertArrayNotHasKey('token', $plan->toArray());
    }

    public function test_recurring_without_token_is_paid_but_not_active(): void
    {
        $donation = $this->donate(['frequency' => 'year', 'amount' => 12000]);

        app(ConfirmPayment::class)->apply($donation->latestPayment, $this->outcome(PaymentStatus::Paid, 12000));

        $this->assertSame('paid', $donation->refresh()->status->value);
        $this->assertSame(PlanStatus::Pending, $donation->recurringPlan->status);
    }

    public function test_crm_down_does_not_lose_the_donation_and_can_be_retried(): void
    {
        Queue::fake();
        $donation = $this->donate();
        app(ConfirmPayment::class)->apply($donation->latestPayment, $this->outcome(PaymentStatus::Paid));
        $this->assertSame('paid', $donation->refresh()->status->value);

        $sync = CrmSync::sole();
        $job = new SendDonationToCrm($sync);

        $this->mock(FakeCrm::class)->shouldReceive('push')->once()->andThrow(new RuntimeException('Mentor fermo'));
        try {
            app()->call([$job, 'handle']);
            $this->fail('Il job deve sollevare l\'errore per essere ripetuto.');
        } catch (RuntimeException) {
            $this->assertSame('Mentor fermo', $sync->refresh()->last_error);
        }

        $this->app->forgetInstance(FakeCrm::class);
        app()->call([$job, 'handle']);

        $sync->refresh();
        $this->assertSame('synced', $sync->status->value);
        $this->assertSame(2, $sync->attempts);
        $this->assertNull($sync->last_error);
        $this->assertCount($job->tries - 1, $job->backoff());
    }

    public function test_without_a_crm_nothing_is_queued(): void
    {
        config(['donations.crm' => null]);
        $donation = $this->donate();

        app(ConfirmPayment::class)->apply($donation->latestPayment, $this->outcome(PaymentStatus::Paid));

        $this->assertDatabaseCount('crm_syncs', 0);
        $this->assertSame(1, Payment::query()->where('status', 'paid')->count());
    }
}
