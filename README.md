# B2B Sneakers Catalog — b2b.shoesclothingstore.com

Catalogo sneakers B2B in sola lettura, dietro password condivisa. Gli utenti
sfogliano il catalogo (stock per taglia, prezzi per piano Base/Pro/Max),
compongono un carrello e inviano una **richiesta d'ordine via email** — nessun
checkout/pagamento. La fonte di verità del catalogo è il feed GoldenSneakers.

La specifica completa è in [`docs/`](docs/) (leggere in ordine 01→08).
Le regole non negoziabili sono in [`CLAUDE.md`](CLAUDE.md) — su tutte:
**`offer_price` (costo wholesale) non deve MAI raggiungere il client.**

## Stack

PHP 8.3 · Slim 4 + PHP-DI · Twig · PDO/MySQL 8 · Tailwind CSS + Alpine.js
(compilati in build, niente Node in runtime) · PHPMailer · Docker Compose.

## Setup locale (Docker)

```bash
cp .env.example .env
php bin/hash-password.php "password-catalogo"   # → CATALOG_PASSWORD_HASH nel .env
php bin/hash-password.php "password-admin"      # → ADMIN_PASSWORD_HASH nel .env
# ⚠ nel .env racchiudi gli hash tra APICI SINGOLI ('$argon2id$...'):
#   contengono "$" e Docker Compose altrimenti li interpola mutilandoli

npm ci && npm run build                          # asset in public/assets/

docker compose -f docker-compose.dev.yml up -d
docker compose -f docker-compose.dev.yml exec php composer install
docker compose -f docker-compose.dev.yml exec php php bin/migrate.php --wait=60
docker compose -f docker-compose.dev.yml exec php php bin/sync-feed.php   # FEED_SOURCE=fixture
```

- App: http://localhost:8080 — Mailpit (email di test): http://localhost:8025
- Con `FEED_SOURCE=fixture` il sync legge `fixtures/goldensneakers-dev.json`
  (12 SKU realistici); quando il proprietario fornisce il token, impostare
  `FEED_SOURCE=live` e `FEED_BEARER_TOKEN` nel `.env`.

### Sviluppo senza Docker (facoltativo)

`DB_DRIVER=sqlite` + `DB_NAME=var/dev.sqlite` fanno girare l'app su SQLite con
`php -S localhost:8080 -t public` — solo per sviluppo/test: lo schema ufficiale
resta MySQL (`database/migrations/`).

## Test e analisi statica

```bash
composer test    # PHPUnit (formula pricing, adapter feed, carrello, rate limiting, sync)
composer stan    # PHPStan livello 6
```

## Deploy su VPS (dietro Caddy Docker Proxy)

Il VPS ha già `lucaslorentz/caddy-docker-proxy` che possiede le porte 80/443,
gestisce TLS/ACME e instrada verso i container sulla network esterna `caddy`.
`docker-compose.yml` rispetta i vincoli: nessuna porta pubblicata, solo il
servizio `web` sta sulla network `caddy`, config via label.

```bash
git clone <repo> && cd scs-b2b
cp .env.example .env               # compilare TUTTO (hash, DB, SMTP, token feed)
docker network inspect caddy >/dev/null   # la network esterna deve esistere
bin/deploy.sh
```

**Ogni aggiornamento successivo è un solo comando**, dalla root del repo sul VPS:

```bash
bin/deploy.sh
```

Fa in ordine, fermandosi al primo errore: `git pull --rebase` (eventuali
commit locali del VPS, es. logo/foto, restano sopra il codice nuovo), build asset
(`npm ci && npm run build`), `docker compose up -d --build`, permessi di
`var/` e `logs/`, `composer install --no-dev`, migrazioni, reload di PHP-FPM
(OPcache), reload di nginx con controllo che il sito risponda 200 (se no
ricrea php e web) e sync del feed (un sync fallito non fa fallire il deploy: l'esito
resta in `/admin/sync`). Opzioni: `--no-pull`, `--no-sync`.

Il DNS di `b2b.shoesclothingstore.com` deve puntare al VPS: Caddy emette il
certificato al primo accesso.

### Cron del feed

Il container `cron` esegue `php bin/sync-feed.php` ogni `FEED_SYNC_INTERVAL`
secondi (default 7200 = 2h) e logga su `logs/cron-sync.log`. Ogni run è
registrato anche in tabella `sync_logs` (visibile in `/admin/sync`, dove c'è
anche il pulsante "Sincronizza ora"). Dopo un cambio di percentuali in `.env`:

```bash
docker compose exec php php bin/sync-feed.php --reprice
```

### IP reale del client (rate limiting)

nginx accetta `X-Forwarded-For` dalle subnet Docker private
(`docker/nginx/default.conf`, direttive `set_real_ip_from`). Per restringere
alla sola subnet della network `caddy`:

```bash
docker network inspect caddy | grep Subnet
# → sostituire le set_real_ip_from in docker/nginx/default.conf
```

Senza questa configurazione tutti i client sembrerebbero l'IP di Caddy e il
lockout del login diventerebbe globale.

## Email via AWS SES

