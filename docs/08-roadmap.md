# 08 — Roadmap e domande aperte

## Milestone

**M1 — Fondamenta**
Scaffolding (Slim, Twig, Docker Compose, build Tailwind/Alpine), `.env`,
migrazioni/schema, auth catalogo + admin con rate limiting, layout base con nav.
✔ Done quando: login funziona in Docker locale, pagine vuote protette, PHPStan verde.

**M2 — Feed e pricing**
`GoldenSneakersAdapter` + `bin/sync-feed.php` (modalità fixture e live),
normalizzazione flat→DB, precalcolo prezzi 3 piani, `sync_logs`, seed da fixture.
✔ Done quando: sync da fixture popola il DB con prezzi corretti per i 3 piani
(test unitari sulla formula, rounding incluso) e un secondo run è idempotente.

**M3 — Catalogo**
Grid, card, filtri (disponibilità/brand/prezzo/recommended), ricerca, ordinamento,
paginazione, toggle EU/US, dropdown piano, export Excel.
✔ Done quando: tutti i filtri componibili via URL, export corretto e senza dati riservati.

**M4 — Carrello e ordine**
Carrello in sessione, tabella taglie con validazione stock, riepilogo, minimo 5 pezzi,
form richiesta, salvataggio `order_requests`, email admin + cliente, pagina conferma.
✔ Done quando: flusso completo end-to-end con SMTP di test (es. Mailpit nel compose dev)
e resilienza a SMTP giù verificata.

**M5 — Admin e rifiniture**
/admin (richieste, sync log, sync now, flag recommended), pagina contatti,
error pages, README di deploy, hardening finale, revisione mobile.

**M6 — Ordini dropship GoldenSneakers (anteprima, vedi docs/09; API sostituita in M10)**
Flusso /admin con tripla conferma per creare l'ordine direttamente presso il
fornitore. Oggi SOLO simulazione (`DROPSHIP_MODE=simulation`, nessuna chiamata
HTTP); la modalità live richiede la checklist in docs/09.
✔ Done (anteprima) quando: flusso a 3 step funzionante end-to-end in
simulazione, payload conforme all'API, `supplier_size_id` popolato dal sync.

**M7 — Catalogo europeo (luglio 2026) ✔**
Prezzi VAT esclusa con dicitura esplicita; selettore paese (UE-27 + UK/CH,
default IT) e calcolo VAT alla richiesta d'ordine (domestic / aliquota paese /
reverse charge con P.IVA / export); multi-lingua IT/EN (default IT); listino
unico con regole margine gestite da /admin/margini (per brand o nome, percento
o fisso, + default) al posto dei piani Base/Pro/Max; email cliente formale
localizzata con ricevuta pro-forma PDF (dompdf) numerata PF-<anno>-<NNNN>.
Migrazione: 0003_europe.sql (al deploy: `php bin/migrate.php` poi un
`--reprice`/sync per passare ai prezzi netti).

**M8 — Ciclo ordine con pagamento via bonifico (luglio 2026) ✔**
Stati richiesta (pending → confirmed/cancelled) con azioni admin; email alla
richiesta = istruzioni di pagamento via bonifico (coordinate da `BANK_*`,
causale, avviso esplicito "ordine confermato all'arrivo del pagamento");
ricevuta pro-forma spostata all'email di conferma (numero assegnato lì);
indirizzo di spedizione nel form ordine; **auto-dropship alla richiesta**
dietro flag `AUTO_DROPSHIP_ON_REQUEST` (kill-switch; vedi docs/09); dati
bancari in /contatti e nel modal al checkout; navigazione brand con sidebar
sticky/chips mobile; nuovo numero di telefono/WhatsApp (+39 392 772 0691);
countdown di ripensamento 15s con "Annulla" prima dell'invio reale;
riallineamento righe da /admin con rinotifica cliente; densità griglia
catalogo selezionabile (grande/media/compatta).
Migrazione: 0004_order_lifecycle.sql.

