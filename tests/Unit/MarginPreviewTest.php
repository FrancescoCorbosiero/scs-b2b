<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\MarginRuleRepository;
use App\Repository\ProductRepository;
use App\Repository\PriceFloorRepository;
use App\Repository\SettingsRepository;
use App\Service\MarginPreview;
use App\Service\MarginResolver;
use App\Service\PricingService;
use App\Tests\Support\TestDb;
use PHPUnit\Framework\TestCase;

/** Anteprima del margine su un prodotto in /admin/margini (solo admin). */
final class MarginPreviewTest extends TestCase
{
    public function testPreviewShowsTheRuleThatAppliesAndTheResultingPrices(): void
    {
        $pdo = TestDb::create();
        $products = new ProductRepository($pdo);
        $rules = new MarginRuleRepository($pdo);
        $settings = new SettingsRepository($pdo);
        $id = $products->upsertProduct([
            'sku' => 'NK1001', 'name' => 'Nike Dunk Low', 'brand' => 'Nike', 'size_mapper' => 'men',
            'size_category' => 'normal', 'image_url' => null, 'total_quantity' => 5, 'min_price' => '130.00',
        ], '2026-12-01 10:00:00')['id'];
        $products->replaceSizes($id, [
            ['size_eu' => '42', 'size_us' => '8.5', 'barcode' => '1', 'quantity' => 3, 'offer_price' => '100.00', 'price' => '130.00'],
            ['size_eu' => '43', 'size_us' => '9.5', 'barcode' => '2', 'quantity' => 2, 'offer_price' => '110.00', 'price' => '143.00'],
        ]);
        $ruleId = $rules->insert(10, 'brand', 'Nike', 'fixed', 5.0);
        $preview = new MarginPreview($products, $rules, new MarginResolver($rules, $settings, new PriceFloorRepository($pdo)), new PricingService('none'));

        $result = $preview->forSku(' NK1001 ');

        self::assertNotNull($result);
        self::assertSame($ruleId, $result['margin']['rule_id']);
        self::assertSame('brand', $result['rule']['match_type']);
        self::assertSame(['42', '43'], array_column($result['sizes'], 'size_eu'));
        self::assertSame('100.00', $result['sizes'][0]['cost']);
        // listino attuale (non ancora ricalcolato) e anteprima con la regola +5 €
        self::assertSame('130.00', $result['sizes'][0]['price']);
        self::assertSame('105.00', $result['sizes'][0]['preview']);
        self::assertSame('115.00', $result['sizes'][1]['preview']);
    }

    public function testUnknownSkuGivesNull(): void
    {
        $pdo = TestDb::create();
        $rules = new MarginRuleRepository($pdo);
        $preview = new MarginPreview(new ProductRepository($pdo), $rules,
            new MarginResolver($rules, new SettingsRepository($pdo), new PriceFloorRepository($pdo)), new PricingService('whole'));

        self::assertNull($preview->forSku('NOPE'));
    }
}
