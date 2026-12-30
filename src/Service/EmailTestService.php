<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\AccountRequestRepository;
use App\Repository\ManualReceiptRepository;
use App\Repository\NewsletterRepository;
use App\Repository\OrderRequestRepository;
use App\Repository\TransportDocumentRepository;
use App\Repository\UserRepository;
use App\Support\Config;
use App\Support\Lang;
use App\Support\SmtpMailer;
use Psr\Log\LoggerInterface;

/**
 * Prova email (/admin/prova-email, docs/12): anteprima e invio di prova di
 * TUTTE le email della piattaforma, con dati d'esempio o presi da un ordine,
 * una pro-forma, un cliente… veri.
 *
 * - Le email le compongono i mailer veri: SmtpMailer::capture() le trattiene
 *   invece di spedirle. Una prova è quindi sempre uguale all'email reale.
 * - Una prova non cambia nulla: nessun numero di ricevuta assegnato, nessun
 *   token emesso (i link di invito e reset sono finti), nessuno stato
 *   "inviata", nessun avviso segnato come notificato.
 * - Parte SOLO verso l'indirizzo scritto dall'admin, mai al cliente del
 *   record scelto, e senza Reply-To: rispondendo a una prova non si scrive
 *   al cliente.
 * - I costi fornitore dei record veri non entrano mai in una prova (Regola
 *   d'oro n.1: gli indirizzi sono liberi); l'esempio usa costi inventati.
 *
 * Aggiungere un'email: una voce in TYPES, il ramo in compose() e i testi
 * emailtest.type_* in lang/it.php.
 */
final class EmailTestService
{
    private const RECORDS_LIMIT = 50;
    public const MAX_PAIRS = 500;
    private const FAKE_TOKEN = 'anteprima';
    private const FAKE_EMAIL = 'mario.rossi@example.com';

    /**
     * group: raggruppamento nell'elenco; to: chi la riceve davvero;
     * source: da dove si possono prendere dati veri; fields: opzioni
     * d'esempio che cambiano l'email. Le email all'admin sono solo in italiano.
     *
     * @var array<string, array{group: string, to: string, source: string|null, fields: list<string>}>
     */
    private const TYPES = [
        'order_customer' => ['group' => 'orders', 'to' => 'customer', 'source' => 'order', 'fields' => ['name', 'country', 'pairs']],
        'order_updated' => ['group' => 'orders', 'to' => 'customer', 'source' => 'order', 'fields' => ['name', 'country', 'pairs']],
        'order_confirmed' => ['group' => 'orders', 'to' => 'customer', 'source' => 'order', 'fields' => ['name', 'country', 'pairs']],
        'order_admin' => ['group' => 'orders', 'to' => 'admin', 'source' => 'order', 'fields' => ['name', 'country', 'pairs']],
        'proforma' => ['group' => 'orders', 'to' => 'customer', 'source' => 'proforma', 'fields' => ['name', 'country', 'pairs']],
        'ddt' => ['group' => 'orders', 'to' => 'customer', 'source' => 'ddt', 'fields' => ['name', 'country', 'pairs']],
        'account_invite' => ['group' => 'accounts', 'to' => 'customer', 'source' => 'user', 'fields' => ['name']],
        'account_reset' => ['group' => 'accounts', 'to' => 'customer', 'source' => 'user', 'fields' => ['name']],
        'signup_ack' => ['group' => 'accounts', 'to' => 'customer', 'source' => 'signup', 'fields' => ['name', 'country']],
        'signup_admin' => ['group' => 'accounts', 'to' => 'admin', 'source' => 'signup', 'fields' => ['name', 'country']],
        'newsletter_campaign' => ['group' => 'newsletter', 'to' => 'customer', 'source' => 'newsletter', 'fields' => ['name']],
        'newsletter_anno-nuovo' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_natale' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_pasqua' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_estate' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_nuovi-arrivi' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_nuova-stagione' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_selezione' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_di-nuovo-disponibili' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_ultimi-pezzi' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_black-friday' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_orari' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_grazie' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_personalizzato' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'newsletter_invite' => ['group' => 'newsletter', 'to' => 'customer', 'source' => null, 'fields' => ['name']],
        'sync_failed' => ['group' => 'alerts', 'to' => 'admin', 'source' => null, 'fields' => []],
        'sync_restored' => ['group' => 'alerts', 'to' => 'admin', 'source' => null, 'fields' => []],
        'site_down' => ['group' => 'alerts', 'to' => 'admin', 'source' => null, 'fields' => []],
        'site_restored' => ['group' => 'alerts', 'to' => 'admin', 'source' => null, 'fields' => []],
    ];

