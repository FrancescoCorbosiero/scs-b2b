# 06 — Pagine e funzionalità

Il **sito pubblico** (`/`, `/spedizioni`, `/come-ordinare`, `/richiedi-accesso`)
è accessibile senza login ed è l'unica parte indicizzabile. Senza login si
apre anche la **vetrina** `/vetrina`: lo stesso catalogo SENZA prezzi,
`noindex` (vedi § /vetrina). Tutto il resto (catalogo con i prezzi, carrello,
area personale, admin) richiede la sessione catalogo attiva ed è `noindex`
(vedi `public/robots.txt` e docs/07).
UI multi-lingua **IT/EN** (default italiano): stringhe in `lang/it.php` +
`lang/en.php`, switcher in header, preferenza in sessione. Mobile-first: i
clienti usano molto lo smartphone. Nav con: Catalogo, Carrello (con badge
conteggio pezzi), Contatti, **selettore paese di residenza** (default IT,
determina il VAT alla richiesta d'ordine), selettore lingua, logout.
Ovunque i prezzi sono **VAT esclusa**, con dicitura esplicita (banner
catalogo + footer).

**Convenzione righe cliccabili**: ovunque un record abbia una pagina di
dettaglio, si apre cliccando **l'intera riga/scheda**, non solo il link `#id`.
Il pattern è `data-row-link="<url>"` sul `<tr>` (gestito in `assets/js/app.js`;
`data-row-link-target="_blank"` per aprire in nuova scheda), più:
riga evidenziata in hover/focus, colonna finale "Apri ›" come affordance e il
link vero nella prima cella per tastiera e no-JS. Click su link, bottoni o
campi interni alla riga continuano a fare la loro azione; ctrl/cmd/tasto
centrale aprono in una nuova scheda come su un link normale.

## Sito pubblico (senza login, indicizzabile)

Pagine di presentazione servite da `PageController` con header/footer dedicati
(layout `public_page`), meta description + Open Graph e `robots: index, follow`.
**Non mostrano mai prezzi o prodotti del feed**: solo informazioni commerciali
(i brand sono nomi, che aprono la vetrina già filtrata). I prodotti si
vedono nella vetrina, mai su queste pagine indicizzabili.

- **`/` — home**: hero con claim e CTA (**"Sfoglia il catalogo"** → vetrina
  come azione principale, poi "Richiedi accesso" e "Come funziona"), accanto
  un **mockup illustrativo** di scheda catalogo (sneaker disegnata in
  `pages/_sneaker.twig`, sostituibile con una foto in `public/img/custom/mockup-shoe.png`, taglie d'esempio, prezzo "visibile dopo l'accesso":
  nessun dato del feed), numeri chiave animati (modelli, brand, giorni di
  consegna, paesi), **nastro brand** che scorre (ognuno apre
  `/vetrina?brand=…`, più "Tutto il catalogo"), fascia "Catalogo aperto"
  con il bottone per la vetrina, griglia "bento" dei sei motivi con
  mini-illustrazioni (barre stock, selettore taglie EU/US, rotte di
  spedizione, bonifico, pro-forma), timeline dei 5 passi, blocco spedizioni
  con **"Cosa cambia in base al paese"** (selettore Alpine: consegna,
  soglia di spedizione e regime IVA — IT `domestic`, UE `reverse_charge`,
  UK/CH `export`, come `VatService` con partita IVA obbligatoria), FAQ a
  fisarmonica (`<details>`, stesse risposte di `/come-ordinare`), CTA
  finale e, su mobile, barra fissa "Sfoglia / Richiedi accesso" dopo la
  hero. La vetrina è anche la prima voce del menu pubblico ("Catalogo", su
  desktop e mobile) e del footer; per chi ha già l'accesso gli stessi link
  portano a `/catalogo` (e la barra mobile non compare).
- **`/come-ordinare`**: i 5 passi in timeline (registrazione → richiesta
  d'ordine → bonifico → conferma → ricezione), ognuno con testo, due punti
  chiave e icona; comparsa animata allo scroll. In fondo nota sui tempi e FAQ
  a fisarmonica (Alpine).
- **`/spedizioni`**: tempi (`SHIPPING_DAYS_MIN`–`SHIPPING_DAYS_MAX`, default
  4–5 giorni lavorativi), tabella costi (gratis da `FREE_SHIPPING_MIN_ITEMS`
  paia, altrimenti `SHIPPING_FEE`), copertura UE-27 + UK/CH, cosa succede dopo
  la conferma e dettagli operativi.
- **`/richiedi-accesso`**: modulo di richiesta profilo (vedi sotto).

Le pagine leggono i valori reali da `ShippingService` e `MIN_ORDER_ITEMS`:
cambiando `.env` cambia anche il testo pubblico, senza copia da riallineare.

**Immagini** (`App\Support\Images`, disponibili nei template come `images.*`):
sfondi delle intestazioni scure, texture della fascia brand, blocchi CTA
illustrati e mappa della rete di consegna. Di serie sono illustrazioni SVG in
`public/img/`; per passare a **foto reali** basta metterle in
`public/img/custom/` con lo stesso nome (`hero.jpg`, `cta.jpg`, `network.jpg`,
`pattern.png`) — vengono usate automaticamente, con cache-busting sul
timestamp del file e nessuna modifica ai template (istruzioni in
`public/img/custom/README.md`). Gli sfondi sono `<img>` posizionati, non
`background-image`: la CSP vieta gli style inline. Mai usare foto dei prodotti
del feed su queste pagine: sono indicizzabili.

**Stile del sito pubblico**: header e sezioni scure in nero "ink", fondo
"paper" per le chiare, titoli in Archivo largo (classe `scs-display`, e tutti
gli `h1`/`h2` sotto `body.scs-public`), testo in Inter. I font sono
self-hosted (pacchetti `@fontsource-variable/*`, copiati in
`public/assets/fonts/` da `scripts/copy-js.mjs` durante `npm run build`):
la CSP non ammette CDN. Gli effetti (grana, griglia, nastro, spotlight,
contatori) sono classi in `assets/css/app.css` e poche righe in `app.js`;
con `prefers-reduced-motion` restano tutti fermi.

## /vetrina — catalogo pubblico senza prezzi

Lo **stesso catalogo** di `/catalogo` (stessi template, stessi filtri, stessa
scheda rapida, stesse sezioni), aperto a chiunque senza login, ma **senza
alcun prezzo**. Header e footer sono quelli del sito pubblico. Serve a far
vedere ai potenziali rivenditori modelli, taglie e disponibilità reali prima
di chiedere l'accesso.

- **Nessun prezzo arriva al client**: `CatalogController` toglie i prezzi dai
  DATI prima del rendering (`price_from` delle card, `price` e `barcode`
  delle taglie nel JSON della scheda rapida e nei frammenti "Carica altri"),
  non solo dal markup. Niente export Excel, niente carrello.
- **Filtri e ordinamenti per prezzo ignorati lato server** (`prezzo_min`,
  `prezzo_max`, `ordina=prezzo_*`): una query string costruita a mano non
  permette di risalire ai prezzi per bisezione. Il pannello filtri non ha la
  sezione prezzo e il menu ordinamento non ha le voci per prezzo.
- Al posto del prezzo la card mostra "Riservato ai rivenditori" e il bottone
  "Vedi taglie" apre la scheda rapida con taglie e disponibilità; un banner
  e la scheda invitano a "Richiedi accesso" o "Accedi per i prezzi". Senza
  JS il bottone porta a `/richiedi-accesso`.
- Chi ha già la sessione catalogo viene rediretto a `/catalogo` con gli
  stessi filtri.
- `noindex` (meta robots) e `Disallow: /vetrina` in `robots.txt`: mostra i
  prodotti del feed, quindi resta fuori dai motori di ricerca come il resto
  del catalogo.
- Le preferenze taglie EU/US e densità griglia (`POST /taglie`, `/griglia`)
  sono pubbliche: solo sessione, con CSRF.

## /richiedi-accesso — profilazione self-service

Il cliente chiede l'attivazione inviando **dati aziendali** (ragione sociale,
P.IVA, indirizzo completo, paese) e **referente** (nome, email, telefono):
sono gli stessi dati che poi precompilano checkout, ricevuta e ordine dropship
GoldenSneakers, così non vanno richiesti a ogni ordine.

Difese: CSRF, honeypot, rate limit 3 richieste/ora per IP, blocco dei doppioni
(email già cliente → invito ad accedere; richiesta già in coda → nessun nuovo
record). La richiesta finisce in `account_requests` con stato `pending`; parte
un'email all'admin (italiano, con tutti i dati) e una conferma di ricezione al
cliente nel suo locale (nessun link riservato).

**Coda admin** (`/admin/richieste-profilo`, badge nella nav e scheda in
dashboard): **Approva** crea l'account con i dati della richiesta — indirizzo
incluso — e invia l'invito per impostare la password (`UserService`), oppure
**Rifiuta** archivia senza creare nulla. Entrambe le azioni sono one-shot: una
richiesta già gestita non si riapre.

Il form ha anche la casella **newsletter** (facoltativa, NON spuntata): il
consenso passa all'account all'approvazione, con la data della richiesta
(docs/11).

## /login
Login con **account personale** (email + password) e, finché
`GUEST_LOGIN_ENABLED=1`, modalità ospite con la password condivisa
(toggle nella stessa pagina). "Password dimenticata?" → `/password-dimenticata`
(risposta neutra). Rate limited (vedi 07). Gli account si creano solo da
`/admin/clienti` con invito via email (link monouso 72h per impostare la
password su `/account/imposta-password`).

## /account (area personale — richiede account, non ospite)
- **Profilo**: nome, azienda, telefono, indirizzo, paese, P.IVA, lingua
  (email modificabile solo dall'admin) → precompila il checkout; al login le
  preferenze paese/lingua del profilo diventano quelle della sessione.
- **Cambio password** (con verifica dell'attuale).
- **Newsletter**: casella per iscriversi/disiscriversi (docs/11).
- **/account/ordini**: richieste con stato e totali; **ricevuta pro-forma PDF**
  scaricabile per gli ordini confermati (ownership verificata per user_id o
  email; mai offer_price).

## /catalogo

**Sezioni**: i prodotti del feed e i **prodotti propri** (importati da
`/admin/prodotti-propri`) non si mescolano. Quando esiste almeno un prodotto
proprio attivo, sopra la griglia compaiono due schede: **"Catalogo"** (il
feed) e **"Disponibili in sede"** (`?sezione=sede`). Filtri, conteggi dei
brand/taglie/categorie, ricerca, paginazione ed export lavorano dentro la
sezione scelta; senza prodotti propri la scheda non esiste e il catalogo è
quello di sempre. Carrello e richiesta d'ordine accettano entrambi: le righe
dei prodotti propri restano fuori dall'ordine a GoldenSneakers (docs/09) e
sono marcate "In sede" lato admin.

Grid di card prodotto (`catalog/_card.twig`, riusata dal frammento
`_cards.twig`). Ogni card:
- immagine (lazy, fallback placeholder, zoom in hover) con badge "Recommended"
  e **pillola disponibilità** colorata (alta/media/bassa + pezzi totali)
- SKU con pulsante copia-negli-appunti, nome su 2 righe, brand cliccabile
- strip delle **taglie in stock** (`42·11`), nel sistema taglie attivo (EU default)
- prezzo "a partire da X €" (min tra le taglie, netto di listino, VAT esclusa)
- CTA **"Scegli taglie"** → apre la scheda rapida; senza JS resta il POST
  `/carrello/aggiungi` che porta al carrello

**Scheda rapida (quick view)** — `catalog/_quickview.twig`: si apre dalla card
(immagine o CTA) e mostra tutte le taglie con stock, prezzo netto per taglia e
uno stepper quantità. Il totale pezzi/importo si aggiorna live; "Aggiungi al
carrello" scrive le quantità nel carrello di sessione via `/carrello/aggiorna`
(una chiamata per taglia), aggiorna il badge e mostra un toast — senza mai
lasciare il catalogo. `Esc` o clic fuori chiudono. Dati esposti: SOLO stock e
prezzi netti (mai offer_price).

**Prodotti esauriti**: il fornitore tiene a feed anche ciò che ha finito
(docs/03), quindi il catalogo può contenere prodotti a stock 0. Non vengono
nascosti ma **marcati**: badge `ESAURITO`, immagine sbiadita, niente prezzo
"a partire da" e niente bottone d'ordine (nemmeno la scheda rapida si apre),
sempre **in fondo alla griglia** qualunque sia l'ordinamento, ed **esclusi
dall'export Excel** — che è il listino di ciò che si può ordinare, quindi
salta anche le singole taglie a quantità 0. L'interruttore "Solo disponibili"
li toglie del tutto dalla vista.

**IVA addebitata in base al paese** (`VAT_ON_ORDER=1`, scelta del titolare da
dicembre 2026, docs/04): il riepilogo carrello e il form ordine mostrano la riga
IVA del paese di residenza (22% Italia, reverse charge 0% con P.IVA UE, export
0% extra-UE) e il "Totale da bonificare (IVA inclusa)". Nel carrello è una
stima sul paese scelto in header; il form la ricalcola su paese + P.IVA e il
server resta l'unica verità. I testi del percorso — banner catalogo, footer,
hint del paese in header, hint P.IVA, home e `/come-ordinare` — hanno una
variante `*_charged` in `lang/` scelta da `vat_charged`; con `VAT_ON_ORDER=0`
tornano i testi "nessuna IVA aggiunta, si bonifica il netto".

**Azzera / Ripristina** (`components/_reset.twig` + `assets/js/app.js`): due
componenti riusabili presenti dove si seleziona o si configura qualcosa.
- lato client, un contenitore `data-reset-group` raccoglie i campi: `Azzera`
  li svuota, `Ripristina` li riporta al loro `data-default`. Con
  `data-reset-submit` il form parte subito (usato da ogni sezione del pannello
  filtri del catalogo, che così si azzera senza toccare gli altri filtri);
- lato server, per i dati salvati a DB, i bottoni sono piccoli form POST (quindi
  funzionano anche senza JS): in `/admin/margini` azzerano o ripristinano le
  regole margine (set di partenza, migrazione 0006), il margine di default e le
  aliquote VAT (tutte o per singolo paese).

**Pannello filtri** (`catalog/_filters.twig`): un unico blocco DOM che su
desktop è un rail sticky e su mobile un drawer a scorrimento. I campi sono
legati al form GET `#catalog-filters` con l'attributo `form=`, così lo stato
resta interamente nella query string (URL condivisibili) senza annidare form:
- **Brand** con conteggi, stato attivo e ricerca client-side
- **Categoria taglia**: Normali (adulti) / GS (ragazzi) / PS (bambini), con
  conteggio prodotti; selezione multipla (OR). La categoria è dedotta a sync
  dal feed (vedi docs/03 § Categoria di taglia) e finisce anche come badge
  sulla card e come colonna dell'export
- **Taglie** (faccette con conteggio prodotti, solo taglie con stock): il
  prodotto passa se ha stock in almeno una delle taglie scelte
- **Prezzo** min–max (sul prezzo netto di listino)
- **Disponibilità**: Tutte / Alta / Media / Bassa — soglie da `.env`
  (`AVAILABILITY_HIGH_MIN=60`, `AVAILABILITY_LOW_MAX=20` sul totale pezzi)
- Interruttori **Recommended** e **Solo disponibili**

Toolbar sticky sopra la griglia: ricerca per nome/SKU (debounce 300ms, scorciatoia
`/`), ordinamento (rilevanza/nome, prezzo ↑↓, disponibilità ↓; la rilevanza,
default all'atterraggio, mette prima la disponibilità alta, poi media, poi bassa,
e dentro ogni fascia i consigliati), toggle taglie
**EU/US** e densità griglia **grande/media/compatta** (entrambi persistono in
sessione), più i **chip dei filtri attivi**: ognuno si rimuove da solo con la
sua × e c'è "Azzera filtri".

Ogni cambio filtro invia il form (barra di avanzamento + griglia in dissolvenza
come feedback) e ripulisce l'URL dai parametri vuoti o di default. Senza JS
resta il bottone "Applica" (in `<noscript>`).

Altro:
- **Paginazione**: `PRODUCTS_PER_PAGE` (24/pagina). Con JS diventa "Carica altri
  prodotti" — il client chiede `?...&fragment=1&page=N` (solo le card) e le
  accoda, proseguendo poi in automatico allo scroll; senza JS restano i link
  Precedente/Successiva.
- Animazioni: comparsa a cascata delle card, hover con sollevamento e zoom
  immagine, transizioni della scheda rapida, toast, "torna su". Tutto disattivato
  con `prefers-reduced-motion` (vedi `assets/css/app.css`; niente style inline,
  la CSP vieta `style-src 'unsafe-inline'`).
- **Export Excel** del risultato filtrato: SKU, nome, brand, taglia EU, taglia US,
  barcode, qty, prezzo netto (colonna marcata "VAT esclusa"). MAI offer_price.

## /carrello

Per ogni prodotto nel carrello: thumbnail, SKU, nome, "Remove", e la **tabella taglie**:

| | 41.5 | 42 | 42.5 | … |
|---|---|---|---|---|
| PREZZO | 105 | 105 | … | |
| STOCK | 5 | 18 | … | (rosso se ≤ 5) |
| ORDINA | [input] | [input] | … | |

- Input numerici con `max` = stock; validazione client E server (lo stock può essere
  cambiato da un sync: alla submission ricontrollare e segnalare le righe ridotte).
- Per prodotto: "Prendi tutto" (qty = stock su ogni taglia), "Svuota", subtotale.
- Riepilogo laterale (sticky): pezzi totali, **totale netto (VAT esclusa)**,
  **spedizione**, VAT stimata e totale, con nota sul paese e avviso "Ordine
  minimo: 5 pezzi" (`MIN_ORDER_ITEMS=5`) con CTA disabilitata sotto soglia.
- **Spedizione**: gratuita da `FREE_SHIPPING_MIN_ITEMS=7` paia in su, altrimenti
  forfait `SHIPPING_FEE=10.00` (netto, VAT esclusa). Il riquadro mostra la regola
  e quanti paia mancano al gratis; l'importo si aggiorna con le quantità (JS) ma
  il calcolo autoritativo è server-side (`ShippingService`). Essendo spesa
  accessoria alla cessione, entra nell'imponibile VAT insieme alla merce.
- Persistenza: sessione server-side; sopravvive a refresh e navigazione.

## /richiesta-ordine (dal carrello) — ciclo di vita a stati

Form: nome*, azienda, email*, telefono*, **indirizzo di spedizione***
(via/civico, città, CAP), **paese di residenza*** (precompilato dal selettore
in header), **partita IVA** (facoltativa), note. Honeypot + CSRF + rate limit
(max 3 invii/ora per sessione/IP). Il riepilogo mostra un'anteprima live di
imponibile / **spedizione** / VAT / totale che reagisce a paese e P.IVA (JS, dati pubblici);
il calcolo autoritativo resta server-side (`VatService`, docs/04). Un banner
esplicita che il pagamento avviene SOLO via bonifico e che **l'ordine viene
confermato all'arrivo del pagamento**, con modal "Come funziona" (coordinate
bancarie da `BANK_*` in `.env`).

**Stati**: `pending` (in attesa di pagamento) → `confirmed` / `cancelled`.

**Finestra di ripensamento**: al submit un countdown di 15 secondi con
bottone "Annulla" trattiene l'invio REALE (niente email né ordine automatico
al fornitore finché non scade); senza JavaScript l'invio è diretto.

All'invio (stato `pending`), in quest'ordine:
1. Rivalidare carrello vs stock corrente; risolvere il VAT per paese/P.IVA;
   salvare `order_requests` (snapshot completo + imponibile/VAT/totale +
   indirizzo). NIENTE numero ricevuta a questo stadio.
2. **Ordine automatico GoldenSneakers** (se `AUTO_DROPSHIP_ON_REQUEST=1`):
   crea subito l'ordine presso il fornitore con l'API ordini
   (`POST /api/orders/create/`) e l'indirizzo del cliente, per bloccare lo
   stock prima che arrivi il bonifico (vedi docs/09 § Ordine automatico; in
   `DROPSHIP_MODE=simulation` nessun ordine parte). Le righe di prodotti
   propri restano fuori. L'esito è riportato nell'email admin; un fallimento
   non blocca mai la richiesta.
3. Email admin a `ADMIN_EMAIL`, sempre in italiano: tabella completa (righe
   "IN SEDE" evidenziate), paese, P.IVA, indirizzo, esito dell'ordine
   GoldenSneakers (numero; totale e spedizione del fornitore solo con
   `ADMIN_EMAIL_SHOW_COST=1`), promemoria "conferma alla ricezione del
   pagamento"; se `ADMIN_EMAIL_SHOW_COST=1` anche costo e margine.
4. Email al cliente nella sua lingua (IT/EN): riepilogo + **istruzioni di
   pagamento** (coordinate, importo, causale "Richiesta ordine #id") con
   l'avviso esplicito che l'ordine si conferma alla ricezione del pagamento.
   Nessun allegato.
5. Svuotare il carrello → pagina di conferma con recapiti.

**Conferma admin** (`POST /admin/richieste/{id}/conferma`, dopo verifica
dell'accredito): stato `confirmed`, assegnazione del numero ricevuta
(PF-<anno>-<NNNN>, serie condivisa con le pro-forma manuali di
`/admin/proforma`) e **email di conferma al cliente con la ricevuta pro-forma
PDF in allegato** (dompdf; scaricabile anche da /admin). Con l'IVA non
addebitata la ricevuta porta la **Nota IVA** col totale che la richiesta
avrebbe con l'IVA di legge, solo indicativo (docs/04). **Annulla**
(`/annulla`): stato `cancelled`, nessuna email.

**Riallineamento admin** (`/admin/richieste/{id}/modifica`, solo `pending`):
se lo stock cambia durante l'attesa del bonifico, l'admin corregge le
quantità riga per riga (0 = rimuovi; stock corrente mostrato a fianco, righe
oltre stock evidenziate) e applica gli **sconti** che vuole, di riga e sul
totale merce (docs/04 § Sconti), con totale e margine dal vivo; prezzi unitari
quotati invariati, totali, spedizione
(la soglia gratis vale sui nuovi pezzi) e VAT ricalcolati; con la spunta
"rinotifica" il cliente riceve le istruzioni di
pagamento AGGIORNATE. Poi conferma/annulla come sempre. Con l'ordine
automatico attivo il caso è raro (lo stock è bloccato subito): è la rete di
sicurezza.

Un fallimento SMTP NON deve perdere la richiesta né la conferma (già a DB,
flag `email_*_sent=0` / flash admin, log dell'errore).

## /contatti

Recapiti da config (valori in `01-overview.md`): email, telefono, WhatsApp
(`wa.me`), sede, P.IVA, link al sito principale. Card semplici + bottoni azione
(mailto, tel, WhatsApp). Sezione **Pagamenti — Bonifico bancario** con le
coordinate da `BANK_*` (con `BANK_IBAN` vuoto: invito a contattarci).

## /admin (password dedicata `ADMIN_PASSWORD_HASH`)

Minimale, server-rendered (sempre in italiano):
- **/admin/clienti — gestione account**: lista con **indirizzo di spedizione** e
  telefono in primo piano, stato (attivo / invito in
  attesa / disattivato), ultimo accesso e conteggio ordini. "Copia" mette negli
  appunti azienda, referente, indirizzo e telefono su più righe; "Modifica"
  corregge via, CAP, città e telefono (non il paese, che decide l'IVA). Se il
  profilo non ha un indirizzo completo si mostra quello dell'ultima richiesta,
  segnalato; il filtro "Senza indirizzo" elenca gli account attivi che non ne
  hanno nessuno. La ricerca copre anche via, città, CAP e telefono
  (`App\Service\ShippingAddress`). Creazione (indirizzo facoltativo) con
  invio automatico dell'invito nella lingua del cliente; reinvio invito o
  reset; **sconto fisso** in percentuale (docs/04 § Sconti); disattivazione immediata (le sessioni attive decadono); **export
  Excel** (`/admin/clienti/export.xlsx`) di tutti gli account con anagrafica,
  P.IVA, indirizzo, paese/lingua, stato, date e conteggio richieste (mai
  hash password o token).
- Elenco richieste d'ordine (stato del ciclo con badge e filtro, data, cliente,
  paese/regime VAT, numero ricevuta, pezzi, imponibile, stato invio email) con
  paginazione; dashboard con contatore "in attesa di pagamento"; dettaglio con
  snapshot, riquadro **«Spedire a»** in testa (destinatario finale se è una
  consegna al cliente del rivenditore) con "Copia", totali imponibile/VAT/lordo, costo
  fornitore, margine, **bottoni Conferma (pagamento ricevuto) / Annulla** e
  **download della ricevuta pro-forma PDF**.
- **/admin/proforma — Pro-forma manuali** (decisioni del titolare del
  03/10/2026): ricevute pro-forma create a mano, fuori dalle richieste
  d'ordine (vendite in sede, accordi al telefono, preventivi da pagare).
  - **Numero dalla stessa serie** delle ricevute degli ordini (PF-<anno>-<NNNN>,
    `receipt_counters`), assegnato alla creazione nella stessa transazione
    dell'inserimento (un errore non consuma il numero) e mai più cambiato.
  - Cliente: nome, azienda, email, telefono, indirizzo, paese, **P.IVA
    obbligatoria** e lingua di PDF/email; si può precompilare da un account di
    `/admin/clienti` (i dati restano modificabili solo per quella pro-forma).
  - **Righe libere** (SKU facoltativo, descrizione, taglia EU/US, quantità,
    prezzo unitario netto; prezzo 0 = omaggio; max 100 righe, quelle vuote si
    ignorano). "Cerca" su uno SKU a catalogo (feed o prodotti propri, solo
    attivi) precompila descrizione, taglie, barcode e **prezzo di listino**
    tramite `GET /admin/proforma/prodotto?sku=` — mai `offer_price`.
  - Spedizione netta scritta a mano (vuota = gratuita; il form ricorda la
    regola standard degli ordini), note stampate sul PDF e nell'email,
    casella "Mostra le coordinate per il bonifico" (causale = numero della
    pro-forma; da togliere se documenta un pagamento già ricevuto).
  - **IVA come nelle richieste d'ordine**: schema da paese + P.IVA
    (`VatService`), aliquota azzerata con `VAT_ON_ORDER=0`, imponibile =
    righe + spedizione; con l'IVA non addebitata il PDF porta la Nota IVA
    indicativa "di questo documento".
  - **Sconto di riga** sul prezzo di ogni paio, in % o in € (docs/04 § Sconti).
  - **Sconto sul totale** (12/2026, richiesta del titolare): nessuno, percentuale
    (0–100%) o importo fisso in euro, con descrizione facoltativa. Si applica
    al totale merce prima dell'IVA (riduce l'imponibile, come uno sconto in
    fattura); la spedizione resta fuori; mai oltre il totale righe. Riga
    "Sconto 10% — descrizione −xx €" su PDF, email al cliente e dettaglio
    admin; l'anteprima del form la ricalcola dal vivo.
  - **Regime IVA a mano** (12/2026, "massima flessibilità" chiesta dal
    titolare): oltre ad *Automatico* (sopra), *IVA 0%* e *Aliquota
    personalizzata* (0–100%, decimali con la virgola) ignorano paese e P.IVA
    nel calcolo; si salvano con `vat_scheme = 'manual'`. La *Dicitura IVA*
    è facoltativa (es. riferimento alla dichiarazione d'intento) e finisce
    sul PDF nel riquadro "IVA applicata". Nessun controllo di merito: la
    correttezza fiscale è a carico del titolare. L'anteprima del form mostra
    IVA e totale per le scelte manuali. Le richieste d'ordine dei clienti
    restano sempre automatiche.
  - **PDF** dallo stesso template della ricevuta degli ordini
    (`receipt/proforma.twig` con `manual`): niente riferimento a una
    richiesta d'ordine; indirizzo, note, coordinate per il bonifico e stato
    "annullata" quando servono. **Invio al cliente**: email nella lingua
    della pro-forma con il PDF allegato; un errore SMTP viene mostrato
    all'admin e la pro-forma non risulta inviata.
  - Elenco con ricerca (numero, cliente, azienda, email) e stato dell'invio;
    dettaglio con Scarica PDF / Invia (o Invia di nuovo) / Modifica / Duplica /
    Annulla. La modifica conserva numero e data; se avviene dopo l'invio, il
    dettaglio ricorda di inviarla di nuovo. **Annullata**: non si modifica né
    si invia, il PDF è marcato "Documento annullato" e il numero resta
    occupato (mai cancellata).
- **/admin/ddt — DDT, documenti di trasporto** (12/2026, richieste del
  titolare): un DDT appartiene a una **pro-forma manuale** o a una **richiesta
  d'ordine** (in attesa o confermata).
  - Si crea dal riquadro DDT nella pagina del documento, con la casella "Crea
    anche il DDT" della nuova pro-forma (attiva di partenza, stessa
    transazione) o con "Crea e allega il DDT" alla conferma dell'ordine. **Un
    solo DDT emesso per documento**; annullare il documento annulla anche il DDT.
  - **L'invio lo decide l'admin**: da solo, con un'email sua (riquadro o
    registro, "Invia al cliente" / "Invia di nuovo"), oppure con la casella
    "Allega il DDT" accanto a "Invia" della pro-forma e a "Conferma"
    dell'ordine. Crearlo non lo spedisce mai. Data e destinatario dell'ultimo
    invio restano sul DDT, con l'avviso se i dati sono cambiati dopo.
  - **Serie propria** DDT-<anno>-<NNNN> (`ddt_counters`), separata dalla PF. La
    data è modificabile ma resta nell'anno del numero. Un DDT annullato
    conserva il numero e se ne può creare un altro.
  - **Destinatario e merce si leggono dal documento collegato**, mai ricopiati:
    modificandolo cambia anche il DDT. Le righe con stesso SKU e descrizione
    diventano una sola, con le taglie ("42 ×2, 43 ×1").
  - Suoi sono: data, causale (vendita, conto estimatorio, reso o altra, scritta a mano), porto,
    numero colli, peso, aspetto esteriore dei beni,
    trasporto a cura di, vettore, luogo di partenza (vuoto = sede), luogo di
    consegna (vuoto = indirizzo del cliente o, per gli ordini, «Spedire a»), data e ora di partenza, note. I
    campi vuoti si stampano come righe da compilare a penna.
  - **PDF** (`receipt/ddt.twig`) con i dati del modulo del titolare,
    impaginato come la stampa di un gestionale: bianco e nero, riquadri a filo,
    niente effetti grafici (scelta del titolare, 30/12/2026). **Senza prezzi**,
    nella lingua del documento. Logo: `public/logo-documenti.png` (il logo B2B
    del sito in nero su trasparente, per il foglio bianco), se manca `public/logo.png`; il segnaposto
    del repository non si stampa mai.
    Contiene quanto chiede l'art. 1, c. 3, DPR 472/1996 (numero, data, mittente e
    destinatario, vettore, natura, qualità e quantità dei beni) più causale,
    firme (mittente, conducente, destinatario) e «pag. n di N». Mittente dai
    `CONTACT_*` del `.env` (sede: `LEGAL_REGISTERED_OFFICE` se diversa, REA:
    `LEGAL_REA`), con il titolare della ditta individuale (`CONTACT_OWNER_NAME`,
    poi `LEGAL_OWNER_NAME`).
  - **Cosa manca**: il modulo elenca i dati ancora vuoti (P.IVA nostra o del
    cliente, indirizzo, vettore, partenza); è un avviso, non blocca l'invio. La
    data di partenza non può precedere quella del DDT.
  - Registro con ricerca (numero DDT o pro-forma, `#ordine`, cliente, azienda).
