# Contribuire

Segnalazioni e pull request sono benvenute, in italiano o in inglese.

## Prima di aprire una pull request

```bash
vendor/bin/pint     # sistema lo stile del codice
php artisan test    # i test usano SQLite in memoria, non serve un database
```

Gli stessi controlli partono su ogni pull request, anche su MySQL.

- Una pull request, un argomento. Per i cambiamenti grandi apri prima una issue.
- Ogni correzione o funzione nuova porta con sé un test.
- I nomi nel codice sono in inglese; commenti e documentazione possono essere in italiano.
- Se cambi una rotta dell'API aggiorna `docs/openapi.yaml`: un test controlla che ci siano tutte.

## Regole che non si toccano

- **Mai dati di carte** nel codice, nei log o nel database. Vanno dal browser del donatore al gateway, mai da questo server.
- **Mai credenziali** nel repository, nemmeno di prova. Vanno in `.env`.
- **Mai dati personali** nei log o nelle risposte pubbliche dell'API.
- **Importi in centesimi**, sempre interi.

## Aggiungere un gateway di pagamento

1. Crea una classe in `app/Gateways` che implementa `App\Contracts\PaymentGateway`.
   Se sa addebitare le rate successive implementa anche `SupportsRecurring`.
2. Registrala in `config/donations.php`, sotto `gateways`.
3. Scegli per quale metodo usarla, in `.env`: per esempio `DONATIONS_CARD_GATEWAY=stripe`.

`App\Gateways\FakeGateway` è l'esempio più semplice da cui partire.

## Aggiungere un CRM

1. Crea una classe in `app/Crm` che implementa `App\Contracts\CrmConnector`.
2. Registrala in `config/donations.php`, sotto `crms`, e sceglila con `DONATIONS_CRM`.

`push()` può essere chiamato due volte per la stessa donazione: cerca sempre prima di inserire.

## Problemi di sicurezza

Non aprire una issue pubblica. Usa *Security → Report a vulnerability* su GitHub.
