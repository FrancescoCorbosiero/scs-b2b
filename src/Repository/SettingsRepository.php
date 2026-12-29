<?php

declare(strict_types=1);

namespace App\Repository;

use PDO;

/** Impostazioni chiave/valore modificabili da /admin (es. margine di default). */
final class SettingsRepository
{
    /**
     * Margine di default "di fabbrica": i valori indicati dal titolare nella
     * migrazione 0006 (5% sui brand non elencati). È ciò a cui torna il
     * bottone "Ripristina" in /admin/margini.
     */
    public const FACTORY_DEFAULT_MARGIN = ['type' => 'percent', 'value' => '5.00'];

    /**
     * Prezzo minimo di listino delle taglie "alternative" (GS e PS/TD/TS):
     * 82 € netti, richiesta del titolare del 29/12/2026. Vale finché
     * /admin/margini non salva un valore diverso; 0 = nessun minimo.
     */
    public const FACTORY_PRICE_FLOOR = ['price' => '82.00', 'categories' => ['gs', 'ps']];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function get(string $key, string $default = ''): string
    {
        $stmt = $this->pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();

        return $value === false ? $default : (string) $value;
    }

    /** @return array{price: string, categories: list<string>} prezzo minimo in vigore e categorie a cui si applica */
    public function priceFloor(): array
    {
        $price = $this->get('floor_price', self::FACTORY_PRICE_FLOOR['price']);
        $categories = $this->get('floor_categories', implode(',', self::FACTORY_PRICE_FLOOR['categories']));

        return [
            'price' => is_numeric($price) ? number_format(max(0.0, (float) $price), 2, '.', '') : '0.00',
            'categories' => $categories === '' ? [] : explode(',', $categories),
        ];
    }

    /** @param list<string> $categories */
    public function savePriceFloor(float $price, array $categories): void
    {
        $this->set('floor_price', number_format($price, 2, '.', ''));
        $this->set('floor_categories', implode(',', $categories));
    }

    public function set(string $key, string $value): void
    {
        // upsert portabile MySQL/SQLite: UPDATE, poi INSERT se non esisteva
        $update = $this->pdo->prepare('UPDATE settings SET setting_value = ?, updated_at = ? WHERE setting_key = ?');
        $update->execute([$value, date('Y-m-d H:i:s'), $key]);
        if ($update->rowCount() === 0) {
            $insert = $this->pdo->prepare('INSERT INTO settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)');
            try {
                $insert->execute([$key, $value, date('Y-m-d H:i:s')]);
            } catch (\PDOException) {
                // corsa con un altro writer: la riga ora esiste, riprova l'update
                $update->execute([$value, date('Y-m-d H:i:s'), $key]);
            }
        }
    }
}
