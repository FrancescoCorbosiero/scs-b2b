<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Adapter\GoldenSneakersDropshipClient;
use App\Adapter\GoldenSneakersOrdersClient;
use App\Repository\DropshipOrderRepository;
use App\Repository\ManualReceiptRepository;
use App\Repository\OrderRequestRepository;
use App\Repository\ProductRepository;
use App\Repository\TransportDocumentRepository;
use App\Service\CartService;
use App\Service\DropshipOrderService;
use App\Service\LegalPages;
use App\Service\OrderMailer;
use App\Service\OrderService;
use App\Service\ReceiptService;
use App\Service\ShippingService;
use App\Service\TransportDocumentService;
use App\Service\VatService;
use App\Repository\UserRepository;
use App\Repository\VatRateRepository;
use App\Support\Config;
use App\Support\Lang;
use App\Support\Session;
use App\Support\SmtpMailer;
use App\Support\TwigExtension;
use App\Tests\Support\TestDb;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Ciclo di vita della richiesta (docs/06): pending → confirm (numero ricevuta
 * + email col PDF) / cancel. E auto-dropship alla richiesta con l'indirizzo
 * del cliente (AUTO_DROPSHIP_ON_REQUEST).
 */
final class OrderLifecycleTest extends TestCase
{
    private PDO $pdo;
    private OrderRequestRepository $orders;
    private OrderService $service;
    private CartService $cart;
    private DropshipOrderService $dropship;
    private DropshipOrderRepository $dropshipOrders;
    private ReceiptService $receipts;
    private Environment $twig;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->pdo = TestDb::create();
        $root = dirname(__DIR__, 2);
        // SMTP volutamente NON configurato: l'invio email fallisce ma il flusso
        // deve completarsi comunque (come in produzione con SMTP giù)
        $config = new Config([
            'ROOT_PATH' => $root,
            'DROPSHIP_ENABLED' => '1',
            'DROPSHIP_MODE' => 'simulation',
            'AUTO_DROPSHIP_ON_REQUEST' => '1',
        ]);
        $lang = new Lang($root);
        $twig = new Environment(new FilesystemLoader($root . '/templates'), ['autoescape' => 'html']);
        $twig->addExtension(new TwigExtension($lang));

        $products = new ProductRepository($this->pdo);
        $session = new Session($config);
        $this->orders = new OrderRequestRepository($this->pdo);
        $this->dropshipOrders = new DropshipOrderRepository($this->pdo);
        $receipts = new ReceiptService($this->pdo, $twig, $lang, $config, new VatService(new VatRateRepository($this->pdo)));
        $this->receipts = $receipts;
        $this->twig = $twig;
        $this->dropship = new DropshipOrderService(
            $products,
            $this->dropshipOrders,
            new GoldenSneakersDropshipClient($config, new NullLogger()),
            new GoldenSneakersOrdersClient($config, new NullLogger()),
            $session,
            $config,
            $lang,
            new NullLogger(),
        );
        $this->cart = new CartService($session, $products, $config);
        $mailer = new OrderMailer($config, $twig, $lang, $receipts, new SmtpMailer($config));
        $documents = new TransportDocumentRepository($this->pdo);
        $this->service = new OrderService(
            $this->cart,
            $products,
            $this->orders,
            $mailer,
            new VatService(new VatRateRepository($this->pdo)),
            new ShippingService($config),
            $receipts,
            $this->dropship,
            new UserRepository($this->pdo),
            $session,
            $config,
            $lang,
            new NullLogger(),
            new TransportDocumentService($documents, $receipts, $twig, $lang, $config, $this->pdo, new NullLogger(), new ManualReceiptRepository($this->pdo), $this->orders, $mailer),
            $documents,
        );
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /** Carrello valido (≥ MIN_ORDER_ITEMS) per i test su submit(). */
    private function seedCart(): void
    {
        if ((new ProductRepository($this->pdo))->findIdBySku('NK1001') === null) {
            TestDb::seedProduct($this->pdo, 'NK1001', 'Nike Dunk Low', 'Nike', [
                ['size_eu' => '42', 'quantity' => 30, 'price' => '100.00'],
            ]);
        }
        $this->cart->addProduct('NK1001');
        $this->cart->setQuantity('NK1001', '42', 6);
    }

