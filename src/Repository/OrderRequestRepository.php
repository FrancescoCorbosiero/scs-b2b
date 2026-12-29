<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

final class OrderRequestRepository
{
    public const STATUSES = ['pending', 'confirmed', 'cancelled'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * La richiesta nasce 'pending' e SENZA numero ricevuta: entrambi arrivano
     * con la conferma admin (pagamento ricevuto), vedi docs/06.
     *
     * @param array{user_id: int|null, customer_name: string, company: string|null, email: string, phone: string,
     *   address_street: string|null, address_city: string|null, address_zip: string|null,
     *   notes: string|null, locale: string, country_code: string, vat_number: string|null,
     *   vat_scheme: string, vat_rate: string, vat_amount: string, total_gross: string,
     *   total_items: int, total_amount: string, shipping_amount?: string,
     *   discount_type?: string, discount_value?: string, discount_amount?: string, discount_label?: string|null,
     *   cart_snapshot: string, ip_address: string, user_agent: string|null,
     *   ship_to?: string, recipient_name?: string|null, recipient_street?: string|null,
     *   recipient_city?: string|null, recipient_zip?: string|null, recipient_country?: string|null,
     *   recipient_phone?: string|null, client_provides_label?: int, terms_version?: string|null} $data
     */
    public function insert(array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO order_requests (user_id, created_at, customer_name, company, email, phone,
                address_street, address_city, address_zip, notes, status,
                locale, country_code, vat_number, vat_scheme, vat_rate, vat_amount, total_gross,
                total_items, total_amount, discount_type, discount_value, discount_amount, discount_label,
                shipping_amount, cart_snapshot, email_admin_sent, email_customer_sent,
                ship_to, recipient_name, recipient_street, recipient_city, recipient_zip, recipient_country,
                recipient_phone, client_provides_label, ip_address, user_agent, terms_version)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'pending\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['user_id'] ?? null,
            date('Y-m-d H:i:s'),
            $data['customer_name'],
            $data['company'],
            $data['email'],
            $data['phone'],
            $data['address_street'],
            $data['address_city'],
            $data['address_zip'],
            $data['notes'],
            $data['locale'],
            $data['country_code'],
            $data['vat_number'],
            $data['vat_scheme'],
            $data['vat_rate'],
            $data['vat_amount'],
            $data['total_gross'],
            $data['total_items'],
            $data['total_amount'],
            $data['discount_type'] ?? 'none',
            $data['discount_value'] ?? '0.00',
            $data['discount_amount'] ?? '0.00',
            $data['discount_label'] ?? null,
            $data['shipping_amount'] ?? '0.00',
            $data['cart_snapshot'],
            $data['ship_to'] ?? 'reseller',
            $data['recipient_name'] ?? null,
            $data['recipient_street'] ?? null,
            $data['recipient_city'] ?? null,
            $data['recipient_zip'] ?? null,
            $data['recipient_country'] ?? null,
            $data['recipient_phone'] ?? null,
            $data['client_provides_label'] ?? 0,
            $data['ip_address'],
            $data['user_agent'],
            $data['terms_version'] ?? null,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Per ogni account, l'ultima richiesta che ha un indirizzo di spedizione completo.
     *
     * @return array<int, array<string, mixed>> user_id => dati dell'indirizzo
     */
    public function lastAddressByUser(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, user_id, customer_name, company, phone, address_street, address_city, address_zip, country_code
             FROM order_requests
             WHERE id IN (
                SELECT MAX(id) FROM order_requests
                WHERE user_id IS NOT NULL AND address_street <> '' AND address_city <> '' AND address_zip <> ''
                GROUP BY user_id
             )"
        );
        $byUser = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
            $byUser[(int) $row['user_id']] = $row;
        }

        return $byUser;
    }

