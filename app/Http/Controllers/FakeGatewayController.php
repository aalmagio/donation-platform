<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Pagina di pagamento del gateway finto. Le rotte non esistono in produzione. */
class FakeGatewayController extends Controller
{
    public function show(string $reference): View
    {
        return view('fake-gateway.show', ['reference' => $reference, 'state' => $this->state($reference)]);
    }

    public function update(Request $request, string $reference): RedirectResponse
    {
        $outcome = $request->validate(['outcome' => ['required', 'in:paid,failed']])['outcome'];
        $state = $this->state($reference);

        Cache::put("fake-gateway:$reference", ['status' => $outcome] + $state, now()->addDay());

        return redirect()->away($state['return_url']);
    }

    /** @return array<string, mixed> */
    private function state(string $reference): array
    {
        return Cache::get("fake-gateway:$reference") ?? abort(404);
    }
}