    /** @return array<string, mixed> */
    private function orderInput(array $overrides = []): array
    {
        return $overrides + [
            'customer_name' => 'Mario Rossi',
            'email' => 'mario.rossi@example.it',
            'phone' => '+393401234567',
            'address_street' => 'Via Montenapoleone 12',
            'address_city' => 'Milano',
            'address_zip' => '20121',
            'country' => 'IT',
            'vat_number' => 'IT01234567890',
            'terms' => '1',
        ];
    }

    /** Condizioni di vendita (docs/13): si accettano per forza e resta la versione. */
    public function testTermsMustBeAcceptedAndAreRecorded(): void
    {
        $this->seedCart();
        $refused = $this->service->submit($this->orderInput(['terms' => '']), '10.0.0.1', 'test');
        self::assertFalse($refused['ok']);
        self::assertStringContainsString('condizioni di vendita', implode(' ', $refused['errors']));

        $accepted = $this->service->submit($this->orderInput(), '10.0.0.1', 'test');
        self::assertTrue($accepted['ok']);
        self::assertSame(LegalPages::VERSION, $this->orders->find((int) $accepted['order_id'])['terms_version']);
    }

    /**
     * P.IVA obbligatoria per tutti i clienti (decisione del titolare): senza,
     * la richiesta d'ordine non parte. Il catalogo è riservato ai rivenditori.
     */
    public function testOrderRequiresVatNumber(): void
    {
        $this->seedCart();

        $noVat = $this->service->submit($this->orderInput(['vat_number' => '']), '127.0.0.1', '');
        self::assertFalse($noVat['ok']);
        self::assertSame(0, $this->orders->countAll(), 'Nessuna richiesta salvata senza P.IVA');

        $bogus = $this->service->submit($this->orderInput(['vat_number' => 'IT12']), '127.0.0.1', '');
        self::assertFalse($bogus['ok'], 'Formato implausibile → rifiutata');
    }

    /**
     * Il cliente bonifica SEMPRE il netto (VAT_ON_ORDER=0, default): nessuna
     * imposta sommata al totale, né per l'Italia né per l'estero. Lo schema
     * fiscale resta registrato sull'ordine per la fatturazione.
     */
    public function testCustomerAlwaysTransfersTheNetTotal(): void
    {
        $this->seedCart();
        $ok = $this->service->submit($this->orderInput(), '127.0.0.1', '');
        self::assertTrue($ok['ok'], implode(' / ', $ok['errors']));

        $italian = $this->orders->find((int) $ok['order_id']);
        self::assertSame('domestic', $italian['vat_scheme'], 'Lo schema di legge resta tracciato');
        self::assertSame('IT01234567890', $italian['vat_number']);
        self::assertSame('0.00', number_format((float) $italian['vat_amount'], 2, '.', ''), 'Nessuna IVA addebitata');
        // totale da bonificare = merce + spedizione
        $expected = (float) $italian['total_amount'] + (float) $italian['shipping_amount'];
        self::assertSame(
            number_format($expected, 2, '.', ''),
            number_format((float) $italian['total_gross'], 2, '.', ''),
        );

        $this->seedCart();
        $german = $this->service->submit(
            $this->orderInput(['country' => 'DE', 'vat_number' => 'DE123456789']),
            '127.0.0.2',
            '',
        );
        self::assertTrue($german['ok'], implode(' / ', $german['errors']));
        $order = $this->orders->find((int) $german['order_id']);
        self::assertSame('reverse_charge', $order['vat_scheme']);
        self::assertSame('0.00', number_format((float) $order['vat_amount'], 2, '.', ''));
    }

