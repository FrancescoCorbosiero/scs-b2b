<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Sconti a discrezione dell'admin (docs/04 § Sconti): un solo calcolo per
 * richieste d'ordine, pro-forma manuali e carrello.
 *
 * - Di RIGA: `unit_price` e `subtotal` sono già scontati, il prezzo di partenza
 *   resta in `list_price`. Chi legge le righe (totali, margine, PDF) non deve
 *   sapere nulla dello sconto; una riga senza sconto non ha le tre chiavi.
 * - Sul TOTALE MERCE: `total_amount` resta il totale delle righe,
 *   `discount_amount` è l'importo da togliere prima di spedizione e IVA.
 *
 * Tutto in centesimi interi, IVA esclusa.
 */
final class Discount
{
    public const TYPES = ['none', 'percent', 'amount'];
    public const MAX_LABEL = 255;
    private const MAX_AMOUNT = 99_999_999.99; // DECIMAL(10,2)

    /**
     * Valore scritto dall'admin ("10", "7,5%", "1.234,50 €"); null = non
     * valido. Deve essere maggiore di 0 e, per le percentuali, fino a 100.
     */
    public static function parse(string $type, string $raw): ?float
    {
        $number = CustomProductService::decimal(rtrim(trim($raw), '%€ '));
        if (!is_numeric($number)) {
            return null;
        }
        $value = round((float) $number, 2);

        return $value > 0 && $value <= ($type === 'percent' ? 100 : self::MAX_AMOUNT) ? $value : null;
    }

    /** Campo lasciato vuoto o a zero: nessuno sconto, non un errore. */
    public static function isBlank(string $raw): bool
    {
        return preg_match('/^[0.,%€\s]*$/u', $raw) === 1;
    }

    /** Sconto in centesimi; un importo fisso può superare la base: lo controlla il chiamante. */
    public static function cents(string $type, float $value, int $baseCents): int
    {
        return match ($type) {
            'percent' => (int) round($baseCents * $value / 100),
            'amount' => (int) round($value * 100),
            default => 0,
        };
    }

    /**
     * Prezzo unitario di partenza della riga, prima dello sconto.
     *
     * @param array<string, mixed> $line
     */
    public static function listPrice(array $line): string
    {
        return (string) ($line['list_price'] ?? $line['unit_price'] ?? '0');
    }

    /**
     * Applica lo sconto a una riga (con `qty` già definitiva) ripartendo dal
     * prezzo di partenza; con 'none' lo toglie. null = sconto oltre il prezzo.
     *
     * @param array<string, mixed> $line
     * @return array<string, mixed>|null
     */
    public static function applyToLine(array $line, string $type, float $value): ?array
    {
        $listCents = CartService::cents(self::listPrice($line));
        $discountCents = self::cents($type, $value, $listCents);
        if ($discountCents > $listCents) {
            return null;
        }
        unset($line['list_price'], $line['discount_type'], $line['discount_value']);
        $unitCents = $listCents - $discountCents;
        $line['unit_price'] = CartService::money($unitCents);
        $line['subtotal'] = CartService::money($unitCents * (int) ($line['qty'] ?? 0));
        if ($discountCents > 0) {
            $line['list_price'] = CartService::money($listCents);
            $line['discount_type'] = $type;
            $line['discount_value'] = number_format($value, 2, '.', '');
        }

        return $line;
    }

    /**
     * Campi discount_* da salvare per uno sconto sul totale merce.
     *
     * @return array{discount_type: string, discount_value: string, discount_amount: string, discount_label: string|null}
     */
    public static function fields(string $type, float $value, int $goodsCents, string $label = ''): array
    {
        $cents = self::cents($type, $value, $goodsCents);

        return $cents > 0
            ? [
                'discount_type' => $type,
                'discount_value' => number_format($value, 2, '.', ''),
                'discount_amount' => CartService::money($cents),
                'discount_label' => $label !== '' ? $label : null,
            ]
            : ['discount_type' => 'none', 'discount_value' => '0.00', 'discount_amount' => '0.00', 'discount_label' => null];
    }

    /**
     * Sconto fisso del cliente (users.discount_percent) sulla merce; nessuno
     * sconto per gli ospiti.
     *
     * @param array<string, mixed>|null $user
     * @return array{discount_type: string, discount_value: string, discount_amount: string, discount_label: string|null}
     */
    public static function forCustomer(?array $user, string $goodsAmount): array
    {
        return self::fields('percent', (float) ($user['discount_percent'] ?? 0), CartService::cents($goodsAmount));
    }
}
