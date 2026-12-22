# 07 — Sicurezza

> **Perimetro pubblico**: le sole pagine senza login sono `/`, `/spedizioni`,
> `/come-ordinare` e `/richiedi-accesso` — indicizzabili, senza prezzi né
> prodotti del feed — più la **vetrina** `/vetrina`: il catalogo SENZA prezzi,
> `noindex` e in `Disallow`. Nella vetrina i prezzi vengono tolti lato server
> dai dati passati ai template (card, JSON della scheda rapida, frammenti
> "Carica altri"), non nascosti col CSS; filtri e ordinamenti per prezzo sono
> ignorati lato server (niente bisezione sui prezzi via query string); niente
> carrello né export. Tutto il resto (catalogo con i prezzi, carrello, area
> personale, admin) resta dietro sessione e `noindex`; `public/robots.txt`
> elenca le sezioni escluse. Il modulo di richiesta profilo ha CSRF, honeypot e rate
> limit 3/ora per IP: l'account nasce **solo** dopo l'approvazione admin e la
> password la imposta il cliente col token monouso di invito.

## Autenticazione

- **Account clienti** (dalla M9): creati dall'admin (`/admin/clienti`) oppure
  approvando una richiesta arrivata da `/richiedi-accesso`; in nessun caso
  l'account si attiva da solo (il listino è riservato). Attivazione con
  **invito via email**: link monouso con scadenza (72h) per impostare la
  password — la password non viaggia MAI via email. A DB vive solo l'hash
  sha256 del token (`user_tokens`); un nuovo invito/reset invalida i
  precedenti; i tentativi con password invalida NON bruciano il token.
  Reset self-service con risposta **neutra** (mai rivelare se un'email
  esiste) e throttle (max 3 token/ora per utente). Password Argon2id,
  minimo 10 caratteri. Account disattivato → sessioni decadute al primo
  request (controllo in `CatalogAuthMiddleware`).
- **Catalogo (ospite, transizione)**: password unica condivisa in `.env` come
  `CATALOG_PASSWORD_HASH` (Argon2id). Attiva finché `GUEST_LOGIN_ENABLED=1`:
  spegnerla quando tutti i clienti hanno l'account.
- **Admin**: seconda password dedicata, `ADMIN_PASSWORD_HASH`, sessione separata
  (flag distinto in sessione, non riusare quella catalogo).
- Sessioni PHP: cookie `HttpOnly`, `Secure`, `SameSite=Lax`; rigenerare l'id al login;
  durata `SESSION_LIFETIME_DAYS` (default 7) con "ricordami".
- Rate limiting login su tabella `login_attempts`: lockout dopo 5 tentativi falliti
  in 15 minuti per (IP, scope — 'catalog' | 'admin' | 'user'), risposta generica
  senza rivelare il motivo esatto.
- Fornire `bin/hash-password.php` per generare gli hash da mettere in `.env`.

## Non indicizzabilità

- `robots.txt`: `Allow` solo per le pagine pubbliche di presentazione,
  `Disallow` per tutto il resto (vetrina compresa).
- Header `X-Robots-Tag` su ogni risposta dell'app (`RobotsMiddleware`):
  `index, follow` solo per le pagine pubbliche di presentazione (stesso elenco
  di robots.txt), `noindex, nofollow` per tutto il resto. Fino a novembre 2026
  lo mandava nginx con `noindex` su OGNI risposta, home compresa: le pagine
  pubbliche erano di fatto escluse dai motori nonostante il meta `index`.
