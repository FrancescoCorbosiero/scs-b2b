<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\ApiClientRepository;
use App\Repository\LinkedSiteRepository;
use App\Repository\SettingsRepository;
use App\Support\Config;

/**
 * Siti collegati all'API catalogo (docs/10): un token per sito.
 *
 * - Il token è `scs_` + 48 cifre esadecimali casuali; se ne salva solo
 *   l'hash SHA-256 e lo si mostra in chiaro una volta sola, alla creazione o
 *   alla rotazione.
 * - Rotazione con sovrapposizione: il token precedente resta valido per le
 *   ore scelte (OVERLAP_HOURS), così il sito collegato si aggiorna senza buchi.
 * - CATALOG_API_TOKEN del .env diventa da solo il primo sito (importEnvToken):
 *   ignaziodalto continua a usare lo stesso token. Una volta importato, il
 *   token del .env vale solo come token di quel sito: ruotarlo, sospenderlo o
 *   eliminarlo da /admin/integrazioni ha effetto anche se il .env non cambia.
 */
final class LinkedSiteService
{
    /** Finestre di sovrapposizione offerte alla rotazione (ore). */
    public const OVERLAP_HOURS = [0, 1, 24, 168];

    /** Impostazione: hash dell'ultimo CATALOG_API_TOKEN importato come sito. */
    public const ENV_IMPORTED_KEY = 'catalog_api_env_token_hash';

    /** Nome del sito creato dal token del .env (oggi lo usa solo ignaziodalto). */
    public const ENV_SITE_NAME = 'ignaziodalto.alpacode.it';
    public const ENV_SITE_URL = 'https://ignaziodalto.alpacode.it';

    public function __construct(
        private readonly LinkedSiteRepository $sites,
        private readonly ApiClientRepository $clients,
        private readonly SettingsRepository $settings,
        private readonly Config $config,
    ) {
    }

