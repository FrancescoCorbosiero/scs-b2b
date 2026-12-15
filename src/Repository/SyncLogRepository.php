<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class SyncLogRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public const KIND_FEED = 'feed';
    public const KIND_REPRICE = 'reprice';

    /** @param self::KIND_* $kind */
    public function start(string $kind = self::KIND_FEED): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO sync_logs (kind, started_at, status, rows_read, products_created, products_updated, products_deactivated)
             VALUES (?, ?, 'error', 0, 0, 0, 0)"
        );
        $stmt->execute([$kind, date('Y-m-d H:i:s')]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array{rows_read: int, products_created: int, products_updated: int, products_deactivated: int} $counters */
    public function finish(int $id, string $status, array $counters, ?string $message = null): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sync_logs SET finished_at = ?, status = ?, rows_read = ?, products_created = ?,
                products_updated = ?, products_deactivated = ?, message = ?
             WHERE id = ?'
        );
        $stmt->execute([
            date('Y-m-d H:i:s'),
            $status === 'ok' ? 'ok' : 'error',
            $counters['rows_read'],
            $counters['products_created'],
            $counters['products_updated'],
            $counters['products_deactivated'],
            $message,
            $id,
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $stmt = $this->pdo->query("SELECT * FROM sync_logs ORDER BY id DESC LIMIT {$limit}");

        /** @var list<array<string, mixed>> */
        return $stmt === false ? [] : $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function latest(): ?array
    {
        $rows = $this->recent(1);

        return $rows[0] ?? null;
    }

    /**
     * Ultimo sync andato a buon fine (l'API catalogo ne espone l'orario, docs/10).
     *
     * @return array<string, mixed>|null
     */
    public function latestOk(): ?array
    {
        $stmt = $this->pdo->query("SELECT * FROM sync_logs WHERE status = 'ok' ORDER BY id DESC LIMIT 1");
        $row = $stmt === false ? false : $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Ultimo DOWNLOAD del feed riuscito (esclusi i reprice): da qui l'orario
     * del listino esposto dall'API catalogo e lo stato in dashboard.
     *
     * @return array<string, mixed>|null
     */
    public function latestFeedOk(): ?array
    {
        $stmt = $this->pdo->query(
            "SELECT * FROM sync_logs WHERE kind = 'feed' AND status = 'ok' ORDER BY id DESC LIMIT 1"
        );
        $row = $stmt === false ? false : $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Ultimo download del feed concluso (riuscito o no), prima di $beforeId se dato.
     * Un sync ancora in corso (finished_at NULL) non conta.
     *
     * @return array<string, mixed>|null
     */
    public function latestFeed(?int $beforeId = null): ?array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM sync_logs WHERE kind = 'feed' AND finished_at IS NOT NULL AND id < ?
             ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$beforeId ?? PHP_INT_MAX]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** Download del feed falliti di fila, dal più recente all'indietro. */
    public function feedFailureStreak(): int
    {
        $stmt = $this->pdo->query(
            "SELECT status FROM sync_logs WHERE kind = 'feed' AND finished_at IS NOT NULL ORDER BY id DESC LIMIT 100"
        );
        $streak = 0;
        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_COLUMN) as $status) {
            if ($status === 'ok') {
                break;
            }
            $streak++;
        }

        return $streak;
    }
}
