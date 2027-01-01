<?php

namespace Tests\Feature;

use App\Crm\MentorCrm;
use App\Enums\CrmSyncStatus;
use App\Enums\PaymentStatus;
use App\Jobs\SendDonationToCrm;
use App\Jobs\SendRefundToCrm;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\Refund;
use App\Services\RefundDonation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/** Il finto Mentor risponde con le forme viste sull'ambiente di prova. */
class MentorCrmTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, list<array<string, mixed>>> */
    private array $stored = ['donors' => [], 'plans' => [], 'donations' => [], 'refunds' => []];

    private int $tokens = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'donations.mentor.user' => 'utente',
            'donations.mentor.key' => 'prova',
            'donations.mentor.methods.card' => '5',
            'donations.mentor.methods.card_recurring' => 'S',
        ]);
        $empty = fn () => Http::response(['Result' => 'KO', 'Message' => 'Nessun dato trovato'], 404);
        $ok = fn ($json) => Http::response(['Result' => 'OK', 'Data' => [['Descrizione' => 'ok', 'Json' => $json]]]);

        Http::preventStrayRequests();
        Http::fake([
            '*/Token' => function () {
                $this->tokens++;

                return Http::response(['Result' => 'OK', 'Data' => ['Token' => 'accesso', 'ExpireTimeSecond' => 7200]]);
            },
            '*Controllo=True' => fn (Request $r) => $ok(($known = collect($this->stored['donors'])->firstWhere('Email1', $r[0]['Email1'])) ? json_encode($known) : ''),
            '*Controllo=False' => function (Request $r) use ($ok) {
                if (! isset($r[0]['Codice'])) {
                    $this->stored['donors'][] = $r[0] + ['Codice' => 'D'.count($this->stored['donors'])];

                    return $ok(end($this->stored['donors']));
                }

                return $ok(['Codice' => $r[0]['Codice']]);
            },
            '*/GetVersamentoCodiceTransazione*' => fn () => $this->stored['donations'] ? Http::response(['Result' => 'OK', 'Data' => $this->stored['donations']]) : $empty(),
            '*/Periodico/Get*' => fn () => $this->stored['plans'] ? Http::response(['Result' => 'OK', 'Data' => $this->stored['plans']]) : $empty(),
            '*/InsertPeriodici' => function (Request $r) use ($ok) {
                $this->stored['plans'][] = ['ID' => 128, 'urn' => substr($r[0]['urn'], 0, 32)] + $r[0];

                return $ok(end($this->stored['plans']));
            },
            '*/InsertRestituzione' => function (Request $r) use ($ok) {
                $this->stored['refunds'][] = $r[0];
                // Come Mentor: una riga per rimborso, ognuna con il suo importo.
                $this->stored['donations'] = array_map(
                    fn ($refund) => ['ImportoRestituito' => $refund['Importo']] + $this->stored['donations'][0],
                    $this->stored['refunds'],
                );

                return $ok($r[0]);
            },
            '*/InsertVersamento' => function (Request $r) use ($ok) {
                $this->stored['donations'][] = $r[0] + ['idVersamento' => 7];

                return $ok([end($this->stored['donations'])]);
            },
        ]);
    }

    /** @param array<string, mixed> $data */
    private function paid(array $data = [], ?array $codes = ['campaign' => 'SINGOLA', 'recurring_campaign' => 'REGOLARE', 'center' => '601']): Donation
    {
        static $n = 0;
        $campaign = Campaign::factory()->create(['crm_codes' => $codes ? ['mentor' => $codes] : null]);
        $this->postJson("/api/v1/campaigns/$campaign->slug/donations", array_replace_recursive($this->donationData(), $data))->assertCreated();
        $donation = Donation::query()->latest('id')->first();
        // Le 23:30 UTC sono già il giorno dopo in Italia.
        $donation->latestPayment->update(['status' => PaymentStatus::Paid, 'reference' => 'T'.++$n, 'paid_at' => '2027-01-31 23:30:00']);

        return $donation->refresh();
    }

    public function test_sends_donor_and_donation_once(): void
    {
        $donation = $this->paid(['donor' => ['country' => 'FR'], 'consents' => ['newsletter' => false]]);

        $first = app(MentorCrm::class)->push($donation);
        $second = app(MentorCrm::class)->push($donation);

        $this->assertSame(['D0', '7'], [$first->donorId, $first->donationId]);
        $this->assertEquals($first, $second);
        $this->assertSame(1, $this->tokens);
        $this->assertCount(1, $this->stored['donors']);
        $this->assertSame('F', $this->stored['donors'][0]['CodiceNazione']);
        // Il consenso negato non si scrive.
        $this->assertSame(['G'], array_column($this->stored['donors'][0]['Privacy'], 'Codice'));

        $this->assertCount(1, $this->stored['donations']);
        $sent = $this->stored['donations'][0];
        $this->assertEquals(25, $sent['Importo']);
        $this->assertSame(['SINGOLA', '601', '5', '2027-02-01'], [$sent['Campagna'], $sent['Centro'], $sent['Metodo'], $sent['DataOperazione']]);
        $this->assertArrayNotHasKey('idRegolare', $sent);
    }

    public function test_known_donor_only_gets_new_consents(): void
    {
        app(MentorCrm::class)->push($this->paid());
        $this->stored['donations'] = [];
        app(MentorCrm::class)->push($this->paid(['consents' => ['newsletter' => true]]));

        $this->assertCount(1, $this->stored['donors']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), 'Controllo=False')
            && array_keys($r[0]) === ['Codice', 'Privacy'] && array_column($r[0]['Privacy'], 'Codice') === ['G', 'E']);
    }

    public function test_installments_share_one_plan_and_the_token_stays_here(): void
    {
        $donation = $this->paid(['frequency' => 'month']);
        $donation->recurringPlan->update(['token' => 'token-di-prova', 'started_on' => '2027-02-01']);

        app(MentorCrm::class)->push($donation->refresh());
        $this->stored['donations'] = [];
        app(MentorCrm::class)->push($donation);

        $this->assertCount(1, $this->stored['plans']);
        $this->assertSame([1, 'REGOLARE', 'S'], [$this->stored['plans'][0]['Frequenza'], $this->stored['plans'][0]['Campagna'], $this->stored['plans'][0]['MetodoPagamento']]);
        $this->assertSame(128, $this->stored['donations'][0]['idRegolare']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->body(), 'token-di-prova'));
    }

    public function test_failed_sync_can_be_retried(): void
    {
        config(['donations.crm' => 'mentor']);
        $donation = $this->paid();
        $sync = $donation->crmSyncs()->create(['crm' => 'mentor', 'status' => CrmSyncStatus::Failed]);

        $this->artisan('donations:crm-retry')->assertSuccessful();

        $this->assertSame(CrmSyncStatus::Synced, $sync->refresh()->status);
        $this->assertSame('7', $sync->external_donation_id);
    }

    public function test_refunds_are_recorded_once(): void
    {
        config(['donations.crm' => 'mentor']);
        $donation = $this->paid();
        $sync = $donation->crmSyncs()->create(['crm' => 'mentor', 'status' => CrmSyncStatus::Pending]);

        // La donazione non è ancora in Mentor: il rimborso aspetta.
        try {
            app(RefundDonation::class)($donation, 1000);
            $this->fail('Doveva aspettare la donazione.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('non è ancora', $e->getMessage());
        }

        SendDonationToCrm::dispatch($sync);
        $first = Refund::query()->sole();
        $first->update(['crm_status' => CrmSyncStatus::Failed]);
        $this->artisan('donations:crm-retry')->assertSuccessful();
        $second = app(RefundDonation::class)($donation->refresh(), 500);

        $this->assertSame([10, 5], array_map(intval(...), array_column($this->stored['refunds'], 'Importo')));
        $this->assertSame(7, $this->stored['refunds'][0]['IdVersamento']);

        // Risposta persa: Mentor l'ha già, qui non risulta.
        $second->update(['crm_status' => CrmSyncStatus::Pending]);
        SendRefundToCrm::dispatch($second, 'mentor');
        $this->assertCount(2, $this->stored['refunds']);
        $this->assertSame(CrmSyncStatus::Synced, $second->refresh()->crm_status);
    }

    public function test_missing_campaign_code_sends_nothing(): void
    {
        try {
            app(MentorCrm::class)->push($this->paid(codes: null));
            $this->fail('Doveva fermarsi.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('campagna', $e->getMessage());
        }

        Http::assertNothingSent();
    }
}
