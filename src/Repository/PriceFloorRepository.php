<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

/**
 * Prezzi minimi di listino gestiti da /admin/margini (docs/04). Ogni regola è
 * un prezzo più una o più condizioni (marca, testo nel nome, SKU, categoria di
 * taglia): dentro una regola le condizioni valgono TUTTE insieme, tra regole
 * diverse ne basta una. Così "le New Balance 9060 GS" è una regola sola, e
 * "tutte le GS più tutte le 9060" sono due.
 *
 * @phpstan-type PriceFloor array{id: int, min_price: string, brand: string, name_contains: string,
 *   skus: string, size_category: string, is_active: bool}
 */
final class PriceFloorRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<PriceFloor> */
    public function all(): array
    {
        $stmt = $this->pdo->query(
            'SELECT id, min_price, brand, name_contains, skus, size_category, is_active FROM price_floors ORDER BY id'
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'min_price' => number_format((float) $row['min_price'], 2, '.', ''),
            'brand' => (string) $row['brand'],
            'name_contains' => (string) $row['name_contains'],
            'skus' => (string) $row['skus'],
            'size_category' => (string) $row['size_category'],
            'is_active' => (bool) $row['is_active'],
        ], $stmt === false ? [] : $stmt->fetchAll());
    }

    /** @return list<PriceFloor> */
    public function active(): array
    {
        return array_values(array_filter($this->all(), static fn (array $floor): bool => $floor['is_active']));
    }

    /** Condizione vuota = non filtra. Chi salva garantisce che ce ne sia almeno una. */
    public function insert(float $minPrice, string $brand, string $nameContains, string $skus, string $sizeCategory): int
    {
        $now = date('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO price_floors (min_price, brand, name_contains, skus, size_category, is_active, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, 1, ?, ?)'
        );
        $stmt->execute([number_format($minPrice, 2, '.', ''), $brand, $nameContains, $skus, $sizeCategory, $now, $now]);

        return (int) $this->pdo->lastInsertId();
    }

    public function setActive(int $id, bool $active): bool
    {
        $stmt = $this->pdo->prepare('UPDATE price_floors SET is_active = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$active ? 1 : 0, date('Y-m-d H:i:s'), $id]);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM price_floors WHERE id = ?');
        $stmt->execute([$id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Il prodotto rispetta tutte le condizioni della regola? Marca, SKU e
     * categoria per uguaglianza, nome per contenuto, sempre senza badare alle
     * maiuscole. Uno SKU che finisce con * vale come inizio ("GC9060*").
     *
     * @param PriceFloor $floor
     */
    public static function matches(array $floor, string $brand, string $name, string $sku, string $sizeCategory): bool
    {
        $lower = static fn (string $text): string => mb_strtolower(trim($text));
        [$wantBrand, $wantName, $wantCategory] = [$lower($floor['brand']), $lower($floor['name_contains']), $lower($floor['size_category'])];
        // un asterisco da solo prenderebbe ogni SKU: non è una condizione
        $wantSkus = array_filter(MarginRuleRepository::skuTokens($floor['skus']), static fn (string $t): bool => rtrim($t, '*') !== '');
        if ($wantBrand === '' && $wantName === '' && $wantCategory === '' && $wantSkus === []) {
            return false; // mai su tutto il catalogo per sbaglio
        }
        if ($wantSkus !== []) {
            $sku = $lower($sku);
            $found = false;
            foreach ($wantSkus as $want) {
                $found = $found || (str_ends_with($want, '*') ? str_starts_with($sku, rtrim($want, '*')) : $sku === $want);
            }
            if (!$found) {
                return false;
            }
        }

        return ($wantBrand === '' || $wantBrand === $lower($brand))
            && ($wantName === '' || str_contains($lower($name), $wantName))
            && ($wantCategory === '' || $wantCategory === $lower($sizeCategory));
    }

    /**
     * Quanti prodotti attivi copre ogni regola, con lo stesso confronto usato
     * per i prezzi.
     *
     * @param list<PriceFloor> $floors
     * @return array<int, int> id regola => modelli
     */
    public function matchingCounts(array $floors): array
    {
        $counts = array_fill_keys(array_column($floors, 'id'), 0);
        if ($floors === []) {
            return $counts;
        }
        $stmt = $this->pdo->query('SELECT brand, name, sku, size_category FROM products WHERE is_active = 1');
        foreach ($stmt === false ? [] : $stmt->fetchAll() as $row) {
            foreach ($floors as $floor) {
                if (self::matches($floor, (string) $row['brand'], (string) $row['name'], (string) $row['sku'], (string) $row['size_category'])) {
                    $counts[$floor['id']]++;
                }
            }
        }

        return $counts;
    }
}
