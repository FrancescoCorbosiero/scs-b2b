<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\SyncLogRepository;
use App\Support\Config;

/**
 * Stato del sync per la dashboard admin: il download del feed GoldenSneakers
 * e la lettura del listino da parte dei siti collegati (API catalogo, docs/10).
 *
 * Stati: ok (verde), warn (giallo), error (rosso), off (non configurato).
 * - Feed: rosso se l'ultimo download riuscito è più vecchio di due giri del
 *   cron (+15 min) o se non ce n'è mai stato uno; giallo se l'ultimo giro è
 *   fallito ma il listino non è ancora vecchio.
 * - Siti collegati: uno stato per sito (LinkedSiteService::health), rosso se
 *   non legge il listino da più dei suoi minuti di tolleranza (default
 *   CATALOG_API_STALE_MINUTES = 30) o se dopo l'ultima lettura riuscita usa
 *   un token non più valido. I siti sospesi non contano.
 */
final class SyncHealth
{
    public function __construct(
        private readonly SyncLogRepository $syncLogs,
        private readonly LinkedSiteService $linkedSites,
        private readonly Config $config,
    ) {
    }

    /**
     * @return array{state: string, feed: array<string, mixed>, api: array<string, mixed>}
     */
    public function report(?int $now = null): array
    {
        $now ??= time();
        $feed = $this->feed($now);
        $api = $this->api($now);
        $rank = ['off' => 0, 'ok' => 1, 'warn' => 2, 'error' => 3];
        $state = $rank[$feed['state']] >= $rank[$api['state']] ? $feed['state'] : $api['state'];

        return ['state' => $state, 'feed' => $feed, 'api' => $api];
    }

    /** @return array<string, mixed> */
    private function feed(int $now): array
    {
        $interval = max(60, $this->config->int('FEED_SYNC_INTERVAL', 7200));
        $staleAfter = 2 * $interval + 900;
        $lastOk = $this->syncLogs->latestFeedOk();
        $lastRun = $this->syncLogs->latestFeed();
        $failures = $this->syncLogs->feedFailureStreak();
        $okAt = $lastOk !== null ? self::time($lastOk['finished_at'] ?? null) : null;

        $state = 'ok';
        if ($lastRun === null) {
            $state = 'warn';
        } elseif ($okAt === null || $now - $okAt > $staleAfter) {
            $state = 'error';
        } elseif ($failures > 0) {
            $state = 'warn';
        }

        return [
            'state' => $state,
            'last_ok_at' => $lastOk['finished_at'] ?? null,
            'age_minutes' => $okAt !== null ? intdiv(max(0, $now - $okAt), 60) : null,
            'stale_after_minutes' => intdiv($staleAfter, 60),
            'interval_minutes' => intdiv($interval, 60),
            'failures' => $failures,
            'last_error' => $failures > 0 ? ($lastRun['message'] ?? null) : null,
            'last_run_at' => $lastRun['finished_at'] ?? null,
        ];
    }

    /**
     * Stato complessivo dei siti collegati: il peggiore tra i siti attivi;
     * off se non ce n'è nessuno (API spenta).
     *
     * @return array{state: string, sites: list<array<string, mixed>>, active: int}
     */
    private function api(int $now): array
    {
        $sites = $this->linkedSites->healthAll($now);
        $rank = ['off' => 0, 'ok' => 1, 'warn' => 2, 'error' => 3];
        $state = 'off';
        $active = 0;
        foreach ($sites as $site) {
            if ($site['state'] === 'off') {
                continue;
            }
            $active++;
            if ($rank[$site['state']] > $rank[$state]) {
                $state = $site['state'];
            }
        }

        return ['state' => $state, 'sites' => $sites, 'active' => $active];
    }

    private static function time(mixed $value): ?int
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $ts = strtotime($value);

        return $ts === false ? null : $ts;
    }
}