    public function __construct(
        private readonly OrderMailer $orderMailer,
        private readonly AccountMailer $accountMailer,
        private readonly SyncAlertMailer $syncAlerts,
        private readonly SiteAlertMailer $siteAlerts,
        private readonly NewsletterService $newsletter,
        private readonly ManualReceiptService $manualReceipts,
        private readonly OrderRequestRepository $orders,
        private readonly ManualReceiptRepository $receipts,
        private readonly TransportDocumentRepository $transportDocuments,
        private readonly TransportDocumentService $transport,
        private readonly UserRepository $users,
        private readonly AccountRequestRepository $signups,
        private readonly NewsletterRepository $campaigns,
        private readonly VatService $vat,
        private readonly ShippingService $shipping,
        private readonly SmtpMailer $smtp,
        private readonly Lang $lang,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    // ── Elenco per la pagina ─────────────────────────────────────────

    /**
     * Le email per gruppo. "La tua newsletter" compare solo se ce n'è una.
     *
     * @return array<string, list<array{key: string, to: string, source: string|null, fields: list<string>}>>
     */
    public function groups(): array
    {
        $hasCampaigns = $this->records('newsletter') !== [];
        $groups = [];
        foreach (self::TYPES as $key => $type) {
            if ($key === 'newsletter_campaign' && !$hasCampaigns) {
                continue;
            }
            $groups[$type['group']][] = ['key' => $key, 'to' => $type['to'], 'source' => $type['source'], 'fields' => $type['fields']];
        }

        return $groups;
    }

    /**
     * Ultimi record veri da cui prendere i dati, per ogni sorgente.
     *
     * @return array<string, list<array{id: int, label: string}>>
     */
    public function allRecords(): array
    {
        $all = [];
        foreach (['order', 'proforma', 'ddt', 'user', 'signup', 'newsletter'] as $source) {
            $all[$source] = $this->records($source);
        }

        return $all;
    }

    /** @return list<array{id: int, label: string}> */
    private function records(string $source): array
    {
        $rows = match ($source) {
            'order' => $this->orders->paginate(1, self::RECORDS_LIMIT)['items'],
            'proforma' => $this->receipts->paginate(1, self::RECORDS_LIMIT)['items'],
            'ddt' => $this->transportDocuments->paginate(1, self::RECORDS_LIMIT)['items'],
            'user' => array_slice($this->users->all(), 0, self::RECORDS_LIMIT),
            'signup' => $this->signups->all(null, self::RECORDS_LIMIT),
            'newsletter' => array_slice(array_values(array_filter(
                $this->campaigns->listCampaigns(),
                static fn (array $c): bool => $c['kind'] === NewsletterRepository::KIND_NEWSLETTER,
            )), 0, self::RECORDS_LIMIT),
            default => [],
        };

        return array_map(static function (array $row) use ($source): array {
            $who = trim((string) ($row['company'] ?? '')) !== '' ? (string) $row['company'] : (string) ($row['customer_name'] ?? $row['name'] ?? '');

            return [
                'id' => (int) $row['id'],
                'label' => match ($source) {
                    'order' => '#' . $row['id'] . ' · ' . $who,
                    'proforma' => $row['receipt_number'] . ' · ' . $who,
                    'ddt' => $row['ddt_number'] . ' · ' . $who,
                    'newsletter' => (string) $row['subject_it'],
                    default => $who . ' · ' . $row['email'],
                },
            ];
        }, array_values($rows));
    }

    // ── Composizione ─────────────────────────────────────────────────

    /**
     * L'email com'è davvero, senza spedirla.
     *
     * Opzioni (tutte facoltative): record (id), lingua (it|en; vuoto = quella
     * del record, o italiano), nome, paese, paia.
     *
     * @param array<string, mixed> $input
     * @return array{subject: string, html: string, reply_to: string|null, attachments: list<array{content: string, name: string}>}
     * @throws \InvalidArgumentException email o record inesistente (messaggio per l'admin)
     */
    public function compose(string $type, array $input): array
    {
        if (!isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException($this->lang->t('emailtest.error_type'));
        }
        $locale = in_array($input['lingua'] ?? '', Lang::LOCALES, true) ? (string) $input['lingua'] : null;
        $record = $this->record(self::TYPES[$type]['source'], $input['record'] ?? null);

        if (self::TYPES[$type]['source'] === 'newsletter' && $record === null) {
            // non esiste una newsletter d'esempio "tua": si parte dall'ultima
            $latest = $this->records('newsletter')[0] ?? null;
            $record = $latest !== null ? $this->campaigns->findCampaign($latest['id']) : null;
            if ($record === null) {
                throw new \InvalidArgumentException($this->lang->t('emailtest.error_record'));
            }
        }
        $sample = $this->sampleOptions($input, $locale ?? 'it');
        if ($record !== null && $locale !== null) {
            $record['locale'] = $locale;
        }

        $direct = match (true) {
            $type === 'newsletter_campaign' => $this->newsletter->render($record ?? [], $locale ?? 'it', $sample['name'], null),
            $type === 'newsletter_invite' => $this->newsletter->render(['kind' => NewsletterRepository::KIND_INVITE], $locale ?? 'it', $sample['name'], null),
            str_starts_with($type, 'newsletter_') => $this->newsletter->renderSample(substr($type, strlen('newsletter_')), $locale ?? 'it', $sample['name']),
            $type === 'sync_failed' => $this->syncAlerts->failedMessage($this->lang->tIn('it', 'emailtest.sample_error')),
            $type === 'sync_restored' => $this->syncAlerts->restoredMessage(),
            $type === 'site_down' => $this->siteAlerts->downMessage(self::sampleSite(), [
                'reason' => 'stale', 'stale_minutes' => 30, 'last_ok_at' => date('Y-m-d H:i:s', time() - 3600),
            ]),
            $type === 'site_restored' => $this->siteAlerts->restoredMessage(self::sampleSite()),
            default => null,
        };
        if ($direct !== null) {
            return $direct + ['reply_to' => null, 'attachments' => []];
        }

        $captured = $this->smtp->capture(function () use ($type, $record, $sample): void {
            match ($type) {
                'order_customer' => $this->orderMailer->sendCustomerEmail($this->order($record, $sample, false)),
                'order_updated' => $this->orderMailer->sendCustomerEmail($this->order($record, $sample, false), isUpdate: true),
                'order_confirmed' => $this->orderMailer->sendCustomerConfirmedEmail($this->order($record, $sample, true)),
                'order_admin' => $this->orderMailer->sendAdminEmail($this->order($record, $sample, false), $record === null ? $this->sampleDropship() : null),
                'proforma' => $record !== null
                    ? $this->manualReceipts->deliver($record, $this->transportDocuments->issuedFor(TransportDocumentRepository::KIND_RECEIPT, $record['id']))
                    : $this->manualReceipts->deliver($this->sampleProforma($sample), self::sampleDdt()),
                'ddt' => $record !== null
                    ? $this->transport->deliver($record, array_filter(['locale' => $record['locale'] ?? null]) + ($this->transport->source($record['kind'], $record['source_id']) ?? []))
                    : $this->transport->deliver(self::sampleDdt(), TransportDocumentService::orderSource($this->sampleOrder($sample, true))),
                'account_invite' => $this->accountMailer->sendInvite($record ?? $sample, self::FAKE_TOKEN, UserService::INVITE_TTL_HOURS),
                'account_reset' => $this->accountMailer->sendReset($record ?? $sample, self::FAKE_TOKEN, UserService::RESET_TTL_HOURS),
                'signup_ack' => $this->accountMailer->sendAccountRequestAck($record ?? $this->sampleSignup($sample)),
                'signup_admin' => $this->accountMailer->sendAccountRequestAdmin($record ?? $this->sampleSignup($sample)),
                default => null,
            };
        });
        if ($captured === []) {
            throw new \InvalidArgumentException($this->lang->t('emailtest.error_empty'));
        }

        return [
            'subject' => $captured[0]['subject'],
            'html' => $captured[0]['html'],
            'reply_to' => $captured[0]['reply_to'],
            'attachments' => $captured[0]['attachments'],
        ];
    }

    /**
     * Una prova a UN indirizzo: la pagina chiama questa azione per ogni coppia
     * email/indirizzo, così non c'è un tetto né un'attesa unica lunghissima.
     *
     * @param array<string, mixed> $input opzioni di compose() + email, prefisso ('1' = "[PROVA]" nell'oggetto)
     * @return array{ok: bool, error: string|null}
     */
    public function send(string $type, array $input): array
    {
        $to = is_string($input['email'] ?? null) ? trim($input['email']) : '';
        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => $this->lang->t('emailtest.error_email')];
        }
        try {
            $message = $this->compose($type, $input);
            $prefix = ($input['prefisso'] ?? '') === '1' ? '[PROVA] ' : '';
            $this->smtp->send($to, $prefix . $message['subject'], $message['html'], null, $message['attachments']);
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } catch (\Throwable $e) {
            $this->logger->error('Prova email non inviata', ['type' => $type, 'error' => $e->getMessage()]);

            return ['ok' => false, 'error' => $e->getMessage()];
        }
        $this->logger->info('Prova email inviata', ['type' => $type]);

