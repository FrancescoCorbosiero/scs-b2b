<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\ManualReceiptRepository;
use App\Repository\OrderRequestRepository;
use App\Repository\TransportDocumentRepository;
use App\Service\EmailTestService;
use App\Service\ManualReceiptService;
use App\Service\OrderService;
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
 * DDT di pro-forma e richieste d'ordine (/admin/ddt): serie propria, un solo
 * DDT emesso per documento, merce raggruppata, PDF con i dati di legge, invio da
 * solo o allegato.
 */
final class TransportDocumentServiceTest extends TestCase
{
    private const PF = TransportDocumentRepository::KIND_RECEIPT;
    private const ORDER = TransportDocumentRepository::KIND_ORDER;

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
                'CONTACT_COMPANY_NAME' => 'SHOES & CLOTHING DISTRIBUTION (B2B)',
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
        $ddt = $this->documents->issuedFor(self::PF, $receiptId);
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
        self::assertNull($this->documents->issuedFor(self::PF, $without['id']));
        // creato dopo, prosegue la serie dei DDT e non quella delle pro-forma
        $this->service->createFor(self::PF, $without['id']);
        self::assertSame("DDT-{$year}-0002", $this->ddtOf($without['id'])['ddt_number']);
    }

    public function testASecondCreationReturnsTheSameDdtWithoutConsumingANumber(): void
    {
        $receipt = $this->receipt();
        $ddt = $this->ddtOf($receipt['id']);

        self::assertSame($ddt['id'], $this->service->createFor(self::PF, $receipt['id']));
        self::assertFalse($this->pdo->inTransaction());
        self::assertSame(1, (int) $this->pdo->query('SELECT last_number FROM ddt_counters')->fetchColumn());

        // annullato: il numero resta occupato e se ne può fare un altro
        self::assertTrue($this->documents->cancel($ddt['id']));
        self::assertFalse($this->documents->update($ddt['id'], TransportDocumentService::defaults()));
        $this->service->createFor(self::PF, $receipt['id']);
        self::assertSame('DDT-' . date('Y') . '-0002', $this->ddtOf($receipt['id'])['ddt_number']);
        self::assertCount(2, $this->documents->forSource(self::PF, $receipt['id']));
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
        self::assertNull($this->documents->issuedFor(self::PF, $receipt['id']));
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

    public function testTheDocumentHasTheFieldsRequiredByLawAndNoPrices(): void
    {
        $receipt = $this->receipt();
        $ddt = ['reason' => 'consignment', 'transport_by' => 'carrier', 'carrier' => 'BRT', 'departure_date' => '2026-12-30', 'departure_time' => '09:30', 'packages' => 2, 'weight_kg' => '12.50', 'appearance' => 'Scatole', 'port' => 'prepaid'] + $this->ddtOf($receipt['id']);
        $html = $this->service->renderHtml($ddt, $receipt);
        $text = self::text($html);

        foreach ([
            'DOCUMENTO DI TRASPORTO (D.D.T.)', $ddt['ddt_number'], 'Ditta individuale di Vanessa Devincenzo', 'P.IVA 00000000000',
            'Destinatario Rossi Sneakers Via Roma 1, 20121 Milano P.IVA / C.F. IT01234567890 Referente Mario Rossi - Tel. 340123',
            'Causale del trasporto Conto estimatorio', 'Pro-forma ' . $receipt['receipt_number'], 'Porto Franco', '42 ×2, 43 ×1', 'Totale pezzi 6',
            'Vettore (ditta, sede, P.IVA) BRT', 'Luogo di partenza Via Paolo Ricci 12/a, 76121 Barletta (BT)',
            'Luogo di consegna Via Roma 1, 20121 Milano', '30/12/2026 09:30', 'Numero colli 2', 'Peso 12,5 kg', 'Scatole',
            'Firma del conducente', 'Firma del destinatario', 'D.P.R. 14 agosto 1996, n. 472',
        ] as $expected) {
            self::assertStringContainsString($expected, $text);
        }
        self::assertStringNotContainsString('89,90', $text);
        self::assertStringNotContainsString('€', $text);
        self::assertStringNotContainsString('Vendita', $text);
        self::assertSame(1, substr_count($html, '<div class="value">&nbsp;</div>'), 'vuote solo le annotazioni');

        // campi vuoti: righe da compilare a penna; causale scritta a mano
        $blank = $this->service->renderHtml(['reason' => 'other', 'reason_other' => 'Riparazione'] + $this->ddtOf($receipt['id']), $receipt);
        self::assertSame(8, substr_count($blank, '<div class="value">&nbsp;</div>'));
        self::assertStringContainsString('Causale del trasporto Riparazione', self::text($blank));

        $english = self::text($this->service->renderHtml($ddt, ['locale' => 'en'] + $receipt));
        self::assertStringContainsString('TRANSPORT DOCUMENT (D.D.T.)', $english);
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

    public function testTheLogoIsPrintedButNeverThePlaceholder(): void
    {
        $root = sys_get_temp_dir() . '/ddt-logo-' . bin2hex(random_bytes(4));
        mkdir($root . '/public', 0777, true);
        $site = $root . '/public/logo.png';
        $documents = $root . '/public/logo-documenti.png';
        try {
            self::assertNull(TransportDocumentService::logo($root));
            copy(dirname(__DIR__, 2) . '/public/placeholder.svg', $site);
            self::assertSame($site, TransportDocumentService::logo($root));
            copy($site, $documents);
            self::assertSame($documents, TransportDocumentService::logo($root), 'la versione per i documenti vince');
            unlink($documents);
            // il logo.png del repository è un segnaposto: sul server c'è quello vero
            copy(dirname(__DIR__, 2) . '/public/logo.png', $site);
            $placeholder = sha1_file($site) === TransportDocumentService::PLACEHOLDER_LOGO_SHA1;
            self::assertSame($placeholder ? null : $site, TransportDocumentService::logo($root));
        } finally {
            array_map(unlink(...), array_filter([$site, $documents], is_file(...)));
            rmdir($root . '/public');
            rmdir($root);
        }

        $receipt = $this->receipt();
        self::assertStringContainsString('/public/logo-documenti.png"', $this->service->renderHtml($this->ddtOf($receipt['id']), $receipt));
    }

    public function testTransportDetailsAreValidatedAndSaved(): void
    {
        $ddt = $this->ddtOf($this->receipt()['id']);
        $date = $ddt['doc_date'];
        $check = fn (array $input): array => $this->service->validate($input + ['doc_date' => $date, 'reason' => 'sale'], $ddt);

        self::assertCount(1, $check(['reason' => 'other'])['errors']);
        self::assertCount(1, $check(['packages' => '0'])['errors']);
        self::assertCount(1, $check(['weight_kg' => 'tanto'])['errors']);
        self::assertCount(1, $check(['weight_kg' => '0'])['errors']);
        $before = date('Y-m-d', (int) strtotime($date . ' -1 day'));
        self::assertCount(1, $check(['departure_date' => $before])['errors'], 'il DDT precede la partenza');
        self::assertNull($check(['reason_other' => 'resto'])['data']['reason_other']);

        $ok = $check(['reason' => 'other', 'reason_other' => 'Comodato', 'packages' => '3', 'weight_kg' => '12,5', 'appearance' => 'Pallet', 'port' => 'collect', 'departure_date' => $date]);
        self::assertTrue($ok['ok'], implode("\n", $ok['errors']));
        self::assertTrue($this->documents->update($ddt['id'], $ok['data']));
        $saved = $this->documents->find($ddt['id']);
        self::assertNotNull($saved);
        self::assertSame(['Comodato', 3, '12.5', 'Pallet', 'collect'], [$saved['reason_other'], (int) $saved['packages'], $saved['weight_kg'], $saved['appearance'], $saved['port']]);
    }

    public function testTheAdminIsToldWhatIsMissing(): void
    {
        $receipt = $this->receipt();
        $ddt = $this->ddtOf($receipt['id']);
        self::assertSame(['transport_by', 'departure_date'], $this->service->missing($ddt, $receipt));
        self::assertSame(
            ['recipient_address', 'recipient_vat', 'carrier'],
            $this->service->missing(['transport_by' => 'carrier', 'departure_date' => '2026-12-30'] + $ddt, ['address_city' => '', 'vat_number' => ''] + $receipt),
        );
        $italian = require dirname(__DIR__, 2) . '/lang/it.php';
        foreach (['sender_vat', 'recipient_address', 'recipient_vat', 'transport_by', 'carrier', 'departure_date'] as $key) {
            self::assertArrayHasKey('ddt.missing_' . $key, $italian);
        }
    }

    /** @return list<array<string, mixed>> email trattenute */
    private function capture(callable $send): array
    {
        return $this->container->get(SmtpMailer::class)->capture($send);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed> documento "ordine" da source()
     */
    private function order(array $overrides = []): array
    {
        $id = $this->container->get(OrderRequestRepository::class)->insert($overrides + [
            'user_id' => null, 'customer_name' => 'Anna Neri', 'company' => 'Neri Shoes', 'email' => 'anna@example.it',
            'phone' => '333444', 'address_street' => 'Via Po 2', 'address_city' => 'Torino', 'address_zip' => '10100', 'notes' => null,
            'locale' => 'it', 'country_code' => 'IT', 'vat_number' => 'IT01234567890', 'vat_scheme' => 'domestic',
            'vat_rate' => '0.00', 'vat_amount' => '0.00', 'total_gross' => '300.00', 'total_items' => 3, 'total_amount' => '300.00',
            'cart_snapshot' => (string) json_encode(['lines' => [
                ['sku' => 'NK1', 'name' => 'Dunk', 'size_eu' => '42', 'size_us' => '9', 'barcode' => '1', 'qty' => 2, 'unit_price' => '100.00', 'subtotal' => '200.00', 'offer_price' => '61.37'],
                ['sku' => 'NK1', 'name' => 'Dunk', 'size_eu' => '43', 'size_us' => '10', 'barcode' => '2', 'qty' => 1, 'unit_price' => '100.00', 'subtotal' => '100.00', 'offer_price' => '61.37'],
            ]]),
            'ip_address' => '127.0.0.1', 'user_agent' => null,
        ]);
        $source = $this->service->source(self::ORDER, $id);
        self::assertNotNull($source);

        return $source;
    }

    public function testTheProformaEmailCarriesTheDdtOnlyWhenAsked(): void
    {
        $receipt = $this->receipt();
        $ddt = $this->ddtOf($receipt['id']);
        $alone = $this->capture(fn () => $this->proforma->send($receipt));
        self::assertCount(1, $alone[0]['attachments']);
        self::assertStringNotContainsString('documento di trasporto', $alone[0]['html']);
        self::assertNull($this->ddtOf($receipt['id'])['email_sent_at']);

        $both = $this->capture(fn () => $this->proforma->send($receipt, withDdt: true));
        self::assertSame(['ricevuta-' . $receipt['receipt_number'] . '.pdf', $ddt['ddt_number'] . '.pdf'], array_column($both[0]['attachments'], 'name'));
        self::assertStringContainsString($ddt['ddt_number'], $both[0]['html']);
        self::assertSame('mario@example.it', $this->ddtOf($receipt['id'])['email_sent_to']);
    }

    public function testTheDdtIsSentOnItsOwn(): void
    {
        $receipt = $this->receipt();
        $ddt = $this->ddtOf($receipt['id']);
        $source = $this->service->source(self::PF, $receipt['id']);
        self::assertNotNull($source);
        $sent = $this->capture(function () use ($ddt, $source): void {
            self::assertTrue($this->service->send($ddt, $source)['ok']);
        });

        self::assertSame('mario@example.it', $sent[0]['to']);
        self::assertSame([$ddt['ddt_number'] . '.pdf'], array_column($sent[0]['attachments'], 'name'));
        self::assertStringContainsString($receipt['receipt_number'], $sent[0]['html']);
        self::assertStringNotContainsString('€', $sent[0]['html']);
        $after = $this->ddtOf($receipt['id']);
        self::assertNotNull($after['email_sent_at']);
        self::assertSame($ddt['updated_at'], $after['updated_at']);
        self::assertNull($this->receipts->find($receipt['id'])['email_sent_at'] ?? null, 'la pro-forma non risulta inviata');

        // errori: SMTP non configurato, senza email, annullato
        self::assertStringContainsString('SMTP', (string) $this->service->send($ddt, $source)['error']);
        self::assertFalse($this->service->send($ddt, ['email' => null] + $source)['ok']);
        self::assertFalse($this->service->send(['status' => 'cancelled'] + $ddt, $source)['ok']);
        self::assertFalse($this->service->send($ddt, ['status' => 'cancelled'] + $source)['ok']);
    }

    public function testAnOrderHasItsOwnDdtInTheSameSeriesWithoutSupplierCosts(): void
    {
        $this->receipt();
        $order = $this->order();
        self::assertStringNotContainsString('61.37', (string) json_encode($order));

        $id = $this->service->createFor(self::ORDER, (int) $order['id']);
        $ddt = $this->documents->find($id);
        self::assertNotNull($ddt);
        self::assertSame('DDT-' . date('Y') . '-0002', $ddt['ddt_number']);
        self::assertSame([self::ORDER, (int) $order['id']], [$ddt['kind'], $ddt['source_id']]);
        // stesso id della pro-forma, documenti diversi
        self::assertNotSame($id, $this->ddtOf(1)['id']);

        $text = self::text($this->service->renderHtml($ddt, $order));
        self::assertStringContainsString('Neri Shoes Via Po 2, 10100 Torino', $text);
        self::assertStringContainsString("42\u{00A0}×2, 43\u{00A0}×1", html_entity_decode($this->service->renderHtml($ddt, $order)));
        self::assertStringContainsString('Ordine #' . $order['id'], $text);
        self::assertStringContainsString('Luogo di consegna Via Po 2, 10100 Torino', $text);

        self::assertSame(1, $this->documents->paginate(1, 25, 'neri')['total']);
        self::assertSame(1, $this->documents->paginate(1, 25, '#' . $order['id'])['total']);
    }

    public function testDeliveryToTheFinalCustomerIsThePlaceOfDelivery(): void
    {
        $order = $this->order([
            'ship_to' => 'customer', 'recipient_name' => 'Luca Blu', 'recipient_street' => 'Rue A 3', 'recipient_city' => 'Paris',
            'recipient_zip' => '75001', 'recipient_country' => 'FR', 'recipient_phone' => '1',
        ]);
        $text = self::text($this->service->renderHtml(['ddt_number' => 'DDT-X', 'status' => 'issued'] + TransportDocumentService::defaults(), $order));
        self::assertStringContainsString('Luogo di consegna Luca Blu, Rue A 3, 75001 Paris, Francia', $text);
        self::assertStringContainsString('Neri Shoes Via Po 2, 10100 Torino', $text, 'il destinatario resta il cliente');
    }

    public function testConfirmingAnOrderCanCreateAndAttachTheDdt(): void
    {
        $orders = $this->container->get(OrderService::class);
        $plain = (int) $this->order()['id'];
        $sent = $this->capture(fn () => $orders->confirm($plain));
        self::assertCount(1, $sent[0]['attachments']);
        self::assertNull($this->documents->issuedFor(self::ORDER, $plain));

        $with = (int) $this->order()['id'];
        $sent = $this->capture(fn () => $orders->confirm($with, withDdt: true));
        $ddt = $this->documents->issuedFor(self::ORDER, $with);
        self::assertNotNull($ddt);
        self::assertSame($ddt['ddt_number'] . '.pdf', $sent[0]['attachments'][1]['name']);
        self::assertStringContainsString($ddt['ddt_number'], $sent[0]['html']);
        self::assertSame('anna@example.it', $ddt['email_sent_to']);
    }

    public function testCancellingAnOrderCancelsItsDdt(): void
    {
        $id = (int) $this->order()['id'];
        $this->service->createFor(self::ORDER, $id);
        self::assertTrue($this->container->get(OrderService::class)->cancel($id)['ok']);
        self::assertNull($this->documents->issuedFor(self::ORDER, $id));
    }

    public function testTheEmailTestPageUsesARealDdtInTheChosenLanguage(): void
    {
        $id = $this->service->createFor(self::ORDER, (int) $this->order()['id']);
        $message = $this->container->get(EmailTestService::class)->compose('ddt', ['record' => (string) $id, 'lingua' => 'en']);
        self::assertStringContainsString('transport document', $message['html']);
        self::assertStringContainsString('Anna Neri', $message['html']);
        self::assertCount(1, $message['attachments']);
        self::assertNull($this->documents->find($id)['email_sent_at'] ?? null);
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
