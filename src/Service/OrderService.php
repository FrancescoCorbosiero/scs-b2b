<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\OrderRequestRepository;
use App\Repository\ProductRepository;
use App\Repository\TransportDocumentRepository;
use App\Repository\UserRepository;
use App\Support\Config;
use App\Support\Lang;
use App\Support\Session;
use Psr\Log\LoggerInterface;

/**
 * Ciclo di vita della richiesta d'ordine (docs/06):
 *
 * 1. submit(): validazione form (con indirizzo di spedizione), antispam,
 *    snapshot del carrello, VAT per paese (VatService), salvataggio 'pending',
 *    eventuale ordine dropship automatico (AUTO_DROPSHIP_ON_REQUEST) ed email
 *    di istruzioni pagamento (bonifico) — SENZA ricevuta.
 * 2. confirm(): l'admin registra il pagamento → numero ricevuta pro-forma ed
 *    email di conferma col PDF allegato.
 * 3. cancel(): richiesta mai pagata → annullata.
 *
 * Un fallimento SMTP o dropship NON perde la richiesta: è già a DB.
 */
final class OrderService
{
    private const MAX_REQUESTS_PER_HOUR = 3;

    public function __construct(
        private readonly CartService $cart,
        private readonly ProductRepository $products,
        private readonly OrderRequestRepository $orders,
        private readonly OrderMailer $mailer,
        private readonly VatService $vat,
        private readonly ShippingService $shipping,
        private readonly ReceiptService $receipts,
        private readonly DropshipOrderService $dropship,
        private readonly UserRepository $users,
        private readonly Session $session,
        private readonly Config $config,
        private readonly Lang $lang,
        private readonly LoggerInterface $logger,
        private readonly TransportDocumentService $transport,
        private readonly TransportDocumentRepository $transportDocuments,
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, order_id: int|null, errors: list<string>, cart_adjusted: bool}
     */
    public function submit(array $input, string $ip, string $userAgent): array
    {
        $fail = static fn (string $error, bool $adjusted = false): array => [
            'ok' => false, 'order_id' => null, 'errors' => [$error], 'cart_adjusted' => $adjusted,
        ];

        // honeypot: campo invisibile che i bot compilano
        if (!is_string($input['website'] ?? '') || ($input['website'] ?? '') !== '') {
            $this->logger->warning('Richiesta ordine scartata: honeypot compilato', ['ip' => $ip]);

            return $fail($this->lang->t('order.error_generic'));
        }

        // rate limit per IP
        if ($this->orders->countRecentByIp($ip, 60) >= self::MAX_REQUESTS_PER_HOUR) {
            return $fail($this->lang->t('order.error_rate_limited'));
        }

        // validazione campi
        $name = $this->cleanString($input['customer_name'] ?? null, 128);
        $company = $this->cleanString($input['company'] ?? null, 128);
        $email = $this->cleanString($input['email'] ?? null, 255);
        $phone = $this->cleanString($input['phone'] ?? null, 32);
        $street = $this->cleanString($input['address_street'] ?? null, 255);
        $city = $this->cleanString($input['address_city'] ?? null, 128);
        $zip = $this->cleanString($input['address_zip'] ?? null, 16);
        $notes = $this->cleanString($input['notes'] ?? null, 2000);
        $country = strtoupper($this->cleanString($input['country'] ?? null, 2));
        $vatNumberRaw = $this->cleanString($input['vat_number'] ?? null, 32);

        $errors = [];
        if ($name === '') {
            $errors[] = $this->lang->t('order.error_name');
        }
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = $this->lang->t('order.error_email');
        }
        if ($phone === '') {
            $errors[] = $this->lang->t('order.error_phone');
        }
        if ($street === '') {
            $errors[] = $this->lang->t('order.error_street');
        }
        if ($city === '') {
            $errors[] = $this->lang->t('order.error_city');
        }
        if ($zip === '') {
            $errors[] = $this->lang->t('order.error_zip');
        }
        if (!$this->vat->isValidCountry($country)) {
            $errors[] = $this->lang->t('order.error_country');
        }
        // P.IVA obbligatoria per tutti: il catalogo è riservato ai rivenditori
        if (!VatService::isRequiredVatNumberValid($vatNumberRaw, $country !== '' ? $country : 'IT')) {
            $errors[] = $this->lang->t($vatNumberRaw === '' ? 'order.error_vat_required' : 'order.error_vat_number');
        }

