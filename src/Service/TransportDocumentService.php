<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\ManualReceiptRepository;
use App\Repository\OrderRequestRepository;
use App\Repository\TransportDocumentRepository;
use App\Support\Config;
use App\Support\Lang;
use PDO;
use Psr\Log\LoggerInterface;
use Twig\Environment;

/**
 * DDT, documenti di trasporto (/admin/ddt, docs/06).
 *
 * - Un DDT appartiene a una pro-forma manuale o a una richiesta d'ordine e ne
 *   eredita destinatario, merce e lingua: niente dati ricopiati che possano divergere. Suoi sono solo
 *   numero, data, causale e dati del trasporto.
 * - Serie propria DDT-<anno>-<NNNN>, assegnata nella stessa transazione
 *   dell'inserimento; al massimo un DDT emesso per documento.
 * - Si invia da solo, quando decide l'admin, oppure allegato all'email della
 *   pro-forma o della conferma d'ordine.
 * - Il PDF ha i dati del modulo del titolare e quelli dell'art. 1, c. 3, DPR
 *   472/1996: nessun prezzo, e i dati del trasporto non compilati restano righe
 *   da riempire a penna. missing() dice all'admin che cosa manca.
 */
final class TransportDocumentService
{
    public const REASONS = ['sale', 'consignment', 'return', 'other'];
    public const TRANSPORT_BY = ['sender', 'recipient', 'carrier'];
    /** Porto: chi paga il trasporto (franco = mittente, assegnato = destinatario). */
    public const PORTS = ['prepaid', 'collect'];
    /** public/logo.png del repository: un segnaposto, mai da stampare su un documento. */
    public const PLACEHOLDER_LOGO_SHA1 = '0c7b066bffe6161f0053df550328210f6980b820';
    private const MAX_LENGTHS = ['reason_other' => 120, 'appearance' => 60, 'carrier' => 255, 'departure_place' => 255, 'delivery_place' => 255, 'notes' => 500];

    public function __construct(
        private readonly TransportDocumentRepository $documents,
        private readonly ReceiptService $receiptService,
        private readonly Environment $twig,
        private readonly Lang $lang,
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly LoggerInterface $logger,
        private readonly ManualReceiptRepository $receipts,
        private readonly OrderRequestRepository $orders,
        private readonly OrderMailer $mailer,
    ) {
    }

    /**
     * Crea il DDT di un documento con i valori di partenza (vendita, data di
     * oggi). Se il documento ne ha già uno emesso restituisce quello. Usa la
     * transazione aperta dal chiamante, se c'è.
     */
    public function createFor(string $kind, int $sourceId): int
    {
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            // prima il numero: blocca la serie, così due clic non creano due DDT
            $number = $this->documents->nextNumber((int) date('Y'));
            $existing = $this->documents->issuedFor($kind, $sourceId);
            if ($existing !== null) {
                if (!$ownTransaction) {
                    throw new \LogicException('Il documento ha già un DDT emesso');
                }
                $this->pdo->rollBack();

                return $existing['id'];
            }
            $id = $this->documents->insert($number, $kind, $sourceId, self::defaults());
            if ($ownTransaction) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        $this->logger->info('DDT creato', ['id' => $id, 'number' => $number]);

        return $id;
    }

    /**
     * Il documento a cui appartiene un DDT, nella forma che serve a PDF ed
     * email: dati del cliente, `lines` senza costi, `kind`, `reference` (numero
     * da citare) e `url` della sua pagina admin.
     *
     * @return array<string, mixed>|null
     */
    public function source(string $kind, int $id): ?array
    {
        if ($kind === TransportDocumentRepository::KIND_RECEIPT) {
            $receipt = $this->receipts->find($id);

            return $receipt === null ? null : [
                'kind' => $kind, 'reference' => $receipt['receipt_number'], 'url' => '/admin/proforma/' . $id,
            ] + $receipt;
        }
        $order = $this->orders->find($id);

        return $order === null ? null : self::orderSource($order);
    }

