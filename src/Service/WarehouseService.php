<?php

declare(strict_types=1);

namespace App\Service;

use App\Adapter\FeedException;
use App\Repository\ProductRepository;
use App\Repository\WarehouseRepository;
use App\Support\Lang;

/**
 * Regole del magazzino (docs/06 § /admin/magazzino): articoli con le loro
 * taglie, carico/scarico rapido, import da file. Ogni variazione di quantità
 * lascia un movimento. Il catalogo si legge soltanto, per compilare nome, foto
 * e taglie da uno SKU: mai prezzi, mai offer_price.
 */
final class WarehouseService
{
    public const MAX_QUANTITY = 100000;
    public const MAX_LINES = 60;
    private const MAX_ERRORS = 20;

    /** Colonne del file: quelle dei prodotti propri, più prezzo di vendita e posizione. */
    public const COLUMNS = [
        'sku', 'product_name', 'brand_name', 'size_eu', 'size_us', 'barcode', 'available_quantity',
        'offer_price', 'sale_price', 'location', 'image_full_url',
    ];
    public const REQUIRED_COLUMNS = ['sku', 'size_eu', 'available_quantity'];

    public function __construct(
        private readonly WarehouseRepository $warehouse,
        private readonly ProductRepository $products,
        private readonly CustomProductService $files,
        private readonly Lang $lang,
    ) {
    }

    // ── Modulo articolo ──────────────────────────────────────────────

    /**
     * Crea o aggiorna un articolo dal modulo.
     *
     * @param array<string, mixed> $body
     * @return array{id: int|null, errors: list<string>}
     */
    public function save(?int $id, array $body): array
    {
        $errors = [];
        $data = [
            'sku' => self::sku($body['sku'] ?? ''),
            'name' => self::text($body['name'] ?? '', 255),
            'brand' => self::text($body['brand'] ?? '', 128),
            'location' => self::text($body['location'] ?? '', 64),
            'notes' => self::text($body['notes'] ?? '', 500),
            'image_url' => null,
        ];
        if ($data['sku'] === '') {
            $errors[] = $this->lang->t('warehouse.error_sku');
        }
        if ($data['name'] === '') {
            $errors[] = $this->lang->t('warehouse.error_name');
        }
        $image = trim(is_string($body['image_url'] ?? null) ? $body['image_url'] : '');
        if ($image !== '') {
            $data['image_url'] = self::imageUrl($image);
            if ($data['image_url'] === null) {
                $errors[] = $this->lang->t('warehouse.error_image');
            }
        }

        // taglie che il modulo mostrava: solo queste si possono togliere
        $known = array_map(self::size(...), array_values(is_array($body['known'] ?? null) ? $body['known'] : []));

        $lines = [];
        foreach (array_slice(is_array($body['lines'] ?? null) ? $body['lines'] : [], 0, self::MAX_LINES) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $size = self::size($raw['size_eu'] ?? '');
            $qtyText = trim(is_string($raw['qty'] ?? null) ? $raw['qty'] : '');
            if ($size === '') {
                if (!in_array($qtyText, ['', '0'], true)) {
                    $errors[] = $this->lang->t('warehouse.error_size');
                }
                continue; // riga lasciata vuota
            }
            if ($qtyText === '' && !in_array($size, $known, true)) {
                continue; // taglia proposta dal catalogo ma non posseduta
            }
            $qty = self::quantity($qtyText === '' ? '0' : $qtyText);
            $cost = self::price($raw['cost'] ?? '');
            $price = self::price($raw['price'] ?? '');
            if ($qty === null) {
                $errors[] = $this->lang->t('warehouse.error_quantity', ['size' => $size]);
            }
            if ($cost === false || $price === false) {
                $errors[] = $this->lang->t('warehouse.error_price', ['size' => $size]);
            }
            if (isset($lines[$size])) {
                $errors[] = $this->lang->t('warehouse.error_duplicate', ['size' => $size]);
            }
            // quantità vista all'apertura del modulo: se non è stata toccata non
            // si riscrive, così un carico fatto intanto altrove non si perde
            $untouched = self::size($raw['size_was'] ?? '') === $size
                && ($raw['qty_was'] ?? null) === (string) $qty;
            $lines[$size] = [
                'size_us' => self::size($raw['size_us'] ?? ''),
                'barcode' => self::barcode($raw['barcode'] ?? ''),
                'cost' => $cost === false ? null : $cost,
                'price' => $price === false ? null : $price,
                'quantity' => $untouched ? null : $qty,
            ];
        }
        if ($lines === []) {
            $errors[] = $this->lang->t('warehouse.error_no_sizes');
        }
        if ($data['sku'] !== '' && !in_array($this->warehouse->findIdBySku($data['sku']), [null, $id], true)) {
            $errors[] = $this->lang->t('warehouse.error_sku_exists', ['sku' => $data['sku']]);
        }
        if ($errors !== []) {
            return ['id' => null, 'errors' => array_values(array_unique($errors))];
        }

        $category = is_string($body['size_category'] ?? null) ? $body['size_category'] : '';
        $data['size_category'] = in_array($category, SizeCategory::ALL, true)
            ? $category
            : SizeCategory::classify($data['name'], '', array_map(strval(...), array_keys($lines)));

        $savedId = $this->warehouse->transaction(function () use ($id, $data, $lines, $known): int {
            $productId = $this->warehouse->saveProduct($id, $data);
            $current = array_column($this->warehouse->sizesFor([$productId])[$productId] ?? [], null, 'size_eu');
            foreach ($current as $sizeEu => $size) {
                $sizeEu = (string) $sizeEu;
                if (!isset($lines[$sizeEu]) && in_array($sizeEu, $known, true)) {
                    $this->warehouse->deleteSize($size['id']);
                    if ($size['quantity'] !== 0) {
                        $this->warehouse->addMovement($productId, $data['sku'], $data['name'], $sizeEu, -$size['quantity'], 0, 'form');
                    }
                }
            }
            foreach ($lines as $sizeEu => $line) {
                $sizeEu = (string) $sizeEu;
                $sizeId = $this->warehouse->saveSize($productId, $current[$sizeEu]['id'] ?? null, $sizeEu, $line);
                if ($line['quantity'] !== null) {
                    $this->changeQuantity($sizeId, static fn (int $now): int => $line['quantity'], 'form');
                }
            }

            return $productId;
        });

        return ['id' => $savedId, 'errors' => []];
    }