L'app parla SMTP standard (PHPMailer), quindi SES si usa dal suo endpoint
SMTP senza dipendenze AWS nel codice. Setup una tantum nella console SES:

1. **Regione**: scegline una europea (es. `eu-south-1` Milano o
   `eu-central-1` Francoforte) e restaci per tutti i passi.
2. **Identità verificata**: SES → Identities → *Create identity* →
   dominio `shoesclothingstore.com` con **DKIM Easy** → aggiungi i 3 CNAME
   proposti nel DNS (Cloudflare, con nuvoletta **grigia**: sono record di
   verifica, non vanno proxati). Aggiungi/aggiorna anche il record SPF
   (`TXT`: `v=spf1 include:amazonses.com ~all`). Il `MAIL_FROM_ADDRESS`
   (`noreply@shoesclothingstore.com`) deve appartenere al dominio verificato.
3. **Credenziali SMTP**: SES → *SMTP settings* → *Create SMTP credentials*.
   ⚠ Sono uno username/password dedicati (derivati da IAM), NON l'access
   key: usa esattamente quelli mostrati alla creazione.
4. **Uscita dalla sandbox**: SES → *Account dashboard* → *Request
   production access*. In sandbox si può spedire SOLO verso indirizzi
   verificati: l'email di riepilogo ai clienti fallirebbe (la richiesta
   d'ordine resta comunque salvata a DB, flag `email_customer_sent=0`).

Poi nel `.env` (e `docker compose up -d`):

```dotenv
SMTP_HOST=email-smtp.eu-south-1.amazonaws.com
SMTP_PORT=587
SMTP_USER=<SES SMTP username>
SMTP_PASSWORD='<SES SMTP password>'   # apici singoli se contiene "$"
SMTP_ENCRYPTION=tls
MAIL_FROM_ADDRESS=noreply@shoesclothingstore.com
```

Nota: l'email admin ha `Reply-To` impostato al cliente, quindi da
`info@shoesclothingstore.com` puoi rispondere direttamente alla richiesta.
Test rapido dopo la configurazione: da `/admin/prova-email` controlla il
collegamento e spediscitene una.

## Logo

Il logo è servito da **`public/logo.png`** (usato grande nelle pagine di login
e piccolo nell'header, con ridimensionamento responsive). Il file committato è
un segnaposto: sostituirlo caricando il logo reale **con lo stesso percorso e
nome file** (`public/logo.png`, formato PNG, meglio se con sfondo trasparente e
orientamento orizzontale ~3:1 — il segnaposto è 900×260). Nessun'altra modifica
è necessaria; eventualmente svuotare la cache del browser per vederlo subito.

In testa ai DDT esce invece `public/logo-documenti.png`: lo stesso logo in nero su
fondo trasparente, per la stampa su foglio bianco. Se il logo cambia, aggiornare
anche questo.

## Cambiare un valore del `.env`

Per i dati non segreti (contatti, dati dell'impresa, opzioni) c'è uno script che
mostra prima e dopo, chiede conferma e salva una copia del file:

```bash
bin/env-set.sh LEGAL_REA="BA-675892" CONTACT_OWNER_NAME="Vanessa Devincenzo"
bin/deploy.sh   # o docker compose up -d: con `restart` i container tengono i valori vecchi
```

Password, token e hash si modificano a mano. `bin/env-set.sh --help` per le opzioni.
Le copie `.env.backup-*` contengono i segreti: cancellarle quando non servono più.

## Rotazione password e token

1. **Password catalogo/admin**: `php bin/hash-password.php "nuova-password"`,
   aggiornare `CATALOG_PASSWORD_HASH` / `ADMIN_PASSWORD_HASH` nel `.env`, poi
   `docker compose up -d`. Le sessioni attive restano valide fino a
   scadenza (7 giorni di default): per invalidarle subito riavviare anche il
   container `php` dopo aver cambiato il nome cookie o attendere la scadenza.
2. **Token feed**: aggiornare `FEED_BEARER_TOKEN` nel `.env` e
   `docker compose up -d`. Il token non è mai committato né loggato.

## Backup database

Dump giornaliero via cron dell'host (esempio, ore 3:30):

```cron
30 3 * * * cd /path/scs-b2b && docker compose exec -T mysql sh -c 'exec mysqldump -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"' | gzip > /var/backups/b2b-$(date +\%F).sql.gz
```

Conservare almeno 14 giorni; le richieste d'ordine (`order_requests`) sono
l'unico dato non ricostruibile dal feed.

## Struttura del repo

Vedi `docs/02-architecture.md` § "Struttura repo target" (rispettata 1:1).
Punti d'ingresso: `public/index.php` (web), `bin/sync-feed.php` (cron),
`bin/migrate.php` (schema), `bin/hash-password.php` (utility).

## Domande aperte (per il proprietario)

Restano quelle di `docs/08-roadmap.md`: percentuali reali dei piani (ora
30/25/20 placeholder in `.env`), comportamento del rounding (il sample del
feed suggerisce `none`, il default configurato è `whole`: decidere 74,54 € vs
75 €), credenziali SMTP reali, eventale testo privacy sul form ordine.
