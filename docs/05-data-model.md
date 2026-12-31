# 05 — Modello dati (MySQL)

Schema indicativo: rifinire in fase di implementazione mantenendo nomi e semantica.

## `products`
- `id` PK
- `sku` VARCHAR unique — chiave naturale dal feed (unica su tutto il catalogo,
  prodotti propri compresi)
- `source` ENUM('feed','custom') default 'feed' — origine: il feed
  GoldenSneakers o un **prodotto proprio** importato da /admin/prodotti-propri
  (docs/06). Il sync tocca solo i 'feed', l'import solo i 'custom'; il catalogo
  li mostra in sezioni separate e i 'custom' non vanno mai negli ordini al
  fornitore (docs/09). Indice (`source`, `is_active`)
- `name`, `brand`, `size_mapper` VARCHAR
- `size_category` ENUM('adult','gs','ps') default 'adult' — categoria di taglia
  dedotta a sync da nome/size_mapper/taglie (`App\Service\SizeCategory`): filtro
  catalogo e regole margine per categoria
- `image_url` VARCHAR NULL
- `is_recommended` TINYINT default 0 (il feed flat non lo fornisce: gestibile
  da /admin come flag manuale, oppure lasciare sempre 0 in v1)
- `is_active` TINYINT default 1 (0 = sparito dal feed; per i prodotti propri:
  nascosto dall'admin o assente da un import "Sostituisci l'elenco")
- `total_quantity` INT — denormalizzato a sync (somma taglie) per filtri/ordinamenti
- `min_price` DECIMAL(10,2) — prezzo netto minimo denormalizzato per filtro range prezzo e card
- `created_at`, `updated_at`, `last_seen_at` (ultimo sync in cui era presente)
- Indici: `sku`, `brand`, `is_active`, `total_quantity`, `min_price`

## `product_sizes`
- `id` PK, `product_id` FK (ON DELETE CASCADE)
- `size_eu` VARCHAR(32) — stringa, mai numerico (`36 2/3`; da 10 a 32 con la migrazione 0017)
- `size_us` VARCHAR(32), `barcode` VARCHAR(32)
- `quantity` INT
- `offer_price` DECIMAL(10,2) — **riservato**
- `price` DECIMAL(10,2) — prezzo netto di listino (VAT esclusa), precalcolato a sync
  con le regole margine (docs/04)
- `supplier_size_id` INT NULL — `id` riga del feed: `size_id` per l'API ordini
  (docs/09). Sempre NULL per i prodotti propri
- Unique: (`product_id`, `size_eu`)

## `warehouse_products`, `warehouse_sizes`, `warehouse_movements` (magazzino, docs/06)
- Inventario locale, senza legami con `products`. Migrazione 0031.
- `warehouse_products`: `sku` unico, `name`, `brand`, `size_category`,
  `image_url`, `location`, `notes`
- `warehouse_sizes`: `product_id` FK (CASCADE), `size_eu`, `size_us`, `barcode`,
  `quantity` INT con segno, `cost` e `price` DECIMAL NULL — **riservati** all'admin.
  Unique (`product_id`, `size_eu`)
- `warehouse_movements`: `product_id` FK (SET NULL), snapshot di `sku`, `name`,
  `size_eu`, poi `delta`, `quantity_after`, `source` (quick/form/import/delete)

## `users` (account clienti — M9, docs/07)
- `id` PK, `email` UNIQUE, `password_hash` NULL (NULL = invito non completato)
- `name`, `company` NULL, `phone` NULL, `vat_number` NULL
- `address_street|city|zip` NULL, `country_code`, `locale` — precompilano il checkout
- `is_active` TINYINT, `created_at`, `updated_at`, `last_login_at` NULL
- `discount_percent` DECIMAL(5,2) default 0 — sconto fisso del cliente (docs/04
  § Sconti, migrazione 0027)

## `user_tokens` (invito/reset — monouso, a scadenza)
- `id` PK, `user_id` FK (CASCADE), `token_hash` CHAR(64) UNIQUE (sha256: il
  chiaro esiste solo nel link email), `purpose` ENUM('invite','reset')
- `expires_at`, `used_at` NULL, `created_at`

## `order_requests`
- `id` PK, `user_id` FK NULL (ON DELETE SET NULL) — account del cliente;
  NULL per gli ordini ospite/storici (l'area personale li matcha per email)
- `created_at`
- `customer_name`, `company` NULL, `email`, `phone`, `notes` TEXT NULL
- `address_street`, `address_city`, `address_zip` — indirizzo di spedizione
  (alimenta anche l'auto-dropship, docs/09)
- `status` VARCHAR(16) — pending | confirmed | cancelled (+ `confirmed_at`,
  `cancelled_at`); la ricevuta e il suo numero esistono solo da 'confirmed'
- `plan` VARCHAR(8) NULL — solo storico pre-migrazione 0003 (i piani non esistono più)
- `locale` VARCHAR(5) — lingua del cliente al momento dell'ordine ('it'|'en')
- `country_code` CHAR(2), `vat_number` VARCHAR(32) NULL
- `vat_scheme` VARCHAR(20) — domestic | eu | reverse_charge | export (docs/04)
- `vat_rate` DECIMAL(5,2), `vat_amount` DECIMAL(10,2), `total_gross` DECIMAL(10,2)
- `receipt_number` VARCHAR(20) NULL — es. PF-2026-0001 (ricevuta pro-forma)
- `total_items` INT, `total_amount` DECIMAL(10,2) — **imponibile netto** (VAT esclusa)
- `discount_type`, `discount_value`, `discount_amount`, `discount_label` — sconto
  sul totale merce, come in `manual_receipts` (docs/04 § Sconti, migrazione
  0027): `total_amount` resta il totale righe PRIMA dello sconto
- `shipping_amount` DECIMAL(10,2) — spedizione netta (VAT esclusa): 0 da
  `FREE_SHIPPING_MIN_ITEMS` paia in su, altrimenti `SHIPPING_FEE`. È spesa
  accessoria: `vat_amount` si calcola su `total_amount − discount_amount + shipping_amount` e
  `total_gross` = imponibile + spedizione + VAT (righe pre-migrazione 0007: 0,00)
- `cart_snapshot` JSON — righe complete: sku, nome, taglia EU/US, barcode, qty,
  prezzo unitario netto, subtotale (+ offer_price per riga, visibile solo lato admin);
  sulle righe scontate anche `list_price`, `discount_type`, `discount_value`
- `email_admin_sent`, `email_customer_sent` TINYINT — per capire i fallimenti SMTP
- `ip_address`, `user_agent` — antiabuso

## `account_requests` (richieste di profilo dal sito pubblico)
- `id` PK, `created_at`, `status` VARCHAR(16) — pending | approved | rejected
  (+ `reviewed_at`), `user_id` FK NULL — account creato all'approvazione
- `company`, `vat_number` NULL — dati aziendali
- `name`, `email`, `phone` — referente (l'email diventa il login)
- `address_street`, `address_city`, `address_zip`, `country_code` — indirizzo:
  precompila checkout, ricevuta e ordine dropship
- `locale`, `notes` TEXT NULL
- `ip_address`, `user_agent` — antiabuso (rate limit 3/ora per IP)

## `sync_logs`
- `id`, `kind` ENUM('feed','reprice') (migrazione 0018), `started_at`, `finished_at`, `status` ENUM('ok','error')
- `rows_read`, `products_created`, `products_updated`, `products_deactivated` INT
- `message` TEXT NULL (errori)

## `linked_sites` (siti collegati all'API catalogo — docs/10, migrazione 0019)
- `id` PK, `name`, `url` NULL, `status` ENUM('active','suspended'), `from_env`
  (nato da `CATALOG_API_TOKEN` del .env)
- Token: `token_hash` CHAR(64) UNIQUE (SHA-256, mai il token in chiaro),
  `token_hint` (ultime 4 cifre), `previous_token_hash` + `previous_valid_until`
  (finestra di sovrapposizione dopo una rotazione), `rotated_at`
- Avvisi: `stale_minutes` NULL (= `CATALOG_API_STALE_MINUTES`), `alerts_enabled`,
  `alert_email` NULL, `alert_state` ENUM('ok','error') ultimo stato notificato,
  `alert_sent_at`
- Letture: `last_request_at`, `last_status`, `last_ok_at`, `last_unauthorized_at`,
  `ok_requests`, `full_responses` (200, il resto 304), `last_user_agent`

## `api_clients` (chiamate all'API catalogo con token sconosciuto — docs/10)
- `name` PK (`catalog`), `last_request_at`, `last_status`, `last_ok_at`,
  `last_unauthorized_at`, `ok_requests`, `full_responses`, `last_user_agent`.
  Fino alla migrazione 0019 era il registro dell'unico token; ora conta solo i
  401 di token che non appartengono a nessun sito.

## `login_attempts` (rate limiting)
- `id`, `ip_address`, `scope` ENUM('catalog','admin'), `attempted_at`, `success` TINYINT
- Query di lockout: >5 tentativi falliti / 15 min per (ip, scope)

## `dropship_orders` (registro ordini al fornitore — docs/09)
- `id` PK, `order_request_id` FK NULL (ON DELETE SET NULL), `created_at`, `updated_at`
- `mode` VARCHAR ('simulation'|'live') — 'simulation' finché `DROPSHIP_MODE`
  non è `live`
- `api` VARCHAR(16) default 'dropship' — con quale API è nato l'ordine:
  'orders' (API ordini `/api/orders/`, tutti i nuovi) o 'dropship' (storici
  `orders-dropship/`, che si rileggono ancora con quella API)
- `status` VARCHAR — stati fornitore: UNCONFIRMED, TO_SHIP, ENDED, CANCELED,
  WAITING_FOR_INVOICE (UNKNOWN = esito incerto, da verificare)
- `vendor_order_id`, `dropship_package_id` INT NULL — id restituiti dall'API
  (il package solo per gli storici). Indice (`api`, `vendor_order_id`)
- `total_price` DECIMAL(10,2) NULL — stima a costo fornitore, sostituita dal
  `total_amount` dell'API ordini quando arriva; `shipping_cost` DECIMAL(10,2)
  NULL — spedizione addebitata dal fornitore; `currency` VARCHAR default 'EUR'
- `payment_status` VARCHAR(32) NULL, `is_paid` TINYINT NULL — stato del NOSTRO
  pagamento al fornitore (pro-forma da saldare), dall'API ordini
- `request_payload` TEXT — payload JSON esatto per l'API
- `lines_snapshot` TEXT — righe per la vista admin (sku, taglia, qty, costo)
- `response_payload` TEXT NULL, `tracking_numbers` TEXT NULL (JSON)

## `margin_rules` (gestione margini da /admin/margini — docs/04)
- `id` PK, `priority` INT (crescente = valutata prima; le regole 'sku'
  vengono comunque valutate prima di brand/nome)
- `match_type` ENUM('brand','name','sku'), `match_value` VARCHAR(255)
  (per 'sku': uno o più codici separati da virgola)
- `margin_type` ENUM('percent','fixed'), `margin_value` DECIMAL(8,2)
- `is_active` TINYINT, `created_at`, `updated_at`
- Indice: (`is_active`, `priority`)

## `price_floors` (prezzi minimi da /admin/margini — docs/04)
- `id` PK, `min_price` DECIMAL(10,2) netto
- `brand`, `name_contains`, `skus`, `size_category`: condizioni, in AND; vuota = non filtra
- `is_active` TINYINT, `created_at`, `updated_at`

## `settings` (chiave/valore)
- `setting_key` VARCHAR(64) PK, `setting_value` VARCHAR(255), `updated_at`
- Oggi: `default_margin_type`, `default_margin_value` (margine di fallback)

## `vat_rates` (aliquote per paese — docs/04)
- `country_code` CHAR(2) PK, `vat_rate` DECIMAL(5,2)
- `is_eu` TINYINT (0 = extra-UE → export), `sort_order` INT (IT in testa), `updated_at`
- Seed migrazione 0003: UE-27 + GB + CH; modificabili da /admin/margini

## `receipt_counters` (numerazione ricevute pro-forma)
- `year` SMALLINT PK, `last_number` INT — progressivo per anno (PF-<anno>-<NNNN>),
  unico per le ricevute degli ordini e le pro-forma manuali

## `manual_receipts` (pro-forma manuali da /admin/proforma — docs/06)
- `id` PK, `receipt_number` VARCHAR(20) UNIQUE — dalla serie di
  `receipt_counters`, assegnato alla creazione e mai cambiato
- `status` VARCHAR(16) — `issued` | `cancelled` (+ `cancelled_at`): mai
  cancellate, l'annullata conserva il numero
- `user_id` FK NULL (ON DELETE SET NULL) — account da cui sono stati presi i dati
- `locale` ('it'|'en') — lingua di PDF ed email
- `customer_name`, `company` NULL, `email` NULL, `phone` NULL,
  `address_street|city|zip` NULL, `country_code`, `vat_number` (obbligatoria)
- `vat_scheme`, `vat_rate`, `vat_amount`, `total_items`, `total_amount`
  (imponibile righe), `shipping_amount`, `total_gross` — stessi significati e
  calcoli di `order_requests`; in più `vat_scheme = 'manual'` quando l'admin
  forza l'IVA a mano (0% o aliquota personalizzata, migrazione 0020)
- `discount_type` ('none'|'percent'|'amount'), `discount_value` (10 = 10% o
  10,00 €), `discount_amount` (euro, mai oltre la merce), `discount_label`
  NULL — sconto sul totale merce prima dell'IVA (migrazione 0021);
  `total_amount` resta il totale righe PRIMA dello sconto e l'imponibile è
  `total_amount − discount_amount + shipping_amount`
- `vat_reason` VARCHAR(500) NULL — dicitura IVA facoltativa delle scelte
  manuali, stampata sul PDF
- `lines_json` MEDIUMTEXT — righe `{sku, name, size_eu, size_us, barcode, qty,
  unit_price, subtotal}` (+ `list_price`, `discount_type`, `discount_value` sulle
  righe scontate) con i soli prezzi di vendita (`lines` è una parola
  riservata di MySQL)
- `notes` TEXT NULL (stampate sul PDF), `show_bank` TINYINT (coordinate per il
  bonifico su PDF ed email)
- `email_sent_at`, `email_sent_to` NULL — ultimo invio riuscito
- `created_at` (data di emissione), `updated_at`

## `ddt_counters` (numerazione DDT)
- `year` SMALLINT PK, `last_number` INT — progressivo per anno (DDT-<anno>-<NNNN>)

## `transport_documents` (DDT, /admin/ddt — docs/06)
- `id` PK, `ddt_number` VARCHAR(20) UNIQUE, `status` `issued` | `cancelled`
  (+ `cancelled_at`), mai cancellati
- `manual_receipt_id` FK NULL **oppure** `order_request_id` FK NULL (migrazione
  0029): destinatario, merce e lingua si leggono da lì; al massimo un DDT
  `issued` per documento (garantito da `TransportDocumentService`)
- `reason_other` (causale a mano, solo con `reason='other'`), `packages`, `weight_kg`,
  `appearance`, `port` ('prepaid'|'collect') NULL (migrazione 0030)
- `doc_date` DATE, `reason` ('sale'|'consignment'|'return'|'other'), `transport_by`
  NULL ('sender'|'recipient'|'carrier'), `carrier`, `notes` NULL
- `departure_place` NULL (= sede), `delivery_place` NULL (= indirizzo del
  cliente), `departure_date` DATE NULL, `departure_time` 'HH:MM' NULL
- `email_sent_at`, `email_sent_to` NULL — ultimo invio, da solo o allegato
- `created_at`, `updated_at`

Il carrello NON è a DB: vive nella sessione server-side (vedi 06/07).