    private function seedPendingOrder(): int
    {
        return $this->orders->insert([
            'customer_name' => 'Mario Rossi',
            'company' => null,
            'email' => 'mario.rossi@example.it',
            'phone' => '+393401234567',
            'address_street' => 'Via Montenapoleone 12',
            'address_city' => 'Milano',
            'address_zip' => '20121',
            'notes' => null,
            'locale' => 'it',
            'country_code' => 'IT',
            'vat_number' => null,
            'vat_scheme' => 'domestic',
            'vat_rate' => '22.00',
            // 6 paia < 7: spedizione 10,00 nell'imponibile (620,00 × 22%)
            'vat_amount' => '136.40',
            'total_gross' => '756.40',
            'total_items' => 6,
            'total_amount' => '610.00',
            'shipping_amount' => '10.00',
            'cart_snapshot' => (string) json_encode(['lines' => [[
                'sku' => 'JS3801', 'name' => 'adidas Gazelle', 'brand' => 'Adidas',
                'size_eu' => '42', 'size_us' => '8.5', 'barcode' => 'BC42',
                'qty' => 6, 'unit_price' => '101.67', 'subtotal' => '610.00',
            ]]]),
            'ip_address' => '127.0.0.1',
            'user_agent' => null,
        ]);
    }

    public function testInsertStartsPendingWithoutReceipt(): void
    {
        $id = $this->seedPendingOrder();
        $order = $this->orders->find($id);
        self::assertNotNull($order);
        self::assertSame('pending', $order['status']);
        self::assertNull($order['receipt_number']);
    }

    public function testConfirmAssignsReceiptAndStatus(): void
    {
        $id = $this->seedPendingOrder();
        $result = $this->service->confirm($id);

        self::assertTrue($result['ok']);
        self::assertFalse($result['email_sent'], 'SMTP assente: la conferma resta valida, l\'email no');

        $order = $this->orders->find($id);
        self::assertSame('confirmed', $order['status']);
        self::assertNotNull($order['confirmed_at']);
        self::assertMatchesRegularExpression('/^PF-\d{4}-\d{4}$/', (string) $order['receipt_number']);
    }

    public function testConfirmTwiceIsRejected(): void
    {
        $id = $this->seedPendingOrder();
        self::assertTrue($this->service->confirm($id)['ok']);
        self::assertFalse($this->service->confirm($id)['ok'], 'Una richiesta confermata non si riconferma');
    }

    public function testCancelOnlyWorksWhilePending(): void
    {
        $id = $this->seedPendingOrder();
        self::assertTrue($this->service->cancel($id)['ok']);

        $order = $this->orders->find($id);
        self::assertSame('cancelled', $order['status']);
        self::assertNotNull($order['cancelled_at']);

        self::assertFalse($this->service->cancel($id)['ok']);
        self::assertFalse($this->service->confirm($id)['ok'], 'Una richiesta annullata non è confermabile');
    }

    public function testAdminUpdateRecalculatesTotalsAndVat(): void
    {
        $id = $this->seedPendingOrder();

        // da 6 a 3 pezzi: prezzo unitario quotato invariato, totali e VAT ricalcolati
        $result = $this->service->adminUpdate($id, [0 => 3], renotify: false);

        self::assertTrue($result['ok']);
        self::assertNull($result['email_sent'], 'Senza rinotifica non parte alcuna email');

        $order = $this->orders->find($id);
        // normalizzati a 2 decimali: SQLite non conserva gli zeri finali dei DECIMAL
        $money = static fn (mixed $v): string => number_format((float) $v, 2, '.', '');
        self::assertSame(3, (int) $order['total_items']);
        self::assertSame('305.01', $money($order['total_amount']));
        // sempre sotto le 7 paia: spedizione 10,00 nell'imponibile (315,01 × 22%)
        self::assertSame('10.00', $money($order['shipping_amount']));
        self::assertSame('69.30', $money($order['vat_amount']));
        self::assertSame('384.31', $money($order['total_gross']));
        $snapshot = json_decode((string) $order['cart_snapshot'], true);
        self::assertSame(3, $snapshot['lines'][0]['qty']);
        self::assertSame('305.01', $snapshot['lines'][0]['subtotal']);
        self::assertSame('101.67', $snapshot['lines'][0]['unit_price'], 'Prezzo quotato invariato');
    }

