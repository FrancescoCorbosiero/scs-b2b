<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\ProductRepository;
use App\Repository\WarehouseRepository;
use App\Service\CatalogFilters;
use App\Service\CustomProductService;
use App\Service\WarehouseService;
use App\Support\Lang;
use App\Tests\Support\TestDb;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Magazzino (docs/06 § /admin/magazzino): inventario locale indipendente dal
 * catalogo; ogni variazione di quantità lascia un movimento.
 */
final class WarehouseServiceTest extends TestCase
{
    private PDO $pdo;
    private WarehouseRepository $warehouse;
    private WarehouseService $service;
    private ProductRepository $products;

    protected function setUp(): void
    {
        $this->pdo = TestDb::create();
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $lang = new Lang(dirname(__DIR__, 2));
        $this->products = new ProductRepository($this->pdo);
        $this->warehouse = new WarehouseRepository($this->pdo);
        // dell'import dei prodotti propri serve solo la lettura del file
        $files = (new \ReflectionClass(CustomProductService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($files, 'lang'))->setValue($files, $lang);
        $this->service = new WarehouseService($this->warehouse, $this->products, $files, $lang);
    }

    /** @param array<string, mixed> $over */
    private function form(array $over = []): array
    {
        return $over + [
            'sku' => ' dd1391-100 ', 'name' => 'Nike Dunk Low Panda', 'brand' => 'Nike', 'location' => 'A2',
            'lines' => [
                ['size_eu' => '42', 'qty' => '3', 'cost' => '70,50', 'price' => '110'],
                ['size_eu' => '42,5', 'qty' => '1', 'cost' => '', 'price' => '', 'barcode' => '0195866123463'],
                ['size_eu' => '44', 'qty' => ''],
                ['size_eu' => '', 'qty' => ''],
            ],
        ];
    }

    private function create(): int
    {
        $result = $this->service->save(null, $this->form());
        self::assertSame([], $result['errors']);

        return (int) $result['id'];
    }

    /** @return array<string, int> taglia => quantità */
    private function stock(int $id): array
    {
        return array_column($this->warehouse->sizesFor([$id])[$id] ?? [], 'quantity', 'size_eu');
    }

    /** @param array<string, mixed> $query */
    private function search(array $query = []): array
    {
        $filters = (new CatalogFilters(new Lang(dirname(__DIR__, 2))))->parse($query, sorts: ['recenti', 'nome', 'prezzo_asc', 'prezzo_desc', 'disponibilita']);

        return array_column($this->warehouse->search($filters, 1, 50, 10, 3)['items'], 'sku');
    }

    private function catalogProduct(): void
    {
        $id = $this->products->upsertProduct([
            'sku' => 'HQ1234', 'name' => 'adidas Samba OG', 'brand' => 'adidas', 'size_mapper' => 'Adidas MENS', 'size_category' => 'adult',
            'image_url' => 'https://www.goldensneakers.net/a.jpg', 'total_quantity' => 9, 'min_price' => '99.00',
        ], '2026-12-01 10:00:00')['id'];
        $this->products->replaceSizes($id, [
            ['size_eu' => '41', 'size_us' => '8', 'barcode' => '4066', 'quantity' => 9, 'offer_price' => '61.37', 'price' => '99.00'],
        ]);
    }

    public function testCreatesAnItemWithNormalizedValuesAndMovements(): void
    {
        $id = $this->create();

        self::assertSame('DD1391-100', $this->warehouse->find($id)['sku']);
        self::assertSame(['42' => 3, '42.5' => 1], $this->stock($id), 'le taglie senza quantità non si salvano');
        self::assertSame('70.50', $this->warehouse->sizesFor([$id])[$id][0]['cost']);
        self::assertNull($this->warehouse->sizesFor([$id])[$id][1]['cost']);
        self::assertSame(2, $this->warehouse->movements('', $id, 1, 50)['total']);

        $stats = $this->warehouse->stats();
        self::assertSame([4, '211.50', '330.00', 1], [$stats['pairs'], $stats['cost_value'], $stats['price_value'], $stats['pairs_without_cost']]);
    }

    public function testStaysOutOfTheCatalogAndOfTheSitesApi(): void
    {
        $this->create();

        self::assertSame([], $this->products->feedCatalogForApi());
        self::assertSame(['feed' => 0, 'custom' => 0], $this->products->activeCountsBySource());
        self::assertNull($this->products->findActiveBySku('DD1391-100'));
    }

    public function testRejectsInvalidForms(): void
    {
        $this->create();
        $cases = [
            'sku doppio' => $this->form(),
            'senza taglie' => $this->form(['sku' => 'X', 'lines' => []]),
            'taglia ripetuta' => $this->form(['sku' => 'X', 'lines' => [['size_eu' => '42.5', 'qty' => '1'], ['size_eu' => '42,5', 'qty' => '1']]]),
            'quantità' => $this->form(['sku' => 'X', 'lines' => [['size_eu' => '42', 'qty' => '-1']]]),
            'prezzo' => $this->form(['sku' => 'X', 'lines' => [['size_eu' => '42', 'qty' => '1', 'price' => 'abc']]]),
            'foto di un altro sito' => $this->form(['sku' => 'X', 'image_url' => 'https://example.com/a.jpg']),
        ];
        foreach ($cases as $label => $form) {
            self::assertCount(1, $this->service->save(null, $form)['errors'], $label);
        }
        self::assertSame(1, $this->warehouse->stats()['products']);
    }

    public function testQuickAdjustNeverGoesBelowZero(): void
    {
        $id = $this->create();
        $size = $this->warehouse->sizesFor([$id])[$id][1]['id'];

        self::assertSame(0, $this->service->adjust($size, -1, null)['quantity']);
        $refused = $this->service->adjust($size, -1, null);
        self::assertFalse($refused['ok']);
        self::assertSame(0, $refused['quantity']);
        self::assertSame(12, $this->service->adjust($size, null, 12)['quantity']);
        self::assertFalse($this->service->adjust(999, 1, null)['ok']);

        $last = $this->warehouse->movements('', $id, 1, 50)['items'][0];
        self::assertSame([12, 12, 'quick'], [(int) $last['delta'], (int) $last['quantity_after'], $last['source']]);
    }

    public function testEditKeepsQuantitiesChangedMeanwhile(): void
    {
        $id = $this->create();
        // modulo aperto con 42 ×3 e 42.5 ×1; intanto si vende un 42
        $this->service->adjust($this->warehouse->sizesFor([$id])[$id][0]['id'], -1, null);

        $this->service->save($id, $this->form([
            'known' => ['42', '42.5'],
            'lines' => [
                ['size_eu' => '42', 'qty' => '3', 'size_was' => '42', 'qty_was' => '3', 'price' => '120'],
                // la 42.5 diventa 43, stessa quantità
                ['size_eu' => '43', 'qty' => '1', 'size_was' => '42.5', 'qty_was' => '1'],
            ],
        ]));

        self::assertSame(['42' => 2, '43' => 1], $this->stock($id));
        self::assertSame('120.00', $this->warehouse->sizesFor([$id])[$id][0]['price']);
    }

    public function testDeleteKeepsTheHistory(): void
    {
        $id = $this->create();
        self::assertTrue($this->service->delete($id));
        self::assertFalse($this->service->delete($id));

        $history = $this->warehouse->movements('dunk', null, 1, 50);
        self::assertSame(4, $history['total']);
        self::assertNull($history['items'][0]['product_id']);
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM warehouse_sizes')->fetchColumn());
    }

    public function testFiltersAndSearch(): void
    {
        $this->create();
        $this->service->save(null, $this->form(['sku' => 'BB1', 'name' => 'New Balance 9060', 'brand' => 'New Balance', 'location' => 'Vetrina', 'lines' => [
            ['size_eu' => '40', 'qty' => '20', 'price' => '150'],
        ]]));
        $this->service->save(null, $this->form(['sku' => 'CC1', 'name' => 'Air Force 1', 'location' => '', 'lines' => [['size_eu' => '40', 'qty' => '0']]]));

        self::assertSame(['BB1', 'DD1391-100', 'CC1'], $this->search(), 'i finiti in fondo');
        self::assertSame(['DD1391-100'], $this->search(['q' => '00195866123463']), 'barcode con uno zero in più');
        self::assertSame(['BB1'], $this->search(['q' => 'vetrina']));
        self::assertSame(['BB1'], $this->search(['taglia' => ['40']]));
        self::assertSame(['BB1'], $this->search(['disponibilita' => 'alta']));
        self::assertSame(['DD1391-100'], $this->search(['brand' => 'Nike', 'disponibili' => '1']));
        self::assertSame(['BB1'], $this->search(['prezzo_min' => '120']));
        self::assertSame(['DD1391-100', 'BB1', 'CC1'], $this->search(['ordina' => 'prezzo_asc']));
    }

    public function testLookupNeverExposesPrices(): void
    {
        $this->catalogProduct();
        $product = $this->service->lookup('hq1234');

        self::assertSame('adidas Samba OG', $product['name']);
        self::assertSame([['size_eu' => '41', 'size_us' => '8', 'barcode' => '4066']], $product['sizes']);
        self::assertStringNotContainsString('61.37', (string) json_encode($product));
        self::assertStringNotContainsString('99', (string) json_encode($product));
    }

    public function testImportSetsOrAddsAndCompletesFromTheCatalog(): void
    {
        $id = $this->create();
        $this->catalogProduct();
        $csv = "sku;size_eu;available_quantity;sale_price\ndd1391-100;42;5;\nHQ1234;41;2;89,90\n";

        self::assertSame(['errors' => [], 'created' => 1, 'updated' => 1, 'pairs' => 7], $this->service->import($csv, 'a.csv', false));
        self::assertSame(['42' => 5, '42.5' => 1], $this->stock($id), 'le taglie assenti dal file restano');
        self::assertSame('110.00', $this->warehouse->sizesFor([$id])[$id][0]['price'], 'cella vuota = prezzo invariato');
        $samba = (int) $this->warehouse->findIdBySku('HQ1234');
        self::assertSame('adidas Samba OG', $this->warehouse->find($samba)['name']);
        self::assertSame('4066', $this->warehouse->sizesFor([$samba])[$samba][0]['barcode']);

        $this->service->import($csv, 'a.csv', true);
        self::assertSame(['42' => 10, '42.5' => 1], $this->stock($id));
    }

    public function testImportIsAllOrNothing(): void
    {
        $csv = "sku;product_name;size_eu;available_quantity\nA1;Uno;42;1\nA2;;42;1\nA3;Tre;42;x\n";
        $result = $this->service->import($csv, 'a.csv', false);

        self::assertCount(2, $result['errors']);
        self::assertStringContainsString('Riga 4', $result['errors'][0]);
        self::assertSame(0, $this->warehouse->stats()['products']);
    }

    public function testExportedCsvCanBeImportedBack(): void
    {
        $id = $this->create();
        $before = $this->warehouse->sizesFor([$id]);
        $result = $this->service->import($this->service->csv(), 'magazzino.csv', false);

        self::assertSame([], $result['errors']);
        self::assertSame($before, $this->warehouse->sizesFor([$id]));
        self::assertSame(2, $this->warehouse->movements('', $id, 1, 50)['total'], 'niente movimenti se nulla cambia');
    }

    public function testAddsFromTheLiveCatalogSummingToWhatIsThere(): void
    {
        $this->catalogProduct();
        $add = fn (string $qty, string $cost = '', string $size = '41'): array => $this->service->addFromCatalog([
            'sku' => 'HQ1234', 'cost' => $cost, 'lines' => [['size_eu' => $size, 'qty' => $qty]],
        ]);
        self::assertNotNull($add('0')['error']);
        self::assertNotNull($add('1', '', '99')['error'], 'taglia non del modello');
        self::assertNotNull($add('1', 'abc')['error']);
        self::assertSame(0, $this->warehouse->stats()['products']);
        self::assertNotNull($this->service->addFromCatalog(['sku' => 'NIENTE'])['error']);

        $id = (int) $add('2', '50,00')['id'];
        self::assertSame($id, $add('1')['id']);
        $size = $this->warehouse->sizesFor([$id])[$id][0];
        self::assertSame([3, '50.00', null, '4066'], [$size['quantity'], $size['cost'], $size['price'], $size['barcode']]);
        self::assertSame(['HQ1234' => 3], $this->warehouse->pairsBySku(['hq1234', 'X']));

        $item = $this->service->catalogItem('HQ1234');
        self::assertSame([3, 3], [$item['pairs'], $item['sizes'][0]['owned']]);
        self::assertStringNotContainsString('61.37', (string) json_encode($item));
        self::assertSame(9, (int) $this->pdo->query('SELECT quantity FROM product_sizes')->fetchColumn(), 'il catalogo non cambia');
    }
}