    public function delete(int $id): bool
    {
        $product = $this->warehouse->find($id);
        if ($product === null) {
            return false;
        }
        $this->warehouse->transaction(function () use ($id, $product): void {
            foreach ($this->warehouse->sizesFor([$id])[$id] ?? [] as $size) {
                if ($size['quantity'] !== 0) {
                    $this->warehouse->addMovement($id, (string) $product['sku'], (string) $product['name'], $size['size_eu'], -$size['quantity'], 0, 'delete');
                }
            }
            $this->warehouse->deleteProduct($id);
        });

        return true;
    }

    // ── Carico / scarico rapido ──────────────────────────────────────

    /**
     * Dalla scheda rapida: +1/−1 (delta) o quantità contata a mano (quantity).
     *
     * @return array{ok: bool, quantity: int|null, product_id: int|null, error: string|null}
     */
    public function adjust(int $sizeId, ?int $delta, ?int $quantity): array
    {
        $size = $this->warehouse->findSize($sizeId);
        if ($size === null || ($delta === null && $quantity === null)) {
            return ['ok' => false, 'quantity' => null, 'product_id' => null, 'error' => $this->lang->t('warehouse.not_found')];
        }
        $after = $this->warehouse->transaction(fn (): ?int => $this->changeQuantity(
            $sizeId,
            static fn (int $now): int => $quantity ?? $now + (int) $delta,
            'quick',
        ));

        return [
            'ok' => $after !== null,
            'quantity' => $after ?? (int) ($this->warehouse->findSize($sizeId)['quantity'] ?? 0),
            'product_id' => (int) $size['product_id'],
            'error' => $after === null ? $this->lang->t('warehouse.error_below_zero') : null,
        ];
    }