        return ['ok' => true, 'error' => null];
    }

    /** @return array{ok: bool, error: string|null} */
    public function checkConnection(): array
    {
        try {
            $this->smtp->checkConnection();

            return ['ok' => true, 'error' => null];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    // ── Dati veri ────────────────────────────────────────────────────

    /** @return array<string, mixed>|null null = dati d'esempio */
    private function record(?string $source, mixed $id): ?array
    {
        if ($source === null || !is_scalar($id) || (string) $id === '') {
            return null;
        }
        $id = (int) $id;
        $record = match ($source) {
            'order' => $this->orders->find($id),
            'proforma' => $this->receipts->find($id),
            'ddt' => $this->transportDocuments->find($id),
            'user' => $this->users->find($id),
            'signup' => $this->signups->find($id),
            'newsletter' => $this->campaigns->findCampaign($id),
            default => null,
        };
        if ($record === null) {
            throw new \InvalidArgumentException($this->lang->t('emailtest.error_record'));
        }

        return $record;
    }

    /**
     * Ordine vero (righe dallo snapshot, senza costi fornitore) o d'esempio.
     *
     * @param array<string, mixed>|null $record
     * @param array{name: string, email: string, locale: string, country: string, pairs: int} $sample
     * @return array<string, mixed>
     */
    private function order(?array $record, array $sample, bool $confirmed): array
    {
        if ($record === null) {
            return $this->sampleOrder($sample, $confirmed);
        }
        $snapshot = json_decode(is_string($record['cart_snapshot'] ?? null) ? $record['cart_snapshot'] : '[]', true);
        $record['lines'] = is_array($snapshot) && is_array($snapshot['lines'] ?? null) ? $snapshot['lines'] : [];

        return OrderMailer::stripCosts($record);
    }

    // ── Dati d'esempio ───────────────────────────────────────────────

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, email: string, locale: string, country: string, pairs: int}
     */
    private function sampleOptions(array $input, string $locale): array
    {
        $name = is_string($input['nome'] ?? null) ? mb_substr(trim($input['nome']), 0, 128) : '';
        $country = is_string($input['paese'] ?? null) ? strtoupper($input['paese']) : '';
        $pairs = is_numeric($input['paia'] ?? null) ? (int) $input['paia'] : 10;

        return [
            'name' => $name !== '' ? $name : $this->lang->tIn($locale, 'newsletter_email.sample_name'),
            'email' => self::FAKE_EMAIL,
            'locale' => $locale,
            'country' => $this->vat->isValidCountry($country) ? $country : 'IT',
            'pairs' => max(1, min(self::MAX_PAIRS, $pairs)),
        ];
    }

    /**
     * @param array{name: string, email: string, locale: string, country: string, pairs: int} $sample
     * @return array<string, mixed>
     */
    private function sampleCustomer(array $sample): array
    {
        return [
            'company' => 'Sneaker Store Example',
            'email' => $sample['email'],
            'phone' => '+39 000 0000000',
            'address_street' => 'Via di Esempio 1',
            'address_city' => 'Milano',
            'address_zip' => '20100',
            'locale' => $sample['locale'],
        ];
    }

    /**
     * Righe inventate, con prezzi e costi inventati: nessun dato del feed.
     *
     * @return list<array<string, mixed>>
     */
    private static function sampleLines(int $pairs): array
    {
        $products = [
            ['PROVA-001', 'Sneaker di esempio Low Bianca', '42', '8.5', 8900, 7600],
            ['PROVA-001', 'Sneaker di esempio Low Bianca', '43', '9.5', 8900, 7600],
            ['PROVA-002', 'Sneaker di esempio High Nera', '41', '8', 12450, 10500],
        ];
        $lines = [];
        foreach ($products as $i => [$sku, $name, $eu, $us, $price, $cost]) {
            $qty = intdiv($pairs, 3) + ($i < $pairs % 3 ? 1 : 0);
            if ($qty > 0) {
                $lines[] = [
                    'sku' => $sku, 'name' => $name, 'brand' => 'Esempio', 'source' => 'feed',
                    'size_eu' => $eu, 'size_us' => $us, 'barcode' => '000000000000' . ($i + 1), 'qty' => $qty,
                    'unit_price' => CartService::money($price),
                    'subtotal' => CartService::money($price * $qty),
                    'offer_price' => CartService::money($cost),
                ];
            }
        }

        return $lines;
    }

    /**
     * Stessi calcoli della richiesta vera: spedizione, IVA per paese, totale.
     *
     * @param array{name: string, email: string, locale: string, country: string, pairs: int} $sample
     * @return array<string, mixed>
     */
    private function sampleOrder(array $sample, bool $confirmed): array
    {
        $lines = self::sampleLines($sample['pairs']);
        $total = CartService::money(array_sum(array_map(static fn (array $l): int => CartService::cents((string) $l['subtotal']), $lines)));
        $shipping = $this->shipping->amountFor($sample['pairs']);
        $vat = $this->vat->resolve($sample['country'], '00000000000');
        $taxable = OrderService::taxableBase($total, $shipping);
        $vatAmount = VatService::vatAmount($taxable, $vat['rate']);

        return $this->sampleCustomer($sample) + [
            'id' => 0,
            'created_at' => date('Y-m-d H:i:s'),
            'status' => $confirmed ? 'confirmed' : 'pending',
            'confirmed_at' => $confirmed ? date('Y-m-d H:i:s') : null,
            'receipt_number' => $confirmed ? self::sampleNumber() : null,
            'customer_name' => $sample['name'],
            'notes' => '',
            'country_code' => $vat['country_code'],
            'vat_number' => $vat['vat_number'],
            'vat_scheme' => $vat['scheme'],
            'vat_rate' => number_format($vat['rate'], 2, '.', ''),
            'vat_amount' => $vatAmount,
            'total_gross' => VatService::grossTotal($taxable, $vatAmount),
            'total_items' => $sample['pairs'],
            'total_amount' => $total,
            'shipping_amount' => $shipping,
            'ship_to' => 'reseller',
            'client_provides_label' => 0,
            'lines' => $lines,
        ];
    }

    /**
     * Passa dalla validazione vera delle pro-forma, che calcola i totali.
     *
     * @param array{name: string, email: string, locale: string, country: string, pairs: int} $sample
     * @return array<string, mixed>
     */
    private function sampleProforma(array $sample): array
    {
        $lines = array_map(static fn (array $l): array => ['qty' => (string) $l['qty']] + $l, self::sampleLines($sample['pairs']));
        $result = $this->manualReceipts->validate($this->sampleCustomer($sample) + [
            'customer_name' => $sample['name'],
            'country' => $sample['country'],
            'vat_number' => '00000000000',
            'shipping' => $this->shipping->amountFor($sample['pairs']),
            'show_bank' => '1',
            'lines' => $lines,
        ]);
        if ($result['data'] === null) {
            throw new \LogicException('Pro-forma d\'esempio non valida: ' . implode(' ', $result['errors']));
        }

        return [
            'id' => 0,
            'receipt_number' => self::sampleNumber(),
            'created_at' => date('Y-m-d H:i:s'),
            'status' => ManualReceiptRepository::STATUS_ISSUED,
            'lines' => json_decode((string) $result['data']['lines_json'], true),
        ] + $result['data'];
    }

    /**
     * @param array{name: string, email: string, locale: string, country: string, pairs: int} $sample
     * @return array<string, mixed>
     */
    private function sampleSignup(array $sample): array
    {
        return $this->sampleCustomer($sample) + [
            'id' => 0,
            'name' => $sample['name'],
            'country_code' => $sample['country'],
            'vat_number' => (string) VatService::normalizeVatNumber('00000000000', $sample['country']),
            'notes' => '',
            'ip_address' => '192.0.2.1',
        ];
    }

    /** DDT fuori serie, come sampleNumber(). @return array<string, mixed> */
    private static function sampleDdt(): array
    {
        return [
            'id' => 0,
            'ddt_number' => 'DDT-' . date('Y') . '-0000',
            'status' => TransportDocumentRepository::STATUS_ISSUED,
        ] + TransportDocumentService::defaults();
    }

    /** Riquadro dell'ordine automatico, solo se la funzione è accesa. @return array<string, mixed>|null */
    private function sampleDropship(): ?array
    {
        return $this->config->bool('AUTO_DROPSHIP_ON_REQUEST', false) ? [
            'ok' => true, 'skipped' => false, 'dropship_id' => 0, 'vendor_order_id' => null,
            'total_amount' => null, 'shipping_cost' => null, 'message' => null, 'simulated' => true,
        ] : null;
    }

    /** @return array{id: int, name: string} */
    private static function sampleSite(): array
    {
        return ['id' => 0, 'name' => 'sito-di-esempio.it'];
    }

    /** Fuori serie: la numerazione vera parte da 0001. */
    private static function sampleNumber(): string
    {
        return 'PF-' . date('Y') . '-0000';
    }
}
