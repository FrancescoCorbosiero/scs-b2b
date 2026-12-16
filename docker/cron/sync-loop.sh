#!/bin/sh
# Sidecar cron: esegue il sync del feed ogni FEED_SYNC_INTERVAL secondi
# (default 7200 = 2h) e, ogni SITE_CHECK_INTERVAL secondi (default 600 =
# 10 min), il controllo dei siti collegati all'API catalogo, che manda
# un'email quando un sito smette di leggere il listino (docs/10).
# Logga l'esito su logs/cron-sync.log.
set -u

INTERVAL="${FEED_SYNC_INTERVAL:-7200}"
TICK="${SITE_CHECK_INTERVAL:-600}"
[ "$TICK" -gt "$INTERVAL" ] && TICK="$INTERVAL"
LOG_FILE="/var/www/html/logs/cron-sync.log"

mkdir -p /var/www/html/logs

echo "[cron] avvio sync-loop, feed ogni ${INTERVAL}s, siti collegati ogni ${TICK}s" >> "$LOG_FILE"

# primo giro: attende che mysql e le migrazioni siano pronti
sleep 15

LAST_SYNC=0
while true; do
    NOW=$(date +%s)
    if [ $((NOW - LAST_SYNC)) -ge "$INTERVAL" ]; then
        LAST_SYNC=$NOW
        php /var/www/html/bin/sync-feed.php >> "$LOG_FILE" 2>&1
        echo "[cron] sync exit=$? — prossimo sync tra ${INTERVAL}s" >> "$LOG_FILE"
    fi
    php /var/www/html/bin/check-sites.php >> "$LOG_FILE" 2>&1
    sleep "$TICK"
done