        // condizioni di vendita: si accettano sempre (docs/13)
        if (($input['terms'] ?? '') !== '1') {
            $errors[] = $this->lang->t('legal.error_terms');
        }

        // dropshipping: consegna al cliente finale del rivenditore (docs/09).
        // Con ship_to=customer il destinatario è obbligatorio per intero; la
        // scelta etichetta vale solo in questo scenario.
        $shipTo = ($input['ship_to'] ?? '') === 'customer' ? 'customer' : 'reseller';
        $recipient = [
            'name' => $this->cleanString($input['recipient_name'] ?? null, 128),
            'street' => $this->cleanString($input['recipient_street'] ?? null, 255),
            'city' => $this->cleanString($input['recipient_city'] ?? null, 128),
            'zip' => $this->cleanString($input['recipient_zip'] ?? null, 16),
            'country' => strtoupper($this->cleanString($input['recipient_country'] ?? null, 2)),
            'phone' => $this->cleanString($input['recipient_phone'] ?? null, 32),
        ];
        // Opzione "etichetta fornita dal cliente" NASCOSTA per ora (docs/09):
        // si forza false qualunque cosa arrivi dal form. Spedizione ed
        // etichetta le gestisce sempre GoldenSneakers. Il flusso completo
        // (upload etichetta+tracking) resta pronto lato admin.
        $clientProvidesLabel = false;
        if ($shipTo === 'customer') {
            foreach (['name', 'street', 'city', 'zip', 'phone'] as $field) {
                if ($recipient[$field] === '') {
                    $errors[] = $this->lang->t('order.error_recipient_' . $field);
                }
            }
            if (!$this->vat->isValidCountry($recipient['country'])) {
                $errors[] = $this->lang->t('order.error_recipient_country');
            }
        }

        if ($errors !== []) {
            return ['ok' => false, 'order_id' => null, 'errors' => $errors, 'cart_adjusted' => false];
        }

        // rivalidazione del carrello contro lo stock corrente
        $adjustments = $this->cart->revalidate();
        if ($adjustments !== []) {
            return $fail($this->lang->t('order.error_stock_changed'), true);
        }
        if (!$this->cart->meetsMinimum()) {
            return $fail($this->lang->t('order.error_minimum', ['min' => $this->cart->minOrderItems()]));
        }

        // il paese scelto nel form diventa la preferenza di sessione (header allineato)
        $this->session->setCountry($country);
        $locale = $this->session->locale();

        $detail = $this->cart->detail();
        $vat = $this->vat->resolve($country, $vatNumberRaw !== '' ? $vatNumberRaw : null);
        // spedizione: forfait sotto soglia, gratuita da FREE_SHIPPING_MIN_ITEMS
        // pezzi; è accessoria ai beni, quindi entra nell'imponibile VAT
        $shipping = $this->shipping->amountFor($detail['total_items']);
        // sconto fisso del cliente (/admin/clienti): sulla merce, prima dell'IVA
        $userId = $this->session->userId();
        $discount = Discount::forCustomer($userId !== null ? $this->users->findActive($userId) : null, $detail['total_amount']);
        $taxable = self::taxableBase($detail['total_amount'], $shipping, $discount['discount_amount']);
        $vatAmount = VatService::vatAmount($taxable, $vat['rate']);
        $totalGross = VatService::grossTotal($taxable, $vatAmount);
        $snapshot = $this->buildSnapshot($detail);
        $snapshotJson = (string) json_encode($snapshot, JSON_UNESCAPED_UNICODE);