- API catalogo (docs/10): un token Bearer per sito collegato, salvato solo
  come hash SHA-256 (lookup sull'hash, il token in chiaro si mostra una volta),
  rotazione con sovrapposizione e sospensione da `/admin/integrazioni`;
  nessuna sessione; API spenta (404) senza siti attivi.
- Meta robots noindex nel layout come cintura+bretelle.

## IP reale del client dietro Caddy (critico per il rate limiting)

L'app riceve il traffico da Caddy Docker Proxy: senza configurazione, l'IP visto
da PHP è quello del container Caddy e **tutto il rate limiting per IP (login,
form ordine) diventa un lockout globale**. Obbligatorio:

- nginx: `set_real_ip_from` sulla subnet della network Docker `caddy` +
  `real_ip_header X-Forwarded-For`, così `REMOTE_ADDR` arriva già corretto a PHP.
- In alternativa, un helper `ClientIp::resolve()` che accetta `X-Forwarded-For`
  SOLO se `REMOTE_ADDR` appartiene alla subnet fidata del proxy (mai fidarsi
  dell'header in modo incondizionato: è spoofabile).
- Test esplicito: due "client" con IP diversi non devono condividere il contatore
  di `login_attempts`.
- Analogamente, il TLS termina su Caddy e internamente il traffico è HTTP: fidarsi
  di `X-Forwarded-Proto` (dalla stessa subnet) per marcare la richiesta come HTTPS,
  altrimenti i cookie `Secure` e gli URL assoluti generati risultano errati.
  In produzione forzare comunque cookie `Secure=true` via config (`APP_ENV=production`).

## Hardening applicativo

- CSRF token per sessione su ogni POST (login incluso), verifica costante-time.
- Output escaping: Twig autoescape sempre attivo; niente `|raw` su dati del feed
  o input utente.
- PDO con prepared statements; nessuna concatenazione SQL.
- Validare/sanificare i dati del feed a sync (tipi, lunghezze, URL immagine con
  whitelist di host `goldensneakers.net`). L'import dei prodotti propri usa
  le stesse regole; per le immagini ammette anche `shoesclothingstore.com`
  (`CustomProductService::IMAGE_DOMAINS`, da tenere allineato alla CSP).
- Header nginx: `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`,
  `Referrer-Policy: same-origin`. La CSP (self + host immagini del fornitore e
  del sito principale + badge alpacode.it) la manda l'app:
  `src/Middleware/ContentSecurityPolicyMiddleware.php`, così arriva in
  produzione con il deploy normale senza ricaricare nginx.
- Honeypot + rate limit sul form ordine (3/ora per IP) per lo spam.
- Upload solo in area admin (dietro login admin + CSRF):
  - etichetta di spedizione per gli ordini dropship storici (PDF/immagine,
    max 10 MB), inoltrata al fornitore;
  - file di import dei prodotti propri (JSON/CSV, max 5 MB / 10.000 righe):
    letto in memoria, validato per intero prima di scrivere, **mai salvato**
    su disco né servito; gli errori riportano riga, SKU e campo (escaped da
    Twig), non il contenuto grezzo del file.

## Segreti e dati riservati

- `FEED_BEARER_TOKEN`, hash password, credenziali SMTP e DB: SOLO in `.env`
  (gitignored). `.env.example` con placeholder.
- `offer_price`: vedi CLAUDE.md Regola d'oro n.1. In particolare controllare i punti
  facili da sbagliare: export Excel/CSV, endpoint JSON del carrello, email cliente,
  messaggi di errore/log esposti. Le pro-forma manuali (`/admin/proforma`)
  contengono solo i prezzi scritti dall'admin, e la ricerca SKU che le
  precompila (`/admin/proforma/prodotto`, solo admin) restituisce il prezzo di
  listino, mai `offer_price`.
- Log in `logs/` fuori dal document root; mai loggare token o password.
  Ci scrive anche nginx (`nginx-access.log`, `nginx-error.log`); il cron
  cancella ogni giorno le righe più vecchie di 6 mesi (`bin/prune-logs.php`).

## Robustezza

- Error handler globale: pagina di errore cortese, dettagli solo a log.
- Sync feed transazionale (vedi 03): un feed rotto non deve mai svuotare il catalogo.
- Backup: documentare nel README un dump mysql giornaliero (cron) su volume/host.
