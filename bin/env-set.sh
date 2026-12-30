#!/usr/bin/env bash
# Cambia in modo sicuro uno o più valori NON segreti del .env.
#
# Uso (dalla root del repo):
#   bin/env-set.sh CHIAVE="valore" [CHIAVE="valore"…]
#   bin/env-set.sh --show CHIAVE …       # mostra anche questa chiave, senza toccarla
#   bin/env-set.sh --dry-run …           # solo anteprima
#   bin/env-set.sh --yes …               # senza chiedere conferma
#
# Mostra prima e dopo delle sole chiavi indicate, chiede conferma, salva una
# copia (.env.backup-<data>, stessi permessi) e controlla che il resto del file
# sia rimasto identico: se no rimette la copia. Rilanciarlo non fa danni.
# Password, token e chiavi non passano di qui: finirebbero nella cronologia
# della shell.
#
# I container leggono il .env solo quando vengono creati: dopo la modifica serve
# bin/deploy.sh (o `docker compose up -d`; `restart` non basta).

set -euo pipefail
umask 077
export LC_ALL=C

cd "$(dirname "$0")/.."

ENV_FILE=.env
DRY_RUN=0
YES=0
KEYS=()
VALUES=()
SHOW=()

fail() { printf '✗ %s\n' "$*" >&2; exit 1; }

check_key() {
    [[ "$1" =~ ^[A-Z][A-Z0-9_]*$ ]] || fail "nome di chiave non valido: $1"
    if [[ "$1" =~ (PASS|HASH|TOKEN|SECRET|KEY|CREDENTIAL|DSN) ]]; then
        fail "$1 sembra un segreto: modificalo a mano nel .env"
    fi
}

while [ $# -gt 0 ]; do
    case "$1" in
        --dry-run) DRY_RUN=1 ;;
        --yes) YES=1 ;;
        --show)
            [ $# -ge 2 ] || fail "--show vuole una chiave"
            shift
            check_key "$1"
            SHOW+=("$1")
            ;;
        -h|--help) sed -n '2,19p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        -*) fail "opzione sconosciuta: $1 (vedi --help)" ;;
        *=*)
            key="${1%%=*}"
            value="${1#*=}"
            check_key "$key"
            # caratteri che dotenv e docker compose interpretano, ognuno a modo suo
            case "$value" in
                *[\"\\\$\`]* | *[[:cntrl:]]*) fail "$key: il valore non può contenere \" \\ \$ \` o a capo" ;;
            esac
            for seen in ${KEYS[@]+"${KEYS[@]}"}; do
                [ "$seen" != "$key" ] || fail "$key è indicata due volte"
            done
            KEYS+=("$key")
            VALUES+=("$value")
            ;;
        *) fail "argomento non riconosciuto: $1 (serve CHIAVE=\"valore\")" ;;
    esac
    shift
done
[ $((${#KEYS[@]} + ${#SHOW[@]})) -gt 0 ] || fail "nessuna chiave indicata (vedi --help)"
[ -f "$ENV_FILE" ] || fail ".env non trovato in $(pwd)"
[ -r "$ENV_FILE" ] || fail ".env non leggibile da questo utente"

# spazio e tab per esteso: i vecchi mawk (Debian, Ubuntu) non conoscono [[:space:]]
TAB="$(printf '\t')"
pattern() { printf '^[ %s]*(export[ %s]+)?%s[ %s]*=' "$TAB" "$TAB" "$1" "$TAB"; }
current() { grep -E "$(pattern "$1")" "$2" | tr -d '\r' || true; }
count() { grep -cE "$(pattern "$1")" "$2" || true; }

for key in ${KEYS[@]+"${KEYS[@]}"}; do
    [ "$(count "$key" "$ENV_FILE")" -le 1 ] || fail "$key compare più volte nel .env: lascia una riga sola e riprova"
done

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
cp "$ENV_FILE" "$work/before"
cp "$work/before" "$work/after"

changed=0
echo "Modifiche a $(pwd)/.env"
for i in ${KEYS[@]+"${!KEYS[@]}"}; do
    key="${KEYS[$i]}"
    line="$key=\"${VALUES[$i]}\""
    old="$(current "$key" "$work/before")"
    echo
    if [ "$old" = "$line" ]; then
        printf '  = %s   (già così)\n' "$line"
        continue
    fi
    changed=1
    if [ -n "$old" ]; then
        printf '  - %s\n  + %s\n' "$old" "$line"
        LINE="$line" PATTERN="$(pattern "$key")" awk '
            $0 ~ ENVIRON["PATTERN"] { cr = /\r$/ ? "\r" : ""; print ENVIRON["LINE"] cr; next } { print }
        ' "$work/after" > "$work/next"
    else
        printf '  + %s   (nuova)\n' "$line"
        { awk '{ print }' "$work/after"; printf '%s\n' "$line"; } > "$work/next"
    fi
    mv "$work/next" "$work/after"
done
if [ ${#SHOW[@]} -gt 0 ]; then
    printf '\nDa controllare (non modificate)\n'
    for key in "${SHOW[@]}"; do
        shown="$(current "$key" "$work/before")"
        printf '    %s\n' "${shown:-$key non presente}"
    done
fi
echo

if [ "$changed" -eq 0 ]; then
    echo "Niente da cambiare."
    exit 0
fi

# tutto ciò che non è una chiave richiesta deve restare uguale, riga per riga
others() {
    awk -v keys="${KEYS[*]}" '
        BEGIN { n = split(keys, k, " ") }
        { for (i = 1; i <= n; i++) if ($0 ~ ("^[ \t]*(export[ \t]+)?" k[i] "[ \t]*=")) next; print }
    ' "$1"
}
others "$work/before" > "$work/others-before"
others "$work/after" > "$work/others-after"
cmp -s "$work/others-before" "$work/others-after" || fail "controllo interno fallito: .env non toccato"

if [ "$DRY_RUN" -eq 1 ]; then
    echo "Solo anteprima: .env non toccato."
    exit 0
fi
[ -w "$ENV_FILE" ] || fail ".env non scrivibile da questo utente: riprova con l'utente che fa il deploy"
if [ "$YES" -eq 0 ]; then
    [ -t 0 ] || fail "serve un terminale per la conferma (oppure --yes): .env non toccato"
    read -r -p "Scrivo queste modifiche? [s/N] " answer
    case "$answer" in
        s|S|si|SI|Si|sì) ;;
        *) echo "Annullato: .env non toccato."; exit 0 ;;
    esac
fi
cmp -s "$work/before" "$ENV_FILE" || fail ".env è cambiato nel frattempo: non toccato, rilancia lo script"

backup=".env.backup-$(date +%Y%m%d-%H%M%S)"
[ ! -e "$backup" ] || backup="$backup-$$"
cp -p "$ENV_FILE" "$backup"
cmp -s "$work/before" "$backup" || fail "copia di sicurezza non riuscita: .env non toccato"

# scrive nello stesso file, così restano proprietario, permessi ed eventuali link
if ! cat "$work/after" > "$ENV_FILE" || ! cmp -s "$work/after" "$ENV_FILE"; then
    cat "$backup" > "$ENV_FILE" || fail "scrittura non riuscita: ripristina a mano con: cp -p $backup .env"
    fail "scrittura non riuscita: ho rimesso il .env di prima"
fi

echo "✓ .env aggiornato. Copia di prima: $backup"
echo "  Per tornare indietro:  cp -p $backup .env"
echo "  Per applicare:         bin/deploy.sh"
