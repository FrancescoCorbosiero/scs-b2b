#!/bin/sh
# Sidecar cron:
#  - sync del feed ogni FEED_SYNC_INTERVAL secondi (default 7200 = 2h),
#    esito su logs/cron-sync.log;
#  - ogni SITE_CHECK_INTERVAL secondi (default 600 = 10 min) il controllo dei
#    siti collegati all'API catalogo, che manda un'email quando un sito smette
#    di leggere il listino (docs/10), stesso log;
#  - ogni NEWSLETTER_TICK secondi (default 60) spedisce un blocco della coda
#    newsletter (bin/send-newsletter.php, docs/11), esito su
#    logs/cron-newsletter.log (scrive solo quando c'è qualcosa da inviare).
#  - una volta al giorno toglie dai file in logs/ le righe più vecchie di
#    6 mesi (bin/prune-logs.php, docs/13).
# Il giro del loop dura NEWSLETTER_TICK: gli altri intervalli scattano al primo
# giro utile.
set -u

INTERVAL="${FEED_SYNC_INTERVAL:-7200}"
SITE_INTERVAL="${SITE_CHECK_INTERVAL:-600}"
TICK="${NEWSLETTER_TICK:-60}"
LOG_FILE="/var/www/html/logs/cron-sync.log"
NEWSLETTER_LOG="/var/www/html/logs/cron-newsletter.log"

mkdir -p /var/www/html/logs

echo "[cron] avvio sync-loop, feed ogni ${INTERVAL}s, siti collegati ogni ${SITE_INTERVAL}s, newsletter ogni ${TICK}s" >> "$LOG_FILE"

# primo giro: attende che mysql e le migrazioni siano pronti
sleep 15

LAST_SYNC=0
LAST_SITE_CHECK=0
LAST_PRUNE=0
while true; do
    NOW=$(date +%s)
    if [ $((NOW - LAST_SYNC)) -ge "$INTERVAL" ]; then
        LAST_SYNC=$NOW
        php /var/www/html/bin/sync-feed.php >> "$LOG_FILE" 2>&1
        echo "[cron] sync exit=$? — prossimo sync tra ${INTERVAL}s" >> "$LOG_FILE"
    fi
    if [ $((NOW - LAST_SITE_CHECK)) -ge "$SITE_INTERVAL" ]; then
        LAST_SITE_CHECK=$NOW
        php /var/www/html/bin/check-sites.php >> "$LOG_FILE" 2>&1
    fi
    if [ $((NOW - LAST_PRUNE)) -ge 86400 ]; then
        LAST_PRUNE=$NOW
        php /var/www/html/bin/prune-logs.php >> "$LOG_FILE" 2>&1
    fi
    php /var/www/html/bin/send-newsletter.php >> "$NEWSLETTER_LOG" 2>&1
    sleep "$TICK"
done