**M9 — Profilazione clienti (luglio 2026) ✔**
Account personali creati dall'admin (`/admin/clienti`) con invito via email
(link monouso 72h, la password non viaggia mai in chiaro); login email+password
con lockout per IP; modalità ospite (password condivisa) in coesistenza dietro
`GUEST_LOGIN_ENABLED` per la transizione; reset password self-service con
risposta neutra e throttle; area personale `/account` (profilo che precompila
il checkout, cambio password, ordini con ricevute); ordini agganciati a
`user_id` (storici matchati per email). Migrazione: 0005_users.sql.
Nota: con gli account attivi, l'auto-dropship live diventa tracciabile per
cliente — prerequisito consigliato prima di `DROPSHIP_MODE=live`.

**M10 — API ordini, vetrina pubblica, prodotti propri (ottobre 2026) ✔**
- **API ordini GoldenSneakers** (decisione del titolare del 02/10/2026,
  docs/09): i nuovi ordini al fornitore si creano con
  `POST /api/orders/create/` (ordine automatico alla richiesta e flusso
  manuale a tre conferme), al posto di `orders-dropship/` che resta solo per
  rileggere gli ordini storici. Stesse protezioni (simulazione di default,
  nessun retry sulla creazione, esiti incerti `UNKNOWN`, tetto importo,
  `AUTO_DROPSHIP_ALLOW_LIVE`). `/admin/ordini-fornitore`: elenco e dettaglio
  live (`GET /api/orders/`, `GET /api/orders/{id}/`) con pagamento al
  fornitore e pro-forma/fattura; "Aggiorna stato dal fornitore" sulla
  richiesta. Migrazione: 0014_supplier_orders_api.sql.
- **Vetrina pubblica** `/vetrina` (docs/06): lo stesso catalogo senza login e
  senza prezzi (tolti lato server, filtri/ordinamenti per prezzo ignorati),
  `noindex`, linkata in evidenza da home, menu e footer (i brand in home
  aprono la vetrina filtrata).
- **Prodotti propri** (`/admin/prodotti-propri`, docs/06): import JSON/CSV nel
  formato del feed, validazione tutto-o-niente, prezzi con le regole margine,
  sezione separata "Disponibili in sede" nel catalogo, mai inviati a
  GoldenSneakers. Migrazione: 0015_custom_products.sql.
- **Pro-forma manuali** (`/admin/proforma`, docs/06): ricevute pro-forma
  create a mano dall'admin con la stessa serie PF delle ricevute degli ordini,
  righe libere con ricerca SKU (prezzo di listino, mai il costo), IVA come
  nelle richieste d'ordine, PDF e invio email al cliente, modifica, duplica e
  annullamento. Migrazione: 0016_manual_receipts.sql.
- **DDT** (`/admin/ddt`, docs/06): documento di trasporto allegato alle
  pro-forma, serie propria. Migrazione: 0027_transport_documents.sql. Dal
  29/12/2026 anche dalle richieste d'ordine e con invio separato
  (0029_transport_documents_orders.sql). Dal 30/12/2026 nuova grafica e dati
  completi (0030_transport_documents_details.sql).
✔ Done quando: test unitari su client ordini (payload, esiti certi/incerti,
paginazione, link documenti), vetrina senza prezzi (HTML, JSON, frammenti) e
import (formati, errori, collisioni con il feed) e pro-forma manuali (calcoli,
numerazione condivisa, PDF/email, nessun costo nella ricerca SKU); verifica
end-to-end con un mock dell'API ordini e un server SMTP locale.

## Domande aperte (chiedere al proprietario, NON assumere)

