<?php

namespace App\Crm;

use App\Contracts\CrmConnector;
use App\Contracts\RecordsRefunds;
use App\Data\CrmResult;
use App\Enums\CrmSyncStatus;
use App\Enums\Frequency;
use App\Enums\PaymentStatus;
use App\Models\Consent;
use App\Models\CrmSync;
use App\Models\Donation;
use App\Models\Donor;
use App\Models\Payment;
use App\Models\RecurringPlan;
use App\Models\Refund;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Mentor (Direct Channel) con le API REST.
 *
 * Prova e produzione hanno lo stesso indirizzo: decide l'utenza.
 * Ogni passo cerca prima di inserire, perché Mentor non scarta i doppioni da solo.
 */
class MentorCrm implements CrmConnector, RecordsRefunds
{
    public function push(Donation $donation): CrmResult
    {
        // Due donazioni della stessa persona arrivate insieme creerebbero due anagrafiche.
        return Cache::lock('mentor-donor-'.sha1(Str::lower($donation->donor->email)), 300)
            ->block(30, fn () => $this->send($donation));
    }

    private function send(Donation $donation): CrmResult
    {
        $payment = $donation->payments()->where('status', PaymentStatus::Paid)->firstOrFail();
        $plan = $donation->recurringPlan;
        $codes = $donation->campaign->crm_codes['mentor'] ?? [];
        $common = array_filter([
            'Campagna' => ($plan ? $codes['recurring_campaign'] ?? null : null) ?? $codes['campaign'] ?? null,
            'Centro' => $codes['center'] ?? null,
            'Canale' => $codes['channel'] ?? null,
            'Progetto' => $codes['project'] ?? null,
        ], filled(...));
        $method = $this->methodCode($donation, $payment);

        // Meglio un invio fallito e visibile che una donazione registrata nel posto sbagliato.
        if (! isset($common['Campagna']) || ! $method) {
            throw new RuntimeException('Mentor: manca il codice '.($method ? "della campagna [{$donation->campaign->slug}]." : "del metodo di pagamento [{$payment->method->value}]."));
        }

        $donorId = $this->donorId($donation->donor);

        if ($found = $this->findDonation($payment, $donorId, $method)->first()) {
            return new CrmResult($donorId, (string) $found['idVersamento']);
        }

        $paidOn = $this->date($payment->paid_at);

        $saved = $this->save('Versamento/InsertVersamento', $common + array_filter([
            'CodiceCliente' => $donorId,
            'idRegolare' => $plan ? $this->planId($plan, $donorId, $method, $common) : null,
            'idWeb' => $donation->public_id,
            'CodiceTransazione' => $payment->reference,
            'Importo' => $donation->amount / 100,
            'Metodo' => $method,
            'DataOperazione' => $paidOn,
            'DataValuta' => $paidOn,
            'Note' => $donation->note,
        ], filled(...)));

        return new CrmResult($donorId, (string) ($saved[0]['idVersamento'] ?? throw new RuntimeException('Mentor: risposta senza codice della donazione.')));
    }

    public function pushRefund(Refund $refund, CrmSync $donation): void
    {
        $payment = $refund->payment;
        $method = $this->methodCode($donation->donation, $payment);
        $rows = $this->findDonation($payment, $donation->external_donor_id, $method);

        if ($rows->isEmpty()) {
            throw new RuntimeException('Mentor: donazione da rimborsare non trovata.');
        }

        // Mentor ripete la donazione su una riga per ogni rimborso. Se il totale comprende già
        // questo, la risposta si era persa oppure l'ha registrato un operatore.
        $recorded = (int) round($rows->sum('ImportoRestituito') * 100);
        $sent = (int) $payment->refunds()->where('crm_status', CrmSyncStatus::Synced)->sum('amount');

        if ($recorded >= $sent + $refund->amount) {
            return;
        }

        $this->save('Versamento/InsertRestituzione', [
            'CodiceCliente' => $donation->external_donor_id,
            'IdVersamento' => (int) $rows[0]['idVersamento'],
            'Importo' => $refund->amount / 100,
            'DataRichiesta' => $this->date($refund->created_at),
            'DataRimborso' => $this->date($refund->refunded_at),
            'Approvato' => '1',
            'Metodo' => $method,
        ]);
    }

    private function methodCode(Donation $donation, Payment $payment): ?string
    {
        return config('donations.mentor.methods.'.$payment->method->value.($donation->recurring_plan_id ? '_recurring' : ''));
    }

    /** @return Collection<int, array<string, mixed>> */
    private function findDonation(Payment $payment, string $donorId, string $method): Collection
    {
        return $this->find('Versamento/GetVersamentoCodiceTransazione', [
            'CodiceCliente' => $donorId, 'CodiceTransazione' => $payment->reference, 'MetodoPagamento' => $method,
        ])->where('CodiceTransazione', $payment->reference)->values();
    }

