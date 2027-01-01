# Donation Platform

**[EN]** An open-source, white-label donation platform for non-profits, built with Laravel.
It is being rewritten: see [Status](#stato). Documentation is in Italian for now; issues and
pull requests in English are welcome.

---

Piattaforma di donazioni **open source e white label** per organizzazioni non profit.
Riceve donazioni singole e regolari da pagine proprie o da siti esterni, le fa pagare
tramite il gateway scelto e le invia al CRM.

È nata da un sistema sviluppato per una campagna di Emergency e poi adattato per Wineraising.

## Stato

La riscrittura è in corso: **non è ancora pronta per raccogliere donazioni vere**.

- [x] **1. Fondamenta:** modello dati, API, interfacce per gateway e CRM, test
- [ ] **2. Pagamenti:** Fabrick, PayPal e rimborsi, provati sugli ambienti di prova; Satispay, ancora da provare
- [x] **3. Mentor:** donatori, consensi, donazioni singole e regolari, rimborsi
- [ ] **4. Pagine di donazione e pannello di gestione**

Dopo la prima versione: Stripe e Nexi come alternative a Fabrick, poi CiviCRM e altri CRM.

Il codice precedente è in [`legacy/`](legacy/) come riferimento, e sparirà a riscrittura finita.
**Non installarlo:** i dati delle carte passano dal server, e le API di Mentor che usa non esistono più.

## Provarla in locale

Servono PHP 8.4.1 o successivo, Composer e MySQL 8.

```bash
git clone https://github.com/aalmagio/donation-platform.git
cd donation-platform
composer install
cp .env.example .env          # indica i dati del database
php artisan key:generate
php artisan migrate --seed    # crea le tabelle e la campagna "demo"
php artisan serve
```

In un altro terminale avvia la coda, che invia le donazioni al CRM:

```bash
php artisan queue:work
```

Apri <http://localhost:8000/dona/demo> e prova a donare: gateway e CRM sono finti, quindi non si
paga nulla.

Oppure usa direttamente l'API:

```bash
curl -X POST http://localhost:8000/api/v1/campaigns/demo/donations \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -d '{"amount": 2500, "frequency": "once", "method": "card",
       "donor": {"first_name": "Ada", "last_name": "Rossi", "email": "ada@example.org"},
       "consents": {"privacy": true}}'
```

Apri nel browser il `redirect_url` della risposta e scegli se pagare o rifiutare.

## La pagina di donazione

Ogni campagna attiva ha la sua pagina: `https://tuo-sito/dona/{campagna}`. Un link può proporre
frequenza e importo, per esempio `/dona/natale?frequency=month&amount=25`.

Nome, logo, colore, informativa e contatti si impostano in `.env` con le variabili `BRAND_…`; i
testi dei consensi sono in `config/branding.php`. Prima di andare online indica almeno
`BRAND_NAME`, `BRAND_PRIVACY_URL` e `BRAND_EMAIL`.

Nella pagina girano solo gli script della piattaforma, perché vi si scrivono i dati della carta.
Strumenti come Google Analytics vanno quindi sulle altre pagine del sito.

## Usare Fabrick per le carte

In `.env`:

```dotenv
DONATIONS_CARD_GATEWAY=fabrick
FABRICK_SANDBOX=true          # false solo per incassare davvero
FABRICK_SHOP_LOGIN=GESPAY00000
FABRICK_API_KEY=
```

Il donatore scrive la carta nel modulo di donazione, e il suo browser la invia direttamente a
Fabrick con [`public/js/card-form.js`](public/js/card-form.js): non passa mai dal server. La
pagina che ospita il modulo rientra però negli obblighi PCI DSS, di solito con il questionario
SAQ A-EP. Con `FABRICK_CARD_FORM=false` il donatore scrive la carta sulla pagina di Fabrick, e
di solito basta il SAQ A, molto più breve. Chiedi conferma alla tua banca.

Nel pannello di Fabrick controlla che:

- autorizzazione e incasso siano **contestuali**. Se sono separati, le donazioni risultano
  autorizzate ma i soldi non arrivano finché qualcuno non conferma ogni incasso;
- la **tokenizzazione** sia attiva, se accetti donazioni regolari;
- il **controllo degli ordini duplicati** ti vada bene. Se è attivo, chi ripete a breve una donazione
  dello stesso importo con la stessa carta trova una pagina di Fabrick che gli chiede conferma.

## Usare PayPal

Crea un'app nella dashboard per sviluppatori di PayPal e attiva il salvataggio dei metodi di
pagamento (*Vault*) se accetti donazioni regolari. Poi, in `.env`:

```dotenv
DONATIONS_PAYPAL_GATEWAY=paypal
PAYPAL_SANDBOX=true           # false solo per incassare davvero
PAYPAL_CLIENT_ID=
PAYPAL_CLIENT_SECRET=
```

Nella stessa app registra il webhook `https://tuo-sito/api/v1/webhooks/paypal` con gli eventi
`CHECKOUT.ORDER.APPROVED`, `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.DENIED` e
`VAULT.PAYMENT-TOKEN.CREATED`.

## Usare Satispay

In `.env`:

```dotenv
DONATIONS_SATISPAY_GATEWAY=satispay
SATISPAY_SANDBOX=true         # false solo per incassare davvero
```

Genera un codice di attivazione nella dashboard di Satispay, poi:

```bash
php artisan satispay:activate
```

Il comando crea le chiavi e le salva cifrate in `storage/app/private`. Conservane una copia insieme
ad `APP_KEY`, che serve per leggerle: il codice di attivazione vale una volta sola.

## Inviare le donazioni a Mentor

Prova e produzione hanno lo stesso indirizzo: **è l'utenza a decidere dove si scrive**. In `.env`
metti `DONATIONS_CRM=mentor`, le credenziali avute da Direct Channel (`MENTOR_UTENTE`,
`MENTOR_CHIAVE`) e i codici dei metodi di pagamento della tua installazione (`MENTOR_METODO_…`).

I codici della campagna stanno nel campo `crm_codes` della campagna:

```json
{"mentor": {"campaign": "CODICE", "recurring_campaign": "CODICE", "center": "601", "channel": "7"}}
```

Solo `campaign` è obbligatorio. Se `recurring_campaign` manca, le donazioni regolari usano `campaign`.

- Mentor riconosce chi ha già donato da nome, cognome ed email. In quel caso si aggiungono solo i
  consensi: gli altri dati restano com'erano.
- Si inviano i consensi dati, non quelli negati. Mentor non permette di cambiare da qui un "no" già
  registrato: se il donatore ci ripensa, va corretto in Mentor.
- I rimborsi fatti da qui vengono registrati sulla donazione.
- Le rate le addebita questa piattaforma. A Mentor non si invia il token della carta o del conto.

Se un invio fallisce anche dopo tutti i tentativi, correggi la causa e lancia
`php artisan donations:crm-retry`.

## Rate e pagamenti in sospeso

Le rate e il controllo dei pagamenti sospesi partono dallo scheduler di Laravel. Sul server
serve una riga di cron:

```
* * * * * cd /percorso/donation-platform && php artisan schedule:run >> /dev/null 2>&1
```

## Rimborsi

```bash
php artisan donations:refund ID_DONAZIONE          # tutto l'importo
php artisan donations:refund ID_DONAZIONE 500      # solo 5,00 €
```

## Come funziona

1. La pagina di donazione chiama l'API, che registra la donazione e apre il pagamento.
2. Il donatore paga sul sito del gateway, oppure scrive la carta nel modulo e il browser la invia
   al gateway. I dati della carta non toccano mai questo server.
3. Il gateway rimanda indietro il donatore e manda una notifica. In entrambi i casi
   l'esito viene chiesto al gateway, e l'importo confrontato con quello atteso.
4. Se è pagata, la donazione entra in coda per il CRM. Se il CRM è fermo l'invio si ripete,
   e la donazione resta valida.

Per approfondire: [architettura](docs/architettura.md) e [API](docs/openapi.yaml).

## Contribuire

Leggi [CONTRIBUTING.md](CONTRIBUTING.md).

## Licenza

[MIT](LICENSE)