    /** Salendo alla soglia la spedizione sparisce (e l'imponibile con lei). */
    public function testAdminUpdateMakesShippingFreeFromThreshold(): void
    {
        $id = $this->seedPendingOrder();

        $result = $this->service->adminUpdate($id, [0 => 7], renotify: false);

        self::assertTrue($result['ok']);
        $order = $this->orders->find($id);
        $money = static fn (mixed $v): string => number_format((float) $v, 2, '.', '');
        self::assertSame(7, (int) $order['total_items']);
        self::assertSame('711.69', $money($order['total_amount']));
        self::assertSame('0.00', $money($order['shipping_amount']), '7 paia: spedizione gratuita');
        self::assertSame('156.57', $money($order['vat_amount']));
        self::assertSame('868.26', $money($order['total_gross']));
    }

    public function testAdminUpdateRejectsEmptyResult(): void
    {
        $id = $this->seedPendingOrder();
        $result = $this->service->adminUpdate($id, [0 => 0], renotify: false);

        self::assertFalse($result['ok'], 'Tutte le righe a 0 → errore, meglio annullare la richiesta');
        $order = $this->orders->find($id);
        self::assertSame(6, (int) $order['total_items'], 'Nessuna modifica applicata');
    }

    public function testAdminUpdateOnlyWorksWhilePending(): void
    {
        $id = $this->seedPendingOrder();
        $this->service->confirm($id);

        $result = $this->service->adminUpdate($id, [0 => 1], renotify: false);
        self::assertFalse($result['ok']);
    }

    public function testAutoDropshipUsesCustomerAddress(): void
    {
        $productId = TestDb::seedProduct($this->pdo, 'JS3801', 'adidas Gazelle', 'Adidas', [
            ['size_eu' => '42', 'size_us' => '8.5', 'quantity' => 10],
        ]);
        $this->pdo->exec("UPDATE product_sizes SET supplier_size_id = 11769 WHERE product_id = {$productId}");
        $id = $this->seedPendingOrder();
        $order = $this->orders->find($id);

        $result = $this->dropship->autoCreateFromRequest($order);

        self::assertTrue($result['ok'], (string) $result['message']);
        self::assertTrue($result['simulated'], 'DROPSHIP_MODE=simulation: nessuna chiamata reale');
        $summary = $this->dropshipOrders->findByOrderRequest($id)[0] ?? null;
        self::assertNotNull($summary);
        $record = $this->dropshipOrders->find((int) $summary['id']);
        self::assertNotNull($record);
        self::assertSame('orders', $record['api'], 'ordine creato con l\'API ordini GoldenSneakers');
        $payload = json_decode((string) $record['request_payload'], true);
        self::assertSame('EUR', $payload['currency']);
        self::assertSame('Mario Rossi', $payload['shipping_address']['recipient_name']);
        self::assertSame('Via Montenapoleone 12', $payload['shipping_address']['address_l1']);
        self::assertSame('IT', $payload['shipping_address']['country']);
        self::assertSame([['size_id' => 11769, 'quantity' => 6]], $payload['items']);
    }

    public function testRecipientAndLabelChoicePersistOnInsert(): void
    {
        $id = $this->orders->insert([
            'customer_name' => 'Mario Rossi', 'company' => null,
            'email' => 'mario.rossi@example.it', 'phone' => '+393401234567',
            'address_street' => 'Via Montenapoleone 12', 'address_city' => 'Milano', 'address_zip' => '20121',
            'notes' => null, 'locale' => 'it', 'country_code' => 'IT', 'vat_number' => null,
            'vat_scheme' => 'domestic', 'vat_rate' => '22.00', 'vat_amount' => '22.00',
            'total_gross' => '122.00', 'total_items' => 1, 'total_amount' => '100.00',
            'cart_snapshot' => '{"lines":[]}', 'ip_address' => '127.0.0.1', 'user_agent' => null,
            'ship_to' => 'customer',
            'recipient_name' => 'Luca Bianchi',
            'recipient_street' => 'Rue de Rivoli 10',
            'recipient_city' => 'Paris',
            'recipient_zip' => '75001',
            'recipient_country' => 'FR',
            'recipient_phone' => '+33123456789',
            'client_provides_label' => 1,
        ]);

        $order = $this->orders->find($id);
        self::assertNotNull($order);
        self::assertSame('customer', $order['ship_to']);
        self::assertSame('Luca Bianchi', $order['recipient_name']);
        self::assertSame('FR', $order['recipient_country']);
        self::assertSame(1, (int) $order['client_provides_label']);
    }

