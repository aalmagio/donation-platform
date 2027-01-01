<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\GatewayException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDonationRequest;
use App\Http\Resources\DonationResource;
use App\Models\Campaign;
use App\Models\Donation;
use App\Services\StartDonation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;

class DonationController extends Controller
{
    public function store(StoreDonationRequest $request, Campaign $campaign, StartDonation $start): JsonResponse
    {
        $key = $request->header('Idempotency-Key');
        abort_if($key !== null && ! preg_match('/^[\x21-\x7e]{1,64}$/', $key), 422, 'Idempotency-Key non valida.');

        $hash = hash('sha256', json_encode($request->validated()));

        if ($key !== null && $existing = $this->find($campaign, $key)) {
            return $this->repeat($existing, $hash);
        }

        try {
            $donation = $start($campaign, $request->validated(), $key, $hash);
        } catch (UniqueConstraintViolationException $e) {
            // Due richieste identiche nello stesso istante: vince la prima.
            $existing = $key !== null ? $this->find($campaign, $key) : null;

            return $existing ? $this->repeat($existing, $hash) : throw $e;
        } catch (GatewayException $e) {
            report($e);
            abort(502, 'Il servizio di pagamento non risponde. Riprova tra poco.');
        }

        return (new DonationResource($donation))->response()->setStatusCode(201);
    }

    public function show(Donation $donation): DonationResource
    {
        return new DonationResource($donation);
    }

    private function find(Campaign $campaign, string $key): ?Donation
    {
        return Donation::query()->whereBelongsTo($campaign)->where('idempotency_key', $key)->first();
    }

    private function repeat(Donation $donation, string $hash): JsonResponse
    {
        abort_unless(hash_equals((string) $donation->request_hash, $hash), 409, 'Idempotency-Key già usata per una donazione diversa.');

        return (new DonationResource($donation))->response()->setStatusCode(200);
    }
}
