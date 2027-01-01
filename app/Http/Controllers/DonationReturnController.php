<?php

namespace App\Http\Controllers;

use App\Models\Donation;
use App\Services\ConfirmPayment;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Throwable;

/** Il donatore torna qui dal gateway, e da qui va alla pagina della campagna. */
class DonationReturnController extends Controller
{
    public function __invoke(Donation $donation, ConfirmPayment $confirm): RedirectResponse|View
    {
        try {
            $confirm($donation->latestPayment);
        } catch (Throwable $e) {
            // Il donatore non deve vedere un errore: l'esito arriverà con la notifica.
            report($e);
        }

        $donation->refresh();

        if ($donation->return_url === null) {
            return view('donation-result', ['donation' => $donation]);
        }

        [$url, $fragment] = array_pad(explode('#', $donation->return_url, 2), 2, null);
        $query = http_build_query(['donation' => $donation->public_id, 'status' => $donation->status->value]);

        return redirect()->away($url.(str_contains($url, '?') ? '&' : '?').$query.($fragment === null ? '' : "#$fragment"));
    }
}
