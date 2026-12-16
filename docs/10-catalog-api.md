# 10 — API catalogo per i siti collegati

Endpoint in sola lettura che espone il **listino netto** del catalogo (prezzi già
calcolati con le regole margine di docs/04) a siti esterni collegati, server-to-server.

Primo consumatore: **ignaziodalto.alpacode.it** (repo
`FrancescoCorbosiero/ignaziodalto`), catalogo vetrina che mostra il nostro
listino netto **+3,00 €** a taglia. Il margine aggiuntivo lo applica il sito
collegato: qui non si tocca nulla.

## Richiesta

```
GET /api/v1/catalogo
Authorization: Bearer <token del sito collegato>
If-None-Match: "<etag della risposta precedente>"   (facoltativo)
```

| Caso | Risposta |
|---|---|
| Nessun sito collegato attivo (e `CATALOG_API_TOKEN` vuoto) | `404` — API spenta |
| Token mancante/sconosciuto, sito sospeso, token vecchio scaduto | `401` + `WWW-Authenticate: Bearer` |
| `If-None-Match` uguale all'ETag attuale (anche nella forma debole `W/"…"`) | `304` vuoto (listino invariato) |
| OK | `200` JSON |

Nessuna sessione né cookie (`SessionMiddleware` salta `/api/`), header
`X-Robots-Tag: noindex, nofollow`, `Cache-Control: private, no-cache`.

## Risposta

```json
{
  "version": 1,
  "generated_at": "2026-11-17T17:29:13+00:00",
  "synced_at": "2026-11-17T17:29:13+00:00",
  "currency": "EUR",
  "vat_included": false,
  "count": 1,
  "products": [
    {
      "sku": "AD2001",
      "name": "adidas Samba OG 'Cloud White'",
      "brand": "Adidas",
      "size_mapper": "Adidas MENS/GS",
      "size_category": "adult",
      "image_url": "https://www.goldensneakers.net/images/AD2001/main/main.png",
      "total_quantity": 67,
      "price_from": "75.00",
      "updated_at": "2026-11-17 18:29:13",
      "sizes": [
        { "size_eu": "38", "size_us": "5.5", "barcode": "4000000630056", "quantity": 8, "price": "75.00" }
      ]
    }
  ]
}
```

- **Solo i prodotti del feed attivi** (`source = 'feed'`, `is_active = 1`): i
  prodotti propri "Disponibili in sede" non escono. Gli esauriti (stock 0) sì,
  con `quantity: 0`: decide il consumatore se mostrarli.
- `price` = prezzo netto di listino (VAT esclusa), stringa con 2 decimali, lo
  stesso del catalogo riservato. **`offer_price` non esce mai** (Regola d'oro n.1),
  né l'id riga del fornitore. Test: `tests/Unit/CatalogApiTest.php`.
- `synced_at` = fine dell'ultimo sync riuscito: il consumatore lo può mostrare
  ("aggiornato alle …") o usare per accorgersi di un feed fermo.
- L'**ETag** è calcolato sui dati: cambia a ogni sync che modifica qualcosa e a
  ogni reprice da `/admin/margini`. Il consumatore può interrogare spesso (es.
  ogni 5–10 minuti): finché non cambia nulla riceve un 304 da pochi byte.

### Confronto debole dell'ETag

nginx comprime il JSON (`gzip on`) e trasforma l'ETag `"abc"` in `W/"abc"`: il
client lo rimanda così. Fino al 12/2026 il confronto era esatto, non
combaciava mai e ignaziodalto riscaricava l'intero listino a ogni giro (5 min).
Ora `W/` si ignora (`CatalogApiController::matches`, confronto debole come da
RFC 9110). In dashboard la quota di 304 delle letture dice se funziona.

## Siti collegati e token (/admin/integrazioni)

Ogni sito collegato ha **il suo token** (tabella `linked_sites`, migrazione
0019), gestito da `/admin/integrazioni` (`AdminIntegrationController`,
`LinkedSiteService`):

- **Crea**: nome, indirizzo, tolleranza e email per gli avvisi. Il token
  (`scs_` + 48 cifre esadecimali) si mostra **una volta sola**; nel DB resta
  solo l'hash SHA-256 e le ultime 4 cifre per riconoscerlo.
- **Ruota**: nuovo token; il precedente resta valido per la finestra scelta
  (subito, 1 ora, 24 ore, 7 giorni), così il sito collegato si aggiorna senza
  buchi. «Chiudi ora» chiude la finestra in anticipo.
- **Sospendi / Riattiva**: le chiamate del sito ricevono 401 da subito; il
  token resta lo stesso. **Elimina** solo dopo averlo sospeso.
- **CATALOG_API_TOKEN** del `.env` diventa da solo il primo sito
  («ignaziodalto.alpacode.it», badge «Token dal .env») alla prima chiamata o
  alla prima apertura della pagina, con le statistiche del vecchio registro:
  per ignaziodalto non cambia nulla. Il valore si importa una volta sola
  (`settings.catalog_api_env_token_hash`): dopo una rotazione o
  un'eliminazione lo stesso valore nel `.env` non torna valido.
- Le chiamate di un token sconosciuto si contano a parte (`api_clients`,
  riga `catalog`): la pagina mostra l'ultima.

Il token vive solo nel `.env` del sito collegato, mai nel browser. Per
spegnere l'API: sospendere tutti i siti.

## Monitoraggio (dashboard admin)

- Ogni chiamata aggiorna la riga del sito in `linked_sites`: ultima lettura
  riuscita (200/304), ultimo 401 (token vecchio o sito sospeso), user agent,
  contatori. Niente log che cresce.
- `/admin`, `/admin/sync` e `/admin/integrazioni` mostrano lo stato
  **di ogni sito** (`LinkedSiteService::health`, aggregato in `SyncHealth`):
  - feed: ultimo DOWNLOAD riuscito (i reprice da `/admin/margini` non
    contano: prima un reprice «ok» nascondeva un feed fermo), tentativi
    falliti di fila e ultimo errore; rosso oltre 2 giri del cron + 15 min;
  - sito collegato: giallo se non ha mai letto; rosso se non legge da più
    della sua tolleranza (default `CATALOG_API_STALE_MINUTES` = 30) o se dopo
    l'ultima lettura riuscita riceve 401 (token ruotato da una sola parte).
    I siti sospesi non contano.
- Email all'admin (`SYNC_ALERT_EMAIL`, default `ADMIN_EMAIL`, `off` per
  spegnerle) al primo download del feed fallito e al ripristino, mai a ogni giro.
- Email per sito (`SiteAlertMailer`, `bin/check-sites.php` lanciato dal
  sidecar cron ogni `SITE_CHECK_INTERVAL` secondi, default 600) quando il sito
  diventa rosso e quando torna verde; destinatario: l'email avvisi del sito,
  altrimenti come sopra. Avvisi disattivabili per sito.
- `synced_at` è la fine dell'ultimo download del feed riuscito, non di un reprice.

## Perché il token

Il listino netto è riservato ai rivenditori con accesso (Regola d'oro n.2: i
prezzi stanno dietro login). Senza token l'endpoint sarebbe un export
completo e strutturato del listino, a disposizione di chiunque. Un token per
sito permette di spegnere o ruotare un sito senza toccare gli altri.
