<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\MarginRuleRepository;
use App\Repository\PriceFloorRepository;
use App\Repository\ProductRepository;
use App\Repository\SettingsRepository;
use App\Service\MarginResolver;
use App\Tests\Support\TestDb;
use PDO;
use PHPUnit\Framework\TestCase;

/** Prezzi minimi a condizioni (docs/04): AND dentro la regola, OR tra regole. */
final class PriceFloorTest extends TestCase
{
    private PDO $pdo;
    private PriceFloorRepository $floors;

    protected function setUp(): void
    {
        $this->pdo = TestDb::create();
        $this->floors = new PriceFloorRepository($this->pdo);
    }

    private function min(string $brand, string $name, string $sku, string $category): ?string
    {
        return (new MarginResolver(new MarginRuleRepository($this->pdo), new SettingsRepository($this->pdo), $this->floors))
            ->minPrice($brand, $name, $sku, $category);
    }

    /** La regola del titolare: solo le New Balance 9060 che sono anche GS. */
    public function testAllConditionsOfARuleMustMatch(): void
    {
        $this->floors->insert(82, 'New Balance', '9060', '', 'gs');

        self::assertSame('82.00', $this->min('new balance', "New Balance 9060 'Sea Salt' (GS)", 'GC9060EV', 'gs'));
        self::assertNull($this->min('New Balance', "New Balance 9060 'Sea Salt'", 'U9060EV', 'adult'));
        self::assertNull($this->min('New Balance', 'New Balance 9060 (PS)', 'PC9060EV', 'ps'));
        self::assertNull($this->min('New Balance', 'New Balance 550 (GS)', 'GSB550', 'gs'));
        self::assertNull($this->min('Nike', 'Nike Dunk Low (GS)', 'CW1590', 'gs'));
    }

    /** L'altra lettura (tutte le GS più tutte le 9060) sono due regole. */
    public function testRulesAddUpAndTheHighestWins(): void
    {
        $this->floors->insert(82, '', '', '', 'gs');
        $this->floors->insert(90, 'New Balance', '9060', '', '');

        self::assertSame('82.00', $this->min('Nike', 'Nike Dunk Low (GS)', 'CW1590', 'gs'));
        self::assertSame('90.00', $this->min('New Balance', 'New Balance 9060', 'U9060EV', 'adult'));
        self::assertSame('90.00', $this->min('New Balance', 'New Balance 9060 (GS)', 'GC9060EV', 'gs'));
        self::assertNull($this->min('Nike', 'Nike Dunk Low', 'DD1391', 'adult'));
    }

    public function testSkuListAndPrefix(): void
    {
        $this->floors->insert(82, '', '', 'GC9060*, JS3801', '');

        self::assertSame('82.00', $this->min('New Balance', 'x', 'gc9060ev', 'adult'));
        self::assertSame('82.00', $this->min('Adidas', 'x', 'JS3801', 'adult'));
        self::assertNull($this->min('Adidas', 'x', 'JS38010', 'adult'));
    }

    public function testRuleWithoutConditionsOrInactiveNeverApplies(): void
    {
        $this->floors->insert(82, '', ' ', ' , ', '');
        $this->floors->insert(82, '', '', '*', '');
        $this->floors->setActive($this->floors->insert(82, 'Nike', '', '', ''), false);

        self::assertNull($this->min('Nike', 'Nike Dunk Low', 'DD1391', 'adult'));
    }

    public function testMatchingCountsOnlyActiveProducts(): void
    {
        $products = new ProductRepository($this->pdo);
        foreach (['A' => 'gs', 'B' => 'gs', 'C' => 'adult'] as $sku => $category) {
            $products->upsertProduct(['sku' => $sku, 'name' => 'New Balance 9060', 'brand' => 'New Balance', 'size_mapper' => '',
                'size_category' => $category, 'image_url' => null, 'total_quantity' => 1, 'min_price' => '80.00'], '2026-12-31 10:00:00');
        }
        $this->pdo->exec("UPDATE products SET is_active = 0 WHERE sku = 'B'");
        $id = $this->floors->insert(82, 'New Balance', '9060', '', 'gs');

        self::assertSame([$id => 1], $this->floors->matchingCounts($this->floors->all()));
    }
}
