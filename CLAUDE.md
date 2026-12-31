# B2B Sneakers Catalog — b2b.shoesclothingstore.com

Piattaforma catalogo sneakers B2B in sola lettura, ad accesso riservato con
account personali creati dall'admin via invito email (più una password condivisa
"ospite" di transizione, `GUEST_LOGIN_ENABLED`), valida in tutta Europa
(UE-27 + UK/CH) e multi-lingua IT/EN (default IT).
I rivenditori possono chiedere l'attivazione del profilo da `/richiedi-accesso`
(dati aziendali + referente): l'admin approva e parte l'invito via email.
Senza login chiunque può sfogliare la **vetrina** `/vetrina`: lo stesso catalogo
senza alcun prezzo (`noindex`), linkata in evidenza dalla home.
Gli utenti sfogliano il catalogo (stock per taglia, prezzi netti VAT esclusa),
compongono un carrello e inviano una **richiesta d'ordine** che riceve subito le
istruzioni di pagamento via **bonifico bancario** (unico canale): l'ordine viene
**confermato dall'admin all'arrivo del pagamento**, momento in cui parte l'email
di conferma con la ricevuta pro-forma PDF. La **partita IVA è obbligatoria per
tutti i clienti** e il VAT si calcola alla richiesta in base al paese di
residenza (reverse charge per B2B UE, 22% per l'Italia). Con
`AUTO_DROPSHIP_ON_REQUEST=1` la richiesta crea subito l'ordine presso
GoldenSneakers con l'API ordini (docs/09) per bloccare lo stock prima del bonifico;
gli ordini dell'account si consultano da `/admin/ordini-fornitore`.
Oltre al feed, l'admin può importare **prodotti propri** (JSON/CSV nello stesso
formato del feed) da `/admin/prodotti-propri`: stanno in una sezione separata
del catalogo ("Disponibili in sede") e non vengono mai ordinati al fornitore.
Da `/admin/magazzino` tiene l'**inventario locale** (tabelle `warehouse_*`):
sezione solo admin e indipendente, mai in catalogo, vetrina, ordini o API.
Da `/admin/proforma` l'admin crea anche **pro-forma manuali** (stessa serie PF
delle ricevute degli ordini), le scarica in PDF e le invia al cliente, anche con il **DDT** allegato.
Il DDT (documento di trasporto, serie propria, registro in `/admin/ddt`) si crea
da pro-forma e richieste d'ordine e si invia al cliente quando decide l'admin.
Da `/admin/newsletter` l'admin scrive e invia una **newsletter** ai soli clienti
registrati che hanno dato il consenso (casella facoltativa al form di accesso o
dall'account), senza prezzi e con disiscrizione in ogni email (docs/11).
Da `/admin/email` scrive **email libere** (editor visuale o HTML) a indirizzi
singoli, clienti e liste salvate; quelle promozionali rispettano consenso e
disiscrizioni della newsletter (docs/14).
Gli **sconti** sono a discrezione dell'admin (docs/04 § Sconti): fissi per
cliente, per riga e sul totale di richieste d'ordine e pro-forma.
Il listino netto esce anche verso i **siti collegati** dall'API catalogo
`/api/v1/catalogo` (un token Bearer per sito, solo prodotti del feed, docs/10):
oggi la usa il catalogo vetrina di ignaziodalto.alpacode.it, che ci aggiunge il
proprio margine. I siti e i loro token (crea, ruota, sospendi, avvisi email) si
gestiscono da `/admin/integrazioni`.
Sito secondario del principale https://shoesclothingstore.com/ (WordPress, non toccarlo).

## Come usare questa documentazione

Leggi i file in `docs/` in ordine numerico PRIMA di scrivere codice:

| File | Contenuto |
|---|---|
| `docs/01-overview.md` | Obiettivo, utenti, flussi, cosa NON è in scope |
| `docs/02-architecture.md` | Stack, Docker, struttura repo target, build |
| `docs/03-feed-goldensneakers.md` | Feed fornitore: endpoint, auth, mapping, sync |
| `docs/04-pricing.md` | Piani markup (base/pro/max), formula prezzi, sicurezza |
| `docs/05-data-model.md` | Schema database |
| `docs/06-features.md` | Pagine e funzionalità dettagliate |
| `docs/07-security.md` | Auth, sessioni, hardening |
| `docs/08-roadmap.md` | Milestone di sviluppo + domande aperte |
| `docs/09-order-dropship.md` | Ordini GoldenSneakers con l'API ordini: crea, elenco, dettaglio (simulazione di default) |
| `docs/10-catalog-api.md` | API catalogo `/api/v1/catalogo` (un token per sito, `/admin/integrazioni`) per i siti collegati, es. ignaziodalto.alpacode.it |
| `docs/11-newsletter.md` | Newsletter agli iscritti da `/admin/newsletter`: consenso, editor, coda di invio dal cron, disiscrizione |
| `docs/14-email-libere.md` | Email libere da `/admin/email`: editor visuale/HTML, indirizzi, clienti, liste, consenso, coda condivisa con la newsletter |
| `docs/12-email-test.md` | Prova email da `/admin/prova-email`: anteprima e invio di prova di tutte le email, garanzie, come aggiungerne una |

Fixture reale del feed: `fixtures/goldensneakers-sample.json`.
Variabili d'ambiente: `.env.example` (documentato riga per riga).
Privacy, cookie e condizioni di vendita: `docs/13-legal.md` (testi, dati mancanti,
scelte da confermare). Le pagine sono sempre pubbliche.

## Stack (vincolante)

- PHP 8.3, Composer, micro-framework Slim 4 (o routing custom leggero), PDO/MySQL
- Template server-side (Twig), Tailwind CSS compilato in build, Alpine.js per interattività
- Niente SPA, niente Laravel, niente Node in runtime (Node solo per build asset)
- Deploy: Docker Compose su VPS (nginx + php-fpm + mysql + cron)

## Regole d'oro (non negoziabili)

1. **`offer_price` (prezzo wholesale del fornitore) non deve MAI raggiungere il client**:
   non in HTML, non in JSON, non in export, non in email al cliente, non nella
   ricevuta pro-forma, non nell'API catalogo. L'unico prezzo esposto è il netto di listino precalcolato
   con le regole margine admin (vedi `docs/04-pricing.md`).
2. Il **catalogo e tutto ciò che mostra prezzi** stanno dietro login e sono
   **non indicizzabili** (noindex + robots.txt). Fanno eccezione le pagine
   pubbliche di presentazione (`/`, `/spedizioni`, `/come-ordinare`,
   `/richiedi-accesso`): sono indicizzabili ma non espongono MAI prezzi o
   prodotti del feed. Il catalogo vive su `/catalogo`. La **vetrina**
   `/vetrina` è lo stesso catalogo aperto senza login ma SENZA prezzi: resta
   `noindex`, i prezzi si tolgono lato server dai dati (non solo dal markup)
   e i filtri/ordinamenti per prezzo vi sono ignorati.
3. La fonte di verità del catalogo è il feed GoldenSneakers: nessun CRUD prodotti.
   Unica aggiunta: i **prodotti propri** importati dall'admin da file nel formato
   del feed (`products.source = 'custom'`), mai mescolati ai prodotti del feed,
   mai toccati dal sync e mai inviati a GoldenSneakers.
4. Tutte le stringhe UI centralizzate e multi-lingua: `lang/it.php` (fonte di
   verità, default) + `lang/en.php` (stesse chiavi; fallback sull'italiano).
   Area admin ed email admin solo in italiano; email cliente e ricevuta nel
   locale del cliente. **I prezzi si mostrano sempre VAT esclusa.**
5. Prepared statements ovunque, escaping sistematico dell'output, CSRF su ogni POST.
6. Se una spec è ambigua o manca un dato (vedi `docs/08-roadmap.md` § Domande aperte):
   **chiedi, non assumere**.

## Comandi previsti

```bash
docker compose up -d              # ambiente locale (nginx, php, mysql)
composer install                  # dipendenze PHP
npm run build                     # compila Tailwind/Alpine in public/assets
php bin/sync-feed.php             # sync manuale del feed (idempotente)
php bin/migrate.php               # applica schema/migrazioni
php bin/send-newsletter.php       # spedisce un blocco della coda newsletter (di norma lo fa il cron)
bin/deploy.sh                     # deploy/aggiornamento in produzione (un solo comando)
```

## Processo di lavoro

- Procedi per milestone (`docs/08-roadmap.md`); a fine milestone riepiloga e verifica.
- Prima della milestone 1, presenta il piano (struttura cartelle, rotte, schema) per conferma.
- Usa `fixtures/goldensneakers-sample.json` come dato di sviluppo finché il token
  del feed non è configurato nel `.env`.