    /**
     * @param array<string, mixed> $order riga di order_requests
     * @return array<string, mixed>
     */
    public static function orderSource(array $order): array
    {
        if (!isset($order['lines'])) {
            $snapshot = json_decode(is_string($order['cart_snapshot'] ?? null) ? $order['cart_snapshot'] : '[]', true);
            $order['lines'] = is_array($snapshot) && is_array($snapshot['lines'] ?? null) ? $snapshot['lines'] : [];
        }
        unset($order['cart_snapshot']); // contiene i costi del fornitore
        $id = (int) ($order['id'] ?? 0);

        return [
            'kind' => TransportDocumentRepository::KIND_ORDER, 'reference' => '#' . $id, 'url' => '/admin/richieste/' . $id,
        ] + OrderMailer::stripCosts($order);
    }

    /**
     * Invia al cliente il solo DDT, quando lo decide l'admin.
     *
     * @param array<string, mixed> $ddt
     * @param array<string, mixed> $source da source()
     * @return array{ok: bool, error: string|null}
     */
    public function send(array $ddt, array $source): array
    {
        if ($ddt['status'] !== TransportDocumentRepository::STATUS_ISSUED || ($source['status'] ?? '') === 'cancelled') {
            return ['ok' => false, 'error' => $this->lang->t('ddt.error_send_cancelled')];
        }
        $to = is_string($source['email'] ?? null) ? $source['email'] : '';
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => $this->lang->t('ddt.error_send_no_email')];
        }
        try {
            $this->deliver($ddt, $source);
        } catch (\Throwable $e) {
            $this->logger->error('Invio DDT fallito', ['number' => $ddt['ddt_number'], 'error' => $e->getMessage()]);

            return ['ok' => false, 'error' => $this->lang->t('ddt.error_send_failed', ['error' => $e->getMessage()])];
        }
        $this->documents->markSent($ddt['id'], $to);

        return ['ok' => true, 'error' => null];
    }

    /**
     * Compone e spedisce l'email senza toccare il DB: la usa anche la prova
     * email dell'admin (EmailTestService).
     *
     * @param array<string, mixed> $ddt
     * @param array<string, mixed> $source
     */
    public function deliver(array $ddt, array $source): void
    {
        $this->mailer->sendTransportDocumentEmail($ddt, $source, $this->pdf($ddt, $source));
    }

    /** Il documento è annullato: con lui il suo DDT. */
    public function cancelFor(string $kind, int $sourceId): void
    {
        $ddt = $this->documents->issuedFor($kind, $sourceId);
        if ($ddt !== null) {
            $this->documents->cancel($ddt['id']);
        }
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'doc_date' => date('Y-m-d'), 'reason' => 'sale', 'reason_other' => null, 'transport_by' => null, 'carrier' => null,
            'departure_place' => null, 'delivery_place' => null, 'departure_date' => null,
            'departure_time' => null, 'packages' => null, 'weight_kg' => null, 'appearance' => null,
            'port' => null, 'notes' => null,
        ];
    }

    /**
     * Valida il form di modifica. L'anno della data deve restare quello del
     * numero, altrimenti la serie dell'anno non tornerebbe.
     *
     * @param array<string, mixed> $input corpo POST
     * @param array<string, mixed> $ddt documento in modifica
     * @return array{ok: bool, errors: list<string>, data: array<string, mixed>}
     */
    public function validate(array $input, array $ddt): array
    {
        $data = [];
        foreach (array_keys(self::defaults()) as $field) {
            $value = is_string($input[$field] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $input[$field])) : '';
            $data[$field] = $value === '' ? null : $value;
        }
        $errors = [];
        $year = self::isDate($data['doc_date']) ? substr((string) $data['doc_date'], 0, 4) : null;
        if ($year === null) {
            $errors[] = $this->lang->t('ddt.error_date');
        } elseif (!str_starts_with((string) $ddt['ddt_number'], "DDT-{$year}-")) {
            $errors[] = $this->lang->t('ddt.error_year', ['number' => (string) $ddt['ddt_number']]);
        }
        if (!in_array($data['reason'], self::REASONS, true)) {
            $errors[] = $this->lang->t('ddt.error_reason');
        }
        if ($data['reason'] !== 'other') {
            $data['reason_other'] = null;
        } elseif ($data['reason_other'] === null) {
            $errors[] = $this->lang->t('ddt.error_reason_other');
        }
        if ($data['port'] !== null && !in_array($data['port'], self::PORTS, true)) {
            $data['port'] = null;
        }
        if ($data['packages'] !== null && preg_match('/^[1-9]\d{0,3}$/', $data['packages']) !== 1) {
            $errors[] = $this->lang->t('ddt.error_packages');
        }
        if ($data['weight_kg'] !== null) {
            $data['weight_kg'] = str_replace(',', '.', $data['weight_kg']);
            if (preg_match('/^\d{1,5}(\.\d{1,2})?$/', $data['weight_kg']) !== 1 || (float) $data['weight_kg'] <= 0) {
                $errors[] = $this->lang->t('ddt.error_weight');
            }
        }
        if ($data['transport_by'] !== null && !in_array($data['transport_by'], self::TRANSPORT_BY, true)) {
            $data['transport_by'] = null;
        }
        if ($data['departure_date'] !== null && !self::isDate($data['departure_date'])) {
            $errors[] = $this->lang->t('ddt.error_departure_date');
        } elseif ($data['departure_date'] !== null && $year !== null && $data['departure_date'] < $data['doc_date']) {
            // il DDT si emette prima che la merce parta
            $errors[] = $this->lang->t('ddt.error_departure_before');
        }
        if ($data['departure_time'] !== null && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $data['departure_time']) !== 1) {
            $errors[] = $this->lang->t('ddt.error_departure_time');
        }
        foreach (self::MAX_LENGTHS as $field => $max) {
            if (mb_strlen((string) $data[$field]) > $max) {
                $errors[] = $this->lang->t('proforma.error_too_long', ['field' => $this->lang->t('ddt.field_' . $field), 'max' => $max]);
            }
        }

        return ['ok' => $errors === [], 'errors' => $errors, 'data' => $data];
    }

    /**
     * Dati che la norma o la prassi vogliono sul DDT e che qui mancano: avviso
     * per il solo admin, non blocca nulla (si possono scrivere a penna).
     *
     * @param array<string, mixed> $ddt
     * @param array<string, mixed> $source
     * @return list<string> chiavi `ddt.missing_*`
     */
    public function missing(array $ddt, array $source): array
    {
        $senderVat = LegalPages::stripVatLabel($this->config->str('CONTACT_VAT'));
        $noAddress = trim((string) ($source['address_street'] ?? '')) === '' || trim((string) ($source['address_city'] ?? '')) === '';

        return array_keys(array_filter([
            'sender_vat' => !LegalPages::isItalianVatNumber((string) preg_replace('/\D/', '', $senderVat)),
            'recipient_address' => $noAddress,
            'recipient_vat' => trim((string) ($source['vat_number'] ?? '')) === '',
            'transport_by' => ($ddt['transport_by'] ?? null) === null,
            'carrier' => ($ddt['transport_by'] ?? null) === 'carrier' && ($ddt['carrier'] ?? null) === null,
            'departure_date' => ($ddt['departure_date'] ?? null) === null,
        ]));
    }

    /**
     * Righe del DDT: le righe della pro-forma con lo stesso SKU e la stessa
     * descrizione diventano una sola, con tutte le taglie ("41 ×2, 42 ×1").
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array{sku: string, name: string, qty: int, sizes: string}>
     */
    public static function rows(array $lines): array
    {
        $groups = [];
        foreach ($lines as $line) {
            $sku = (string) ($line['sku'] ?? '');
            $name = (string) ($line['name'] ?? '');
            $key = $sku . "\0" . $name;
            $qty = (int) ($line['qty'] ?? 0);
            $size = (string) ($line['size_eu'] ?? '');
            if ($size === '' && ($line['size_us'] ?? '') !== '') {
                $size = 'US ' . $line['size_us'];
            }
            $groups[$key] ??= ['sku' => $sku, 'name' => $name, 'qty' => 0, 'sizes' => []];
            $groups[$key]['qty'] += $qty;
            if ($size !== '') {
                // il prefisso evita che PHP trasformi "42" in un indice intero
                $groups[$key]['sizes']['s' . $size] = ($groups[$key]['sizes']['s' . $size] ?? 0) + $qty;
            }
        }

        $rows = [];
        foreach ($groups as $group) {
            $sizes = [];
            foreach ($group['sizes'] as $size => $qty) {
                $sizes[] = substr($size, 1) . "\u{00A0}×" . $qty; // la quantità non va a capo da sola
            }
            // una sola taglia per tutta la quantità: la quantità è già nella sua colonna
            if (count($sizes) === 1 && reset($group['sizes']) === $group['qty']) {
                $sizes = [substr((string) array_key_first($group['sizes']), 1)];
            }
            $rows[] = ['sizes' => implode(', ', $sizes)] + $group;
        }

        return $rows;
    }

    /**
     * PDF nella lingua del documento collegato.
     *
     * @param array<string, mixed> $ddt
     * @param array<string, mixed> $receipt da source(), o la pro-forma (con `lines`)
     * @return array{content: string, name: string}
     */
    public function pdf(array $ddt, array $receipt): array
    {
        return [
            'content' => $this->receiptService->pdfFromHtml(
                $this->renderHtml($ddt, $receipt),
                $ddt['ddt_number'] . ' · ' . $this->lang->tIn(ManualReceiptService::localeOf($receipt), 'ddt_doc.page', ['n' => '{PAGE_NUM}', 'total' => '{PAGE_COUNT}']),
            ),
            'name' => $ddt['ddt_number'] . '.pdf',
        ];
    }

    /**
     * HTML del DDT (sorgente del PDF), pubblico anche per i test.
     *
     * @param array<string, mixed> $ddt
     * @param array<string, mixed> $receipt
     */
    public function renderHtml(array $ddt, array $receipt): string
    {
        $locale = ManualReceiptService::localeOf($receipt);
        $lines = is_array($receipt['lines'] ?? null) ? array_values(array_filter($receipt['lines'], is_array(...))) : [];
        $rows = self::rows($lines);
        $senderAddress = $this->config->str('CONTACT_ADDRESS');
        $company = trim((string) ($receipt['company'] ?? ''));
        $contact = trim((string) ($receipt['customer_name'] ?? ''));

        $previous = $this->lang->locale();
        $this->lang->setLocale($locale);
        try {
            $recipientAddress = self::recipientAddress($receipt, $this->lang);

            return $this->twig->render('receipt/ddt.twig', [
                'ddt' => $ddt,
                'cancelled' => ($ddt['status'] ?? '') === TransportDocumentRepository::STATUS_CANCELLED
                    || ($receipt['status'] ?? '') === ManualReceiptRepository::STATUS_CANCELLED,
                'kind' => $receipt['kind'] ?? TransportDocumentRepository::KIND_RECEIPT,
                'reference' => (string) ($receipt['reference'] ?? $receipt['receipt_number'] ?? ''),
                'rows' => $rows,
                'filler' => self::fillerHeight($rows),
                'logo' => self::logo($this->config->rootPath()),
                'total_items' => array_sum(array_column($rows, 'qty')),
                'sender' => [
                    'name' => $this->config->str('CONTACT_COMPANY_NAME', 'SHOES & CLOTHING RESELLING'),
                    'owner' => LegalPages::ownerName($this->config),
                    'rea' => $this->config->str('LEGAL_REA'),
                    'phone' => $this->config->str('CONTACT_PHONE'),
                    'email' => $this->config->str('CONTACT_EMAIL'),
                    'address' => $this->config->str('LEGAL_REGISTERED_OFFICE', $senderAddress),
                    'vat' => LegalPages::stripVatLabel($this->config->str('CONTACT_VAT')),
                ],
                'recipient' => [
                    'name' => $company !== '' ? $company : $contact,
                    'contact' => $company !== '' && $contact !== $company ? $contact : '',
                    'address' => $recipientAddress,
                    'vat' => (string) ($receipt['vat_number'] ?? ''),
                    'phone' => (string) ($receipt['phone'] ?? ''),
                ],
                'reason' => $ddt['reason'] === 'other' ? (string) ($ddt['reason_other'] ?? '') : $this->lang->t('ddt_doc.reason_' . $ddt['reason']),
                // senza vettore non resta una riga da compilare
                'carrier' => $ddt['carrier'] ?? (in_array($ddt['transport_by'] ?? null, ['sender', 'recipient'], true) ? '—' : ''),
                'departure_at' => self::departureAt($ddt),
                'weight' => ($ddt['weight_kg'] ?? null) === null ? '' : self::formatWeight((string) $ddt['weight_kg'], $locale) . ' kg',
                'departure_place' => $ddt['departure_place'] ?? $senderAddress,
                'delivery_place' => $ddt['delivery_place'] ?? self::deliveryAddress($receipt, $this->lang),
            ]);
        } finally {
            $this->lang->setLocale($previous);
        }
    }

    /**
     * "Via Roma 1, 20121 Milano", con il paese se non è l'Italia.
     *
     * @param array<string, mixed> $receipt
     */
    public static function recipientAddress(array $receipt, Lang $lang): string
    {
        $parts = array_filter([
            (string) ($receipt['address_street'] ?? ''),
            trim(($receipt['address_zip'] ?? '') . ' ' . ($receipt['address_city'] ?? '')),
        ]);
        $country = (string) ($receipt['country_code'] ?? 'IT');
        if ($parts !== [] && $country !== 'IT') {
            $parts[] = $lang->t('country.' . $country);
        }

        return implode(', ', $parts);
    }

    /**
     * Dove va la merce se il DDT non dice altro: l'indirizzo del cliente o, se
     * il rivenditore ha chiesto la consegna al suo cliente, il destinatario
     * finale con il suo nome («Spedire a» della richiesta).
     *
     * @param array<string, mixed> $source
     */
    public static function deliveryAddress(array $source, Lang $lang): string
    {
        $ship = ShippingAddress::forOrder($source);
        $address = self::recipientAddress([
            'address_street' => $ship['street'], 'address_zip' => $ship['zip'],
            'address_city' => $ship['city'], 'country_code' => $ship['country'],
        ], $lang);

        return $ship['source'] === 'recipient' ? implode(', ', array_filter([$ship['name'], $address])) : $address;
    }

    /**
     * Logo da stampare: public/logo-documenti.png se c'è (una versione adatta al
     * foglio bianco), altrimenti il logo del sito. Null con il segnaposto.
     */
    public static function logo(string $rootPath): ?string
    {
        foreach (['logo-documenti.png', 'logo.png'] as $file) {
            $path = $rootPath . '/public/' . $file;
            if (is_file($path)) {
                return sha1_file($path) === self::PLACEHOLDER_LOGO_SHA1 ? null : $path;
            }
        }

        return null;
    }

    /**
     * Altezza (px) dello spazio bianco sotto la merce: porta i dati del
     * trasporto in fondo al foglio se le righe stanno in una pagina, altrimenti 0.
     *
     * @param list<array{sku: string, name: string, qty: int, sizes: string}> $rows
     */
    private static function fillerHeight(array $rows): int
    {
        $lines = 0;
        foreach ($rows as $row) {
            // righe di testo stimate per difetto di spazio: meglio un po' di bianco che una pagina in più
            $lines += max(1, (int) ceil(mb_strlen($row['name']) / 40), (int) ceil(mb_strlen($row['sizes']) / 28), (int) ceil(mb_strlen($row['sku']) / 16));
        }

        return max(0, 510 - 20 * $lines);
    }

    /** @param array<string, mixed> $ddt */
    private static function departureAt(array $ddt): string
    {
        $date = $ddt['departure_date'] ?? null;

        return $date === null ? '' : trim(date('d/m/Y', (int) strtotime((string) $date)) . '  ' . ($ddt['departure_time'] ?? ''));
    }

    /** "12.50" → "12,5" (o "12.5" in inglese) */
    private static function formatWeight(string $weight, string $locale): string
    {
        $value = str_contains($weight, '.') ? rtrim(rtrim($weight, '0'), '.') : $weight;

        return $locale === 'en' ? $value : str_replace('.', ',', $value);
    }

    private static function isDate(?string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