    /**
     * Da chiamare dentro una transazione: la riga resta bloccata fino alla
     * fine, così due modifiche insieme non si perdono.
     *
     * @param callable(int): int $next quantità nuova a partire da quella attuale
     * @return int|null quantità finale; null se fuori dai limiti
     */
    private function changeQuantity(int $sizeId, callable $next, string $source): ?int
    {
        $size = $this->warehouse->findSize($sizeId, lock: true);
        if ($size === null) {
            return null;
        }
        $before = (int) $size['quantity'];
        $after = $next($before);
        if ($after < 0 || $after > self::MAX_QUANTITY) {
            return null;
        }
        if ($after !== $before) {
            $this->warehouse->setQuantity($sizeId, $after);
            $this->warehouse->addMovement(
                (int) $size['product_id'], (string) $size['sku'], (string) $size['name'],
                (string) $size['size_eu'], $after - $before, $after, $source,
            );
        }

        return $after;
    }

    // ── Compilazione da SKU ──────────────────────────────────────────

    /**
     * Dati descrittivi di uno SKU del catalogo per non riscriverli a mano.
     *
     * @return array{sku: string, name: string, brand: string, image_url: string, size_category: string,
     *   sizes: list<array{size_eu: string, size_us: string, barcode: string}>}|null
     */
    public function lookup(string $sku): ?array
    {
        $sku = self::sku($sku);
        $product = $sku === '' ? null : $this->products->findActiveBySku($sku);
        if ($product === null) {
            return null;
        }

        return [
            'sku' => $sku,
            'name' => (string) $product['name'],
            'brand' => (string) $product['brand'],
            'image_url' => (string) ($product['image_url'] ?? ''),
            'size_category' => (string) $product['size_category'],
            'sizes' => array_map(static fn (array $s): array => [
                'size_eu' => $s['size_eu'], 'size_us' => $s['size_us'], 'barcode' => $s['barcode'],
            ], $this->products->sizesForSku((string) $product['sku'])),
        ];
    }

    /**
     * Prodotto del catalogo per la finestra «Aggiungi al magazzino»: i dati di
     * lookup() più ciò che di quello SKU è già in magazzino.
     *
     * @return array<string, mixed>|null
     */
    public function catalogItem(string $sku): ?array
    {
        $product = $this->lookup($sku);
        if ($product === null) {
            return null;
        }
        $id = $this->warehouse->findIdBySku($product['sku']);
        $owned = $id !== null ? array_column($this->warehouse->sizesFor([$id])[$id] ?? [], 'quantity', 'size_eu') : [];
        foreach ($product['sizes'] as $i => $size) {
            $product['sizes'][$i]['owned'] = $owned[$size['size_eu']] ?? 0;
        }

        return $product + ['pairs' => array_sum($owned)];
    }

