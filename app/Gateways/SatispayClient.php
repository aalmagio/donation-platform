<?php

namespace App\Gateways;

use App\Exceptions\GatewayException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Chiamate firmate alle API di Satispay.
 *
 * Le credenziali stanno in un file cifrato, creato da `php artisan satispay:activate`.
 *
 * @see https://developers.satispay.com/reference/introduction
 */
class SatispayClient
{
    private const SANDBOX = 'staging.authservices.satispay.com';

    private const PRODUCTION = 'authservices.satispay.com';

    private const PATH = '/g_business/v1/';

    /** @return array<string, mixed> */
    public function get(string $path): array
    {
        return $this->call(fn () => $this->signed('get', $path, '')->get($this->url($path)));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function post(string $path, array $data, string $idempotencyKey): array
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR);

        return $this->call(fn () => $this->signed('post', $path, $body)
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->withBody($body)
            ->post($this->url($path)));
    }

    /** Scambia il codice di attivazione, valido una volta sola, con le credenziali. */
    public function activate(string $code): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 4096, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);

        $keyId = $this->call(fn () => $this->request()->post($this->url('authentication_keys'), [
            'public_key' => openssl_pkey_get_details($key)['key'],
            'token' => $code,
        ]))['key_id'] ?? throw new GatewayException('Satispay: risposta senza key_id.');

        File::ensureDirectoryExists(dirname($this->file()));
        File::put($this->file(), Crypt::encryptString(json_encode(['key_id' => $keyId, 'private_key' => $private])));
        File::chmod($this->file(), 0600);
    }

    public function isActivated(): bool
    {
        return File::exists($this->file());
    }

    private function signed(string $method, string $path, string $body): PendingRequest
    {
        if (! $this->isActivated()) {
            throw new GatewayException('Satispay non è attivato: usa `php artisan satispay:activate`.');
        }

        $credentials = json_decode(Crypt::decryptString(File::get($this->file())), true);
        $date = now()->utc()->format('D, d M Y H:i:s O');
        $digest = 'SHA-256='.base64_encode(hash('sha256', $body, true));
        $message = implode("\n", [
            "(request-target): $method ".self::PATH.$path,
            'host: '.$this->host(),
            "date: $date",
            "digest: $digest",
        ]);

        openssl_sign($message, $signature, $credentials['private_key'], OPENSSL_ALGO_SHA256);

        return $this->request()->withHeaders([
            'Date' => $date,
            'Digest' => $digest,
            'Authorization' => sprintf(
                'Signature keyId="%s", algorithm="rsa-sha256", headers="(request-target) host date digest", signature="%s"',
                $credentials['key_id'],
                base64_encode($signature),
            ),
        ]);
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(10)->timeout(30);
    }

    private function url(string $path): string
    {
        return 'https://'.$this->host().self::PATH.$path;
    }

    private function host(): string
    {
        return config('donations.satispay.sandbox') ? self::SANDBOX : self::PRODUCTION;
    }

    /** Un file per ambiente: i codici di prova non valgono in produzione. */
    private function file(): string
    {
        return rtrim(config('donations.satispay.credentials_path'), '/').'/satispay-'
            .(config('donations.satispay.sandbox') ? 'sandbox' : 'production').'.key';
    }

    /**
     * @param  callable(): Response  $request
     * @return array<string, mixed>
     */
    private function call(callable $request): array
    {
        try {
            $response = $request();
        } catch (ConnectionException $e) {
            throw new GatewayException('Satispay non risponde.', previous: $e);
        }

        if ($response->failed()) {
            // 401 e 429 riguardano noi, non il pagamento: vanno trattati come un guasto.
            throw new GatewayException(
                Str::limit("Satispay: errore {$response->json('code')} {$response->json('message')} (HTTP {$response->status()})", 300),
                rejected: in_array($response->status(), [400, 403, 404], true),
            );
        }

        return $response->json() ?? [];
    }
}
