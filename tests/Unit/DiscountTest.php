<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Discount;
use PHPUnit\Framework\TestCase;

final class DiscountTest extends TestCase
{
    public function testParseAcceptsItalianNumbersAndRejectsOutOfRange(): void
    {
        self::assertSame(10.0, Discount::parse('percent', '10'));
        self::assertSame(7.5, Discount::parse('percent', '7,5 %'));
        self::assertSame(1234.5, Discount::parse('amount', '1.234,50 €'));
        self::assertSame(100.0, Discount::parse('percent', '100'));
        foreach ([['percent', '100,01'], ['percent', '0'], ['percent', '-5'], ['amount', 'abc'], ['amount', '']] as [$type, $raw]) {
            self::assertNull(Discount::parse($type, $raw), "{$type} '{$raw}'");
        }
        foreach (['', '0', '0,00', ' 0 %'] as $raw) {
            self::assertTrue(Discount::isBlank($raw), "'{$raw}'");
        }
        self::assertFalse(Discount::isBlank('0,5'));
    }

    public function testLineDiscountAlwaysStartsFromTheListPrice(): void
    {
        $line = ['sku' => 'A', 'qty' => 3, 'unit_price' => '89.90', 'subtotal' => '269.70'];

        $ten = Discount::applyToLine($line, 'percent', 10.0);
        self::assertNotNull($ten);
        self::assertSame(['80.91', '242.73', '89.90'], [$ten['unit_price'], $ten['subtotal'], $ten['list_price']]);

        // cambiarlo non lo somma al precedente, toglierlo riporta al listino
        $five = Discount::applyToLine($ten, 'amount', 5.0);
        self::assertNotNull($five);
        self::assertSame(['84.90', '254.70', 'amount', '5.00'], [$five['unit_price'], $five['subtotal'], $five['discount_type'], $five['discount_value']]);
        self::assertSame($line, Discount::applyToLine($five, 'percent', 0.0));

        self::assertNull(Discount::applyToLine($line, 'amount', 90.0), 'oltre il prezzo del paio');
        self::assertSame('0.00', Discount::applyToLine($line, 'percent', 100.0)['subtotal'] ?? null);
    }

    public function testCustomerDiscountAndGuests(): void
    {
        self::assertSame('10.05', Discount::forCustomer(['discount_percent' => '7.50'], '134.00')['discount_amount']);
        self::assertSame('none', Discount::forCustomer(['discount_percent' => 0], '134.00')['discount_type']);
        self::assertSame('0.00', Discount::forCustomer(null, '134.00')['discount_amount']);
    }
}
