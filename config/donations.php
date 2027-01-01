<?php

use App\Crm\FakeCrm;
use App\Gateways\FakeGateway;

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
    ],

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
