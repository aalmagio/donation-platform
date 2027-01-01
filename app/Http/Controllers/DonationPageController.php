<?php

namespace App\Http\Controllers;

use App\Http\Resources\CampaignResource;
use App\Models\Campaign;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/** Pagina di donazione pronta all'uso. Usa le stesse API a disposizione di ogni altro sito. */
class DonationPageController extends Controller
{
    public function __invoke(Request $request, Campaign $campaign): Response
    {
        abort_unless($campaign->active, 404);

        $nonce = Str::random(32);
        $hosts = implode(' ', config('donations.card_form_hosts'));

        // Qui si scrivono i dati della carta: possono girare solo i nostri script, e i dati
        // possono andare solo a noi o al gateway. La pagina non si può aprire dentro un altro sito.
        return response()->view('donate', [
            'campaign' => $campaign,
            'data' => (new CampaignResource($campaign))->resolve($request),
            'nonce' => $nonce,
            'cardForm' => config('donations.methods.card') === 'fabrick' && config('donations.fabrick.card_form'),
        ])->withHeaders([
            'Content-Security-Policy' => implode('; ', [
                "default-src 'none'",
                "script-src 'self'",
                "style-src 'self' 'nonce-$nonce'",
                "img-src 'self' https: data:",
                "connect-src 'self' $hosts",
                "form-action 'self'",
                "base-uri 'none'",
                "frame-ancestors 'none'",
            ]),
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ]);
    }
}
