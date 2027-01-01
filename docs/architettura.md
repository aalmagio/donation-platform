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

**API aperta a ogni sito.** L'API non usa cookie né sessioni, quindi può essere chiamata da
qualunque pagina. Il ritorno del donatore è invece limitato ai siti dichiarati dalla campagna, e le
richieste sono limitate per indirizzo IP. Dietro un proxy vanno configurati i *trusted proxies* di
Laravel, altrimenti tutti i donatori sembrano avere lo stesso IP.

## Cosa manca

- Gateway veri, addebito delle rate successive, controllo dei pagamenti rimasti in sospeso, rimborsi (passo 2)
- Connettore Mentor e comando per ripetere gli invii falliti (passo 3)
- Pagine di donazione, email e pannello di gestione (passo 4)
