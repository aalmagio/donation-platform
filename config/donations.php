<?php

use App\Crm\FakeCrm;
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
