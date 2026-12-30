# 11 — Newsletter

Newsletter gestita direttamente dalla piattaforma, da `/admin/newsletter`.
Obiettivo: **semplice per chi non è tecnico** (si scrive come una normale
email, anteprima, prova, invio), con una sezione "Dettagli tecnici" per lo
sviluppatore.

## Decisioni del titolare (12/2026)

- **Consenso esplicito (opt-in)**: casella facoltativa e NON spuntata di
  default al form `/richiedi-accesso` e nell'area personale `/account`.
  Unica eccezione, decisa dal titolare il 22/12/2026: i clienti registrati
  prima della newsletter che gli hanno già dato il consenso fuori dal sito
  (vedi § Clienti registrati prima della newsletter).
- **Nessun prezzo** nelle email: un'email esce dal login e può essere
  inoltrata (Regole d'oro 1 e 2). I prodotti in evidenza portano a
  `/vetrina?q=SKU`, che con l'accesso fatto rimanda al catalogo coi prezzi.
- **Solo clienti registrati** (tabella `users`, account attivi): niente
  liste importate, niente richieste di profilo non approvate.

## Consenso

Colonne su `users` (migrazione `0022_newsletter.sql`):

| Colonna | Significato |
|---|---|
| `newsletter_opt_in` | 1 = iscritto |
| `newsletter_opt_in_at` | quando ha dato il consenso (per le richieste di profilo: la data della richiesta) |
| `newsletter_opt_in_source` | da dove viene: `signup`, `account`, `link` (scelte del cliente), `admin` (dichiarato dal titolare); NULL = iscrizione precedente alla migrazione 0024 |
| `newsletter_opt_in_note` | solo per `admin`: come è stato raccolto il consenso |
| `newsletter_opt_out_at` | quando ha detto di no: disiscrizione, oppure casella vuota salvata in `/account`. Non riceve più l'invito e l'admin non può iscriverlo |
| `newsletter_invited_at` | quando ha ricevuto l'invito una tantum |
| `newsletter_token` | segreto casuale (32 hex) dei link nelle email, generato al primo invio |

Dove si cambia:

- **Form richiedi accesso**: `account_requests.newsletter_opt_in`, copiato
  sull'account all'approvazione.
- **`/account`**: box "Newsletter" → `POST /account/newsletter`.
- **Link nelle email** (senza login): `/newsletter/disiscrivi/{token}` e
  `/newsletter/iscriviti/{token}`. Il GET mostra solo una conferma e l'azione
  la fa il POST, così gli antivirus che aprono i link non cambiano nulla. Il POST di
  disiscrizione è anche quello "con un clic" dei client di posta
  (`List-Unsubscribe` + `List-Unsubscribe-Post`, RFC 8058, richiesto da
  Gmail/Yahoo per gli invii massivi). Per questo i due percorsi sono esclusi
  dal CSRF: li autentica il token. Pagine `noindex` e `Disallow: /newsletter`.

### Clienti registrati prima della newsletter

Dal riquadro "Iscrivi i clienti che ti hanno già dato il consenso" in
`/admin/newsletter` (`POST /admin/newsletter/iscrivi-registrati`). Non parte da
solo e non invia email: il titolare spunta i clienti e scrive **come** ha
raccolto il consenso (obbligatorio).

- Compaiono solo gli account attivi registrati prima della newsletter, cioè
  prima della data in cui è stata applicata la migrazione 0022 (tabella
  `migrations`). Per chi arriva dal form conta la data della richiesta.
- Mai chi è già iscritto, ha detto di no o ha già ricevuto l'invito.
- La ricerca (nome, azienda, email) nasconde le righe ma non cambia le spunte: chi è
  selezionato e nascosto viene iscritto lo stesso, con un avviso che dice quanti sono.
  "Seleziona/Deseleziona i trovati" agisce solo sulle righe visibili.
- Si registra quello che è: origine `admin`, data dell'operazione e nota. Non
  risulta una casella spuntata dal cliente né una data passata. In `/admin/clienti`
  si legge "consenso dichiarato il…", in `/account` il cliente legge che è stato
  iscritto da noi e può togliersi.

> ⚠ Dal 31/07/2026 fino alla pubblicazione della newsletter (22/12/2026) il form
> `/richiedi-accesso` diceva, in italiano e in inglese: "Usiamo questi dati solo
> per attivare il profilo e gestire i tuoi ordini. **Nessuna newsletter**, nessuna
> condivisione con terzi." La registrazione da sola non vale quindi come consenso:
> l'elenco segnala chi arriva dal form.

### Invito una tantum

Per i clienti registrati prima della newsletter: dal box in `/admin/newsletter`
parte un'email a testo fisso ("Vuoi ricevere le nostre novità?") con il bottone
**Sì** che porta a `/newsletter/iscriviti/{token}`. La ricevono solo gli account
attivi non iscritti, mai disiscritti e mai invitati, e la ricevono una volta sola
(`newsletter_invited_at`). È una campagna con `kind = 'invite'`.

> ⚠ Da verificare con chi cura la privacy policy: anche un'email che chiede
> il consenso può contare come comunicazione promozionale. Per clienti
> esistenti a cui si propongono prodotti analoghi di norma è ammessa (con
> possibilità di opporsi), ma è una decisione del titolare.

## Modelli

"Nuova newsletter" parte dalla scelta del modello (`/admin/newsletter/nuova`,
poi `?modello={chiave}`). Nei modelli pronti la grafica è fissa e si cambiano
solo i parametri; **Personalizzato** è il testo libero descritto sotto. Il
modello non si cambia dopo il primo salvataggio.

| Chiave | Per cosa | Parametri oltre a oggetto, titolo e messaggio |
|---|---|---|
| `anno-nuovo` | auguri di buon anno, con l'anno in grande | prodotti e date (chiusura, riapertura), facoltativi |
| `natale` | auguri | prodotti e date (ultime spedizioni, chiusura, riapertura), facoltativi |
| `pasqua` | auguri | come `natale` |
| `estate` | buone vacanze e chiusura estiva | come `natale` |
| `nuovi-arrivi` | novità, il primo prodotto in grande | prodotti (almeno 1) |
| `nuova-stagione` | cambio di stagione, foto grandi come un lookbook | prodotti (almeno 1) |
| `selezione` | proposte, impaginato da rivista | prodotti (almeno 1) |
| `di-nuovo-disponibili` | riassortimenti, elenco compatto | prodotti (almeno 1) |
| `ultimi-pezzi` | poche paia rimaste | prodotti (almeno 1), scadenza facoltativa |
| `black-friday` | selezione per il Black Friday; il modello non promette sconti, le condizioni le scrive l'admin | prodotti (almeno 1), scadenza facoltativa |
| `orari` | chiusure e spedizioni | almeno una data |
| `grazie` | ringraziamento, come una lettera | — |
| `personalizzato` | qualsiasi cosa | testo libero, prodotti, bottone |

- **Testi già pronti** in italiano e inglese (`newsletter_tpl.*` in `lang/`).
  I clienti EN ricevono l'inglese se ogni testo ce l'ha: scritto a mano, oppure
  quello pronto finché l'italiano non è stato cambiato. Se manca anche un solo
  testo ricevono **tutto** in italiano, mai un'email mezza e mezza.
- La pagina di scelta li divide in tre gruppi (`NewsletterTemplates::GROUPS`):
  auguri e ricorrenze, prodotti, avvisi e messaggi.
- `{anno}` nei testi dei modelli grafici (e il numero grande di `anno-nuovo`) è l'anno
  degli auguri al momento dell'invio: da luglio in poi quello che viene, prima
  quello in corso (`greetingYear`). Il modello vale quindi anche per gli anni dopo.
- Date nella lingua del cliente (`IntlDateFormatter`). Nessun prezzo.
- L'esempio di ogni modello è a `/admin/newsletter/modelli/{chiave}` (`?lingua=en`),
  coi prodotti più disponibili del catalogo.
- Email a tabelle con stili inline; il testo non sta mai dentro le immagini, così
  si legge anche a immagini bloccate. Il logo va su fondo scuro.
- **Stile del sito**: ogni modello usa i colori di `tailwind.config.js` (inchiostro,
  carta, ambra), i titoli in Archivo e i testi in Inter, la pillola ambra come
  bottone principale e la scheda prodotto del catalogo. I pezzi comuni sono in
  `templates/emails/newsletter/_parts.twig`: se cambia il sito si aggiornano lì.
- I caratteri arrivano da `/assets/fonts/` (con `Access-Control-Allow-Origin`,
  vedi `docker/nginx/default.conf`). Dove il programma di posta non li carica,
  come Gmail e Outlook, i titoli passano ad Arial Black o Arial.

**Aggiungere un modello**: una voce in `NewsletterTemplates`, il file
`templates/emails/newsletter/{chiave}.twig` (estende `_base.twig`), i testi in
`lang/it.php` e `lang/en.php`, la voce in `EmailTestService` (docs/12), la miniatura
`public/img/newsletter/modello-{chiave}.png` (600×750).

## Editor del modello Personalizzato

1. **Messaggio**: oggetto + testo. Il testo è testo semplice, convertito in
   HTML sicuro da `NewsletterService::formatBody()` (tutto il resto è escapato,
   niente HTML scritto a mano):
   - riga vuota → nuovo paragrafo; a capo singolo → `<br>`
   - `**parola**` → grassetto; `# Titolo` (blocco di una riga) → titoletto
   - blocco di righe che iniziano con `- ` → elenco puntato
   - `https://…` → link cliccabile; `{nome}` (o `{name}`) → nome del cliente
   Sopra la textarea ci sono i bottoni Grassetto / Titoletto / Elenco / Nome cliente.
2. **Prodotti in evidenza** (facoltativo, max 6): ricerca per nome/brand/SKU
   (`GET /admin/newsletter/prodotti?q=`, solo `sku, name, brand, image_url,
   total_quantity`); nell'email diventano schede con foto, brand, nome e link.
   Gli SKU non più attivi al momento dell'invio spariscono dall'email.
3. **Bottone** (facoltativo): scritta + link (percorso del sito come
   `/catalogo` oppure `https://…`; `javascript:` e `//host` rifiutati).
4. **Inglese** (facoltativo): oggetto + testo (+ scritta bottone). Vuoto =
   i clienti EN ricevono il testo italiano; testata e piè di pagina restano
   comunque nella lingua del cliente.

Una campagna si modifica solo da **bozza**. Dopo l'invio si può solo **duplicare**.

## Invio

`/admin/newsletter/{id}`, in tre passi: **Anteprima** (nuova scheda, HTML
esatto dell'email con un nome d'esempio e una CSP propria: stili inline, nessuno
script), **Prova** (vedi sotto), **Invia a N clienti**.

### Prova

`POST /admin/newsletter/{id}/prova`, campi `emails` e `locale` (IT/EN). Il
campo propone il primo indirizzo di `ADMIN_EMAIL` e accetta **più indirizzi
separati da virgola** (vanno bene anche punto e virgola e a capo):

- spazi e doppioni si tolgono da soli (maiuscole e minuscole non contano);
- nessun numero massimo di destinatari (decisione del titolare 12/2026). La
  prova parte subito, durante la richiesta, senza passare dalla coda;
- se un indirizzo non è valido **non parte nessuna email**: il
  messaggio dice quali correggere e il campo resta compilato;
- ognuno riceve **un'email separata**: gli indirizzi non sono visibili agli altri;
- se l'invio a un indirizzo fallisce gli altri partono lo stesso: il messaggio
  dice a chi non è arrivata e il campo ripropone solo quelli.

Oggetto con prefisso `[PROVA]`, nome d'esempio al posto di `{nome}`, link di
disiscrizione finto. Non conta come invio: niente righe in `newsletter_sends` e
la campagna resta in bozza.

### Invio a tutti

La ricevono **tutti gli iscritti**, senza un numero massimo:
`NEWSLETTER_PER_MINUTE` regola solo la velocità.

"Invia" fotografa i destinatari in `newsletter_sends` (una riga per cliente,
stato `pending`) e porta la campagna in `sending`. Il container **cron**
(`docker/cron/sync-loop.sh`) lancia ogni `NEWSLETTER_TICK` secondi (60)
`bin/send-newsletter.php`, che spedisce al massimo `NEWSLETTER_PER_MINUTE`
email (60) e poi:

- ricontrolla il consenso al momento dell'invio: chi si è disiscritto o è stato
  disattivato nel frattempo → `skipped`;
- per ogni riga: `pending → sending → sent | failed` (presa in carico atomica);
- campagna senza più righe in coda → `sent`.

Le righe rimaste `sending` dopo un crash o un riavvio del cron diventano
`failed` ("forse non è partita") invece di essere rispedite da sole: decide
l'admin con **Riprova** (rimette in coda solo le `failed`). **Ferma l'invio**
porta la campagna in `cancelled` e le `pending` in `skipped`.

La pagina si aggiorna da sola durante l'invio. In "Dettagli tecnici": ID,
contatori della coda e l'elenco dei destinatari falliti/saltati col motivo.
Log del cron: `logs/cron-newsletter.log`, che scrive solo quando c'è qualcosa da inviare.

`bin/deploy.sh` riavvia il container cron perché rilegga lo script del loop.

## Tabelle

- `newsletter_campaigns`: `kind` (newsletter | invite), `template` (chiave del
  modello) e `params` (JSON: titolo IT/EN e date; migrazione 0023), `status` (draft |
  sending | sent | cancelled), oggetti/testi IT ed EN, `product_skus` (uno per
  riga), bottone, `recipients_total`, `queued_at`, `finished_at`.
- `newsletter_sends`: `campaign_id`, `user_id`, `email`, `locale`, `status`
  (pending | sending | sent | failed | skipped), `error`, `sent_at`; unico
  (`campaign_id`, `user_id`).

## Configurazione

| Variabile | Default | |
|---|---|---|
| `NEWSLETTER_PER_MINUTE` | 60 | email massime per blocco; sotto il limite SES (sandbox 1/s) |
| `NEWSLETTER_TICK` | 60 | secondi tra i blocchi (container cron) |
| `MAIL_TRANSPORT` | — | `file` = email salvate in `var/mail` (solo sviluppo, ignorato in produzione) |

## Non in scope (v1)

Programmazione a data/ora, segmenti (paese, lingua), statistiche di apertura e
clic, immagini caricate a mano, editor visuale a blocchi, importazione di
contatti esterni.