    public function testAutoDropshipFailsGracefullyWithoutAddress(): void
    {
        // prodotto a catalogo: l'unico motivo di rifiuto deve essere l'indirizzo
        TestDb::seedProduct($this->pdo, 'JS3801', 'adidas Gazelle', 'Adidas', [
            ['size_eu' => '42', 'size_us' => '8.5', 'quantity' => 10],
        ]);
        $id = $this->seedPendingOrder();
        $order = $this->orders->find($id);
        $order['address_street'] = '';

        $result = $this->dropship->autoCreateFromRequest($order);

        self::assertFalse($result['ok']);
        self::assertFalse($result['skipped']);
        self::assertSame((new Lang(dirname(__DIR__, 2)))->t('dropship.error_address_address_l1'), $result['message']);
        self::assertSame([], $this->dropshipOrders->findByOrderRequest($id));
    }

    public function testSnapshotMarksCustomProductLines(): void
    {
        TestDb::seedProduct($this->pdo, 'LOCAL-01', 'Sneaker in sede', 'Nike', [
            ['size_eu' => '43', 'quantity' => 10, 'price' => '90.00'],
        ], source: 'custom');
        $this->seedCart();
        $this->cart->addProduct('LOCAL-01');
        $this->cart->setQuantity('LOCAL-01', '43', 2);

        $result = $this->service->submit($this->orderInput(), '127.0.0.1', 'phpunit');

        self::assertTrue($result['ok'], implode(' / ', $result['errors']));
        $order = $this->orders->find((int) $result['order_id']);
        self::assertNotNull($order);
        $lines = json_decode((string) $order['cart_snapshot'], true)['lines'] ?? [];
        $sources = array_column($lines, 'source', 'sku');
        self::assertSame(['NK1001' => 'feed', 'LOCAL-01' => 'custom'], $sources);
    }

    // ── Sconti (docs/04 § Sconti) ────────────────────────────────────

    /** @return array<string, string> importi normalizzati a 2 decimali */
    private static function amounts(array $order): array
    {
        $out = [];
        foreach (['total_amount', 'discount_amount', 'shipping_amount', 'vat_amount', 'total_gross'] as $key) {
            $out[$key] = number_format((float) $order[$key], 2, '.', '');
        }

        return $out;
    }

    public function testAdminAppliesLineAndTotalDiscounts(): void
    {
        $id = $this->seedPendingOrder();

        // 101,67 − 10% = 91,50 × 6 = 549,00; − 49,00 = 500,00 + 10,00 di spedizione
        $result = $this->service->adminUpdate($id, [0 => 6], false, [0 => ['type' => 'percent', 'value' => '10']], [
            'type' => 'amount', 'value' => '49,00', 'label' => 'Accordo telefonico',
        ]);

        self::assertTrue($result['ok'], (string) $result['error']);
        $order = $this->orders->find($id);
        self::assertNotNull($order);
        self::assertSame([
            'total_amount' => '549.00', 'discount_amount' => '49.00', 'shipping_amount' => '10.00',
            'vat_amount' => '112.20', 'total_gross' => '622.20',
        ], self::amounts($order));
        self::assertSame('Accordo telefonico', $order['discount_label']);
        $line = json_decode((string) $order['cart_snapshot'], true)['lines'][0];
        self::assertSame(['91.50', '101.67'], [$line['unit_price'], $line['list_price']]);

        // quantità soltanto: gli sconti già dati restano e non si sommano
        self::assertTrue($this->service->adminUpdate($id, [0 => 7], renotify: false)['ok']);
        $order = $this->orders->find($id);
        self::assertSame('640.50', self::amounts($order)['total_amount']);
        self::assertSame('49.00', self::amounts($order)['discount_amount']);

        // elenco e dashboard al netto dello sconto
        self::assertSame('591.50', $this->orders->dashboardSummary('2000-01-01 00:00:00')['pending_amount']);

        // tolti: si torna ai prezzi quotati
        self::assertTrue($this->service->adminUpdate($id, [0 => 6], false, [0 => ['type' => 'percent', 'value' => '']], [
            'type' => 'none', 'value' => '10', 'label' => 'x',
        ])['ok']);
        $order = $this->orders->find($id);
        self::assertSame(['none', null], [$order['discount_type'], $order['discount_label']]);
        self::assertSame('610.02', self::amounts($order)['total_amount']);
        self::assertArrayNotHasKey('list_price', json_decode((string) $order['cart_snapshot'], true)['lines'][0]);
    }

