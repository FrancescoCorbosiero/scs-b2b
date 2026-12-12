#!/bin/sh
# Sidecar cron:
#  - sync del feed ogni FEED_SYNC_INTERVAL secondi (default 7200 = 2h),
#    esito su logs/cron-sync.log;
#  - ogni NEWSLETTER_TICK secondi (default 60) spedisce un blocco della coda
#    newsletter (bin/send-newsletter.php, docs/11), esito su
#    logs/cron-newsletter.log (scrive solo quando c'è qualcosa da inviare).
set -u

INTERVAL="${FEED_SYNC_INTERVAL:-7200}"
TICK="${NEWSLETTER_TICK:-60}"
LOG_FILE="/var/www/html/logs/cron-sync.log"
NEWSLETTER_LOG="/var/www/html/logs/cron-newsletter.log"

mkdir -p /var/www/html/logs

echo "[cron] avvio sync-loop, sync ogni ${INTERVAL}s, newsletter ogni ${TICK}s" >> "$LOG_FILE"

# primo giro: attende che mysql e le migrazioni siano pronti
sleep 15

last_sync=0
while true; do
    now=$(date +%s)
    if [ $((now - last_sync)) -ge "$INTERVAL" ]; then
        php /var/www/html/bin/sync-feed.php >> "$LOG_FILE" 2>&1
        echo "[cron] exit=$? — prossimo sync tra ${INTERVAL}s" >> "$LOG_FILE"
        last_sync=$now
    fi
    php /var/www/html/bin/send-newsletter.php >> "$NEWSLETTER_LOG" 2>&1
    sleep "$TICK"
done