    /** Conferma (pagamento ricevuto): registra stato, timestamp e numero ricevuta. */
    public function markConfirmed(int $id, string $receiptNumber): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE order_requests SET status = 'confirmed', confirmed_at = ?, receipt_number = ?
             WHERE id = ? AND status = 'pending'"
        );
        $stmt->execute([date('Y-m-d H:i:s'), $receiptNumber, $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Riallineamento righe/totali/sconto da /admin (solo richieste ancora in attesa).
     *
     * @param array{discount_type: string, discount_value: string, discount_amount: string, discount_label: string|null} $discount
     */
    public function updateTotalsAndSnapshot(
        int $id,
        int $totalItems,
        string $totalAmount,
        string $shippingAmount,
        string $vatAmount,
        string $totalGross,
        string $snapshotJson,
        array $discount,
    ): bool {
        $stmt = $this->pdo->prepare(
            "UPDATE order_requests
             SET total_items = ?, total_amount = ?, discount_type = ?, discount_value = ?, discount_amount = ?,
                 discount_label = ?, shipping_amount = ?, vat_amount = ?, total_gross = ?, cart_snapshot = ?
             WHERE id = ? AND status = 'pending'"
        );
        $stmt->execute([
            $totalItems, $totalAmount, $discount['discount_type'], $discount['discount_value'],
            $discount['discount_amount'], $discount['discount_label'],
            $shippingAmount, $vatAmount, $totalGross, $snapshotJson, $id,
        ]);

        return $stmt->rowCount() > 0;
    }

    public function markCancelled(int $id): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE order_requests SET status = 'cancelled', cancelled_at = ? WHERE id = ? AND status = 'pending'"
        );
        $stmt->execute([date('Y-m-d H:i:s'), $id]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<string, int> status => conteggio */
    public function countByStatus(): array
    {
        $stmt = $this->pdo->query('SELECT status, COUNT(*) AS n FROM order_requests GROUP BY status');
        $counts = ['pending' => 0, 'confirmed' => 0, 'cancelled' => 0];
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    public function markEmailSent(int $id, string $which): void
    {
        $column = $which === 'admin' ? 'email_admin_sent' : 'email_customer_sent';
        $stmt = $this->pdo->prepare("UPDATE order_requests SET {$column} = 1 WHERE id = ?");
        $stmt->execute([$id]);
    }

    /**
     * Ordini dell'area personale: quelli agganciati all'account + gli storici
     * pre-account con la stessa email.
     *
     * @return list<array<string, mixed>>
     */
    public function forUser(int $userId, string $email): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, created_at, status, receipt_number, country_code, vat_scheme,
                    total_items, total_amount, discount_amount, shipping_amount, vat_amount, total_gross
             FROM order_requests
             WHERE user_id = ? OR (user_id IS NULL AND LOWER(email) = LOWER(?))
             ORDER BY id DESC LIMIT 200'
        );
        $stmt->execute([$userId, $email]);

        /** @var list<array<string, mixed>> */
        return $stmt->fetchAll();
    }

    /** Antispam: richieste inviate da un IP nell'ultima ora. */
    public function countRecentByIp(string $ip, int $windowMinutes = 60): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM order_requests WHERE ip_address = ? AND created_at >= ?');
        $stmt->execute([$ip, date('Y-m-d H:i:s', time() - $windowMinutes * 60)]);

        return (int) $stmt->fetchColumn();
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    /**
     * Elenco paginato con filtri facoltativi: stato, ricerca (numero
     * richiesta "12" o "#12", numero ricevuta, cliente, azienda, email) e
     * data minima di creazione ("Y-m-d H:i:s").
     */
    public function paginate(
        int $page,
        int $perPage = 20,
        ?string $status = null,
        ?string $search = null,
        ?string $since = null,
    ): array {
        $conditions = [];
        $params = [];
        if ($status !== null && in_array($status, self::STATUSES, true)) {
            $conditions[] = 'status = ?';
            $params[] = $status;
        }
        $search = trim((string) $search);
        if ($search !== '') {
            // "!" come carattere di escape: '\\' si scrive diverso in MySQL e SQLite
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)) . '%';
            $or = [];
            foreach (['customer_name', "COALESCE(company, '')", 'email', "COALESCE(receipt_number, '')"] as $column) {
                $or[] = "LOWER({$column}) LIKE ? ESCAPE '!'";
            }
            array_push($params, $like, $like, $like, $like);
            if (preg_match('/^#?(\d{1,9})$/', $search, $m) === 1) {
                $or[] = 'id = ?';
                $params[] = (int) $m[1];
            }
            $conditions[] = '(' . implode(' OR ', $or) . ')';
        }
        if ($since !== null && $since !== '') {
            $conditions[] = 'created_at >= ?';
            $params[] = $since;
        }
        $where = $conditions === [] ? '' : 'WHERE ' . implode(' AND ', $conditions);
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM order_requests {$where}");
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $perPage = max(1, min(100, $perPage));
        $offset = max(0, ($page - 1) * $perPage);
        $stmt = $this->pdo->prepare(
            "SELECT id, created_at, customer_name, company, email, phone, status, country_code, vat_scheme,
                    receipt_number, total_items, total_amount, discount_amount, shipping_amount, vat_amount, total_gross,
                    email_admin_sent, email_customer_sent
             FROM order_requests {$where} ORDER BY id DESC LIMIT {$perPage} OFFSET {$offset}"
        );
        $stmt->execute($params);
        /** @var list<array<string, mixed>> $items */
        $items = $stmt->fetchAll();

        return ['items' => $items, 'total' => $total];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM order_requests WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function countAll(): int
    {
        return (int) ($this->pdo->query('SELECT COUNT(*) FROM order_requests')?->fetchColumn() ?: 0);
    }

    /**
     * Numeri della dashboard «Da fare»: richieste in attesa di bonifico
     * (quante, importo, la più vecchia), confermato e richieste dal
     * $since (inizio mese), email non partite sulle richieste non annullate.
     * Importi = merce al netto dello sconto, come nell'elenco.
     *
     * @return array{pending_count: int, pending_amount: string, oldest_pending_at: string|null,
     *   confirmed_count: int, confirmed_amount: string, requests_since: int, emails_failed: int}
     */
    public function dashboardSummary(string $since): array
    {
        $pending = $this->pdo->query(
            "SELECT COUNT(*) AS n, COALESCE(SUM(total_amount - discount_amount), 0) AS amount, MIN(created_at) AS oldest
             FROM order_requests WHERE status = 'pending'"
        )?->fetch() ?: [];

        $confirmed = $this->pdo->prepare(
            "SELECT COUNT(*) AS n, COALESCE(SUM(total_amount - discount_amount), 0) AS amount
             FROM order_requests WHERE status = 'confirmed' AND confirmed_at >= ?"
        );
        $confirmed->execute([$since]);
        $confirmedRow = $confirmed->fetch() ?: [];

        $requests = $this->pdo->prepare('SELECT COUNT(*) FROM order_requests WHERE created_at >= ?');
        $requests->execute([$since]);

        $failed = $this->pdo->query(
            "SELECT COUNT(*) FROM order_requests
             WHERE status <> 'cancelled' AND (email_admin_sent = 0 OR email_customer_sent = 0)"
        )?->fetchColumn();

        return [
            'pending_count' => (int) ($pending['n'] ?? 0),
            'pending_amount' => number_format((float) ($pending['amount'] ?? 0), 2, '.', ''),
            'oldest_pending_at' => isset($pending['oldest']) ? (string) $pending['oldest'] : null,
            'confirmed_count' => (int) ($confirmedRow['n'] ?? 0),
            'confirmed_amount' => number_format((float) ($confirmedRow['amount'] ?? 0), 2, '.', ''),
            'requests_since' => (int) $requests->fetchColumn(),
            'emails_failed' => (int) ($failed ?: 0),
        ];
    }
}