    /**
     * Carica in magazzino un prodotto del catalogo live: crea l'articolo se
     * manca, poi somma le quantità. Costo e prezzo, se scritti, valgono per le
     * taglie caricate; vuoti lasciano quelli che ci sono.
     *
     * @param array<string, mixed> $body sku, lines[][size_eu, qty], cost, price
     * @return array{id: int|null, added: int, error: string|null}
     */
    public function addFromCatalog(array $body): array
    {
        $fail = fn (string $key, array $args = []): array => ['id' => null, 'added' => 0, 'error' => $this->lang->t($key, $args)];
        $product = $this->lookup(is_string($body['sku'] ?? null) ? $body['sku'] : '');
        if ($product === null) {
            return $fail('warehouse.add_not_found');
        }
        $cost = self::price($body['cost'] ?? '');
        $price = self::price($body['price'] ?? '');
        if ($cost === false || $price === false) {
            return $fail('warehouse.add_error_price');
        }
        $catalog = array_column($product['sizes'], null, 'size_eu');
        $lines = [];
        foreach (is_array($body['lines'] ?? null) ? $body['lines'] : [] as $raw) {
            $size = is_array($raw) && is_string($raw['size_eu'] ?? null) ? $raw['size_eu'] : '';
            $qty = is_array($raw) ? self::quantity($raw['qty'] ?? '') : null;
            if (!isset($catalog[$size]) || $qty === null) {
                return $fail('warehouse.error_quantity', ['size' => $size]);
            }
            if ($qty > 0) {
                $lines[$size] = $qty;
            }
        }
        if ($lines === []) {
            return $fail('warehouse.error_no_sizes');
        }

        try {
            $id = $this->warehouse->transaction(function () use ($product, $catalog, $lines, $cost, $price): int {
                $id = $this->warehouse->findIdBySku($product['sku']) ?? $this->warehouse->saveProduct(null, [
                    'sku' => $product['sku'], 'name' => $product['name'], 'brand' => $product['brand'],
                    'size_category' => $product['size_category'], 'image_url' => $product['image_url'] ?: null,
                    'location' => '', 'notes' => '',
                ]);
                $current = array_column($this->warehouse->sizesFor([$id])[$id] ?? [], null, 'size_eu');
                foreach ($lines as $sizeEu => $qty) {
                    $sizeEu = (string) $sizeEu;
                    $old = $current[$sizeEu] ?? $catalog[$sizeEu];
                    $sizeId = $this->warehouse->saveSize($id, $current[$sizeEu]['id'] ?? null, $sizeEu, [
                        'size_us' => $old['size_us'], 'barcode' => $old['barcode'],
                        'cost' => $cost ?? $old['cost'] ?? null, 'price' => $price ?? $old['price'] ?? null,
                    ]);
                    if ($this->changeQuantity($sizeId, static fn (int $now): int => $now + $qty, 'quick') === null) {
                        throw new \DomainException($this->lang->t('warehouse.error_quantity', ['size' => $sizeEu]));
                    }
                }

                return $id;
            });
        } catch (\DomainException $e) {
            return ['id' => null, 'added' => 0, 'error' => $e->getMessage()];
        }

        return ['id' => $id, 'added' => array_sum($lines), 'error' => null];
    }

    // ── Import da file ───────────────────────────────────────────────

