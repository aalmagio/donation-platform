@extends('layout')

@section('title', $campaign->name)

@push('scripts')
    <script src="{{ asset('js/card-form.js') }}" defer></script>
    <script src="{{ asset('js/donation-form.js') }}" defer></script>
@endpush

@php
    $frequencies = array_intersect_key(['once' => 'Una volta', 'month' => 'Ogni mese', 'year' => 'Ogni anno'], $data['amounts']);
    $methods = ['card' => 'Carta', 'paypal' => 'PayPal', 'satispay' => 'Satispay'];
    $euro = fn (int $cents) => number_format($cents / 100, $cents % 100 ? 2 : 0, ',', '.').' €';
@endphp

@section('content')
    <h1>{{ $campaign->name }}</h1>

    <noscript><p class="alert">Per donare da questa pagina serve JavaScript attivo nel browser.</p></noscript>

    @if ($data['methods'] === [])
        <p class="alert">Le donazioni non sono disponibili in questo momento.</p>
    @else
    <form id="donation" novalidate hidden
          data-endpoint="{{ route('donations.store', $campaign) }}"
          data-organization="{{ config('branding.name') }}"
          data-email="{{ config('branding.email') }}">

        <fieldset>
            <legend>Quanto vuoi donare?</legend>
            <div class="choices" @if (count($frequencies) < 2) hidden @endif>
                @foreach ($frequencies as $value => $label)
                    <label><input type="radio" name="frequency" value="{{ $value }}" @checked($loop->first)><span>{{ $label }}</span></label>
                @endforeach
            </div>
            @foreach ($frequencies as $frequency => $label)
                <div class="choices amounts" data-frequency="{{ $frequency }}" data-min="{{ $data['amounts'][$frequency]['min'] }}" role="group" aria-label="Importo" @unless ($loop->first) hidden @endunless>
                    @foreach ($data['amounts'][$frequency]['suggested'] ?? [] as $amount)
                        <label><input type="radio" name="amount_{{ $frequency }}" value="{{ $amount }}" @checked($loop->first)><span>{{ $euro($amount) }}</span></label>
                    @endforeach
                    <label><input type="radio" name="amount_{{ $frequency }}" value="other" @checked(empty($data['amounts'][$frequency]['suggested']))><span>Altro</span></label>
                </div>
            @endforeach
            <div class="field" id="other-amount" hidden>
                <label for="amount">Importo in euro</label>
                <input id="amount" inputmode="decimal" autocomplete="off" aria-describedby="amount-error">
                <p class="error" id="amount-error"></p>
            </div>
        </fieldset>

        <fieldset>
            <legend>I tuoi dati</legend>
            <div class="choices">
                <label><input type="radio" name="type" value="person" checked><span>Persona</span></label>
                <label><input type="radio" name="type" value="company"><span>Azienda o ente</span></label>
            </div>
            <div class="row person">
                <x-field name="first_name" label="Nome" autocomplete="given-name" maxlength="100" required />
                <x-field name="last_name" label="Cognome" autocomplete="family-name" maxlength="100" required />
            </div>
            <div class="company" hidden>
                <x-field name="company_name" label="Ragione sociale" autocomplete="organization" maxlength="255" required />
            </div>
            <div class="row">
                <x-field name="email" label="Email" type="email" autocomplete="email" maxlength="255" required />
                <x-field name="phone" label="Telefono (facoltativo)" type="tel" autocomplete="tel" maxlength="32" />
            </div>
            <details>
                <summary>Aggiungi i dati per la ricevuta fiscale (facoltativo)</summary>
                <div class="row">
                    <x-field name="tax_code" label="Codice fiscale" autocomplete="off" maxlength="16" autocapitalize="characters" />
                    <x-field name="address" label="Indirizzo" autocomplete="street-address" maxlength="255" />
                </div>
                <div class="row three">
                    <x-field name="postal_code" label="CAP" autocomplete="postal-code" maxlength="16" />
                    <x-field name="city" label="Città" autocomplete="address-level2" maxlength="100" />
                    <x-field name="province" label="Provincia" autocomplete="address-level1" maxlength="100" />
                </div>
            </details>
        </fieldset>

        <fieldset>
            <legend>Come vuoi pagare?</legend>
            <div class="choices" id="methods">
                @foreach ($data['methods'] as $method)
                    <label><input type="radio" name="method" value="{{ $method['method'] }}" data-recurring="{{ $method['recurring'] ? 1 : 0 }}" @checked($loop->first)><span>{{ $methods[$method['method']] }}</span></label>
                @endforeach
            </div>
            <p class="error" id="method-error"></p>

            {{-- Senza "name": i dati della carta vanno dal browser al gateway, mai al nostro server. --}}
            @if ($cardForm)
            <div id="card" hidden>
                <div class="field">
                    <label for="card-holder">Titolare della carta</label>
                    <input id="card-holder" autocomplete="cc-name" maxlength="100">
                    <p class="error"></p>
                </div>
                <div class="field">
                    <label for="card-number">Numero della carta</label>
                    <input id="card-number" inputmode="numeric" autocomplete="cc-number" maxlength="23">
                    <p class="error"></p>
                </div>
                <div class="row">
                    <div class="field">
                        <label for="card-expiry">Scadenza (MM/AA)</label>
                        <input id="card-expiry" inputmode="numeric" autocomplete="cc-exp" maxlength="7" placeholder="MM/AA">
                        <p class="error"></p>
                    </div>
                    <div class="field">
                        <label for="card-cvv">Codice di sicurezza</label>
                        <input id="card-cvv" inputmode="numeric" autocomplete="cc-csc" maxlength="4">
                        <p class="error"></p>
                    </div>
                </div>
            </div>
            @endif
        </fieldset>

        <p class="notice" id="recurring-notice" hidden></p>

        <div class="consents">
            @foreach ($data['consents'] as $consent)
                <label>
                    <input type="checkbox" name="consent" value="{{ $consent['purpose'] }}" @if ($consent['required']) required @endif>
                    <span>{{ config('branding.consents')[$consent['purpose']] ?? $consent['purpose'] }}@if ($consent['purpose'] === 'privacy' && config('branding.privacy_url')) (<a href="{{ config('branding.privacy_url') }}" target="_blank" rel="noopener">leggila</a>)@endif{{ $consent['required'] ? '' : ' (facoltativo)' }}</span>
                </label>
            @endforeach
            <p class="error" id="consent-error"></p>
        </div>

        <p class="alert" id="form-error" role="alert" hidden></p>
        <button type="submit">Dona</button>
    </form>
    @endif
@endsection
