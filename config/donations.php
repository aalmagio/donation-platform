<?php

use App\Crm\FakeCrm;
use App\Crm\MentorCrm;
use App\Gateways\FabrickGateway;
use App\Gateways\FakeGateway;
use App\Gateways\PayPalGateway;
use App\Gateways\SatispayGateway;

return [

    /*
    | Gateway per ogni metodo di pagamento. Ogni metodo ha UN solo gateway:
    | per le carte si sceglie quindi Fabrick oppure, in futuro, Stripe o Nexi.
    | Un metodo senza gateway non viene offerto ai donatori.
    */
    'methods' => [
        'card' => env('DONATIONS_CARD_GATEWAY'),
        'paypal' => env('DONATIONS_PAYPAL_GATEWAY'),
        'satispay' => env('DONATIONS_SATISPAY_GATEWAY'),
    ],

    // Gateway disponibili. Un nuovo gateway si registra qui.
    'gateways' => [
        'fake' => FakeGateway::class,
        'fabrick' => FabrickGateway::class,
        'paypal' => PayPalGateway::class,
        'satispay' => SatispayGateway::class,
    ],

    'fabrick' => [
        'sandbox' => (bool) env('FABRICK_SANDBOX', true),
        'shop_login' => env('FABRICK_SHOP_LOGIN'),
        'api_key' => env('FABRICK_API_KEY'),
        // true: carta nel modulo di donazione. false: il donatore va sulla pagina di Fabrick.
        'card_form' => (bool) env('FABRICK_CARD_FORM', true),
    ],

    // Indirizzi a cui la pagina di donazione può inviare i dati della carta.
    'card_form_hosts' => ['https://sandbox.gestpay.net', 'https://ecomms2s.sella.it'],

    'paypal' => [
        'sandbox' => (bool) env('PAYPAL_SANDBOX', true),
        'client_id' => env('PAYPAL_CLIENT_ID'),
        'client_secret' => env('PAYPAL_CLIENT_SECRET'),
    ],

    'satispay' => [
        'sandbox' => (bool) env('SATISPAY_SANDBOX', true),
        // Cartella delle credenziali create da `php artisan satispay:activate`.
        'credentials_path' => env('SATISPAY_CREDENTIALS_PATH', storage_path('app/private')),
    ],

    // Donazioni regolari: giorni di attesa prima di ripetere una rata non riuscita.
    // Finiti i tentativi, la donazione regolare va in pausa.
    'retry_days' => [3, 7],

    // CRM a cui inviare le donazioni riuscite. Vuoto = nessun invio.
    'crm' => env('DONATIONS_CRM'),

    'crms' => [
        'fake' => FakeCrm::class,
        'mentor' => MentorCrm::class,
    ],

    // I codici delle campagne stanno in campaigns.crm_codes, alla voce "mentor".
    'mentor' => [
        'url' => env('MENTOR_URL', 'https://dc.directchannel.it/ApiRest/v1/api/'),
        'user' => env('MENTOR_UTENTE'),
        'key' => env('MENTOR_CHIAVE'),
        // Codici dei metodi di pagamento: ogni installazione di Mentor ha i suoi.
        'methods' => [
            'card' => env('MENTOR_METODO_CARTA'),
            'card_recurring' => env('MENTOR_METODO_CARTA_REGOLARE'),
            'paypal' => env('MENTOR_METODO_PAYPAL'),
            'paypal_recurring' => env('MENTOR_METODO_PAYPAL_REGOLARE'),
            'satispay' => env('MENTOR_METODO_SATISPAY'),
            'satispay_recurring' => env('MENTOR_METODO_SATISPAY_REGOLARE'),
        ],
        // Codici dei consensi. Un consenso senza codice non viene inviato.
        'consents' => [
            'privacy' => env('MENTOR_CONSENSO_PRIVACY', 'G'),
            'newsletter' => env('MENTOR_CONSENSO_NEWSLETTER', 'E'),
        ],
        // Mentor non usa i codici ISO: "FR" sono le Isole Fær Øer, la Francia è "F".
        // Un paese che non è in elenco diventa "Estero generico".
        'countries' => [
            'IT' => 'I', 'AT' => 'A', 'BE' => 'B', 'BG' => 'BG', 'CA' => 'CDN', 'CH' => 'CH', 'CY' => 'CY', 'CZ' => 'CZ',
            'DE' => 'D', 'DK' => 'DK', 'EE' => 'EST', 'ES' => 'E', 'FI' => 'FIN', 'FR' => 'F', 'GB' => 'UK', 'GR' => 'GR',
            'HR' => 'HR', 'HU' => 'H', 'IE' => 'IRL', 'LT' => 'LT', 'LU' => 'L', 'LV' => 'LR', 'MC' => 'MC', 'MT' => 'M',
            'NL' => 'NL', 'NO' => 'N', 'PL' => 'PL', 'PT' => 'P', 'RO' => 'RO', 'SE' => 'S', 'SI' => 'SLO', 'SK' => 'SK',
            'SM' => 'RSM', 'US' => 'USA', 'VA' => 'SCV',
        ],
        'other_country' => 'EE',
    ],

    'currency' => 'EUR',

    // Importo massimo accettato, in centesimi.
    'max_amount' => (int) env('DONATIONS_MAX_AMOUNT', 1_000_000),

    // Consensi raccolti: true = obbligatorio per donare.
    'consents' => [
        'privacy' => true,
        'newsletter' => false,
    ],

    // Versione dell'informativa, salvata insieme a ogni consenso.
    'privacy_version' => env('DONATIONS_PRIVACY_VERSION', '1'),

    // Richieste di donazione ammesse al minuto per indirizzo IP.
    'rate_limit' => (int) env('DONATIONS_RATE_LIMIT', 10),
];
