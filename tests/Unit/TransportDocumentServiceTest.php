<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\ManualReceiptRepository;
use App\Repository\TransportDocumentRepository;
use App\Service\EmailTestService;
use App\Service\ManualReceiptService;
use App\Service\TransportDocumentService;
use App\Support\Config;
use App\Support\SmtpMailer;
use App\Tests\Support\TestDb;
use DI\Container;
use DI\ContainerBuilder;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * DDT delle pro-forma (/admin/ddt): serie propria, un solo documento emesso
 * per pro-forma, merce raggruppata, PDF come il modulo e allegato all'email.
 */
final class TransportDocumentServiceTest extends TestCase
{
    private PDO $pdo;
    private Container $container;
    private ManualReceiptService $proforma;
    private ManualReceiptRepository $receipts;
    private TransportDocumentService $service;
    private TransportDocumentRepository $documents;

    protected function setUp(): void
    {
        $this->pdo = TestDb::create();
        $builder = new ContainerBuilder();
        $builder->addDefinitions(require dirname(__DIR__, 2) . '/config/container.php', [
            Config::class => new Config([
                'ROOT_PATH' => dirname(__DIR__, 2),
                'APP_ENV' => 'testing',
                'CONTACT_COMPANY_NAME' => 'Shoes & Clothing Reselling',
                'CONTACT_ADDRESS' => 'Via Paolo Ricci 12/a, 76121 Barletta (BT)',
                'CONTACT_VAT' => 'P.IVA 00000000000',
            ]),
            PDO::class => $this->pdo,
            LoggerInterface::class => new NullLogger(),
        ]);
        $this->container = $builder->build();
        $this->proforma = $this->container->get(ManualReceiptService::class);
        $this->receipts = $this->container->get(ManualReceiptRepository::class);
        $this->service = $this->container->get(TransportDocumentService::class);
        $this->documents = $this->container->get(TransportDocumentRepository::class);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed> pro-forma salvata
     */
    private function receipt(bool $withDdt = true, array $overrides = []): array
    {
        $result = $this->proforma->validate($overrides + [
            'customer_name' => 'Mario Rossi', 'company' => 'Rossi Sneakers', 'email' => 'mario@example.it', 'phone' => '340123',
            'address_street' => 'Via Roma 1', 'address_city' => 'Milano', 'address_zip' => '20121', 'country' => 'IT',
            'vat_number' => '01234567890', 'locale' => 'it',
            'lines' => [
                ['sku' => 'NK1001', 'name' => 'Nike Dunk Low Panda', 'size_eu' => '42', 'qty' => '2', 'unit_price' => '89,90'],
                ['sku' => 'NK1001', 'name' => 'Nike Dunk Low Panda', 'size_eu' => '43', 'qty' => '1', 'unit_price' => '89,90'],
                ['sku' => '', 'name' => 'Lacci di ricambio', 'qty' => '3', 'unit_price' => '4,50'],
            ],
        ]);
        self::assertNotNull($result['data'], implode("\n", $result['errors']));
        $receipt = $this->receipts->find($this->proforma->create($result['data'], $withDdt));
        self::assertNotNull($receipt);

        return $receipt;
    }

    /** @return array<string, mixed> */
    private function ddtOf(int $receiptId): array
    {
        $ddt = $this->documents->issuedFor($receiptId);
        self::assertNotNull($ddt);

        return $ddt;
    }

    private static function text(string $html): string
    {
        $html = (string) preg_replace('~<style.*?</style>~s', '', $html);

        return (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function testTheProformaIsBornWithItsDdtOnlyWhenAsked(): void
    {
        $year = date('Y');
        $receipt = $this->receipt();
        $ddt = $this->ddtOf($receipt['id']);
        self::assertSame("DDT-{$year}-0001", $ddt['ddt_number']);
        self::assertSame("PF-{$year}-0001", $receipt['receipt_number']);
        self::assertSame('sale', $ddt['reason']);
        self::assertSame(date('Y-m-d'), $ddt['doc_date']);

        $without = $this->receipt(withDdt: false);
        self::assertNull($this->documents->issuedFor($without['id']));
        // creato dopo, prosegue la serie dei DDT e non quella delle pro-forma
        $this->service->createFor($without['id']);
        self::assertSame("DDT-{$year}-0002", $this->ddtOf($without['id'])['ddt_number']);
    }

    public function testASecondCreationReturnsTheSameDdtWithoutConsumingANumber(): void
    {
        $receipt = $this->receipt();
        $ddt = $this->ddtOf($receipt['id']);

        self::assertSame($ddt['id'], $this->service->createFor($receipt['id']));
        self::assertFalse($this->pdo->inTransaction());
        self::assertSame(1, (int) $this->pdo->query('SELECT last_number FROM ddt_counters')->fetchColumn());

        // annullato: il numero resta occupato e se ne può fare un altro
        self::assertTrue($this->documents->cancel($ddt['id']));
        self::assertFalse($this->documents->update($ddt['id'], TransportDocumentService::defaults()));
        $this->service->createFor($receipt['id']);
        self::assertSame('DDT-' . date('Y') . '-0002', $this->ddtOf($receipt['id'])['ddt_number']);
        self::assertCount(2, $this->documents->forReceipt($receipt['id']));
    }

    public function testAFailedDdtRollsBackTheProformaToo(): void
    {
        $this->pdo->exec('DROP TABLE transport_documents');
        try {
            $this->receipt();
            self::fail('attesa un\'eccezione');
        } catch (\PDOException) {
        }
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM manual_receipts')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM receipt_counters')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ddt_counters')->fetchColumn());
    }

    public function testCancellingTheProformaCancelsItsDdt(): void
    {
        $receipt = $this->receipt();
        $ddt = $this->ddtOf($receipt['id']);

        self::assertTrue($this->proforma->cancel($receipt['id']));
        self::assertNull($this->documents->issuedFor($receipt['id']));
        self::assertSame('cancelled', $this->documents->find($ddt['id'])['status'] ?? null);
    }

    public function testLinesOfTheSameModelBecomeOneRowWithAllTheSizes(): void
    {
        self::assertSame([
            ['sizes' => "42\u{00A0}×2, 43\u{00A0}×1", 'sku' => 'NK1001', 'name' => 'Nike Dunk Low Panda', 'qty' => 3],
            ['sizes' => '', 'sku' => '', 'name' => 'Lacci di ricambio', 'qty' => 3],
        ], TransportDocumentService::rows($this->receipt()['lines']));

        // una taglia sola: la quantità sta già nella sua colonna
        self::assertSame('36.5', TransportDocumentService::rows([['sku' => 'A', 'name' => 'A', 'size_eu' => '36.5', 'qty' => 4]])[0]['sizes']);
        self::assertSame('US 8', TransportDocumentService::rows([['sku' => 'A', 'name' => 'A', 'size_us' => '8', 'qty' => 1]])[0]['sizes']);
        // taglia ripetuta su due righe: si somma
        $twice = ['sku' => 'A', 'name' => 'A', 'size_eu' => '40', 'qty' => 2];
        self::assertSame(['40', 4], [TransportDocumentService::rows([$twice, $twice])[0]['sizes'], TransportDocumentService::rows([$twice, $twice])[0]['qty']]);
    }

    public function testTheDocumentHasTheFieldsOfTheFormAndNoPrices(): void
    {
        $receipt = $this->receipt();
        $ddt = ['reason' => 'consignment', 'carrier' => 'BRT', 'departure_date' => '2026-12-30', 'departure_time' => '09:30'] + $this->ddtOf($receipt['id']);
        $html = $this->service->renderHtml($ddt, $receipt);
        $text = self::text($html);

        foreach ([
            'DOCUMENTO DI TRASPORTO (DDT)', $ddt['ddt_number'], 'Ragione Sociale: Rossi Sneakers — Mario Rossi',
            'Indirizzo: Via Roma 1, 20121 Milano', 'P.IVA/CF: 00000000000', 'P.IVA/CF: IT01234567890', 'Tel.: 340123',
            'X Conto estimatorio', '42 ×2, 43 ×1', 'VETTORE: BRT', 'LUOGO DI PARTENZA: Via Paolo Ricci 12/a, 76121 Barletta (BT)',
            'LUOGO DI CONSEGNA: Via Roma 1, 20121 Milano', '30/12/2026 - 09:30', 'Firma conducente',
        ] as $expected) {
            self::assertStringContainsString($expected, $text);
        }
        self::assertStringNotContainsString('89,90', $text);
        self::assertStringNotContainsString('€', $text);
        self::assertStringNotContainsString('X Vendita normale', $text);
        // righe numerate 1–10 come il modulo, senza ripetizioni
        preg_match_all('~<td class="center"><strong>(\d+)</strong></td>~', $html, $m);
        self::assertSame(array_map(strval(...), range(1, 10)), $m[1]);

        $english = self::text($this->service->renderHtml($ddt, ['locale' => 'en'] + $receipt));
        self::assertStringContainsString('TRANSPORT DOCUMENT (DDT)', $english);
        self::assertDoesNotMatchRegularExpression('/ddt_doc\./', $english);
    }

    public function testInvalidTransportDataIsRejected(): void
    {
        $ddt = $this->ddtOf($this->receipt()['id']);
        $errors = $this->service->validate([
            'doc_date' => '2020-01-10', 'reason' => 'regalo', 'departure_date' => '2026-02-31', 'departure_time' => '25:00',
            'notes' => str_repeat('x', 501),
        ], $ddt)['errors'];
        self::assertCount(5, $errors);
        self::assertStringContainsString($ddt['ddt_number'], $errors[0]);

        $ok = $this->service->validate(['doc_date' => date('Y') . '-06-01', 'reason' => 'return', 'transport_by' => 'boh', 'notes' => "  a\n b "], $ddt);
        self::assertTrue($ok['ok'], implode("\n", $ok['errors']));
        self::assertSame(['return', null, null, 'a b'], [$ok['data']['reason'], $ok['data']['transport_by'], $ok['data']['delivery_place'], $ok['data']['notes']]);
    }

    public function testTheEmailCarriesBothPdfsAndNamesTheDdt(): void
    {
        $receipt = $this->receipt();
        $ddt = $this->ddtOf($receipt['id']);
        $sent = $this->container->get(SmtpMailer::class)->capture(function () use ($receipt): void {
            self::assertTrue($this->proforma->send($receipt)['ok']);
        });

        self::assertSame(['ricevuta-' . $receipt['receipt_number'] . '.pdf', $ddt['ddt_number'] . '.pdf'], array_column($sent[0]['attachments'], 'name'));
        self::assertStringContainsString($ddt['ddt_number'], $sent[0]['html']);

        // senza DDT: come prima, un solo allegato e nessun accenno
        $plain = $this->container->get(EmailTestService::class)->compose('proforma', ['record' => (string) $this->receipt(withDdt: false)['id']]);
        self::assertCount(1, $plain['attachments']);
        self::assertStringNotContainsString('documento di trasporto', $plain['html']);
    }

    public function testTheRegisterSearchesByNumbersAndCustomer(): void
    {
        $first = $this->receipt();
        $this->receipt(overrides: ['customer_name' => 'Luigi Verdi', 'company' => '']);

        self::assertSame(2, $this->documents->paginate(1, 25)['total']);
        self::assertSame(1, $this->documents->paginate(1, 25, 'verdi')['total']);
        self::assertSame($first['receipt_number'], $this->documents->paginate(1, 25, '-0001')['items'][0]['receipt_number']);
    }

    public function testEveryDocumentTextIsTranslated(): void
    {
        $root = dirname(__DIR__, 2);
        $keys = static fn (string $file): array => array_values(array_filter(array_keys(require $file), static fn (string $k): bool => str_starts_with($k, 'ddt_doc.')));
        self::assertSame($keys($root . '/lang/it.php'), $keys($root . '/lang/en.php'));
    }
}
