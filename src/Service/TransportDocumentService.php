<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\ManualReceiptRepository;
use App\Repository\TransportDocumentRepository;
use App\Support\Config;
use App\Support\Lang;
use PDO;
use Psr\Log\LoggerInterface;
use Twig\Environment;

/**
 * DDT, documenti di trasporto delle pro-forma manuali (/admin/ddt, docs/06).
 *
 * - Un DDT appartiene sempre a una pro-forma e ne eredita destinatario, merce
 *   e lingua: niente dati ricopiati che possano divergere. Suoi sono solo
 *   numero, data, causale e dati del trasporto.
 * - Serie propria DDT-<anno>-<NNNN>, assegnata nella stessa transazione
 *   dell'inserimento; al massimo un DDT emesso per pro-forma.
 * - Il PDF ricalca il modulo cartaceo del titolare: nessun prezzo, e i dati
 *   del trasporto non compilati restano righe da riempire a penna.
 */
final class TransportDocumentService
{
    public const REASONS = ['return', 'consignment', 'sale'];
    public const TRANSPORT_BY = ['sender', 'recipient', 'carrier'];
    /** Righe del modulo: quelle in più restano vuote, oltre si va a pagina nuova. */
    private const FORM_ROWS = 10;
    private const MAX_LENGTHS = ['carrier' => 255, 'departure_place' => 255, 'delivery_place' => 255, 'notes' => 500];

    public function __construct(
        private readonly TransportDocumentRepository $documents,
        private readonly ReceiptService $receiptService,
        private readonly Environment $twig,
        private readonly Lang $lang,
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Crea il DDT di una pro-forma con i valori di partenza (vendita, data di
     * oggi). Se la pro-forma ne ha già uno emesso restituisce quello. Usa la
     * transazione aperta dal chiamante, se c'è.
     */
    public function createFor(int $receiptId): int
    {
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) {
            $this->pdo->beginTransaction();
        }
        try {
            // prima il numero: blocca la serie, così due clic non creano due DDT
            $number = $this->documents->nextNumber((int) date('Y'));
            $existing = $this->documents->issuedFor($receiptId);
            if ($existing !== null) {
                if (!$ownTransaction) {
                    throw new \LogicException('La pro-forma ha già un DDT emesso');
                }
                $this->pdo->rollBack();

                return $existing['id'];
            }
            $id = $this->documents->insert($number, $receiptId, self::defaults());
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

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'doc_date' => date('Y-m-d'), 'reason' => 'sale', 'transport_by' => null, 'carrier' => null,
            'departure_place' => null, 'delivery_place' => null, 'departure_date' => null,
            'departure_time' => null, 'notes' => null,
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
        if ($data['transport_by'] !== null && !in_array($data['transport_by'], self::TRANSPORT_BY, true)) {
            $data['transport_by'] = null;
        }
        if ($data['departure_date'] !== null && !self::isDate($data['departure_date'])) {
            $errors[] = $this->lang->t('ddt.error_departure_date');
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
     * PDF nella lingua della pro-forma.
     *
     * @param array<string, mixed> $ddt
     * @param array<string, mixed> $receipt pro-forma collegata (con `lines`)
     * @return array{content: string, name: string}
     */
    public function pdf(array $ddt, array $receipt): array
    {
        return [
            'content' => $this->receiptService->pdfFromHtml($this->renderHtml($ddt, $receipt)),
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

        $previous = $this->lang->locale();
        $this->lang->setLocale($locale);
        try {
            $recipientAddress = self::recipientAddress($receipt, $this->lang);

            return $this->twig->render('receipt/ddt.twig', [
                'ddt' => $ddt,
                'cancelled' => ($ddt['status'] ?? '') === TransportDocumentRepository::STATUS_CANCELLED
                    || ($receipt['status'] ?? '') === ManualReceiptRepository::STATUS_CANCELLED,
                'receipt_number' => (string) ($receipt['receipt_number'] ?? ''),
                'rows' => $rows,
                'empty_rows' => max(0, self::FORM_ROWS - count($rows)),
                'total_items' => array_sum(array_column($rows, 'qty')),
                'sender' => [
                    'name' => $this->config->str('CONTACT_COMPANY_NAME', 'SHOES & CLOTHING RESELLING'),
                    'phone' => $this->config->str('CONTACT_PHONE'),
                    'email' => $this->config->str('CONTACT_EMAIL'),
                    'address' => $senderAddress,
                    'vat' => LegalPages::stripVatLabel($this->config->str('CONTACT_VAT')),
                ],
                'recipient' => [
                    'name' => implode(' — ', array_filter([(string) ($receipt['company'] ?? ''), (string) ($receipt['customer_name'] ?? '')])),
                    'address' => $recipientAddress,
                    'vat' => (string) ($receipt['vat_number'] ?? ''),
                    'phone' => (string) ($receipt['phone'] ?? ''),
                ],
                'departure_place' => $ddt['departure_place'] ?? $senderAddress,
                'delivery_place' => $ddt['delivery_place'] ?? $recipientAddress,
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

    private static function isDate(?string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