    /**
     * Tutto o niente, come i prodotti propri. Le quantità del file prendono il
     * posto di quelle attuali oppure, con $add, si sommano (merce in arrivo).
     * Le celle vuote non cancellano nulla; ciò che non è nel file resta com'è.
     *
     * @return array{errors: list<string>, created: int, updated: int, pairs: int}
     */
    public function import(string $content, string $fileName, bool $add): array
    {
        $fail = static fn (array $errors): array => ['errors' => $errors, 'created' => 0, 'updated' => 0, 'pairs' => 0];
        if (strlen($content) > CustomProductService::MAX_BYTES) {
            return $fail([$this->lang->t('custom.error_too_big', ['mb' => CustomProductService::MAX_BYTES / 1024 / 1024])]);
        }
        try {
            $rows = $this->files->parse($content, $fileName, self::REQUIRED_COLUMNS, self::COLUMNS);
        } catch (FeedException $e) {
            return $fail([$e->getMessage()]);
        }
        if ($rows === []) {
            return $fail([$this->lang->t('custom.error_empty')]);
        }
        if (count($rows) > CustomProductService::MAX_ROWS) {
            return $fail([$this->lang->t('custom.error_too_many_rows', ['max' => CustomProductService::MAX_ROWS])]);
        }

        $errors = [];
        $items = [];
        foreach ($rows as $number => $raw) {
            $sku = self::sku($raw['sku'] ?? '');
            $size = self::size($raw['size_eu'] ?? '');
            $quantity = self::quantity($raw['available_quantity'] ?? '');
            $cost = self::price($raw['offer_price'] ?? '');
            $price = self::price($raw['sale_price'] ?? '');
            $problem = match (true) {
                $sku === '' => 'warehouse.error_sku',
                $size === '' => 'warehouse.error_size',
                $quantity === null => 'warehouse.error_quantity',
                $cost === false || $price === false => 'warehouse.error_price',
                isset($items[$sku]['sizes'][$size]) => 'warehouse.error_duplicate',
                default => null,
            };
            if ($problem !== null) {
                $errors[] = $this->lang->t('warehouse.error_row', ['row' => $number]) . ' ' . $this->lang->t($problem, ['size' => $size]);
                continue;
            }
            $items[$sku]['row'] ??= $number;
            // i dati dell'articolo valgono dalla prima riga che li porta
            foreach (['name' => ['product_name', 255], 'brand' => ['brand_name', 128], 'location' => ['location', 64]] as $key => [$column, $max]) {
                $items[$sku][$key] = ($items[$sku][$key] ?? '') ?: self::text($raw[$column] ?? '', $max);
            }
            $items[$sku]['image_url'] ??= self::imageUrl($raw['image_full_url'] ?? '');
            $items[$sku]['sizes'][$size] = [
                'size_us' => self::size($raw['size_us'] ?? ''),
                'barcode' => self::barcode($raw['barcode'] ?? ''),
                'cost' => $cost, 'price' => $price, 'quantity' => $quantity,
            ];
        }

        $plans = [];
        foreach ($items as $sku => $item) {
            $sku = (string) $sku;
            $id = $this->warehouse->findIdBySku($sku);
            $existing = $id !== null ? $this->warehouse->find($id) : null;
            // uno SKU nuovo già a catalogo si completa da solo
            $catalog = $existing === null ? $this->lookup($sku) : null;
            $base = $existing ?? $catalog ?? [];
            $name = $item['name'] ?: (string) ($base['name'] ?? '');
            if ($name === '') {
                $errors[] = $this->lang->t('warehouse.error_row', ['row' => $item['row']]) . ' ' . $this->lang->t('warehouse.error_name_unknown', ['sku' => $sku]);
                continue;
            }
            $plans[] = [
                'id' => $id,
                'data' => [
                    'sku' => $sku,
                    'name' => $name,
                    'brand' => $item['brand'] ?: (string) ($base['brand'] ?? ''),
                    'size_category' => (string) ($base['size_category'] ?? SizeCategory::classify($name, '', array_map(strval(...), array_keys($item['sizes'])))),
                    'image_url' => $item['image_url'] ?? (($base['image_url'] ?? '') ?: null),
                    'location' => $item['location'] ?: (string) ($existing['location'] ?? ''),
                    'notes' => (string) ($existing['notes'] ?? ''),
                ],
                'sizes' => $item['sizes'],
                'catalog_sizes' => array_column($catalog['sizes'] ?? [], null, 'size_eu'),
            ];
        }
        if ($errors !== []) {
            $more = count($errors) - self::MAX_ERRORS;

            return $fail($more > 0
                ? [...array_slice($errors, 0, self::MAX_ERRORS), $this->lang->t('warehouse.error_more', ['n' => $more])]
                : $errors);
        }

        $result = $fail([]);
        try {
            $this->warehouse->transaction(function () use ($plans, $add, &$result): void {
                foreach ($plans as $plan) {
                    $productId = $this->warehouse->saveProduct($plan['id'], $plan['data']);
                    $result[$plan['id'] === null ? 'created' : 'updated']++;
                    $current = array_column($this->warehouse->sizesFor([$productId])[$productId] ?? [], null, 'size_eu');
                    foreach ($plan['sizes'] as $sizeEu => $line) {
                        $sizeEu = (string) $sizeEu;
                        $old = $current[$sizeEu] ?? $plan['catalog_sizes'][$sizeEu] ?? [];
                        $sizeId = $this->warehouse->saveSize($productId, $current[$sizeEu]['id'] ?? null, $sizeEu, [
                            'size_us' => $line['size_us'] ?: (string) ($old['size_us'] ?? ''),
                            'barcode' => $line['barcode'] ?: (string) ($old['barcode'] ?? ''),
                            'cost' => $line['cost'] ?? $old['cost'] ?? null,
                            'price' => $line['price'] ?? $old['price'] ?? null,
                        ]);
                        $after = $this->changeQuantity(
                            $sizeId,
                            static fn (int $now): int => $add ? $now + $line['quantity'] : $line['quantity'],
                            'import',
                        );
                        if ($after === null) {
                            throw new \DomainException($this->lang->t('warehouse.error_quantity', ['size' => $sizeEu]) . " ({$plan['data']['sku']})");
                        }
                        $result['pairs'] += $line['quantity'];
                    }
                }
            });
        } catch (\DomainException $e) {
            return $fail([$e->getMessage()]);
        }

        return $result;
    }

