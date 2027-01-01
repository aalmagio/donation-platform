<?php

// L'aspetto delle pagine pubbliche. Si cambia da .env, senza toccare il codice.
return [
    'name' => env('BRAND_NAME', env('APP_NAME', 'La tua organizzazione')),

    // Immagine in public/ (es. "images/logo.svg") o indirizzo https completo. Vuoto = solo il nome.
    'logo' => env('BRAND_LOGO'),

    // Colore dei pulsanti, in esadecimale. Il testo sopra è bianco: serve un colore abbastanza scuro.
    'color' => env('BRAND_COLOR', '#0b5f59'),

    'privacy_url' => env('BRAND_PRIVACY_URL'),
    'email' => env('BRAND_EMAIL'),

    // Riga in fondo alla pagina, es. ragione sociale e codice fiscale.
    'legal' => env('BRAND_LEGAL'),

    // Testi dei consensi elencati in donations.consents.
    'consents' => [
        'privacy' => 'Ho letto l\'informativa sulla privacy',
        'newsletter' => 'Voglio ricevere aggiornamenti via email',
    ],
];
