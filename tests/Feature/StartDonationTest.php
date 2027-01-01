<?php

namespace Tests\Feature;

use App\Gateways\FakeGateway;
use App\Models\Campaign;
use App\Models\Consent;
use App\Models\Donation;
use App\Models\Donor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class StartDonationTest extends TestCase
{
    use RefreshDatabase;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campaign = Campaign::factory()->create(['slug' => 'demo']);
    }

    public function test_campaign_lists_amounts_and_active_methods(): void
    {
        $this->getJson('/api/v1/campaigns/demo')
            ->assertOk()
            ->assertJsonPath('data.amounts.once.min', 500)
            ->assertJsonPath('data.methods', [
                ['method' => 'card', 'recurring' => true],
                ['method' => 'paypal', 'recurring' => true],
            ])
            ->assertJsonMissingPath('data.allowed_origins');
    }

    public function test_inactive_campaign_is_not_found(): void
    {
        $this->campaign->update(['active' => false]);

        $this->getJson('/api/v1/campaigns/demo')->assertNotFound();
        $this->postJson('/api/v1/campaigns/demo/donations', [])->assertNotFound();
    }

    public function test_one_off_donation_opens_a_payment(): void
    {
        $response = $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData())
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.frequency', 'once');

        $donation = Donation::sole();
        $this->assertSame($donation->public_id, $response->json('data.id'));
        $this->assertNull($donation->recurring_plan_id);
        $this->assertStringContainsString('/fake-gateway/', $response->json('data.payment.redirect_url'));
        $this->assertSame(['newsletter' => false, 'privacy' => true], Consent::query()->orderBy('purpose')->pluck('granted', 'purpose')->all());
    }

    public function test_public_status_has_no_personal_data(): void
    {
        $id = $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData())->json('data.id');

        $body = $this->getJson("/api/v1/donations/$id")->assertOk()->getContent();

        $this->assertStringNotContainsString('ada@example.org', $body);
        $this->assertStringNotContainsString('Rossi', $body);
    }

    public function test_unknown_fields_are_ignored(): void
    {
        $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData([
            'donor' => ['id' => 99, 'card_number' => '4111111111111111'],
        ]))->assertCreated();

        $this->assertNotSame(99, Donor::sole()->id);
    }

    public function test_company_needs_only_its_name(): void
    {
        $data = $this->donationData();
        $data['donor'] = ['type' => 'company', 'company_name' => 'Rossi srl', 'email' => 'info@example.org'];

        $this->postJson('/api/v1/campaigns/demo/donations', $data)->assertCreated();
    }

    #[DataProvider('invalidData')]
    public function test_invalid_data_is_rejected(array $override, string $field): void
    {
        $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData($override))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseCount('donors', 0);
    }

    public static function invalidData(): array
    {
        return [
            'sotto il minimo' => [['amount' => 499], 'amount'],
            'minimo annuale' => [['amount' => 4999, 'frequency' => 'year'], 'amount'],
            'sopra il massimo' => [['amount' => 1_000_001], 'amount'],
            'importo con decimali' => [['amount' => 25.5], 'amount'],
            'metodo non attivo' => [['method' => 'satispay'], 'method'],
            'frequenza sconosciuta' => [['frequency' => 'week'], 'frequency'],
            'senza email' => [['donor' => ['email' => null]], 'donor.email'],
            'senza cognome' => [['donor' => ['last_name' => null]], 'donor.last_name'],
            'privacy negata' => [['consents' => ['privacy' => false]], 'consents.privacy'],
            'ritorno su altro sito' => [['return_url' => 'https://evil.example/grazie'], 'return_url'],
            'ritorno con prefisso simile' => [['return_url' => 'https://landing.example.org.evil.example/'], 'return_url'],
            'ritorno con credenziali' => [['return_url' => 'https://landing.example.org@evil.example/'], 'return_url'],
            'ritorno con barra rovesciata' => [['return_url' => 'https://landing.example.org\\@evil.example/'], 'return_url'],
            'ritorno javascript' => [['return_url' => 'javascript:alert(1)'], 'return_url'],
        ];
    }

    public function test_recurring_needs_a_gateway_that_supports_it(): void
    {
        config(['donations.gateways.simple' => OneOffOnlyGateway::class, 'donations.methods.paypal' => 'simple']);

        $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData(['method' => 'paypal', 'frequency' => 'month']))
            ->assertJsonValidationErrors('method');
    }

    public function test_same_idempotency_key_does_not_duplicate(): void
    {
        $headers = ['Idempotency-Key' => 'abc-123'];

        $first = $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData(), $headers)->assertCreated();
        $second = $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData(), $headers)->assertOk();

        $this->assertSame($first->json('data'), $second->json('data'));
        $this->assertDatabaseCount('donations', 1);

        $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData(['amount' => 9900]), $headers)->assertConflict();
    }

    public function test_gateway_failure_is_reported_and_recorded(): void
    {
        $this->mock(FakeGateway::class)->shouldReceive('start')->andThrow(new RuntimeException('timeout'));

        $this->postJson('/api/v1/campaigns/demo/donations', $this->donationData())->assertStatus(502);

        $this->assertDatabaseHas('donations', ['status' => 'failed']);
        $this->assertDatabaseHas('payments', ['status' => 'failed', 'error' => 'gateway_unavailable']);
    }

    public function test_requests_are_rate_limited(): void
    {
        config(['donations.rate_limit' => 2]);

        $this->postJson('/api/v1/campaigns/demo/donations', [])->assertUnprocessable();
        $this->postJson('/api/v1/campaigns/demo/donations', [])->assertUnprocessable();
        $this->postJson('/api/v1/campaigns/demo/donations', [])->assertTooManyRequests();
    }

    public function test_external_pages_can_call_the_api(): void
    {
        $this->options('/api/v1/campaigns/demo/donations', [], [
            'Origin' => 'https://landing.example.org',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'content-type,idempotency-key',
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_fake_integrations_are_refused_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->getJson('/api/v1/campaigns/demo')->assertServerError();
    }
}
