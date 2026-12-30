# 13 — Privacy, cookie e condizioni di vendita

Pagine `/privacy`, `/cookie` e `/termini` (IT/EN), `noindex` e **sempre
pubbliche** (decisione del titolare, 22/12/2026: sono obblighi di legge, non
c'è un interruttore; un vecchio `LEGAL_PUBLISHED` nel `.env` viene ignorato).
I testi non sono ancora stati rivisti da un legale.

## Dove compaiono

- link nel piè di pagina di tutto il sito;
- link alla privacy in `/richiedi-accesso` e `/richiesta-ordine`;
- casella obbligatoria "accetto le condizioni" in `/richiesta-ordine`
  (controllata dal server) e link alle condizioni nell'email della richiesta.

Con ogni richiesta si salva `order_requests.terms_version`
(`LegalPages::VERSION`): aggiornare la costante a ogni modifica sostanziale.

## Dove si modifica

- Testi: `lang/legal/it.php` (fonte) e `lang/legal/en.php` (stessa struttura,
  verificata dai test).
- Dati del titolare: `CONTACT_*` e `LEGAL_*` nel `.env`.
- Nei testi pubblici niente segnaposto né note interne: un dato che manca si
  omette (`:vat_part`, `:rea_part`) e lo segnala solo la dashboard admin
  (`LegalPages::missing()`). La partita IVA si mostra come è configurata.

## Perché non c'è un banner cookie

Il sito usa solo strumenti tecnici: il cookie `b2b_session`, la chiave
`scs-catalog-howto` in localStorage e `scs:catalog-search-draft` in
sessionStorage. Per questi le linee guida del Garante del 10/06/2021 chiedono
l'informativa, non il consenso. Chi aggiunge statistiche, pixel, mappe o video
incorporati deve prima aggiungere un consenso vero (bloccarli finché l'utente
non accetta) e aggiornare `/cookie`.

Risorse di terzi caricate dal browser: immagini prodotto (fornitore e sito
principale) e `https://alpacode.it/badge.js` (controllato il 22/12/2026: nessun
cookie né memoria del browser). I cookie dei server delle immagini non sono
stati verificati: `/cookie` dice che possono usarne di propri.

## Scelte nei testi

- L'informativa parla di newsletter a chi ha un account. Con le email libere
  (docs/14) si possono scrivere promozioni anche a contatti esterni: **da
  valutare col legale** se aggiungerli all'informativa.

- **Nessuna clausola vessatoria** (foro esclusivo, limiti di responsabilità):
  per la Cassazione (ord. 20945/2026) online, anche tra imprese, una casella
  spuntata non basta ad approvarle; servirebbe una firma elettronica (es. OTP).
- La newsletter è descritta solo come consenso facoltativo: nessuna
  affermazione su consensi raccolti in passato (docs/11).
- Il fornitore riceve nome, indirizzo, telefono ed email per la consegna
  (docs/09): per questo la nota sotto `/richiedi-accesso` non dice più
  "nessuna condivisione con terzi".
- Il sito non cancella da solo ordini, account e richieste: i periodi di
  conservazione scritti nell'informativa vanno poi rispettati.

## Dati ricavati dal sito principale (22/12/2026)

Su indicazione del titolare, da shoesclothingstore.com (privacy, termini,
resi, spedizioni, informativa clienti locali):

- **Riportati**: indirizzo del titolare, hosting (Contabo, Germania), invio
  email (Amazon SES) e trasferimenti negli USA, conservazione di ordini
  (10 anni), account (fino alla cancellazione) e registri del server (6 mesi).
- **Non riportati**: recesso di 14 giorni e regole di reso (consumatori), foro
  di Trani (vedi clausole vessatorie), tempi e costi di spedizione al dettaglio,
  newsletter "non oltre 24 mesi" (qui nessun automatismo la applica).

## Scelte standard da confermare (22/12/2026)

Il titolare ha chiesto di seguire le norme usuali per un sito B2B. Valori
scelti qui, da confermare col negozio e con il legale: pagamento entro 7
giorni; dazi a carico del cliente; resi senza difetto solo se concordati;
richieste di profilo rifiutate 12 mesi; prova della newsletter 24 mesi dopo la
revoca. Per fornitore della merce e manutenzione si indicano le categorie di
destinatari (ammesso dall'art. 13 GDPR).

Partita IVA, titolare e REA sono quelli della visura camerale del 13/03/2026
(docs/01). Da confermare: il civico della sede, 12 in visura e 12/a sul sito
(`LEGAL_REGISTERED_OFFICE` se la sede legale va scritta diversa dal recapito).

## Cancellazione dei log

`bin/prune-logs.php`, lanciato dal cron una volta al giorno, toglie dai file
`logs/*.log` le righe più vecchie di 6 mesi (`LogPruner::RETENTION_MONTHS`, da
tenere allineato all'informativa). Non tocca database né backup.
nginx scrive in `logs/nginx-access.log` e `logs/nginx-error.log`: prima finiva nei
log di Docker, che non scadono a tempo. I log di Caddy sono fuori dal progetto.

Non sono automatiche, e vanno fatte a mano: la cancellazione delle richieste
rifiutate, della prova della newsletter e dei backup vecchi.
