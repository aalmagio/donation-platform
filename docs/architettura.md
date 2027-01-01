# Architettura

Applicazione Laravel con un'API pubblica. Questo documento spiega le scelte; i dettagli sono nel codice.

## Dati

| Tabella | Contenuto |
|---|---|
| `campaigns` | Campagne: importi per frequenza, siti ammessi, codici del CRM |
| `donors` | Anagrafiche, persone o aziende |
| `consents` | Consensi dati o negati, con la versione dell'informativa |
| `recurring_plans` | Donazioni regolari: importo, frequenza, token cifrato, prossima rata |
| `donations` | Donazioni, singole o rate di una regolare |
| `payments` | Tentativi di pagamento presso i gateway |
| `refunds` | Rimborsi, anche parziali |
| `crm_syncs` | Stato dell'invio di ogni donazione al CRM |

Gli importi sono interi in centesimi. Negli URL si usa `public_id`, non l'id numerico.

## Scelte

**Un solo gateway per metodo.** `config/donations.php` associa a ogni metodo un gateway. Per le
carte si usa quindi Fabrick, oppure un'alternativa, mai due insieme. Una donazione regolare
ricorda il gateway con cui è nata, così cambiarlo non tocca quelle già attive.

**L'esito lo dice solo il gateway.** Il ritorno del donatore e le notifiche si possono falsificare.
Servono a sapere *quando* controllare; lo stato si chiede sempre al gateway con
`PaymentGateway::result()`. Un importo diverso da quello atteso blocca la conferma.

**Ogni donazione crea un nuovo donatore.** Il modulo è pubblico: se aggiornasse un'anagrafica
partendo dall'email, chiunque potrebbe modificare i dati di un altro. I doppioni li riconcilia il CRM.

**Il CRM sta in coda.** La donazione è valida appena il gateway la conferma. L'invio avviene dopo,
con otto tentativi distribuiti su circa un giorno. Se falliscono tutti, `crm_syncs.status` vale `failed`.

**La carta va dal browser al gateway.** Il modulo può chiedere i dati della carta, ma li invia
`public/js/card-form.js` direttamente al gateway. Anche il solo transito dal server imporrebbe un
ambiente certificato PCI DSS, pur senza salvare nulla. Per questo l'API rifiuta il campo `card`.

**Una rata non si addebita due volte.** La rata viene registrata, e la scadenza spostata, prima di
chiamare il gateway. Se la risposta si perde, il pagamento resta in sospeso e ogni ora
`donations:reconcile` ne chiede l'esito: non si riprova alla cieca. Dopo un fermo lungo si addebita
una rata sola.

**Una rata non riuscita si ripete dopo 3 giorni e poi dopo altri 7** (`donations.retry_days`), poi la donazione
regolare va in pausa. Ci va subito se la banca chiede al donatore di autenticarsi di nuovo. I guasti
del gateway non contano: si riprova il giorno dopo.

**Un rimborso dubbio resta in sospeso.** Finché l'esito non è certo l'importo conta come rimborsato,
così non si può restituire due volte. Lo ricontrolla `donations:reconcile`. Rimborsare una rata non
ferma la donazione regolare.

**API aperta a ogni sito.** L'API non usa cookie né sessioni, quindi può essere chiamata da
qualunque pagina. Il ritorno del donatore è invece limitato ai siti dichiarati dalla campagna, e le
richieste sono limitate per indirizzo IP. Dietro un proxy vanno configurati i *trusted proxies* di
Laravel, altrimenti tutti i donatori sembrano avere lo stesso IP.

## Cosa manca

- Riattivare una donazione regolare in pausa (passo 4)
- Controllo formale del codice fiscale
- Informativa sul salvataggio della carta nel modulo delle donazioni regolari: con il modulo nella
  pagina spetta a noi mostrarla prima dell'invio (passo 4)
- Invio dei rimborsi al CRM (passo 3)
- Connettore Mentor e comando per ripetere gli invii falliti (passo 3)
- Pagine di donazione, email e pannello di gestione (passo 4)