- **/admin/newsletter — Newsletter** (docs/11): scelta tra modelli
  grafici pronti divisi per gruppo (anno nuovo, Natale, nuovi arrivi, …) e testo libero, editor semplice (oggetto,
  testo con formattazione minima, fino a 6 prodotti in evidenza senza prezzo,
  bottone, inglese facoltativo), anteprima, email di prova (anche a più indirizzi), invio agli
  iscritti a blocchi dal cron con avanzamento, ferma/riprova, duplica; invito
  una tantum ai clienti che non hanno ancora scelto; iscrizione dei clienti
  registrati prima della newsletter col consenso dichiarato dal titolare.
- **/admin/email — Scrivi email** (docs/14): email libere con editor visuale o
  HTML, a indirizzi singoli, clienti scelti e liste salvate; prova, invio dal
  cron con avanzamento. Le promozionali solo a chi ha dato il consenso.
- **/admin/prova-email — Prova email** (docs/12): anteprima e invio di prova di
  tutte le email (ordini, pro-forma, accessi, newsletter, avvisi) con dati
  d'esempio o veri, a quanti indirizzi si vuole; controllo del server SMTP.
- **/admin/margini — gestione margini** (docs/04): regole per brand o
  nome-contiene (percentuale o importo fisso, priorità, attiva/disattiva,
  conteggio prodotti corrispondenti), margine di default, prezzi minimi
  a condizioni (marca, nome, SKU, taglia), aliquote VAT per paese. Ogni modifica alle regole ricalcola subito i prezzi (reprice).
