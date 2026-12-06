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
    step "Aggiornamento codice (git pull --ff-only)"
    if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
        fail "modifiche locali non committate sul VPS: risolvile prima del deploy"
    fi
    before="$(git rev-parse HEAD)"
    git pull --ff-only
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

if [ "$SYNC" -eq 1 ]; then
    step "Sync del feed"
    if ! dc exec -T php php bin/sync-feed.php; then
        printf '\033[33m⚠ Sync del feed non riuscito: deploy completato comunque, dettagli in /admin/sync\033[0m\n'
    fi
fi

step "Stato"
dc ps
printf '\n\033[32m✓ Deploy completato\033[0m\n'
