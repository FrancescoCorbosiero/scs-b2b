#!/usr/bin/env bash
# Deploy/aggiornamento in produzione sul VPS: un solo comando invece dei passi
# a mano. Idempotente: va bene sia al primo avvio sia a ogni aggiornamento.
#
# Uso (dalla root del repo):
#   bin/deploy.sh              # pull + build + container + composer + migrazioni + sync
#   bin/deploy.sh --no-pull    # deploy del codice già presente (niente git pull)
#   bin/deploy.sh --no-sync    # salta il sync del feed finale
#
# Si ferma al primo passo che fallisce. Il sync finale invece NON fa fallire
# il deploy: se il feed ha problemi l'app è comunque aggiornata, e l'esito
# resta in /admin/sync.

set -euo pipefail

cd "$(dirname "$0")/.."

PULL=1
SYNC=1
for arg in "$@"; do
    case "$arg" in
        --no-pull) PULL=0 ;;
        --no-sync) SYNC=0 ;;
        -h|--help) sed -n '2,12p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Opzione sconosciuta: $arg (vedi --help)" >&2; exit 2 ;;
    esac
done

step() { printf '\n\033[1m==> %s\033[0m\n' "$*"; }
fail() { printf '\033[31m✗ %s\033[0m\n' "$*" >&2; exit 1; }

dc() { docker compose "$@"; }

step "Controlli preliminari"
[ -f .env ] || fail ".env mancante: cp .env.example .env e compilarlo"
command -v docker >/dev/null || fail "docker non trovato"
command -v npm >/dev/null || fail "npm non trovato (serve per compilare gli asset)"
docker network inspect caddy >/dev/null 2>&1 \
    || fail "network esterna 'caddy' assente: Caddy Docker Proxy è avviato?"

if [ "$PULL" -eq 1 ]; then
    step "Aggiornamento codice (git pull --rebase)"
    if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
        fail "modifiche locali non committate sul VPS: risolvile prima del deploy"
    fi
    before="$(git rev-parse HEAD)"
    # --rebase e non --ff-only: sul VPS possono esserci commit locali mai
    # pushati (es. logo e foto reali): si rimettono sopra il codice nuovo.
    # In caso di conflitto si annulla tutto e il deploy si ferma.
    if ! git pull --rebase; then
        git rebase --abort 2>/dev/null || true
        fail "git pull --rebase fallito (conflitto con commit locali del VPS?): nulla è cambiato"
    fi
    if [ "$(git rev-parse HEAD)" != "$before" ]; then
        # il pull può aver cambiato QUESTO script mentre bash lo sta leggendo:
        # si riparte dalla versione nuova, senza ripetere il pull
        args=(--no-pull)
        [ "$SYNC" -eq 0 ] && args+=(--no-sync)
        exec "$0" "${args[@]}"
    fi
fi
echo "Versione: $(git log -1 --format='%h %s')"

step "Build asset (Tailwind/Alpine → public/assets)"
npm ci --no-audit --no-fund
npm run build

step "Container (build + avvio)"
mkdir -p var logs
dc up -d --build --remove-orphans

step "Permessi var/ e logs/ (www-data)"
# via container come root: niente sudo sull'host
dc exec -T -u root php chown -R www-data:www-data var logs

step "Dipendenze PHP (composer install --no-dev)"
dc exec -T php composer install --no-dev --optimize-autoloader --no-interaction

step "Migrazioni database"
dc exec -T php php bin/migrate.php --wait=60

step "Ricarica PHP-FPM (svuota OPcache)"
# USR2 = reload graceful: le richieste in corso finiscono, niente downtime
dc exec -T php kill -USR2 1

step "Riavvio cron (rilegge docker/cron/sync-loop.sh)"
# lo script del loop è montato ma la shell lo ha già letto: senza riavvio
# il cron continuerebbe col loop vecchio (es. senza l'invio newsletter).
# Un blocco newsletter interrotto qui finisce tra i "non partiti" (Riprova).
dc restart cron

step "Ricarica nginx (config aggiornata)"
# rilegge docker/nginx/*.conf; se la config è invalida si ferma qui e
# nginx continua a girare con quella vecchia
dc exec -T web nginx -t
dc exec -T web nginx -s reload

step "Controllo che il sito risponda"
ok=0
for _ in 1 2 3 4 5 6; do
    code="$(dc exec -T web wget -S -O /dev/null http://127.0.0.1/ 2>&1 | awk '/HTTP\//{c=$2} END{print c}')" || true
    if [ "${code:-}" = "200" ]; then ok=1; break; fi
    sleep 5
done
if [ "$ok" -eq 1 ]; then
    echo "Sito OK (HTTP 200 da nginx → php-fpm)"
else
    echo "Risposta: HTTP ${code:-nessuna}. Provo a riavviare php e web..." >&2
    dc up -d --force-recreate php web
    sleep 5
    code="$(dc exec -T web wget -S -O /dev/null http://127.0.0.1/ 2>&1 | awk '/HTTP\//{c=$2} END{print c}')" || true
    [ "${code:-}" = "200" ] || fail "il sito risponde ancora HTTP ${code:-nessuna}: docker compose logs php web, e logs/nginx-error.log"
    echo "Sito OK dopo il riavvio"
fi

if [ "$SYNC" -eq 1 ]; then
    step "Sync del feed"
    if ! dc exec -T php php bin/sync-feed.php; then
        printf '\033[33m⚠ Sync del feed non riuscito: deploy completato comunque, dettagli in /admin/sync\033[0m\n'
    fi
fi

step "Stato"
dc ps
printf '\n\033[32m✓ Deploy completato\033[0m\n'