- **/admin/ordini-fornitore — Ordini GoldenSneakers** (docs/09): elenco in
  tempo reale degli ordini dell'account dall'API ordini (stato, totale,
  pagamento al fornitore, pro-forma/fattura disponibili), collegato alle
  richieste della piattaforma; dettaglio live per ordine con righe,
  indirizzi, link a pro-forma e fattura e pagamento; registro degli ordini
  creati dalla piattaforma con gli esiti incerti (`UNKNOWN`) in evidenza.
- **/admin/prodotti-propri — Prodotti propri**: import da file **JSON o CSV
  nello stesso formato del feed** (una riga per SKU+taglia, colonne `sku`,
  `product_name`, `brand_name`, `size_mapper_name`, `size_eu`, `size_us`,
  `barcode`, `offer_price`, `available_quantity`, `image_full_url`/`image`,
  `image_name`; obbligatorie `sku`, `product_name`, `size_eu`, `offer_price`,
  `available_quantity`; le colonne in più vengono ignorate). Modello CSV
  (separatore ";", virgola decimale, BOM: si apre in colonne con Excel) ed
  esempio JSON scaricabili dalla pagina.
  - Validazione **tutto o niente** con le regole del feed
    (`GoldenSneakersAdapter::normalizeRow`) più: SKU già usati dal feed
    rifiutati (un prodotto proprio non si fonde mai con uno del fornitore),
    taglia ripetuta per lo stesso SKU rifiutata; gli errori arrivano in un
    unico elenco con il numero di riga del foglio. File max 5 MB / 10.000
    righe, letto in memoria e mai salvato. Excel: tollerati BOM, ";",
    virgola decimale (89,90 e 42,5) e file Windows-1252.
  - Prezzo **come per il feed**: `offer_price` (il costo) + regole di
    `/admin/margini` (per un prezzo esatto: regola "Prezzo fisso" sullo SKU);
    categoria di taglia dedotta allo stesso modo. Il reprice li include.
  - Immagini: URL `https` su `goldensneakers.net` o `shoesclothingstore.com`
    (e sottodomini; deve coincidere con la CSP); con `image_name` vuoto si
    usa il file di `image_full_url`. Fuori dominio ⇒ segnaposto.
  - "Sostituisci l'elenco" (facoltativo): i prodotti propri assenti dal
    file vengono nascosti, come fa il feed coi suoi; senza, il file aggiunge
    o aggiorna e basta. Per ogni prodotto: Nascondi/Mostra ed Elimina (le
    richieste passate non cambiano: hanno lo snapshot).
  - Separazione dal feed: `products.source = 'custom'`; il sync del feed non
    li aggiorna né li disattiva e salta, segnalandolo nel log del sync, uno
    SKU del feed che appartenga a un prodotto proprio; l'import non tocca
    mai i prodotti del feed; nessun `size_id` del fornitore (l'`id` del file
    è ignorato), quindi mai ordinati a GoldenSneakers.
