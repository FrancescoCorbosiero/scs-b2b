<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\ApiClientRepository;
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
 * - Sito collegato: rosso se non legge il listino da più di
 *   CATALOG_API_STALE_MINUTES (default 30) o se l'ultima chiamata dopo una
 *   lettura riuscita è stata rifiutata per token sbagliato.
 */
final class SyncHealth
{
    public function __construct(
        private readonly SyncLogRepository $syncLogs,
        private readonly ApiClientRepository $clients,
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

    /** @return array<string, mixed> */
    private function api(int $now): array
    {
        if ($this->config->str('CATALOG_API_TOKEN') === '') {
            return ['state' => 'off'];
        }
        $staleMinutes = max(5, $this->config->int('CATALOG_API_STALE_MINUTES', 30));
        $client = $this->clients->find(ApiClientRepository::CATALOG);
        $okAt = self::time($client['last_ok_at'] ?? null);
        $deniedAt = self::time($client['last_unauthorized_at'] ?? null);

        $state = 'ok';
        $reason = null;
        if ($okAt === null) {
            $state = 'warn';
            $reason = 'never';
        } elseif ($deniedAt !== null && $deniedAt > $okAt && $now - $deniedAt < $staleMinutes * 60) {
            // chiamate rifiutate DOPO l'ultima riuscita: token cambiato da una sola parte
            $state = 'error';
            $reason = 'unauthorized';
        } elseif ($now - $okAt > $staleMinutes * 60) {
            $state = 'error';
            $reason = 'stale';
        }

        $ok = (int) ($client['ok_requests'] ?? 0);
        $full = (int) ($client['full_responses'] ?? 0);

        return [
            'state' => $state,
            'reason' => $reason,
            'stale_minutes' => $staleMinutes,
            'last_ok_at' => $client['last_ok_at'] ?? null,
            'age_minutes' => $okAt !== null ? intdiv(max(0, $now - $okAt), 60) : null,
            'last_status' => isset($client['last_status']) ? (int) $client['last_status'] : null,
            'last_unauthorized_at' => $client['last_unauthorized_at'] ?? null,
            'user_agent' => $client['last_user_agent'] ?? null,
            'ok_requests' => $ok,
            // quota di 304: se resta ~0 il sito riscarica tutto ogni volta (ETag che non combacia)
            'unchanged_percent' => $ok > 0 ? (int) round(100 * ($ok - $full) / $ok) : null,
        ];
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