    /** Mentor riconosce chi ha già donato da nome, cognome (o ragione sociale) ed email. */
    private function donorId(Donor $donor): string
    {
        $data = array_filter([
            'CodiceWeb' => $donor->public_id,
            'Nome' => $donor->first_name,
            'Cognome' => $donor->last_name,
            'RagioneSociale' => $donor->company_name,
            'Email1' => $donor->email,
        ], filled(...));

        $known = $this->save('Anagrafica/InsertCliente?Controllo=True', $data)['Codice'] ?? null;

        // Su un donatore già in archivio aggiungiamo solo i consensi: gli altri dati potrebbe averli corretti un operatore.
        $data = $known ? ['Codice' => $known] : $data + array_filter([
            'DataNascita' => $donor->birth_date?->toDateString(),
            'CodiceFiscale' => $donor->tax_code,
            'PartitaIva' => $donor->vat_number,
            'Telefono1' => $donor->phone,
            'Duf' => $donor->address,
            'Cap' => $donor->postal_code,
            'Localita' => $donor->city,
            'Provincia' => $donor->province,
            'CodiceNazione' => config("donations.mentor.countries.$donor->country", config('donations.mentor.other_country')),
        ], filled(...));

        $consents = $this->consents($donor);

        if ($known && $consents === []) {
            return $known;
        }

        return $this->save('Anagrafica/InsertCliente?Controllo=False', $data + ['Privacy' => $consents])['Codice']
            ?? throw new RuntimeException('Mentor: risposta senza codice del donatore.');
    }

    /**
     * Solo i consensi dati. Un "no" scritto in Mentor non si cambia più da qui,
     * e bloccherebbe il consenso dato con una donazione successiva.
     *
     * @return list<array<string, mixed>>
     */
    private function consents(Donor $donor): array
    {
        return $donor->consents->where('granted', true)
            ->map(fn (Consent $consent) => [
                'Codice' => config("donations.mentor.consents.$consent->purpose"),
                'Concesso' => true,
                'DataConsenso' => $this->date($consent->created_at),
            ])->whereNotNull('Codice')->values()->all();
    }

    /** @param array<string, string> $common */
    private function planId(RecurringPlan $plan, string $donorId, string $method, array $common): int
    {
        // Mentor taglia "urn" a 32 caratteri: senza trattini l'identificativo ci sta esatto.
        $urn = str_replace('-', '', $plan->public_id);
        $found = $this->find('Periodico/Get', ['cl_codice' => $donorId])->firstWhere('urn', $urn);

        // Il token resta qui: le rate le addebita questa piattaforma, non Mentor.
        return $found['ID'] ?? $this->save('Periodico/InsertPeriodici', $common + [
            'CodiceDonatore' => $donorId,
            'Importo' => $plan->amount / 100,
            'Frequenza' => $plan->frequency === Frequency::Year ? 12 : 1,
            'MetodoPagamento' => $method,
            'DataRichiesta' => $plan->started_on->toDateString(),
            'DataProssimaRichiesta' => $plan->started_on->toDateString(),
            'urn' => $urn,
        ])['ID'] ?? throw new RuntimeException('Mentor: risposta senza codice della donazione regolare.');
    }

    private function date(CarbonInterface $date): string
    {
        return $date->copy()->timezone('Europe/Rome')->toDateString();
    }

    /**
     * @param  array<string, string>  $query
     * @return Collection<int, array<string, mixed>>
     */
    private function find(string $path, array $query): Collection
    {
        $response = $this->http()->get($path, $query);

        // Mentor risponde 404 anche quando la ricerca funziona ma non trova nulla.
        if ($response->notFound() && $response->json('Result') === 'KO') {
            return collect();
        }

        return collect($this->json($response)['Data'] ?? [])->filter()->values();
    }

    /**
     * Mentor accetta elenchi: ne mandiamo sempre uno solo e restituiamo i suoi dati.
     *
     * @param  array<string, mixed>  $item
     * @return array<array-key, mixed>
     */
    private function save(string $path, array $item): array
    {
        $response = $this->http()->post($path, [$item]);
        $result = $this->json($response)['Data'][0] ?? [];
        $data = $result['Json'] ?? [];

        // A seconda della chiamata i dati sono un oggetto oppure una stringa JSON.
        return (is_string($data) ? json_decode($data, true) : $data) ?? [];
    }

    private function http(): PendingRequest
    {
        return $this->client()->withToken($this->token());
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(config('donations.mentor.url'))->acceptJson()->connectTimeout(10)->timeout(60);
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        if ($response->unauthorized()) {
            Cache::forget($this->cacheKey());
        }

        if ($response->failed() || $response->json('Result') !== 'OK') {
            // Solo la descrizione: il resto della risposta ripete i dati del donatore.
            $reason = $response->json('Data.0.Descrizione') ?? $response->json('Message');

            throw new RuntimeException(Str::limit("Mentor: $reason (HTTP {$response->status()})", 300));
        }

        return $response->json();
    }

    private function token(): string
    {
        if ($cached = Cache::get($this->cacheKey())) {
            return Crypt::decryptString($cached);
        }

        $config = config('donations.mentor');

        if (! $config['user'] || ! $config['key']) {
            throw new RuntimeException('Mentor: mancano MENTOR_UTENTE o MENTOR_CHIAVE.');
        }

        $data = $this->json($this->client()->withHeaders(['Utente' => $config['user'], 'Chiave' => $config['key']])->get('Token'))['Data'] ?? [];
        $token = $data['Token'] ?? throw new RuntimeException('Mentor: risposta senza token.');
        Cache::put($this->cacheKey(), Crypt::encryptString($token), max(0, ($data['ExpireTimeSecond'] ?? 0) - 300));

        return $token;
    }

    private function cacheKey(): string
    {
        return 'mentor-token-'.sha1(config('donations.mentor.url').config('donations.mentor.user'));
    }
}
