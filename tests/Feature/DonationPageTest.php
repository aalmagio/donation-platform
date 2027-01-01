<?php

namespace Tests\Feature;

use App\Enums\DonationStatus;
use App\Models\Campaign;
use App\Models\Donation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DonationPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_shows_the_campaign_with_a_strict_policy(): void
    {
        config(['donations.methods.card' => 'fabrick', 'branding.name' => 'Ente <di> prova']);
        $campaign = Campaign::factory()->create(['name' => 'Scuola nuova']);

        $response = $this->get(route('donate', $campaign))->assertOk()->assertSee('Scuola nuova')->assertSee('Ente <di> prova');

        $html = $response->getContent();
        $policy = $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self';", $policy);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
        // I campi della carta non hanno "name": un invio normale del modulo non li porterebbe al server.
        $this->assertSame(4, preg_match_all('/<input id="card-[^>]+>/', $html, $inputs));
        $this->assertStringNotContainsString('name="', implode($inputs[0]));
    }

    public function test_card_fields_only_appear_when_the_gateway_needs_them(): void
    {
        $this->get(route('donate', Campaign::factory()->create()))->assertOk()->assertDontSee('card-number');
    }

    public function test_hides_inactive_campaigns(): void
    {
        $this->get(route('donate', Campaign::factory()->create(['active' => false])))->assertNotFound();
    }

    public function test_result_page_covers_every_status(): void
    {
        $campaign = Campaign::factory()->create();
        $this->postJson("/api/v1/campaigns/$campaign->slug/donations", $this->donationData(['frequency' => 'month']))->assertCreated();
        $donation = Donation::query()->sole();

        foreach (DonationStatus::cases() as $status) {
            $donation->update(['status' => $status]);
            $this->view('donation-result', ['donation' => $donation->refresh()])->assertSee('<h1>', false);
        }
    }

    #[DataProvider('taxCodes')]
    public function test_tax_code(string $code, string $country, bool $valid): void
    {
        $campaign = Campaign::factory()->create();
        $response = $this->postJson(
            "/api/v1/campaigns/$campaign->slug/donations",
            $this->donationData(['donor' => ['tax_code' => $code, 'country' => $country]]),
        );

        $valid ? $response->assertCreated() : $response->assertUnprocessable()->assertJsonValidationErrors('donor.tax_code');
    }

    public static function taxCodes(): array
    {
        return [
            'persona, minuscolo con spazi' => ['rss mra 85t10 a562s', 'IT', true],
            'carattere di controllo errato' => ['RSSMRA85T10A562T', 'IT', false],
            'ente' => ['12345678903', 'IT', true],
            'ente, cifra errata' => ['12345678904', 'IT', false],
            'troppo corto' => ['RSSMRA', 'IT', false],
            'estero' => ['AB-123', 'FR', true],
        ];
    }
}