    /**
     * Tutto il magazzino nel formato dell'import (";", virgola decimale, BOM:
     * si apre in colonne con Excel). Vuoto: due righe d'esempio.
     */
    public function csv(): string
    {
        $rows = [];
        $filters = ['q' => '', 'brand' => '', 'availability' => '', 'price_min' => null, 'price_max' => null,
            'sizes' => [], 'size_categories' => [], 'in_stock' => false, 'sort' => 'nome'];
        $items = $this->warehouse->search($filters, 1, self::MAX_QUANTITY, 1, 0)['items'];
        $sizes = $this->warehouse->sizesFor(array_map(static fn (array $i): int => (int) $i['id'], $items));
        $decimal = static fn (?string $value): string => str_replace('.', ',', (string) $value);
        foreach ($items as $item) {
            foreach ($sizes[(int) $item['id']] ?? [] as $s) {
                $rows[] = [$item['sku'], $item['name'], $item['brand'], $s['size_eu'], $s['size_us'], $s['barcode'],
                    $s['quantity'], $decimal($s['cost']), $decimal($s['price']), $item['location'], $item['image_url']];
            }
        }
        if ($rows === []) {
            $rows = [
                ['DD1391-100', 'Nike Dunk Low Panda', 'Nike', '42', '8.5', '0195866123456', 3, '70,00', '110,00', 'Scaffale A2', ''],
                ['DD1391-100', 'Nike Dunk Low Panda', 'Nike', '42.5', '9', '0195866123463', 2, '70,00', '110,00', 'Scaffale A2', ''],
            ];
        }
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }
        foreach ([self::COLUMNS, ...$rows] as $row) {
            fputcsv($handle, $row, ';', '"', '');
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return "\u{FEFF}" . $csv;
    }

    // ── Normalizzazione dei valori scritti a mano ────────────────────

    private static function text(mixed $value, int $max): string
    {
        $value = is_scalar($value) ? (string) $value : '';

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $value)), 0, $max);
    }

    private static function sku(mixed $value): string
    {
        return mb_strtoupper(self::text($value, 64));
    }

    /** "42,5" → "42.5", come nel feed. */
    private static function size(mixed $value): string
    {
        return (string) preg_replace('/^(\d+),(\d+)$/', '$1.$2', self::text($value, 32));
    }

    /** Un barcode rovinato da Excel ("1,95866E+11") si scarta. */
    private static function barcode(mixed $value): string
    {
        $value = self::text($value, 32);

        return preg_match('/^[0-9A-Za-z-]+$/', $value) === 1 ? $value : '';
    }

    private static function quantity(mixed $value): ?int
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return ctype_digit($value) && strlen($value) <= 6 && (int) $value <= self::MAX_QUANTITY ? (int) $value : null;
    }

    /** @return string|false|null importo, null se vuoto, false se non valido */
    private static function price(mixed $value): string|false|null
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        if ($value === '') {
            return null;
        }
        $number = CustomProductService::decimal($value);

        return preg_match('/^\d{1,6}(\.\d+)?$/', $number) === 1 ? number_format((float) $number, 2, '.', '') : false;
    }

    /** Solo i domini ammessi dalla CSP (gli stessi dei prodotti propri). */
    private static function imageUrl(mixed $value): ?string
    {
        $url = is_string($value) ? trim($value) : '';
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host === '' || parse_url($url, PHP_URL_SCHEME) !== 'https' || strlen($url) > 512) {
            return null;
        }
        foreach (CustomProductService::IMAGE_DOMAINS as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return $url;
            }
        }

        return null;
    }
}