- **/admin/magazzino — Inventario di magazzino** (12/2026, richiesta del
  titolare): le sneakers fisicamente in sede. Sezione **indipendente** e solo
  admin: tabelle `warehouse_*`, mai lette da catalogo, vetrina, carrello,
  ordini o API dei siti collegati (docs/10). Diversa dai prodotti propri, che
  invece si vendono dal catalogo; lo stesso SKU può stare in entrambi.
  - Stessa esperienza del catalogo: filtri (`CatalogFilters`, `_filters.twig`),
    ordinamenti, taglie EU/US, densità, "Carica altri", export Excel. La
    ricerca copre anche **barcode** e **posizione**; un barcode letto con lo
    scanner apre la scheda dell'articolo con la taglia evidenziata.
  - **Dal catalogo live** (12/2026): `/admin/magazzino/catalogo` mostra il
    catalogo con ricerca e filtri, senza prezzi; ogni prodotto apre la finestra
    delle taglie, si scelgono le quantità e si caricano in una volta (si
    **sommano**), con costo e prezzo facoltativi. La stessa finestra si apre da
    «Aggiungi al magazzino» su `/catalogo` e `/vetrina`, bottone presente
    nell'HTML solo con la sessione admin, e da «Aggiungi altre taglie» nella
    scheda rapida. Il catalogo si legge soltanto.
  - **Scheda rapida**: carico/scarico (+/−) o quantità contata a mano, salvati
    a ogni tocco; mai sotto zero.
  - Articolo: SKU (unico in magazzino), nome, brand, posizione, foto, note e
    per taglia quantità, barcode, costo e prezzo di vendita facoltativi. "Compila
    dal catalogo" riempie i dati descrittivi da uno SKU del catalogo, mai i prezzi.
    Una quantità non toccata nel modulo non si riscrive (non annulla un carico
    fatto intanto altrove).
  - Riepilogo: paia, modelli, valore di acquisto e di vendita; i paia senza
    costo o prezzo si contano a parte.
  - **Movimenti**: ogni variazione con data, rimanenza e origine; restano
    anche dopo l'eliminazione dell'articolo.
  - **Import** CSV/JSON tutto o niente, colonne dei prodotti propri più
    `sale_price` e `location` (`offer_price` = costo; obbligatorie solo `sku`,
    `size_eu`, `available_quantity`): le quantità sostituiscono o si sommano. Il
    CSV scaricato si può correggere e ricaricare.
  - Le richieste d'ordine e le pro-forma **non** scalano il magazzino.
- Ultimi sync (`sync_logs`) + pulsante "Sincronizza ora" (esegue il sync in
  foreground con feedback, o accoda al container cron).
- Toggle "Recommended" per SKU (ricerca per SKU → flag on/off).
