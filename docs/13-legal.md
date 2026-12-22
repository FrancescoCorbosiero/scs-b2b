# 13 — Privacy, cookie e condizioni di vendita

Pagine `/privacy`, `/cookie` e `/termini` (IT/EN), `noindex`.
I testi sono **bozze**: li deve rivedere chi cura la parte legale.

## Bozza e pubblicazione

`LEGAL_PUBLISHED` nel `.env`:

- `0` (default): le pagine rispondono 404 ai visitatori. Chi è entrato in
  `/admin` le vede, con i link nel piè di pagina e i dati mancanti in giallo.
- `1`: link nel piè di pagina per tutti, link alla privacy nei moduli,
  casella obbligatoria "accetto le condizioni" in `/richiesta-ordine`
  (controllata dal server) e link alle condizioni nell'email della richiesta.

Con ogni richiesta si salva `order_requests.terms_version`
(`LegalPages::VERSION`): aggiornare la costante a ogni modifica sostanziale.

## Dove si modifica

- Testi: `lang/legal/it.php` (fonte) e `lang/legal/en.php` (stessa struttura,
  verificata dai test).
- Dati del titolare: `CONTACT_*` e `LEGAL_*` nel `.env`. Un dato vuoto, o una
  partita IVA che non passa la cifra di controllo, diventa un segnaposto.
- Scelte da prendere (conservazione, resi, termini di pagamento...): `[[...]]`
  dentro i testi.

## Perché non c'è un banner cookie

Il sito usa solo strumenti tecnici: il cookie `b2b_session`, la chiave
`scs-catalog-howto` in localStorage e `scs:catalog-search-draft` in
sessionStorage. Per questi le linee guida del Garante del 10/06/2021 chiedono
l'informativa, non il consenso. Chi aggiunge statistiche, pixel, mappe o video
incorporati deve prima aggiungere un consenso vero (bloccarli finché l'utente
non accetta) e aggiornare `/cookie`.

Risorse di terzi caricate dal browser: immagini prodotto (fornitore e sito
principale) e `https://alpacode.it/badge.js` (controllato il 22/12/2026: nessun
cookie né memoria del browser). I cookie dei server delle immagini sono da
verificare.

## Scelte nei testi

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
- **Da impostare sul server**: i registri di app, nginx e cron non si cancellano
  da soli dopo 6 mesi.