        $orderId = $this->orders->insert([
            'user_id' => $userId,
            'customer_name' => $name,
            'company' => $company !== '' ? $company : null,
            'email' => $email,
            'phone' => $phone,
            'address_street' => $street,
            'address_city' => $city,
            'address_zip' => $zip,
            'notes' => $notes !== '' ? $notes : null,
            'locale' => $locale,
            'country_code' => $vat['country_code'],
            'vat_number' => $vat['vat_number'],
            'vat_scheme' => $vat['scheme'],
            'vat_rate' => number_format($vat['rate'], 2, '.', ''),
            'vat_amount' => $vatAmount,
            'total_gross' => $totalGross,
            'total_items' => $detail['total_items'],
            'total_amount' => $detail['total_amount'],
            ...$discount,
            'shipping_amount' => $shipping,
            'cart_snapshot' => $snapshotJson,
            'ship_to' => $shipTo,
            'recipient_name' => $shipTo === 'customer' ? $recipient['name'] : null,
            'recipient_street' => $shipTo === 'customer' ? $recipient['street'] : null,
            'recipient_city' => $shipTo === 'customer' ? $recipient['city'] : null,
            'recipient_zip' => $shipTo === 'customer' ? $recipient['zip'] : null,
            'recipient_country' => $shipTo === 'customer' ? $recipient['country'] : null,
            'recipient_phone' => $shipTo === 'customer' ? $recipient['phone'] : null,
            'client_provides_label' => $clientProvidesLabel ? 1 : 0,
            'ip_address' => $ip,
            'user_agent' => $userAgent !== '' ? mb_substr($userAgent, 0, 255) : null,
            'terms_version' => LegalPages::VERSION,
        ]);

        $order = [
            'id' => $orderId,
            'created_at' => date('Y-m-d H:i:s'),
            'status' => 'pending',
            'customer_name' => $name,
            'company' => $company,
            'email' => $email,
            'phone' => $phone,
            'address_street' => $street,
            'address_city' => $city,
            'address_zip' => $zip,
            'notes' => $notes,
            'locale' => $locale,
            'country_code' => $vat['country_code'],
            'vat_number' => $vat['vat_number'],
            'vat_scheme' => $vat['scheme'],
            'vat_rate' => number_format($vat['rate'], 2, '.', ''),
            'vat_amount' => $vatAmount,
            'total_gross' => $totalGross,
            'receipt_number' => null,
            'total_items' => $detail['total_items'],
            'total_amount' => $detail['total_amount'],
            ...$discount,
            'shipping_amount' => $shipping,
            'cart_snapshot' => $snapshotJson,
            'ship_to' => $shipTo,
            'recipient_name' => $shipTo === 'customer' ? $recipient['name'] : null,
            'recipient_street' => $shipTo === 'customer' ? $recipient['street'] : null,
            'recipient_city' => $shipTo === 'customer' ? $recipient['city'] : null,
            'recipient_zip' => $shipTo === 'customer' ? $recipient['zip'] : null,
            'recipient_country' => $shipTo === 'customer' ? $recipient['country'] : null,
            'recipient_phone' => $shipTo === 'customer' ? $recipient['phone'] : null,
            'client_provides_label' => $clientProvidesLabel ? 1 : 0,
            'lines' => $snapshot['lines'],
        ];

        // ordine automatico presso GoldenSneakers (per battere il delta del
        // bonifico; i prodotti propri restano fuori): un fallimento non
        // blocca mai la richiesta
        $autoDropship = null;
        if ($this->config->bool('AUTO_DROPSHIP_ON_REQUEST', false)) {
            try {
                $autoDropship = $this->dropship->autoCreateFromRequest($order);
            } catch (\Throwable $e) {
                $this->logger->error('Auto-dropship fallito', ['order_id' => $orderId, 'error' => $e->getMessage()]);
                $autoDropship = [
                    'ok' => false, 'skipped' => false, 'dropship_id' => null, 'vendor_order_id' => null,
                    'total_amount' => null, 'shipping_cost' => null, 'message' => $e->getMessage(), 'simulated' => null,
                ];
            }
        }

