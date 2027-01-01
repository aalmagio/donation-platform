<?php

namespace Tests\Feature;

use App\Enums\DonationStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Gateways\SatispayClient;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\Refund;
use App\Services\RefundDonation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RefundTest extends TestCase
{
    use RefreshDatabase;

    private function paid(string $gateway = 'fake'): Donation
    {
        $this->postJson('/api/v1/campaigns/'.Campaign::factory()->create()->slug.'/donations', $this->donationData())->assertCreated();
        $donation = Donation::query()->latest('id')->first();
        $donation->update(['status' => DonationStatus::Paid]);
        $donation->latestPayment->update(['status' => PaymentStatus::Paid, 'gateway' => $gateway, 'reference' => '100']);

        return $donation->refresh();
    }

    private function refund(Donation $donation, ?int $amount = null): Refund
    {
        return app(RefundDonation::class)($donation, $amount);
    }

    public function test_partial_refunds_up_to_the_paid_amount(): void
    {
        $donation = $this->paid();

        $this->refund($donation, 1000);
        $this->assertSame(DonationStatus::Paid, $donation->refresh()->status);

        $this->assertSame(1500, $this->refund($donation)->amount);
        $this->assertSame(DonationStatus::Refunded, $donation->refresh()->status);

        $this->expectException(InvalidArgumentException::class);
        $this->refund($donation, 1);
    }

    public function test_invalid_requests_are_refused(): void
    {
        $donation = $this->paid();
        $this->artisan('donations:refund', ['donation' => $donation->public_id, 'amount' => '2501'])->assertFailed();
        $this->artisan('donations:refund', ['donation' => $donation->public_id, 'amount' => '10,50'])->assertFailed();
        $this->artisan('donations:refund', ['donation' => 'inesistente'])->assertFailed();

        $donation->latestPayment->update(['status' => PaymentStatus::Failed]);
        $this->artisan('donations:refund', ['donation' => $donation->public_id])->assertFailed();
        $this->assertSame(0, Refund::query()->count());

        $donation->latestPayment->update(['status' => PaymentStatus::Paid]);
        $this->artisan('donations:refund', ['donation' => $donation->public_id])->assertSuccessful();
    }

    /** Il gateway rimborsa ma la risposta si perde: non deve rimborsare di nuovo. */
    public function test_fabrick_lost_answer_is_not_refunded_twice(): void
    {
        config(['donations.fabrick' => ['sandbox' => true, 'shop_login' => 'GESPAY12345', 'api_key' => 'chiave']]);
        // Uno storno fatto a mano dalla dashboard, che non deve ingannarci.
        $refunded = ['10.00'];
        Http::preventStrayRequests();
        Http::fake([
            '*/payment/detail/100' => function () use (&$refunded) {
                return Http::response(['error' => ['code' => '0'], 'payload' => [
                    'events' => array_map(fn ($amount) => ['event' => ['eventtype' => 'STO', 'eventamount' => $amount]], $refunded),
                ]]);
            },
            '*/payment/refund' => function (Request $request) use (&$refunded) {
                $refunded[] = $request['amount'];

                return Http::failedConnection()($request);
            },
        ]);

        $refund = $this->refund($this->paid('fabrick'), 1000);
        $this->assertSame(RefundStatus::Pending, $refund->status);

        $this->travel(1)->hours();
        $this->artisan('donations:reconcile');

        $this->assertSame(RefundStatus::Completed, $refund->refresh()->status);
        $this->assertSame(['10.00', '10.00'], $refunded);
    }

    public function test_fabrick_refusal_frees_the_amount(): void
    {
        config(['donations.fabrick' => ['sandbox' => true, 'shop_login' => 'GESPAY12345', 'api_key' => 'chiave']]);
        Http::fake([
            '*/payment/detail/100' => Http::response(['error' => ['code' => '0'], 'payload' => ['events' => null]]),
            '*/payment/refund' => Http::response(['error' => ['code' => '2018', 'description' => 'Transazione non stornabile'], 'payload' => []]),
        ]);
        $donation = $this->paid('fabrick');

        $refund = $this->refund($donation);

        $this->assertSame(RefundStatus::Failed, $refund->status);
        $this->assertStringContainsString('2018', $refund->error);
        $this->assertSame(2500, $donation->latestPayment->refundable());
    }

    #[DataProvider('paypalStatuses')]
    public function test_paypal(string $status, RefundStatus $expected): void
    {
        config(['donations.paypal' => ['sandbox' => true, 'client_id' => 'utente', 'client_secret' => 'prova']]);
        Http::preventStrayRequests();
        Http::fake([
            '*/oauth2/token' => Http::response(['access_token' => 'accesso', 'expires_in' => 3600]),
            '*/orders/100' => Http::response(['status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [['id' => 'INCASSO1', 'status' => 'COMPLETED']]]]]]),
            '*/captures/INCASSO1/refund' => Http::response(['id' => 'RIMBORSO1', 'status' => $status]),
            '*/refunds/RIMBORSO1' => Http::response(['id' => 'RIMBORSO1', 'status' => 'COMPLETED']),
        ]);

        $refund = $this->refund($this->paid('paypal'), 500);
        $this->assertSame($expected, $refund->status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/refund') && $r['amount']['value'] === '5.00' && $r->hasHeader('PayPal-Request-Id'));

        if ($expected === RefundStatus::Pending) {
            $this->assertSame(RefundStatus::Completed, app(RefundDonation::class)->process($refund)->status);
        }
    }

    public static function paypalStatuses(): array
    {
        return [
            'eseguito' => ['COMPLETED', RefundStatus::Completed],
            'in attesa' => ['PENDING', RefundStatus::Pending],
            'fallito' => ['FAILED', RefundStatus::Failed],
        ];
    }

    public function test_satispay(): void
    {
        $this->mock(SatispayClient::class)->shouldReceive('post')->once()
            ->withArgs(fn (string $path, array $data, string $key) => $path === 'payments'
                && $data['flow'] === 'REFUND' && $data['parent_payment_uid'] === '100' && $data['amount_unit'] === 500
                && preg_match('/-refund-\d+$/', $key) === 1)
            ->andReturn(['id' => 'rim-1', 'status' => 'ACCEPTED']);

        $this->assertSame(RefundStatus::Completed, $this->refund($this->paid('satispay'), 500)->status);
    }
}