    public function testInvalidDiscountsChangeNothing(): void
    {
        $id = $this->seedPendingOrder();
        $before = $this->orders->find($id);
        $none = ['type' => 'none', 'value' => '', 'label' => ''];

        foreach ([
            [[0 => ['type' => 'percent', 'value' => '101']], $none],
            [[0 => ['type' => 'amount', 'value' => '101,68']], $none],
            [[], ['type' => 'percent', 'value' => 'abc', 'label' => '']],
            [[], ['type' => 'amount', 'value' => '9999', 'label' => '']],
        ] as [$lines, $total]) {
            self::assertFalse($this->service->adminUpdate($id, [0 => 6], false, $lines, $total)['ok']);
        }
        self::assertSame($before, $this->orders->find($id));
    }

    public function testCustomerDiscountAppliesToNewRequestsOnly(): void
    {
        $users = new UserRepository($this->pdo);
        $userId = $users->insert([
            'email' => 'mario.rossi@example.it', 'name' => 'Mario Rossi', 'company' => null, 'phone' => null,
            'vat_number' => 'IT01234567890', 'country_code' => 'IT', 'locale' => 'it',
        ]);
        $_SESSION['user_id'] = $userId;

        $this->seedCart();
        $plain = $this->service->submit($this->orderInput(), '127.0.0.1', '');
        $users->setDiscount($userId, 7.5);
        $this->seedCart();
        $discounted = $this->service->submit($this->orderInput(), '127.0.0.2', '');

        $first = $this->orders->find((int) $plain['order_id']);
        self::assertSame(['610.00', '0.00'], [self::amounts($first)['total_gross'], self::amounts($first)['discount_amount']]);
        $second = $this->orders->find((int) $discounted['order_id']);
        self::assertSame('percent', $second['discount_type']);
        // 600,00 − 45,00 + 10,00 di spedizione
        self::assertSame(['565.00', '45.00'], [self::amounts($second)['total_gross'], self::amounts($second)['discount_amount']]);
    }

    /** Lo sconto si legge in tutte le email dell'ordine e nella ricevuta, mai il costo. */
    public function testDiscountsAreShownToTheCustomer(): void
    {
        $id = $this->seedPendingOrder();
        $this->service->adminUpdate($id, [0 => 6], false, [0 => ['type' => 'percent', 'value' => '10']], [
            'type' => 'percent', 'value' => '5', 'label' => 'Sconto fedeltà',
        ]);
        $order = $this->orders->find($id);
        $order['lines'] = json_decode((string) $order['cart_snapshot'], true)['lines'];

        $documents = ['ricevuta' => $this->receipts->renderHtml(OrderMailer::stripCosts($order), 'it')];
        foreach (['customer_order', 'customer_confirmed', 'admin_order'] as $template) {
            $documents[$template] = $this->twig->render("emails/{$template}.twig", ['order' => OrderMailer::stripCosts($order)]);
        }
        foreach ($documents as $name => $html) {
            $text = (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html)));
            self::assertStringContainsString('Listino 101,67 € −10%', $text, $name);
            self::assertStringContainsString('Sconto 5% — Sconto fedeltà', $text, $name);
            self::assertStringContainsString('−27,45 €', $text, $name);
        }
    }
}
