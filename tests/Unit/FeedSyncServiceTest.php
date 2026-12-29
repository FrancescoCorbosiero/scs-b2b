<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Adapter\GoldenSneakersAdapter;
use App\Repository\MarginRuleRepository;
use App\Repository\ProductRepository;
use App\Repository\SettingsRepository;
use App\Repository\SyncLogRepository;
use App\Service\FeedSyncService;
use App\Service\MarginResolver;
use App\Service\PricingService;
use App\Support\Config;
use App\Service\SyncAlertMailer;
use App\Support\SmtpMailer;
use App\Tests\Support\TestDb;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class FeedSyncServiceTest extends TestCase
{
    private PDO $pdo;
    private string $workDir;

    protected function setUp(): void
    {
        $this->pdo = TestDb::create();
        // i test sui margini usano anche un GS: il minimo ha i suoi test in fondo
        (new SettingsRepository($this->pdo))->savePriceFloor(0, []);
        $this->workDir = sys_get_temp_dir() . '/sync-test-' . bin2hex(random_bytes(4));
        mkdir($this->workDir, 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->workDir . '/logs/sync.lock');
        @rmdir($this->workDir . '/logs');
        @unlink($this->workDir . '/feed.json');
        @rmdir($this->workDir);
    }

    private function serviceFor(string $fixturePath, string $rounding = 'whole'): FeedSyncService
    {
        $config = new Config([
            'ROOT_PATH' => $this->workDir,
            'FEED_SOURCE' => 'fixture',
            'FEED_FIXTURE_PATH' => $fixturePath,
        ]);

        return new FeedSyncService(
            $this->pdo,
            new GoldenSneakersAdapter($config, new NullLogger()),
            new ProductRepository($this->pdo),
            new SyncLogRepository($this->pdo),
            new PricingService($rounding),
            new MarginResolver(new MarginRuleRepository($this->pdo), new SettingsRepository($this->pdo)),
            $config,
            new NullLogger(),
            new SyncAlertMailer(new SyncLogRepository($this->pdo), new SmtpMailer($config), $config, new NullLogger()),
        );
    }

    private function realFixture(): string
    {
        return dirname(__DIR__, 2) . '/fixtures/goldensneakers-dev.json';
    }

    /** Righe (SKU+taglia) della fixture: derivate, così crescerla non rompe i test. */
    private function fixtureRowCount(): int
    {
        $rows = json_decode((string) file_get_contents($this->realFixture()), true);

        return is_array($rows) ? count($rows) : 0;
    }

    /** Prodotti distinti (SKU) della fixture. */
    private function fixtureSkuCount(): int
    {
        $rows = json_decode((string) file_get_contents($this->realFixture()), true);
        $skus = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && isset($row['sku'])) {
                $skus[(string) $row['sku']] = true;
            }
        }

        return count($skus);
    }

    public function testSyncFromFixturePopulatesNetPrices(): void
    {
        $result = $this->serviceFor($this->realFixture())->run();

        self::assertSame('ok', $result['status']);
        self::assertSame($this->fixtureRowCount(), $result['rows_read']);
        self::assertSame($this->fixtureSkuCount(), $result['products_created']);
        self::assertSame(0, $result['products_updated']);

        // sample reale: offer 47, margine default 30%, rounding whole → 61 (NETTO, senza IVA)
        // (normalizzato a 2 decimali: SQLite non conserva gli zeri finali dei DECIMAL)
        $stmt = $this->pdo->query(
            "SELECT s.price FROM product_sizes s
             JOIN products p ON p.id = s.product_id WHERE p.sku = 'JS3801' LIMIT 1"
        );
        $price = $stmt === false ? null : $stmt->fetchColumn();
        self::assertSame('61.00', number_format((float) $price, 2, '.', ''));

        // denormalizzazioni: total_quantity e min_price
        $stmt = $this->pdo->query("SELECT total_quantity, min_price FROM products WHERE sku = 'JS3801'");
        $product = $stmt === false ? [] : $stmt->fetch();
        self::assertSame(3, (int) $product['total_quantity']);
        self::assertSame('61.00', number_format((float) $product['min_price'], 2, '.', ''));

        // sync_logs registrato
        $log = (new SyncLogRepository($this->pdo))->latest();
        self::assertNotNull($log);
        self::assertSame('ok', $log['status']);
    }

    public function testSecondRunIsIdempotent(): void
    {
        $service = $this->serviceFor($this->realFixture());
        $service->run();

        $before = $this->dumpCatalog();
        $result = $service->run();

        self::assertSame('ok', $result['status']);
        self::assertSame(0, $result['products_created'], 'Secondo run: nessun prodotto nuovo');
        self::assertSame($this->fixtureSkuCount(), $result['products_updated']);
        self::assertSame(0, $result['products_deactivated']);
        self::assertSame($before, $this->dumpCatalog(), 'Lo stato del catalogo non cambia');
    }

    public function testProductsMissingFromFeedAreDeactivatedNotDeleted(): void
    {
        $this->serviceFor($this->realFixture())->run();

        // feed ridotto: resta solo JS3801
        $rows = json_decode((string) file_get_contents($this->realFixture()), true);
        $reduced = array_values(array_filter(is_array($rows) ? $rows : [], static fn ($r) => is_array($r) && $r['sku'] === 'JS3801'));
        file_put_contents($this->workDir . '/feed.json', json_encode($reduced));

        $result = $this->serviceFor($this->workDir . '/feed.json')->run();

        self::assertSame('ok', $result['status']);
        self::assertSame($this->fixtureSkuCount() - 1, $result['products_deactivated']);
        $active = (int) ($this->pdo->query('SELECT COUNT(*) FROM products WHERE is_active = 1')?->fetchColumn() ?: 0);
        $total = (int) ($this->pdo->query('SELECT COUNT(*) FROM products')?->fetchColumn() ?: 0);
        self::assertSame(1, $active);
        self::assertSame($this->fixtureSkuCount(), $total, 'I prodotti spariti restano a DB (disattivati)');
    }

    public function testBrokenFeedLeavesCatalogUntouched(): void
    {
        $this->serviceFor($this->realFixture())->run();
        $before = $this->dumpCatalog();

        file_put_contents($this->workDir . '/feed.json', '{"non": "una lista"}');
        $result = $this->serviceFor($this->workDir . '/feed.json')->run();

        self::assertSame('error', $result['status']);
        self::assertSame($before, $this->dumpCatalog(), 'Un feed rotto non deve mai toccare il catalogo');

        $log = (new SyncLogRepository($this->pdo))->latest();
        self::assertNotNull($log);
        self::assertSame('error', $log['status']);
    }

    public function testEmptyFeedAbortsForSafety(): void
    {
        $this->serviceFor($this->realFixture())->run();
        $before = $this->dumpCatalog();

        file_put_contents($this->workDir . '/feed.json', '[]');
        $result = $this->serviceFor($this->workDir . '/feed.json')->run();

        self::assertSame('error', $result['status']);
        self::assertSame($before, $this->dumpCatalog(), 'Feed vuoto → catalogo invariato (mai svuotarlo)');
    }

    /**
     * Il feed reale contiene SKU interamente numerici: PHP converte le chiavi
     * array numeriche in int, e il sync deve ricastarle a stringa (regressione
     * del primo sync live: TypeError su findIdBySku).
     */
    public function testNumericSkusSurviveGrouping(): void
    {
        file_put_contents($this->workDir . '/feed.json', json_encode([
            ['sku' => '394215', 'product_name' => 'SKU numerico', 'brand_name' => 'Nike',
             'size_eu' => '42', 'size_us' => 8.5, 'barcode' => 4067907638411,
             'offer_price' => 50, 'available_quantity' => 3],
            ['sku' => 394216, 'product_name' => 'SKU numerico int nel JSON', 'brand_name' => 'Nike',
             'size_eu' => '43', 'offer_price' => 60, 'available_quantity' => 1],
        ]));

        $result = $this->serviceFor($this->workDir . '/feed.json')->run();

        self::assertSame('ok', $result['status'], (string) $result['message']);
        self::assertSame(2, $result['products_created']);
        $stmt = $this->pdo->query("SELECT sku, name FROM products ORDER BY sku");
        $rows = $stmt === false ? [] : $stmt->fetchAll();
        self::assertSame('394215', (string) $rows[0]['sku']);
        self::assertSame('394216', (string) $rows[1]['sku']);

        // i campi numerici del JSON (size_us, barcode) diventano stringhe
        $size = $this->pdo->query("SELECT size_us, barcode FROM product_sizes LIMIT 1");
        $sizeRow = $size === false ? [] : $size->fetch();
        self::assertSame('8.5', (string) $sizeRow['size_us']);
        self::assertSame('4067907638411', (string) $sizeRow['barcode']);
    }

    /**
     * Un sync in cui il feed arriva SENZA campi immagine (glitch del
     * fornitore) non deve cancellare le immagini già note: meglio
     * un'immagine vecchia che il catalogo pieno di placeholder.
     */
    public function testSyncWithoutImagesKeepsKnownImages(): void
    {
        file_put_contents($this->workDir . '/feed.json', json_encode([
            ['sku' => 'KJ8969', 'product_name' => 'Climacool 4D', 'brand_name' => 'Adidas',
             'size_eu' => '42', 'offer_price' => 50, 'available_quantity' => 3,
             'image_full_url' => 'https://www.goldensneakers.net/images/KJ8969/main/', 'image_name' => 'foto.png'],
        ]));
        $this->serviceFor($this->workDir . '/feed.json')->run();
        $url = $this->pdo->query("SELECT image_url FROM products WHERE sku = 'KJ8969'")->fetchColumn();
        self::assertSame('https://www.goldensneakers.net/images/KJ8969/main/foto.png', $url);

        // stesso feed, ma senza i campi immagine
        file_put_contents($this->workDir . '/feed.json', json_encode([
            ['sku' => 'KJ8969', 'product_name' => 'Climacool 4D', 'brand_name' => 'Adidas',
             'size_eu' => '42', 'offer_price' => 50, 'available_quantity' => 3],
        ]));
        $result = $this->serviceFor($this->workDir . '/feed.json')->run();

        self::assertSame('ok', $result['status'], (string) $result['message']);
        $url = $this->pdo->query("SELECT image_url FROM products WHERE sku = 'KJ8969'")->fetchColumn();
        self::assertSame('https://www.goldensneakers.net/images/KJ8969/main/foto.png', $url,
            'l\'immagine nota sopravvive a un sync senza immagini');

        // e quando il feed torna a portare un'immagine NUOVA, questa vince
        file_put_contents($this->workDir . '/feed.json', json_encode([
            ['sku' => 'KJ8969', 'product_name' => 'Climacool 4D', 'brand_name' => 'Adidas',
             'size_eu' => '42', 'offer_price' => 50, 'available_quantity' => 3,
             'image_full_url' => 'https://www.goldensneakers.net/images/KJ8969/main/', 'image_name' => 'nuova.png'],
        ]));
        $this->serviceFor($this->workDir . '/feed.json')->run();
        $url = $this->pdo->query("SELECT image_url FROM products WHERE sku = 'KJ8969'")->fetchColumn();
        self::assertSame('https://www.goldensneakers.net/images/KJ8969/main/nuova.png', $url);
    }

    public function testRepriceAppliesUpdatedDefaultMargin(): void
    {
        $this->serviceFor($this->realFixture())->run();

        // il default cambia da /admin: 50% con rounding none → 47 × 1,50 = 70,50
        $settings = new SettingsRepository($this->pdo);
        $settings->set('default_margin_value', '50');

        $result = $this->serviceFor($this->realFixture(), 'none')->run(repriceOnly: true);

        self::assertSame('ok', $result['status']);
        $stmt = $this->pdo->query(
            "SELECT s.price FROM product_sizes s JOIN products p ON p.id = s.product_id WHERE p.sku = 'JS3801' LIMIT 1"
        );
        self::assertSame('70.50', number_format((float) ($stmt === false ? 0 : $stmt->fetchColumn()), 2, '.', ''));
    }

    public function testRepriceAppliesBrandRuleOverDefault(): void
    {
        $this->serviceFor($this->realFixture())->run();

        $brandStmt = $this->pdo->query("SELECT brand FROM products WHERE sku = 'JS3801'");
        $brand = (string) ($brandStmt === false ? '' : $brandStmt->fetchColumn());
        self::assertNotSame('', $brand);

        // "le Jordan a 3 euro fissi in più": regola brand → offer 47 + 3 = 50
        (new MarginRuleRepository($this->pdo))->insert(10, 'brand', $brand, 'fixed', 3.0);

        $result = $this->serviceFor($this->realFixture(), 'none')->run(repriceOnly: true);

        self::assertSame('ok', $result['status']);
        $stmt = $this->pdo->query(
            "SELECT s.price FROM product_sizes s JOIN products p ON p.id = s.product_id WHERE p.sku = 'JS3801' LIMIT 1"
        );
        self::assertSame('50.00', number_format((float) ($stmt === false ? 0 : $stmt->fetchColumn()), 2, '.', ''));

        // gli altri brand restano al margine di default (30%)
        $other = $this->pdo->query(
            "SELECT s.price, s.offer_price FROM product_sizes s JOIN products p ON p.id = s.product_id
             WHERE p.brand <> " . $this->pdo->quote($brand) . ' LIMIT 1'
        );
        $row = $other === false ? false : $other->fetch();
        self::assertNotFalse($row);
        $expected = (new PricingService('none'))->netPrice((string) $row['offer_price'], 'percent', 30.0);
        self::assertSame($expected, number_format((float) $row['price'], 2, '.', ''));
    }

    public function testRepriceAppliesSkuRuleOverBrandRule(): void
    {
        $this->serviceFor($this->realFixture())->run();

        // la regola SKU vince sul brand anche con priority più alta: 47 + 10 = 57
        $rules = new MarginRuleRepository($this->pdo);
        $brand = (string) $this->pdo->query("SELECT brand FROM products WHERE sku = 'JS3801'")->fetchColumn();
        $rules->insert(10, 'brand', $brand, 'fixed', 3.0);
        $rules->insert(500, 'sku', 'js3801', 'fixed', 10.0);

        $result = $this->serviceFor($this->realFixture(), 'none')->run(repriceOnly: true);

        self::assertSame('ok', $result['status']);
        $stmt = $this->pdo->query(
            "SELECT s.price FROM product_sizes s JOIN products p ON p.id = s.product_id WHERE p.sku = 'JS3801' LIMIT 1"
        );
        self::assertSame('57.00', number_format((float) ($stmt === false ? 0 : $stmt->fetchColumn()), 2, '.', ''));
    }

    // ── Categoria di taglia e prezzo fisso ───────────────────────────

    public function testSyncDeducesSizeCategory(): void
    {
        $this->serviceFor($this->realFixture())->run();

        // "adidas Gazelle Indoor J": la J finale è la sigla junior di adidas
        self::assertSame('gs', $this->categoryOf('JS3801'));
        // "Nike Dunk Low 'Panda'" su taglie adulte
        self::assertSame('adult', $this->categoryOf('NK1001'));
    }

    public function testRepriceRealignsStaleSizeCategories(): void
    {
        $this->serviceFor($this->realFixture())->run();
        $this->pdo->exec("UPDATE products SET size_category = 'adult' WHERE sku = 'JS3801'");

        $result = $this->serviceFor($this->realFixture())->run(repriceOnly: true);

        self::assertSame('ok', $result['status']);
        self::assertSame('gs', $this->categoryOf('JS3801'), 'Il reprice riallinea la categoria senza riscaricare il feed');
    }

    /** "I GS al 50%": regola per categoria di taglia, applicata al reprice. */
    public function testRepriceAppliesSizeCategoryRule(): void
    {
        $this->serviceFor($this->realFixture())->run();
        (new MarginRuleRepository($this->pdo))->insert(10, 'size_category', 'gs', 'percent', 50.0);

        $result = $this->serviceFor($this->realFixture(), 'none')->run(repriceOnly: true);

        self::assertSame('ok', $result['status']);
        // JS3801 è GS: offer 47 × 1,50 = 70,50
        self::assertSame('70.50', $this->firstPriceOf('JS3801'));
        // NK1001 è "normale": resta al default (30%)
        $adult = $this->pdo->query(
            "SELECT s.price, s.offer_price FROM product_sizes s JOIN products p ON p.id = s.product_id
             WHERE p.sku = 'NK1001' LIMIT 1"
        )?->fetch();
        self::assertNotFalse($adult);
        self::assertSame(
            (new PricingService('none'))->netPrice((string) $adult['offer_price'], 'percent', 30.0),
            number_format((float) $adult['price'], 2, '.', ''),
        );
    }

    /**
     * Prezzo fisso su uno SKU: tutte le sue taglie escono a quella cifra
     * esatta (offer_price e arrotondamento ignorati), gli altri prodotti no.
     */
    public function testRepriceAppliesFixedPriceRule(): void
    {
        $this->serviceFor($this->realFixture())->run();
        (new MarginRuleRepository($this->pdo))->insert(100, 'sku', 'JS3801', 'fixed_price', 129.9);

        $result = $this->serviceFor($this->realFixture())->run(repriceOnly: true);

        self::assertSame('ok', $result['status']);
        $prices = $this->pdo->query(
            "SELECT s.price FROM product_sizes s JOIN products p ON p.id = s.product_id WHERE p.sku = 'JS3801'"
        )?->fetchAll() ?: [];
        self::assertNotEmpty($prices);
        foreach ($prices as $row) {
            self::assertSame('129.90', number_format((float) $row['price'], 2, '.', ''));
        }
        // min_price denormalizzato aggiornato di conseguenza
        $min = $this->pdo->query("SELECT min_price FROM products WHERE sku = 'JS3801'")?->fetchColumn();
        self::assertSame('129.90', number_format((float) $min, 2, '.', ''));

        // gli altri prodotti restano al margine di default
        self::assertNotSame('129.90', $this->firstPriceOf('NK1001'));
    }

    // ── Prezzo minimo delle taglie alternative ───────────────────────

    /** Senza nulla di salvato vale il minimo di fabbrica: 82 € sui soli GS. */
    public function testSyncAppliesFactoryPriceFloorToGsOnly(): void
    {
        $this->pdo->exec("DELETE FROM settings WHERE setting_key LIKE 'floor_%'");
        $settings = new SettingsRepository($this->pdo);
        $resolver = new MarginResolver(new MarginRuleRepository($this->pdo), $settings);
        self::assertSame('82.00', $resolver->minPrice('gs'));
        self::assertNull($resolver->minPrice('ps'), 'PS, TD e TS seguono il prezzo normale');
        self::assertNull($resolver->minPrice('adult'));

        $this->serviceFor($this->realFixture())->run();

        self::assertSame('82.00', $this->firstPriceOf('JS3801'));
        $min = $this->pdo->query("SELECT min_price FROM products WHERE sku = 'JS3801'")?->fetchColumn();
        self::assertSame('82.00', number_format((float) $min, 2, '.', ''));
        // adulto sotto gli 82: 38 + 30% = 49, invariato
        self::assertSame('49.00', $this->firstPriceOf('PM5001'));
    }

    public function testRepriceFollowsTheSavedPriceFloor(): void
    {
        $settings = new SettingsRepository($this->pdo);
        $this->serviceFor($this->realFixture())->run();
        self::assertSame('61.00', $this->firstPriceOf('JS3801'));

        $settings->savePriceFloor(82, ['gs', 'ps']);
        $this->serviceFor($this->realFixture())->run(repriceOnly: true);
        self::assertSame('82.00', $this->firstPriceOf('JS3801'));

        // solo PS: il GS torna al prezzo della sua regola
        $settings->savePriceFloor(82, ['ps']);
        $this->serviceFor($this->realFixture())->run(repriceOnly: true);
        self::assertSame('61.00', $this->firstPriceOf('JS3801'));
    }

    private function categoryOf(string $sku): string
    {
        $stmt = $this->pdo->prepare('SELECT size_category FROM products WHERE sku = ?');
        $stmt->execute([$sku]);

        return (string) $stmt->fetchColumn();
    }

    private function firstPriceOf(string $sku): string
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.price FROM product_sizes s JOIN products p ON p.id = s.product_id WHERE p.sku = ? LIMIT 1'
        );
        $stmt->execute([$sku]);

        return number_format((float) $stmt->fetchColumn(), 2, '.', '');
    }

    /** @return list<array<string, mixed>> */
    private function dumpCatalog(): array
    {
        $stmt = $this->pdo->query(
            'SELECT p.sku, p.name, p.is_active, p.total_quantity, s.size_eu, s.quantity, s.price
             FROM products p LEFT JOIN product_sizes s ON s.product_id = p.id
             ORDER BY p.sku, s.size_eu'
        );

        /** @var list<array<string, mixed>> */
        return $stmt === false ? [] : $stmt->fetchAll();
    }
}
