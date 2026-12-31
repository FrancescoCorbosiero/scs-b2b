<?php

declare(strict_types=1);

namespace App\Repository;

use App\Service\SizeCategory;
use PDO;

/**
 * Magazzino (/admin/magazzino, docs/06): inventario locale del titolare.
 * Tabelle proprie (warehouse_*): non legge e non scrive mai `products`, quindi
 * nulla di ciò che sta qui può comparire nel catalogo, negli ordini o nell'API
 * dei siti collegati. Costi e prezzi sono solo per l'area admin.
 */
final class WarehouseRepository
{
    /** Totali per articolo: calcolati dalle taglie, mai denormalizzati. */
    private const FROM = 'FROM warehouse_products p LEFT JOIN (
            SELECT product_id, SUM(quantity) AS total_quantity, MIN(price) AS price_from
            FROM warehouse_sizes GROUP BY product_id
        ) a ON a.product_id = p.id';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $work();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    // ── Elenco ───────────────────────────────────────────────────────

    /**
     * Stessi filtri del catalogo (CatalogFilters::parse); la ricerca copre
     * anche barcode e posizione. Gli articoli finiti restano in fondo.
     *
     * @param array<string, mixed> $filters
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(array $filters, int $page, int $perPage, int $highMin, int $lowMax): array
    {
        $qty = 'COALESCE(a.total_quantity, 0)';
        $where = ['1 = 1'];
        $params = [];
        if ($filters['q'] !== '') {
            $like = '%' . addcslashes($filters['q'], '%_\\') . '%';
            // il lettore di codici può leggere uno zero iniziale in più (UPC/EAN)
            $barcode = ctype_digit($filters['q']) && ltrim($filters['q'], '0') !== ''
                ? '%' . ltrim($filters['q'], '0') . '%'
                : $like;
            $where[] = '(p.name LIKE ? OR p.sku LIKE ? OR p.location LIKE ? OR EXISTS (
                SELECT 1 FROM warehouse_sizes b WHERE b.product_id = p.id AND b.barcode LIKE ?))';
            array_push($params, $like, $like, $like, $barcode);
        }
        if ($filters['brand'] !== '') {
            $where[] = 'p.brand = ?';
            $params[] = $filters['brand'];
        }
        if ($filters['availability'] === 'alta') {
            $where[] = "{$qty} >= {$highMin}";
        } elseif ($filters['availability'] === 'media') {
            $where[] = "{$qty} > {$lowMax} AND {$qty} < {$highMin}";
        } elseif ($filters['availability'] === 'bassa') {
            $where[] = "{$qty} <= {$lowMax}";
        }
        if ($filters['price_min'] !== null) {
            $where[] = sprintf('a.price_from >= %.2F', $filters['price_min']);
        }
        if ($filters['price_max'] !== null) {
            $where[] = sprintf('a.price_from <= %.2F', $filters['price_max']);
        }
        if ($filters['sizes'] !== []) {
            $in = implode(',', array_fill(0, count($filters['sizes']), '?'));
            $where[] = "EXISTS (SELECT 1 FROM warehouse_sizes s
                WHERE s.product_id = p.id AND s.quantity > 0 AND s.size_eu IN ({$in}))";
            array_push($params, ...$filters['sizes']);
        }
        if ($filters['size_categories'] !== []) {
            $in = implode(',', array_fill(0, count($filters['size_categories']), '?'));
            $where[] = "p.size_category IN ({$in})";
            array_push($params, ...$filters['size_categories']);
        }
        if ($filters['in_stock']) {
            $where[] = "{$qty} > 0";
        }
        $whereSql = implode(' AND ', $where);
        $order = "CASE WHEN {$qty} > 0 THEN 0 ELSE 1 END, " . match ($filters['sort']) {
            'nome' => 'p.name, p.id',
            'prezzo_asc' => 'CASE WHEN a.price_from IS NULL THEN 1 ELSE 0 END, a.price_from, p.name, p.id',
            'prezzo_desc' => 'a.price_from DESC, p.name, p.id',
            'disponibilita' => "{$qty} DESC, p.name, p.id",
            default => 'p.id DESC',
        };

        $count = $this->pdo->prepare('SELECT COUNT(*) ' . self::FROM . " WHERE {$whereSql}");
        $count->execute($params);

        $offset = max(0, ($page - 1) * $perPage);
        $stmt = $this->pdo->prepare(
            "SELECT p.*, {$qty} AS total_quantity, a.price_from " . self::FROM
            . " WHERE {$whereSql} ORDER BY {$order} LIMIT {$perPage} OFFSET {$offset}"
        );
        $stmt->execute($params);

        return ['items' => $stmt->fetchAll(), 'total' => (int) $count->fetchColumn()];
    }

    /**
     * @param list<int> $productIds
     * @return array<int, list<array{id: int, size_eu: string, size_us: string, barcode: string,
     *   quantity: int, cost: string|null, price: string|null}>>
     */
    public function sizesFor(array $productIds): array
    {
        $map = [];
        foreach (array_chunk($productIds, 500) as $chunk) {
            $stmt = $this->pdo->prepare(
                'SELECT * FROM warehouse_sizes WHERE product_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
                 ORDER BY product_id, CAST(size_eu AS DECIMAL(6,2)), size_eu'
            );
            $stmt->execute($chunk);
            foreach ($stmt->fetchAll() as $row) {
                $map[(int) $row['product_id']][] = [
                    'id' => (int) $row['id'],
                    'size_eu' => (string) $row['size_eu'],
                    'size_us' => (string) $row['size_us'],
                    'barcode' => (string) $row['barcode'],
                    'quantity' => (int) $row['quantity'],
                    'cost' => self::money($row['cost']),
                    'price' => self::money($row['price']),
                ];
            }
        }

        return $map;
    }

    /** @return list<array{brand: string, products: int}> */
    public function brands(): array
    {
        $rows = $this->pdo->query(
            "SELECT brand, COUNT(*) AS products FROM warehouse_products WHERE brand <> '' GROUP BY brand ORDER BY brand"
        )->fetchAll();

        return array_map(static fn (array $r): array => ['brand' => (string) $r['brand'], 'products' => (int) $r['products']], $rows);
    }

    /** @return list<array{size_eu: string, size_us: string, products: int}> taglie con almeno un paio */
    public function sizeFacets(): array
    {
        $rows = $this->pdo->query(
            'SELECT size_eu, MAX(size_us) AS size_us, COUNT(*) AS products FROM warehouse_sizes
             WHERE quantity > 0 GROUP BY size_eu ORDER BY CAST(size_eu AS DECIMAL(6,2)), size_eu'
        )->fetchAll();

        return array_map(static fn (array $r): array => [
            'size_eu' => (string) $r['size_eu'], 'size_us' => (string) $r['size_us'], 'products' => (int) $r['products'],
        ], $rows);
    }

    /** @return array<string, int> */
    public function sizeCategoryCounts(): array
    {
        $counts = array_fill_keys(SizeCategory::ALL, 0);
        foreach ($this->pdo->query('SELECT size_category, COUNT(*) AS n FROM warehouse_products GROUP BY size_category')->fetchAll() as $row) {
            $counts[SizeCategory::normalize((string) $row['size_category'])] += (int) $row['n'];
        }

        return $counts;
    }

    /**
     * Riepilogo di tutto il magazzino. I paia senza costo/prezzo non entrano
     * nel valore: si contano a parte, così il totale non inganna.
     *
     * @return array{products: int, models: int, pairs: int, cost_value: string, price_value: string,
     *   pairs_without_cost: int, pairs_without_price: int}
     */
    public function stats(): array
    {
        $row = $this->pdo->query(
            'SELECT COUNT(DISTINCT CASE WHEN quantity > 0 THEN product_id END) AS models,
                COALESCE(SUM(quantity), 0) AS pairs,
                COALESCE(SUM(quantity * cost), 0) AS cost_value,
                COALESCE(SUM(quantity * price), 0) AS price_value,
                COALESCE(SUM(CASE WHEN cost IS NULL THEN quantity ELSE 0 END), 0) AS no_cost,
                COALESCE(SUM(CASE WHEN price IS NULL THEN quantity ELSE 0 END), 0) AS no_price
             FROM warehouse_sizes'
        )->fetch();

        return [
            'products' => (int) $this->pdo->query('SELECT COUNT(*) FROM warehouse_products')->fetchColumn(),
            'models' => (int) $row['models'],
            'pairs' => (int) $row['pairs'],
            'cost_value' => (string) self::money($row['cost_value']),
            'price_value' => (string) self::money($row['price_value']),
            'pairs_without_cost' => (int) $row['no_cost'],
            'pairs_without_price' => (int) $row['no_price'],
        ];
    }

    // ── Articoli e taglie ────────────────────────────────────────────

    /** @return array<string, mixed>|null articolo con total_quantity e price_from */
    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT p.*, COALESCE(a.total_quantity, 0) AS total_quantity, a.price_from ' . self::FROM . ' WHERE p.id = ?');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Paia già in magazzino per una pagina di prodotti del catalogo.
     *
     * @param list<string> $skus
     * @return array<string, int> SKU maiuscolo => paia (assente = mai inserito)
     */
    public function pairsBySku(array $skus): array
    {
        if ($skus === []) {
            return [];
        }
        $stmt = $this->pdo->prepare('SELECT p.sku, COALESCE(a.total_quantity, 0) AS pairs ' . self::FROM
            . ' WHERE p.sku IN (' . implode(',', array_fill(0, count($skus), '?')) . ')');
        $stmt->execute(array_map(mb_strtoupper(...), $skus));

        return array_map(intval(...), array_column($stmt->fetchAll(), 'pairs', 'sku'));
    }

    public function findIdBySku(string $sku): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM warehouse_products WHERE sku = ?');
        $stmt->execute([$sku]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @param array<string, string|null> $data sku, name, brand, size_category, image_url, location, notes */
    public function saveProduct(?int $id, array $data): int
    {
        $now = date('Y-m-d H:i:s');
        $values = [
            $data['sku'], $data['name'], $data['brand'], $data['size_category'],
            $data['image_url'], $data['location'], $data['notes'], $now,
        ];
        if ($id !== null) {
            $this->pdo->prepare(
                'UPDATE warehouse_products SET sku = ?, name = ?, brand = ?, size_category = ?, image_url = ?,
                    location = ?, notes = ?, updated_at = ? WHERE id = ?'
            )->execute([...$values, $id]);

            return $id;
        }
        $this->pdo->prepare(
            'INSERT INTO warehouse_products (sku, name, brand, size_category, image_url, location, notes, updated_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([...$values, $now]);

        return (int) $this->pdo->lastInsertId();
    }

    public function deleteProduct(int $id): void
    {
        $this->pdo->prepare('DELETE FROM warehouse_products WHERE id = ?')->execute([$id]);
    }

    /**
     * Taglia con sku e nome dell'articolo. Con $lock la riga resta bloccata
     * fino a fine transazione e si legge il valore più recente (SQLite, usato
     * in sviluppo e nei test, ha già una sola scrittura alla volta).
     *
     * @return array<string, mixed>|null
     */
    public function findSize(int $sizeId, bool $lock = false): ?array
    {
        $forUpdate = $lock && $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE OF s' : '';
        $stmt = $this->pdo->prepare(
            'SELECT s.*, p.sku, p.name FROM warehouse_sizes s
             INNER JOIN warehouse_products p ON p.id = s.product_id WHERE s.id = ?' . $forUpdate
        );
        $stmt->execute([$sizeId]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Dati descrittivi della taglia (non la quantità, che passa da
     * setQuantity). Una taglia nuova nasce a 0.
     *
     * @param array{size_us: string, barcode: string, cost: string|null, price: string|null} $data
     */
    public function saveSize(int $productId, ?int $sizeId, string $sizeEu, array $data): int
    {
        $values = [$data['size_us'], $data['barcode'], $data['cost'], $data['price']];
        if ($sizeId !== null) {
            $this->pdo->prepare('UPDATE warehouse_sizes SET size_us = ?, barcode = ?, cost = ?, price = ? WHERE id = ?')
                ->execute([...$values, $sizeId]);

            return $sizeId;
        }
        $this->pdo->prepare(
            'INSERT INTO warehouse_sizes (size_us, barcode, cost, price, product_id, size_eu, quantity) VALUES (?, ?, ?, ?, ?, ?, 0)'
        )->execute([...$values, $productId, $sizeEu]);

        return (int) $this->pdo->lastInsertId();
    }

    public function setQuantity(int $sizeId, int $quantity): void
    {
        $this->pdo->prepare('UPDATE warehouse_sizes SET quantity = ? WHERE id = ?')->execute([$quantity, $sizeId]);
    }

    public function deleteSize(int $sizeId): void
    {
        $this->pdo->prepare('DELETE FROM warehouse_sizes WHERE id = ?')->execute([$sizeId]);
    }

    // ── Movimenti ────────────────────────────────────────────────────

    public function addMovement(int $productId, string $sku, string $name, string $sizeEu, int $delta, int $after, string $source): void
    {
        $this->pdo->prepare(
            'INSERT INTO warehouse_movements (product_id, sku, name, size_eu, delta, quantity_after, source, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$productId, $sku, $name, $sizeEu, $delta, $after, $source, date('Y-m-d H:i:s')]);
    }

    /** @return array{items: list<array<string, mixed>>, total: int} dal più recente */
    public function movements(string $q, ?int $productId, int $page, int $perPage): array
    {
        $where = ['1 = 1'];
        $params = [];
        if ($productId !== null) {
            $where[] = 'product_id = ?';
            $params[] = $productId;
        }
        if ($q !== '') {
            $where[] = '(sku LIKE ? OR name LIKE ?)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            array_push($params, $like, $like);
        }
        $whereSql = implode(' AND ', $where);
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM warehouse_movements WHERE {$whereSql}");
        $count->execute($params);
        $offset = max(0, ($page - 1) * $perPage);
        $stmt = $this->pdo->prepare("SELECT * FROM warehouse_movements WHERE {$whereSql} ORDER BY id DESC LIMIT {$perPage} OFFSET {$offset}");
        $stmt->execute($params);

        return ['items' => $stmt->fetchAll(), 'total' => (int) $count->fetchColumn()];
    }

    private static function money(mixed $value): ?string
    {
        return $value === null ? null : number_format((float) $value, 2, '.', '');
    }
}