    public static function generateToken(): string
    {
        return 'scs_' . bin2hex(random_bytes(24));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function hint(string $token): string
    {
        return substr($token, -4);
    }

    /**
     * @param array{name: string, url?: ?string, stale_minutes?: ?int, alerts_enabled?: bool, alert_email?: ?string} $data
     * @return array{id: int, token: string}
     */
    public function create(array $data): array
    {
        $token = self::generateToken();
        $id = $this->sites->create($data, self::hash($token), self::hint($token));

        return ['id' => $id, 'token' => $token];
    }

    /** Nuovo token per il sito; il vecchio vale ancora $overlapHours ore. */
    public function rotate(int $id, int $overlapHours, ?int $now = null): string
    {
        $now ??= time();
        $token = self::generateToken();
        $until = $overlapHours > 0 ? date('Y-m-d H:i:s', $now + $overlapHours * 3600) : null;
        $this->sites->rotate($id, self::hash($token), self::hint($token), $until);

        return $token;
    }

    /**
     * Il token del .env diventa un sito, una volta per valore: se l'admin
     * l'ha poi ruotato o eliminato, lo stesso valore nel .env non torna valido.
     */
    public function importEnvToken(): void
    {
        $token = $this->config->str('CATALOG_API_TOKEN');
        if ($token === '') {
            return;
        }
        $hash = self::hash($token);
        if ($this->settings->get(self::ENV_IMPORTED_KEY) === $hash) {
            return;
        }
        if ($this->sites->findByHash($hash) === null) {
            $first = !$this->sites->hasFromEnv();
            $id = $this->sites->create([
                'name' => $first ? self::ENV_SITE_NAME : 'Sito collegato (.env)',
                'url' => $first ? self::ENV_SITE_URL : null,
            ], $hash, self::hint($token), fromEnv: true);
            // la storia delle letture del token unico passa al sito
            $legacy = $this->clients->find(ApiClientRepository::CATALOG);
            if ($first && $legacy !== null && $legacy['last_ok_at'] !== null) {
                $this->sites->copyStats($id, $legacy);
            }
        }
        $this->settings->set(self::ENV_IMPORTED_KEY, $hash);
    }

    /**
     * Chi presenta questo token?
     * - ['site' => riga, 'ok' => true]: sito attivo, token attuale o
     *   precedente ancora nella finestra.
     * - ['site' => riga, 'ok' => false, 'reason' => 'suspended'|'expired']:
     *   il token è di un sito ma non vale (sospeso, o token vecchio scaduto).
     * - null: token sconosciuto.
     *
     * @return array{site: array<string, mixed>, ok: bool, reason: ?string}|null
     */
    public function authenticate(string $bearer, ?int $now = null): ?array
    {
        if ($bearer === '') {
            return null;
        }
        $now ??= time();
        $hash = self::hash($bearer);
        $site = $this->sites->findByHash($hash);
        if ($site === null) {
            return null;
        }
        $isCurrent = hash_equals((string) $site['token_hash'], $hash);
        if (!$isCurrent) {
            $until = self::time($site['previous_valid_until'] ?? null);
            if ($until === null || $until <= $now) {
                return ['site' => $site, 'ok' => false, 'reason' => 'expired'];
            }
        }
        if ($site['status'] !== 'active') {
            return ['site' => $site, 'ok' => false, 'reason' => 'suspended'];
        }

        return ['site' => $site, 'ok' => true, 'reason' => null];
    }

    /** L'API risponde (401) solo se c'è almeno un sito attivo; altrimenti è spenta (404). */
    public function apiEnabled(): bool
    {
        return $this->sites->countActive() > 0;
    }

    public function defaultStaleMinutes(): int
    {
        return max(5, $this->config->int('CATALOG_API_STALE_MINUTES', 30));
    }

    /**
     * Stato di un sito per dashboard, Sync, Integrazioni e avvisi email.
     * off (sospeso), warn (mai letto), error (fermo da più di stale_minutes o
     * rifiutato dopo l'ultima lettura buona), ok.
     *
     * @param array<string, mixed> $site
     * @return array<string, mixed>
     */
    public function health(array $site, ?int $now = null): array
    {
        $now ??= time();
        $stale = (int) ($site['stale_minutes'] ?? 0) > 0 ? (int) $site['stale_minutes'] : $this->defaultStaleMinutes();
        $okAt = self::time($site['last_ok_at'] ?? null);
        $deniedAt = self::time($site['last_unauthorized_at'] ?? null);
        $previousUntil = self::time($site['previous_valid_until'] ?? null);

        $state = 'ok';
        $reason = null;
        if ($site['status'] !== 'active') {
            $state = 'off';
            $reason = 'suspended';
        } elseif ($okAt === null) {
            $state = 'warn';
            $reason = 'never';
        } elseif ($deniedAt !== null && $deniedAt > $okAt && $now - $deniedAt < $stale * 60) {
            // rifiutato DOPO l'ultima lettura buona: usa ancora il token vecchio
            $state = 'error';
            $reason = 'unauthorized';
        } elseif ($now - $okAt > $stale * 60) {
            $state = 'error';
            $reason = 'stale';
        }

        $ok = (int) ($site['ok_requests'] ?? 0);
        $full = (int) ($site['full_responses'] ?? 0);

        return [
            'id' => (int) $site['id'],
            'name' => (string) $site['name'],
            'url' => $site['url'] ?? null,
            'state' => $state,
            'reason' => $reason,
            'stale_minutes' => $stale,
            'last_ok_at' => $site['last_ok_at'] ?? null,
            'age_minutes' => $okAt !== null ? intdiv(max(0, $now - $okAt), 60) : null,
            'last_status' => isset($site['last_status']) ? (int) $site['last_status'] : null,
            'last_unauthorized_at' => $site['last_unauthorized_at'] ?? null,
            'user_agent' => $site['last_user_agent'] ?? null,
            'ok_requests' => $ok,
            // quota di 304: se resta ~0 il sito riscarica tutto ogni volta (ETag che non combacia)
            'unchanged_percent' => $ok > 0 ? (int) round(100 * ($ok - $full) / $ok) : null,
            'overlap_until' => $previousUntil !== null && $previousUntil > $now ? $site['previous_valid_until'] : null,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function healthAll(?int $now = null): array
    {
        $this->importEnvToken();

        return array_map(fn (array $site): array => $this->health($site, $now), $this->sites->all());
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
