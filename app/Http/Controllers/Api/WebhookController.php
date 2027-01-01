<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\ConfirmPayment;
use App\Services\Integrations;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Notifiche dei gateway. La notifica serve solo a sapere quale pagamento
 * controllare: l'esito lo chiediamo sempre al gateway.
 */
class WebhookController extends Controller
{
    public function __invoke(Request $request, string $gateway, Integrations $integrations, ConfirmPayment $confirm): Response
    {
        abort_unless(in_array($gateway, array_filter(config('donations.methods')), true), 404);

        $reference = $integrations->gateway($gateway)->referenceFromNotification($request);

        $payment = $reference === null
            ? null
            : Payment::query()->where('gateway', $gateway)->where('reference', $reference)->first();

        abort_if($payment === null, 404);

        // Se il gateway non risponde parte un errore 500, e il gateway ripete la notifica.
        $confirm($payment);

        return response()->noContent(200);
    }
}
