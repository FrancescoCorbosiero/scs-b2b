<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

/**
 * Siti collegati all'API catalogo (docs/10, migrazione 0019): un token per
 * sito, salvato solo come hash SHA-256, con le statistiche dell'ultima
 * lettura del listino sulla stessa riga.
 */
final class LinkedSiteRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array<string, mixed>> attivi prima, poi per nome */
    public function all(): array
    {
        $stmt = $this->pdo->query(
            "SELECT * FROM linked_sites ORDER BY CASE WHEN status = 'active' THEN 0 ELSE 1 END, name, id"
        );

        return $stmt === false ? [] : $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM linked_sites WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Sito il cui token attuale O precedente (rotazione) ha questo hash. Il
     * chiamante decide se il precedente è ancora nella finestra di validità.
     *
     * @return array<string, mixed>|null
     */
    public function findByHash(string $hash): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM linked_sites WHERE token_hash = ? OR previous_token_hash = ? ORDER BY id LIMIT 1'
        );
        $stmt->execute([$hash, $hash]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function countActive(): int
    {
        $stmt = $this->pdo->query("SELECT COUNT(*) FROM linked_sites WHERE status = 'active'");

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    public function hasFromEnv(): bool
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM linked_sites WHERE from_env = 1');

        return $stmt !== false && (int) $stmt->fetchColumn() > 0;
    }

    /**
     * @param array{name: string, url?: ?string, stale_minutes?: ?int, alerts_enabled?: bool, alert_email?: ?string} $data
     */
    public function create(array $data, string $tokenHash, string $tokenHint, bool $fromEnv = false): int
    {
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO linked_sites (name, url, token_hash, token_hint, from_env, stale_minutes, alerts_enabled,
                alert_email, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $data['name'], $data['url'] ?? null, $tokenHash, $tokenHint, $fromEnv ? 1 : 0,
            $data['stale_minutes'] ?? null, ($data['alerts_enabled'] ?? true) ? 1 : 0,
            $data['alert_email'] ?? null, $now, $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array{name: string, url: ?string, stale_minutes: ?int, alerts_enabled: bool, alert_email: ?string} $data
     */
    public function update(int $id, array $data): void
    {
        $this->pdo->prepare(
            'UPDATE linked_sites SET name = ?, url = ?, stale_minutes = ?, alerts_enabled = ?, alert_email = ?, updated_at = ?
             WHERE id = ?'
        )->execute([
            $data['name'], $data['url'], $data['stale_minutes'], $data['alerts_enabled'] ? 1 : 0,
            $data['alert_email'], date('Y-m-d H:i:s'), $id,
        ]);
    }

    /**
     * Nuovo token; il vecchio resta valido fino a $previousValidUntil (null:
     * smette subito). Una seconda rotazione durante la finestra scarta il
     * token di due giri fa.
     */
    public function rotate(int $id, string $newHash, string $newHint, ?string $previousValidUntil): void
    {
        $now = date('Y-m-d H:i:s');
        if ($previousValidUntil === null) {
            $this->pdo->prepare(
                'UPDATE linked_sites SET token_hash = ?, token_hint = ?, previous_token_hash = NULL,
                    previous_valid_until = NULL, rotated_at = ?, updated_at = ? WHERE id = ?'
            )->execute([$newHash, $newHint, $now, $now, $id]);

            return;
        }
        $this->pdo->prepare(
            'UPDATE linked_sites SET previous_token_hash = token_hash, previous_valid_until = ?,
                token_hash = ?, token_hint = ?, rotated_at = ?, updated_at = ? WHERE id = ?'
        )->execute([$previousValidUntil, $newHash, $newHint, $now, $now, $id]);
    }

    /** Chiude subito la finestra del token precedente. */
    public function revokePrevious(int $id): void
    {
        $this->pdo->prepare(
            'UPDATE linked_sites SET previous_token_hash = NULL, previous_valid_until = NULL, updated_at = ? WHERE id = ?'
        )->execute([date('Y-m-d H:i:s'), $id]);
    }

    public function setStatus(int $id, string $status): void
    {
        $this->pdo->prepare('UPDATE linked_sites SET status = ?, updated_at = ? WHERE id = ?')
            ->execute([$status === 'suspended' ? 'suspended' : 'active', date('Y-m-d H:i:s'), $id]);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM linked_sites WHERE id = ?')->execute([$id]);
    }

    public function setAlertState(int $id, string $state): void
    {
        $this->pdo->prepare('UPDATE linked_sites SET alert_state = ?, alert_sent_at = ? WHERE id = ?')
            ->execute([$state === 'error' ? 'error' : 'ok', date('Y-m-d H:i:s'), $id]);
    }

    /**
     * Stesse regole di ApiClientRepository::record: 200/304 = lettura
     * riuscita, altro = rifiutata (token vecchio o sito sospeso).
     */
    public function recordHit(int $id, int $status, string $userAgent): void
    {
        $now = date('Y-m-d H:i:s');
        if ($status === 200 || $status === 304) {
            $this->pdo->prepare(
                'UPDATE linked_sites SET last_request_at = ?, last_status = ?, last_ok_at = ?,
                    ok_requests = ok_requests + 1, full_responses = full_responses + ?, last_user_agent = ?
                 WHERE id = ?'
            )->execute([$now, $status, $now, $status === 200 ? 1 : 0, $userAgent, $id]);

            return;
        }
        $this->pdo->prepare(
            'UPDATE linked_sites SET last_request_at = ?, last_status = ?, last_unauthorized_at = ? WHERE id = ?'
        )->execute([$now, $status, $now, $id]);
    }

    /**
     * Statistiche ereditate dal vecchio registro unico (api_clients) quando
     * il token del .env diventa il primo sito: la dashboard non riparte da zero.
     *
     * @param array<string, mixed> $client
     */
    public function copyStats(int $id, array $client): void
    {
        $this->pdo->prepare(
            'UPDATE linked_sites SET last_request_at = ?, last_status = ?, last_ok_at = ?, last_unauthorized_at = ?,
                ok_requests = ?, full_responses = ?, last_user_agent = ? WHERE id = ?'
        )->execute([
            $client['last_request_at'] ?? null, $client['last_status'] ?? null, $client['last_ok_at'] ?? null,
            $client['last_unauthorized_at'] ?? null, (int) ($client['ok_requests'] ?? 0),
            (int) ($client['full_responses'] ?? 0), $client['last_user_agent'] ?? null, $id,
        ]);
    }
}