1. **Margine di default**: la migrazione parte da **30%** (continuità col
   vecchio piano Base, ma ora al NETTO dell'IVA rimossa) — confermare o
   modificare da /admin/margini (l'esempio citato dal titolare era "flat 5%").
2. Il **rounding**: comportamento da verificare empiricamente. Anomalia già
   riscontrata sul sample: il feed riporta `presented_price` senza
   arrotondamento all'intero nonostante `rounding_type=whole` nell'URL.
   `PRICE_ROUNDING=whole` oggi arrotonda il prezzo netto all'intero: confermare.
3. L'endpoint flat è **paginato**? Rate limit? → verificare su Swagger col token.
4. Badge "Recommended": in v1 flag manuale da /admin — confermare che vada bene
   o se esiste un campo del fornitore da usare.
5. SMTP: host/porta/user reali (il proprietario li inserirà direttamente in `.env`).
6. ~~Serve un testo legale/privacy sul form ordine?~~ — sì (12/2026):
   pagine sempre pubbliche, docs/13. Resta la revisione legale dei testi.
7. **P.IVA / reverse charge**: oggi la validazione è solo sul formato (niente
   VIES). Serve la verifica VIES automatica in futuro?
8. ~~**IVA non addebitata (`VAT_ON_ORDER=0`)**~~ — superata a dicembre 2026:
   il titolare ha chiesto l'IVA nel totale da bonificare (`VAT_ON_ORDER=1`).
   Nota storica: con `VAT_ON_ORDER=0` il cliente bonifica il netto.
   Per le cessioni interne italiane l'IVA resta però dovuta e finisce in
   fattura: confermare col commercialista come si chiude il cerchio
   (fattura con IVA a fronte di un incasso netto, oppure prezzi già
   "IVA compresa" per i clienti IT). Interessa solo l'Italia: UE con P.IVA
   ed extra-UE sono a 0% per legge.
9. **Categoria di taglia (normali/GS/PS)**: il feed non la dichiara, quindi è
   dedotta con un'euristica (docs/03 § Categoria di taglia). Da confermare sul
   catalogo reale: (a) le TD/toddler sono accorpate a PS — va bene o servono
   quattro categorie? (b) i prodotti senza sigle nel nome e con taglie 35,5–40
   restano "normali": se il fornitore usasse un `size_mapper` univoco per i GS
   si potrebbe togliere l'euristica.

10. **Vetrina indicizzabile?** Oggi `/vetrina` è pubblica ma `noindex` e in
    `Disallow` (mostra i prodotti del feed, regola d'oro 2). Se si vuole che
    Google indicizzi modelli e brand, basta togliere il noindex e la riga di
    `robots.txt`: decisione del titolare (e da verificare che il fornitore
    non abbia nulla in contrario a vedere il suo assortimento indicizzato).
11. **API ordini GoldenSneakers**: codici d'errore, stati e `payment_status`
    completi, paginazione, annullamento, tracking, webhook — elenco in docs/09
    § Domande aperte, da chiudere coi primi ordini live o col fornitore.
12. **Prodotti propri — stock**: le richieste d'ordine NON scalano lo stock
    dei prodotti propri (come per il feed, lo stock arriva dalla fonte: qui il
    file importato). Va bene aggiornarlo re-importando il file, oppure le
    richieste confermate devono scalarlo da sole?
13. **Prodotti propri — spedizione**: partono dalla sede e non dal magazzino
    del fornitore. Un carrello misto (feed + "in sede") arriva quindi in due
    pacchi: oggi si applica comunque una sola spedizione con la regola
    standard (`FREE_SHIPPING_MIN_ITEMS` / `SHIPPING_FEE`). Confermare o
    definire una regola diversa.

## Valori già decisi (non richiedere di nuovo)

- Ordine minimo: **5 pezzi** · Valuta: **EUR** · Taglie primarie: **EU**
- Prezzi di listino: **VAT esclusa**; aliquote per paese in tabella `vat_rates`
  (UE-27 + UK/CH), extra-UE = export 0%; reverse charge con P.IVA UE valida
- Lingue: **IT (default) + EN**; area admin ed email admin solo in italiano
- Email ordini: **info@shoesclothingstore.com** · Dominio: **b2b.shoesclothingstore.com**
- PHP host: **8.3.6** · Deploy: **Docker Compose dietro Caddy Docker Proxy**
  (network esterna `caddy`, config via label, TLS gestito da Caddy — vedi 02)
- Recapiti pubblici: vedi `01-overview.md`
- Pro-forma manuali (03/10/2026): **stessa serie PF** delle ricevute degli
  ordini; PDF scaricabile **e** invio email al cliente; righe libere con
  ricerca SKU facoltativa; IVA con le stesse regole delle richieste d'ordine
