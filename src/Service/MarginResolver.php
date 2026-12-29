<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\MarginRuleRepository;
use App\Repository\SettingsRepository;

/**
 * Risolve il margine di un prodotto dalle regole admin (/admin/margini):
 * prima le regole SKU (le più specifiche, a prescindere dalla priority), poi
 * la prima regola brand/nome/categoria-taglia attiva che corrisponde (priority
 * crescente); altrimenti si applica il margine di default dalla tabella
 * settings. Esempio: "JS3801 a 129€ fissi di prezzo" (sku), "Air Force 1 al
 * 7%" (name), "Jordan +3€ fissi" (brand), "i GS al 10%" (size_category),
 * "tutto il resto 5%".
 */
final class MarginResolver
{
    /** @var list<array{id: int, priority: int, match_type: string, match_value: string, margin_type: string, margin_value: float, is_active: bool}>|null */
    private ?array $rules = null;

    /** @var array{margin_type: string, margin_value: float, rule_id: int|null}|null */
    private ?array $default = null;

    /** @var array{price: string, categories: list<string>}|null */
    private ?array $floor = null;

    public function __construct(
        private readonly MarginRuleRepository $ruleRepo,
        private readonly SettingsRepository $settings,
    ) {
    }

    /** @return array{margin_type: string, margin_value: float, rule_id: int|null} */
    public function resolve(string $brand, string $name, string $sku = '', string $sizeCategory = ''): array
    {
        // activeOrdered() restituisce le regole già in ordine di valutazione:
        // prima le 'sku', poi le altre per priority crescente
        $this->rules ??= $this->ruleRepo->activeOrdered();

        $brandLower = mb_strtolower(trim($brand));
        $nameLower = mb_strtolower($name);
        $skuLower = mb_strtolower(trim($sku));
        $categoryLower = mb_strtolower(trim($sizeCategory));
        foreach ($this->rules as $rule) {
            $value = mb_strtolower(trim($rule['match_value']));
            if ($value === '') {
                continue;
            }
            $matches = match ($rule['match_type']) {
                'sku' => $skuLower !== '' && in_array($skuLower, MarginRuleRepository::skuTokens($rule['match_value']), true),
                'size_category' => $categoryLower !== '' && $categoryLower === $value,
                'brand' => $brandLower === $value,
                default => str_contains($nameLower, $value),
            };
            if ($matches) {
                return [
                    'margin_type' => $rule['margin_type'],
                    'margin_value' => $rule['margin_value'],
                    'rule_id' => $rule['id'],
                ];
            }
        }

        return $this->defaultMargin();
    }

    /** @return array{margin_type: string, margin_value: float, rule_id: int|null} */
    public function defaultMargin(): array
    {
        if ($this->default === null) {
            $type = $this->settings->get('default_margin_type', 'percent');
            $this->default = [
                'margin_type' => in_array($type, PricingService::DEFAULT_MARGIN_TYPES, true) ? $type : 'percent',
                'margin_value' => (float) $this->settings->get('default_margin_value', '30'),
                'rule_id' => null,
            ];
        }

        return $this->default;
    }

    /**
     * Prezzo minimo di listino per la categoria di taglia (docs/04), o null.
     * È indipendente dalla regola che ha dato il margine: vale su tutte.
     */
    public function minPrice(string $sizeCategory): ?string
    {
        $this->floor ??= $this->settings->priceFloor();

        return (float) $this->floor['price'] > 0 && in_array($sizeCategory, $this->floor['categories'], true)
            ? $this->floor['price']
            : null;
    }

    /** Da richiamare dopo un salvataggio regole nello stesso processo (es. reprice post-save). */
    public function clearCache(): void
    {
        $this->rules = null;
        $this->default = null;
        $this->floor = null;
    }
}
