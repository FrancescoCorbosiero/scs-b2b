<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\MarginRuleRepository;
use App\Repository\ProductRepository;

/**
 * Anteprima del margine su un prodotto (/admin/margini?anteprima=SKU): quale
 * regola si applica e, taglia per taglia, costo fornitore → prezzo di listino
 * con le regole attuali. SOLO /admin: legge offer_price (Regola d'oro n.1),
 * non va mai usato da pagine cliente o API.
 */
final class MarginPreview
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly MarginRuleRepository $rules,
        private readonly MarginResolver $resolver,
        private readonly PricingService $pricing,
    ) {
    }

    /**
     * @return array{product: array<string, mixed>, margin: array{margin_type: string, margin_value: float, rule_id: int|null},
     *   rule: array<string, mixed>|null, min_price: string|null,
     *   sizes: list<array{size_eu: string, cost: string|null, price: string, preview: string|null, floored: bool}>}|null
     */
    public function forSku(string $sku): ?array
    {
        $product = $this->products->findActiveBySku(trim($sku));
        if ($product === null) {
            return null;
        }
        // le regole possono essere appena cambiate nello stesso processo
        $this->resolver->clearCache();
        $margin = $this->resolver->resolve(
            (string) $product['brand'],
            (string) $product['name'],
            (string) $product['sku'],
            (string) ($product['size_category'] ?? ''),
        );
        $rule = null;
        if ($margin['rule_id'] !== null) {
            foreach ($this->rules->all() as $candidate) {
                if ((int) $candidate['id'] === $margin['rule_id']) {
                    $rule = $candidate;
                    break;
                }
            }
        }

        $minPrice = $this->resolver->minPrice(
            (string) $product['brand'],
            (string) $product['name'],
            (string) $product['sku'],
            (string) ($product['size_category'] ?? ''),
        );
        $costs = $this->products->costBySkuSize([(string) $product['sku']])[(string) $product['sku']] ?? [];
        $sizes = [];
        foreach ($this->products->sizesForSku((string) $product['sku']) as $size) {
            $cost = $costs[$size['size_eu']]['offer_price'] ?? null;
            $cost = $cost === null ? null : number_format((float) $cost, 2, '.', '');
            $plain = $cost === null ? null
                : $this->pricing->netPrice($cost, $margin['margin_type'], $margin['margin_value']);
            $preview = $cost === null ? null
                : $this->pricing->netPrice($cost, $margin['margin_type'], $margin['margin_value'], $minPrice);
            $sizes[] = [
                'size_eu' => $size['size_eu'],
                'cost' => $cost,
                'price' => number_format((float) $size['price'], 2, '.', ''),
                'preview' => $preview,
                // un prezzo minimo ha alzato il prezzo della regola
                'floored' => $preview !== $plain,
            ];
        }

        return ['product' => $product, 'margin' => $margin, 'rule' => $rule, 'min_price' => $minPrice, 'sizes' => $sizes];
    }
}
