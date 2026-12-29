<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

/**
 * DDT (documenti di trasporto) delle pro-forma manuali, docs/06 § /admin/ddt.
 * Qui stanno solo numero, data e dati del trasporto: destinatario e merce si
 * leggono dalla pro-forma collegata.
 */
final class TransportDocumentRepository
{
    public const STATUS_ISSUED = 'issued';
    public const STATUS_CANCELLED = 'cancelled';

    /** Colonne scritte da insert/update: i dati arrivano validati da TransportDocumentService. */
    private const FIELDS = [
        'doc_date', 'reason', 'transport_by', 'carrier', 'departure_place', 'delivery_place',
        'departure_date', 'departure_time', 'notes',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Prossimo numero della serie DDT dell'anno. Va chiamato dentro una
     * transazione: il FOR UPDATE serializza le creazioni contemporanee (SQLite,
     * solo sviluppo e test, serializza da sé).
     */
    public function nextNumber(int $year): string
    {
        if (!$this->pdo->inTransaction()) {
            throw new \LogicException('La numerazione dei DDT richiede una transazione aperta');
        }
        $forUpdate = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare("SELECT last_number FROM ddt_counters WHERE year = ?{$forUpdate}");
        $stmt->execute([$year]);
        $last = $stmt->fetchColumn();
        $next = (int) $last + 1;
        $this->pdo->prepare($last === false
            ? 'INSERT INTO ddt_counters (last_number, year) VALUES (?, ?)'
            : 'UPDATE ddt_counters SET last_number = ? WHERE year = ?')->execute([$next, $year]);

        return sprintf('DDT-%d-%04d', $year, $next);
    }

    /** @param array<string, mixed> $data */
    public function insert(string $number, int $receiptId, array $data): int
    {
        $now = date('Y-m-d H:i:s');
        $columns = implode(', ', self::FIELDS);
        $placeholders = implode(', ', array_fill(0, count(self::FIELDS), '?'));
        $stmt = $this->pdo->prepare(
            "INSERT INTO transport_documents (ddt_number, status, manual_receipt_id, {$columns}, created_at, updated_at)
             VALUES (?, ?, ?, {$placeholders}, ?, ?)"
        );
        $stmt->execute([$number, self::STATUS_ISSUED, $receiptId, ...self::values($data), $now, $now]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): bool
    {
        $assignments = implode(', ', array_map(static fn (string $field): string => "{$field} = ?", self::FIELDS));
        $stmt = $this->pdo->prepare(
            "UPDATE transport_documents SET {$assignments}, updated_at = ? WHERE id = ? AND status = ?"
        );
        $stmt->execute([...self::values($data), date('Y-m-d H:i:s'), $id, self::STATUS_ISSUED]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM transport_documents WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : self::hydrate($row);
    }

    /**
     * Tutti i DDT di una pro-forma, dal più recente (al massimo uno è emesso).
     *
     * @return list<array<string, mixed>>
     */
    public function forReceipt(int $receiptId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM transport_documents WHERE manual_receipt_id = ? ORDER BY id DESC');
        $stmt->execute([$receiptId]);

        return array_map(self::hydrate(...), array_values($stmt->fetchAll()));
    }

    /**
     * Il DDT valido di una pro-forma, quello da allegare.
     *
     * @return array<string, mixed>|null
     */
    public function issuedFor(int $receiptId): ?array
    {
        foreach ($this->forReceipt($receiptId) as $ddt) {
            if ($ddt['status'] === self::STATUS_ISSUED) {
                return $ddt;
            }
        }

        return null;
    }

    public function cancel(int $id): bool
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'UPDATE transport_documents SET status = ?, cancelled_at = ?, updated_at = ? WHERE id = ? AND status = ?'
        );
        $stmt->execute([self::STATUS_CANCELLED, $now, $now, $id, self::STATUS_ISSUED]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Registro per /admin/ddt, più recenti prima; `q` cerca su numero DDT,
     * numero pro-forma, cliente e azienda.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function paginate(int $page, int $perPage, string $q = ''): array
    {
        $from = 'FROM transport_documents d JOIN manual_receipts r ON r.id = d.manual_receipt_id';
        $params = [];
        if ($q !== '') {
            $from .= ' WHERE (d.ddt_number LIKE ? OR r.receipt_number LIKE ? OR r.customer_name LIKE ? OR r.company LIKE ?)';
            $params = array_fill(0, 4, '%' . $q . '%');
        }
        $count = $this->pdo->prepare("SELECT COUNT(*) {$from}");
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $offset = max(0, ($page - 1) * $perPage);
        $stmt = $this->pdo->prepare(
            "SELECT d.id, d.ddt_number, d.status, d.doc_date, d.reason, d.manual_receipt_id,
                    r.receipt_number, r.customer_name, r.company, r.total_items
             {$from} ORDER BY d.id DESC LIMIT " . (int) $perPage . ' OFFSET ' . (int) $offset
        );
        $stmt->execute($params);

        /** @var list<array<string, mixed>> $items */
        $items = $stmt->fetchAll();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<mixed>
     */
    private static function values(array $data): array
    {
        return array_map(static fn (string $field): mixed => $data[$field] ?? null, self::FIELDS);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrate(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['manual_receipt_id'] = (int) $row['manual_receipt_id'];

        return $row;
    }
}
