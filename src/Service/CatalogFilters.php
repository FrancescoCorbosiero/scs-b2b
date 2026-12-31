<?php

declare(strict_types=1);

namespace App\Service;

use App\Support\Lang;

/**
 * Filtri di una griglia di sneakers letti dalla query string: li usano il
 * catalogo, la vetrina e il magazzino (/admin/magazzino), con gli stessi
 * parametri e gli stessi "chip" rimovibili.
 */
final class CatalogFilters
{
    public const SORTS = ['rilevanza', 'nome', 'prezzo_asc', 'prezzo_desc', 'disponibilita'];
    /** Ordinamenti che rivelerebbero i prezzi: mai nella vetrina pubblica. */
    public const PRICE_SORTS = ['prezzo_asc', 'prezzo_desc'];

    public function __construct(private readonly Lang $lang)
    {
    }

    /**
     * Con $showcase (vetrina pubblica) filtri e ordinamenti per prezzo sono
     * ignorati QUI, lato server: una query string costruita a mano non deve
     * permettere di risalire ai prezzi per bisezione.
     *
     * @param array<string, mixed> $query
     * @param list<string> $sorts ordinamenti ammessi; il primo è quello di partenza
     * @return array{q: string, brand: string, availability: string, recommended: bool,
     *   price_min: float|null, price_max: float|null, sort: string,
     *   sizes: list<string>, in_stock: bool, size_categories: list<string>}
     */
    public function parse(array $query, bool $showcase = false, array $sorts = self::SORTS): array
    {
        $str = static fn (string $key): string => is_string($query[$key] ?? null) ? trim((string) $query[$key]) : '';
        $availability = $str('disponibilita');
        $sort = $str('ordina');
        $priceMin = $showcase ? null : ($query['prezzo_min'] ?? null);
        $priceMax = $showcase ? null : ($query['prezzo_max'] ?? null);
        if ($showcase && in_array($sort, self::PRICE_SORTS, true)) {
            $sort = $sorts[0];
        }

        // taglie: ?taglia[]=42&taglia[]=43 (max 40, valori normalizzati)
        $sizes = [];
        foreach ((array) ($query['taglia'] ?? []) as $size) {
            if (is_string($size) && trim($size) !== '' && !in_array(trim($size), $sizes, true)) {
                $sizes[] = mb_substr(trim($size), 0, 10);
            }
        }

        // categoria di taglia: ?categoria[]=gs&categoria[]=ps (normali/GS/PS)
        $categories = [];
        foreach ((array) ($query['categoria'] ?? []) as $category) {
            $category = is_string($category) ? mb_strtolower(trim($category)) : '';
            if (in_array($category, SizeCategory::ALL, true) && !in_array($category, $categories, true)) {
                $categories[] = $category;
            }
        }

        return [
            'q' => mb_substr($str('q'), 0, 100),
            'brand' => mb_substr($str('brand'), 0, 128),
            'availability' => in_array($availability, ['alta', 'media', 'bassa'], true) ? $availability : '',
            'recommended' => ($query['recommended'] ?? '') === '1',
            'price_min' => is_numeric($priceMin) ? max(0.0, (float) $priceMin) : null,
            'price_max' => is_numeric($priceMax) ? max(0.0, (float) $priceMax) : null,
            'sort' => in_array($sort, $sorts, true) ? $sort : $sorts[0],
            'sizes' => array_slice($sizes, 0, 40),
            'in_stock' => ($query['disponibili'] ?? '') === '1',
            'size_categories' => $categories,
        ];
    }

    /**
     * Filtri attivi come "chip" rimovibili: ognuno con l'URL che lo toglie
     * lasciando gli altri (stato interamente nella query string).
     *
     * @param array<string, mixed> $query
     * @param array<string, mixed> $filters
     * @return list<array{label: string, value: string, remove_url: string}>
     */
    public function chips(array $query, array $filters, string $basePath): array
    {
        $chips = [];
        $urlWithout = function (string $key, ?string $value = null) use ($query, $basePath): string {
            $clean = array_diff_key($query, ['page' => null]);
            if ($value !== null && is_array($clean[$key] ?? null)) {
                $clean[$key] = array_values(array_filter(
                    $clean[$key],
                    static fn ($v): bool => (string) $v !== $value,
                ));
            } else {
                unset($clean[$key]);
            }
            $qs = http_build_query(array_filter($clean, static fn ($v) => $v !== '' && $v !== null && $v !== []));

            return $qs === '' ? $basePath : $basePath . '?' . $qs;
        };

        if ($filters['q'] !== '') {
            $chips[] = ['label' => $this->lang->t('catalog.chip_search'), 'value' => $filters['q'], 'remove_url' => $urlWithout('q')];
        }
        if ($filters['brand'] !== '') {
            $chips[] = ['label' => $this->lang->t('catalog.filter_brand'), 'value' => $filters['brand'], 'remove_url' => $urlWithout('brand')];
        }
        foreach ($filters['sizes'] as $size) {
            $chips[] = [
                'label' => $this->lang->t('catalog.chip_size'),
                'value' => $size,
                'remove_url' => $urlWithout('taglia', $size),
            ];
        }
        foreach ($filters['size_categories'] as $category) {
            $chips[] = [
                'label' => $this->lang->t('catalog.filter_size_category'),
                'value' => $this->lang->t('catalog.size_category_' . $category),
                'remove_url' => $urlWithout('categoria', $category),
            ];
        }
        if ($filters['availability'] !== '') {
            $chips[] = [
                'label' => $this->lang->t('catalog.filter_availability'),
                'value' => $this->lang->t('catalog.availability_' . $filters['availability']),
                'remove_url' => $urlWithout('disponibilita'),
            ];
        }
        if ($filters['price_min'] !== null || $filters['price_max'] !== null) {
            $min = $filters['price_min'] !== null ? number_format($filters['price_min'], 0, ',', '.') . ' €' : '—';
            $max = $filters['price_max'] !== null ? number_format($filters['price_max'], 0, ',', '.') . ' €' : '—';
            $chips[] = [
                'label' => $this->lang->t('catalog.chip_price'),
                'value' => $min . ' – ' . $max,
                // il prezzo è una coppia: si azzera insieme
                'remove_url' => (static function () use ($query, $basePath): string {
                    $clean = array_diff_key($query, ['page' => null, 'prezzo_min' => null, 'prezzo_max' => null]);
                    $qs = http_build_query(array_filter($clean, static fn ($v) => $v !== '' && $v !== null && $v !== []));

                    return $qs === '' ? $basePath : $basePath . '?' . $qs;
                })(),
            ];
        }
        if ($filters['recommended']) {
            $chips[] = [
                'label' => $this->lang->t('catalog.chip_filter'),
                'value' => $this->lang->t('catalog.filter_recommended'),
                'remove_url' => $urlWithout('recommended'),
            ];
        }
        if ($filters['in_stock']) {
            $chips[] = [
                'label' => $this->lang->t('catalog.chip_filter'),
                'value' => $this->lang->t('catalog.filter_in_stock'),
                'remove_url' => $urlWithout('disponibili'),
            ];
        }

        return $chips;
    }

    /**
     * Query string corrente senza le chiavi indicate (e senza valori vuoti).
     *
     * @param array<string, mixed> $query
     * @param list<string> $without
     */
    public function queryString(array $query, array $without = []): string
    {
        $clean = array_diff_key($query, array_fill_keys([...$without, 'fragment'], null));

        return http_build_query(array_filter($clean, static fn ($v) => $v !== '' && $v !== null && $v !== []));
    }
}