        // email: un fallimento non blocca la richiesta (già salvata).
        // Cliente: istruzioni di pagamento via bonifico, NIENTE ricevuta
        // (arriva con la conferma admin a pagamento ricevuto).
        try {
            $this->mailer->sendAdminEmail($order, $autoDropship);
            $this->orders->markEmailSent($orderId, 'admin');
        } catch (\Throwable $e) {
            $this->logger->error('Invio email admin fallito', ['order_id' => $orderId, 'error' => $e->getMessage()]);
        }
        try {
            $this->mailer->sendCustomerEmail($order);
            $this->orders->markEmailSent($orderId, 'customer');
        } catch (\Throwable $e) {
            $this->logger->error('Invio email cliente fallito', ['order_id' => $orderId, 'error' => $e->getMessage()]);
        }

        $this->cart->clearAll();

        return ['ok' => true, 'order_id' => $orderId, 'errors' => [], 'cart_adjusted' => false];
    }

    /**
     * Conferma admin (pagamento ricevuto): assegna il numero ricevuta e invia
     * al cliente l'email di conferma con la ricevuta pro-forma PDF allegata.
     * Con $withDdt allega anche il DDT dell'ordine, creandolo se manca.
     *
     * @return array{ok: bool, error: string|null, email_sent: bool}
     */
    public function confirm(int $orderId, bool $withDdt = false): array
    {
        $order = $this->orders->find($orderId);
        if ($order === null) {
            return ['ok' => false, 'error' => $this->lang->t('admin.order_not_found'), 'email_sent' => false];
        }
        if (($order['status'] ?? 'pending') !== 'pending') {
            return ['ok' => false, 'error' => $this->lang->t('admin.order_not_pending'), 'email_sent' => false];
        }

        // il numero esiste solo per ordini confermati (richieste legacy incluse)
        $receiptNumber = is_string($order['receipt_number'] ?? null) && $order['receipt_number'] !== ''
            ? (string) $order['receipt_number']
            : $this->receipts->assignNumber();
        if (!$this->orders->markConfirmed($orderId, $receiptNumber)) {
            return ['ok' => false, 'error' => $this->lang->t('admin.order_not_pending'), 'email_sent' => false];
        }

        $order['status'] = 'confirmed';
        $order['receipt_number'] = $receiptNumber;
        $snapshot = json_decode(is_string($order['cart_snapshot'] ?? null) ? $order['cart_snapshot'] : '[]', true);
        $order['lines'] = is_array($snapshot) && is_array($snapshot['lines'] ?? null) ? $snapshot['lines'] : [];

        $emailSent = true;
        try {
            $ddt = $withDdt
                ? $this->transportDocuments->find($this->transport->createFor(TransportDocumentRepository::KIND_ORDER, $orderId))
                : null;
            $this->mailer->sendCustomerConfirmedEmail(
                $order,
                $ddt !== null ? $this->transport->pdf($ddt, TransportDocumentService::orderSource($order)) : null,
                $ddt !== null ? (string) $ddt['ddt_number'] : null,
            );
            if ($ddt !== null) {
                $this->transportDocuments->markSent($ddt['id'], (string) $order['email']);
            }
        } catch (\Throwable $e) {
            $emailSent = false;
            $this->logger->error('Invio email conferma fallito', ['order_id' => $orderId, 'error' => $e->getMessage()]);
        }

        return ['ok' => true, 'error' => null, 'email_sent' => $emailSent];
    }

    /**
     * Modifica admin di una richiesta: quantità (es. stock cambiato durante
     * l'attesa del bonifico) e sconti, di riga e sul totale merce. Ricalcola
     * subtotali, imponibile, VAT e totale partendo dai prezzi unitari quotati
     * alla richiesta. Uno sconto non passato resta com'era. Con $renotify invia al cliente le
     * istruzioni di pagamento aggiornate. Solo per richieste 'pending'.
     *
     * @param array<int, mixed> $quantities indice riga snapshot => nuova qty (0 = rimuovi)
     * @param array<int, mixed> $lineDiscounts indice riga snapshot => {type, value}; value vuoto = nessuno sconto
     * @param array{type: string, value: string, label: string}|null $totalDiscount null = invariato
     * @return array{ok: bool, error: string|null, email_sent: bool|null}
     */
    public function adminUpdate(int $orderId, array $quantities, bool $renotify, array $lineDiscounts = [], ?array $totalDiscount = null): array
    {
        $order = $this->orders->find($orderId);
        if ($order === null) {
            return ['ok' => false, 'error' => $this->lang->t('admin.order_not_found'), 'email_sent' => null];
        }
        if (($order['status'] ?? 'pending') !== 'pending') {
            return ['ok' => false, 'error' => $this->lang->t('admin.order_not_pending'), 'email_sent' => null];
        }

        $snapshot = json_decode(is_string($order['cart_snapshot'] ?? null) ? $order['cart_snapshot'] : '[]', true);
        $rawLines = is_array($snapshot) && is_array($snapshot['lines'] ?? null) ? $snapshot['lines'] : [];

        $fail = fn (string $key, array $params = []): array => [
            'ok' => false, 'error' => $this->lang->t($key, $params), 'email_sent' => null,
        ];

        $lines = [];
        $totalItems = 0;
        $totalCents = 0;
        foreach (array_values($rawLines) as $i => $line) {
            if (!is_array($line)) {
                continue;
            }
            $qty = is_numeric($quantities[$i] ?? null) ? max(0, (int) $quantities[$i]) : 0;
            if ($qty < 1) {
                continue;
            }
            $line['qty'] = $qty;
            $posted = is_array($lineDiscounts[$i] ?? null) ? $lineDiscounts[$i] : [
                'type' => $line['discount_type'] ?? 'percent',
                'value' => $line['discount_value'] ?? '',
            ];
            $type = ($posted['type'] ?? '') === 'amount' ? 'amount' : 'percent';
            $raw = is_string($posted['value'] ?? null) ? trim($posted['value']) : '';
            $value = Discount::isBlank($raw) ? 0.0 : Discount::parse($type, $raw);
            $line = $value !== null ? Discount::applyToLine($line, $type, $value) : null;
            if ($line === null) {
                return $fail('discount.error_line', ['row' => $i + 1]);
            }
            $lines[] = $line;
            $totalItems += $qty;
            $totalCents += CartService::cents((string) $line['subtotal']);
        }
        if ($lines === []) {
            return ['ok' => false, 'error' => $this->lang->t('admin.edit_error_empty'), 'email_sent' => null];
        }

        $totalAmount = CartService::money($totalCents);
        $totalDiscount ??= [
            'type' => (string) ($order['discount_type'] ?? 'none'),
            'value' => (string) ($order['discount_value'] ?? ''),
            'label' => (string) ($order['discount_label'] ?? ''),
        ];
        $discountType = in_array($totalDiscount['type'], Discount::TYPES, true) ? $totalDiscount['type'] : 'none';
        $discountValue = $discountType === 'none' ? 0.0 : Discount::parse($discountType, $totalDiscount['value']);
        if ($discountValue === null) {
            return $fail($discountType === 'percent' ? 'proforma.error_discount_percent' : 'proforma.error_discount_amount');
        }
        if (Discount::cents($discountType, $discountValue, $totalCents) > $totalCents) {
            return $fail('proforma.error_discount_too_high');
        }
        $discount = Discount::fields($discountType, $discountValue, $totalCents, $this->cleanString($totalDiscount['label'], Discount::MAX_LABEL));
        // la spedizione segue le nuove quantità: scendere sotto soglia la
        // fa ricomparire (e viceversa)
        $shipping = $this->shipping->amountFor($totalItems);
        $taxable = self::taxableBase($totalAmount, $shipping, $discount['discount_amount']);
        $vatAmount = VatService::vatAmount($taxable, (float) ($order['vat_rate'] ?? 0));
        $totalGross = VatService::grossTotal($taxable, $vatAmount);
        $snapshotJson = (string) json_encode(['lines' => $lines], JSON_UNESCAPED_UNICODE);

        if (!$this->orders->updateTotalsAndSnapshot($orderId, $totalItems, $totalAmount, $shipping, $vatAmount, $totalGross, $snapshotJson, $discount)) {
            return ['ok' => false, 'error' => $this->lang->t('admin.order_not_pending'), 'email_sent' => null];
        }
        $this->logger->info('Richiesta riallineata da admin', ['order_id' => $orderId, 'total_items' => $totalItems]);

        $emailSent = null;
        if ($renotify) {
            $order = $discount + $order;
            $order['total_items'] = $totalItems;
            $order['total_amount'] = $totalAmount;
            $order['shipping_amount'] = $shipping;
            $order['vat_amount'] = $vatAmount;
            $order['total_gross'] = $totalGross;
            $order['lines'] = $lines;
            try {
                $this->mailer->sendCustomerEmail($order, isUpdate: true);
                $emailSent = true;
            } catch (\Throwable $e) {
                $emailSent = false;
                $this->logger->error('Invio email aggiornamento fallito', ['order_id' => $orderId, 'error' => $e->getMessage()]);
            }
        }

        return ['ok' => true, 'error' => null, 'email_sent' => $emailSent];
    }

    /** @return array{ok: bool, error: string|null} */
    public function cancel(int $orderId): array
    {
        $order = $this->orders->find($orderId);
        if ($order === null) {
            return ['ok' => false, 'error' => $this->lang->t('admin.order_not_found')];
        }
        if (($order['status'] ?? 'pending') !== 'pending' || !$this->orders->markCancelled($orderId)) {
            return ['ok' => false, 'error' => $this->lang->t('admin.order_not_pending')];
        }
        $this->transport->cancelFor(TransportDocumentRepository::KIND_ORDER, $orderId);

        return ['ok' => true, 'error' => null];
    }

    /**
     * Imponibile VAT = merce − sconto + spedizione (spesa accessoria alla cessione,
     * art. 12 DPR 633/72 · art. 78 Dir. 2006/112/CE: stessa aliquota dei beni).
     */
    public static function taxableBase(string $netAmount, string $shippingAmount, string $discountAmount = '0.00'): string
    {
        return CartService::money(
            CartService::cents($netAmount) - CartService::cents($discountAmount) + CartService::cents($shippingAmount)
        );
    }

    /**
     * Snapshot completo per order_requests.cart_snapshot. L'offer_price per riga
     * è incluso SOLO qui (visibile esclusivamente lato admin, mai al cliente).
     * `source` distingue i prodotti propri ('custom'), che non vanno ordinati
     * a GoldenSneakers, da quelli del feed.
     *
     * @param array{products: list<array{sku: string, name: string, brand: string, source: string,
     *   image_url: string|null, sizes: list<array{size_eu: string, size_us: string,
     *   quantity_stock: int, price: string, qty: int, row_total: string}>,
     *   product_items: int, product_total: string}>, total_items: int, total_amount: string} $detail
     * @return array{lines: list<array<string, mixed>>}
     */
    private function buildSnapshot(array $detail): array
    {
        $skus = array_map(static fn (array $p): string => $p['sku'], $detail['products']);
        $costs = $this->products->costBySkuSize($skus);
        $barcodes = [];
        foreach ($skus as $sku) {
            foreach ($this->products->sizesForSku($sku) as $size) {
                $barcodes[$sku][$size['size_eu']] = $size['barcode'];
            }
        }

        $lines = [];
        foreach ($detail['products'] as $product) {
            foreach ($product['sizes'] as $size) {
                if ($size['qty'] < 1) {
                    continue;
                }
                $lines[] = [
                    'sku' => $product['sku'],
                    'name' => $product['name'],
                    'brand' => $product['brand'],
                    'source' => $product['source'],
                    'size_eu' => $size['size_eu'],
                    'size_us' => $size['size_us'],
                    'barcode' => $barcodes[$product['sku']][$size['size_eu']] ?? '',
                    'qty' => $size['qty'],
                    'unit_price' => $size['price'],
                    'subtotal' => $size['row_total'],
                    // riservato: solo email/vista admin
                    'offer_price' => $costs[$product['sku']][$size['size_eu']]['offer_price'] ?? null,
                ];
            }
        }

        return ['lines' => $lines];
    }

    private function cleanString(mixed $value, int $maxLength): string
    {
        if (!is_string($value)) {
            return '';
        }

        return mb_substr(trim(strip_tags($value)), 0, $maxLength);
    }
}
