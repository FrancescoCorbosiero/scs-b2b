<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\DropshipOrderRepository;
use App\Repository\MarginRuleRepository;
use App\Repository\OrderRequestRepository;
use App\Repository\PriceFloorRepository;
use App\Repository\ProductRepository;
use App\Repository\SettingsRepository;
use App\Repository\SyncLogRepository;
use App\Repository\TransportDocumentRepository;
use App\Repository\VatRateRepository;
use App\Service\AuthService;
use App\Service\Discount;
use App\Service\DropshipOrderService;
use App\Service\FeedSyncService;
use App\Service\LegalPages;
use App\Service\OrderMailer;
use App\Service\OrderService;
use App\Service\MarginPreview;
use App\Service\PricingService;
use App\Service\ReceiptService;
use App\Service\ShippingAddress;
use App\Service\ShippingService;
use App\Service\SyncHealth;
use App\Service\SizeCategory;
use App\Support\ClientIp;
use App\Support\Http;
use App\Support\Lang;
use App\Support\Session;
use App\Support\TwigExtension;
use App\Support\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class AdminController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly AuthService $auth,
        private readonly ClientIp $clientIp,
        private readonly Lang $lang,
        private readonly OrderRequestRepository $orders,
        private readonly SyncLogRepository $syncLogs,
        private readonly ProductRepository $products,
        private readonly FeedSyncService $feedSync,
        private readonly DropshipOrderRepository $dropshipOrders,
        private readonly DropshipOrderService $dropship,
        private readonly MarginRuleRepository $marginRules,
        private readonly SettingsRepository $settings,
        private readonly PriceFloorRepository $priceFloors,
        private readonly VatRateRepository $vatRates,
        private readonly ReceiptService $receipts,
        private readonly OrderService $orderService,
        private readonly ShippingService $shipping,
        private readonly SyncHealth $syncHealth,
        private readonly MarginPreview $marginPreview,
        private readonly LegalPages $legal,
        private readonly TransportDocumentRepository $transportDocuments,
    ) {
    }

    // ── Login ────────────────────────────────────────────────────────

    public function loginForm(Request $request, Response $response): Response
    {
        if ($this->session->isAdminAuthed()) {
            return Http::redirect($response, '/admin');
        }

        return $this->view->render($response, 'admin/login.twig');
    }

    public function loginSubmit(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';

        if ($this->auth->attempt(AuthService::SCOPE_ADMIN, $password, $this->clientIp->resolve())) {
            return Http::redirect($response, '/admin');
        }
        $this->session->flash('error', $this->lang->t('login.failed'));

        return Http::redirect($response, '/admin/login');
    }

    public function logout(Request $request, Response $response): Response
    {
        $this->session->logout(AuthService::SCOPE_ADMIN);

        return Http::redirect($response, '/admin/login');
    }

    // ── Dashboard ────────────────────────────────────────────────────

    public function dashboard(Request $request, Response $response): Response
    {
        $recentOrders = $this->orders->paginate(1, 5);

        return $this->view->render($response, 'admin/dashboard.twig', [
            'orders_total' => $this->orders->countAll(),
            'orders_by_status' => $this->orders->countByStatus(),
            'recent_orders' => $recentOrders['items'],
            'last_sync' => $this->syncLogs->latest(),
            'sync_health' => $this->syncHealth->report(),
            'summary' => $this->orders->dashboardSummary(date('Y-m-01 00:00:00')),
            'legal_missing' => $this->legal->missing(),
        ]);
    }

    // ── Richieste d'ordine ───────────────────────────────────────────

    public function orders(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $page = max(1, (int) ($query['page'] ?? 1));
        $status = is_string($query['stato'] ?? null) ? $query['stato'] : '';
        $status = in_array($status, OrderRequestRepository::STATUSES, true) ? $status : null;
        $perPage = 20;
        $search = mb_substr(trim(is_string($query['q'] ?? null) ? $query['q'] : ''), 0, 100);
        $period = is_string($query['periodo'] ?? null) ? $query['periodo'] : '';
        $since = match ($period) {
            '7' => date('Y-m-d 00:00:00', strtotime('-6 days')),
            '30' => date('Y-m-d 00:00:00', strtotime('-29 days')),
            'mese' => date('Y-m-01 00:00:00'),
            'anno' => date('Y-01-01 00:00:00'),
            default => null,
        };
        if ($since === null) {
            $period = '';
        }
        $result = $this->orders->paginate($page, $perPage, $status, $search, $since);

        return $this->view->render($response, 'admin/orders.twig', [
            'orders' => $result['items'],
            'total' => $result['total'],
            'page' => $page,
            'total_pages' => max(1, (int) ceil($result['total'] / $perPage)),
            'status_filter' => $status,
            'search' => $search,
            'period' => $period,
            'orders_by_status' => $this->orders->countByStatus(),
        ]);
    }

    /**
     * Conferma (pagamento ricevuto): numero ricevuta + email al cliente con PDF.
     *
     * @param array<string, string> $args
     */
    public function orderConfirm(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);
        $result = $this->orderService->confirm($id, ($body['with_ddt'] ?? '') === '1');
        if (!$result['ok']) {
            $this->session->flash('error', (string) $result['error']);
        } elseif ($result['email_sent']) {
            $this->session->flash('success', $this->lang->t('admin.order_confirmed'));
        } else {
            $this->session->flash('error', $this->lang->t('admin.order_confirmed_email_failed'));
        }

        return Http::redirect($response, '/admin/richieste/' . $id);
    }

    /**
     * Modifica di una richiesta in attesa: quantità (0 = rimuovi riga) e
     * sconti, di riga e sul totale merce.
     *
     * @param array<string, string> $args
     */
    public function orderEdit(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->find((int) ($args['id'] ?? 0));
        if ($order === null) {
            $this->session->flash('error', $this->lang->t('admin.order_not_found'));

            return Http::redirect($response, '/admin/richieste');
        }
        if (($order['status'] ?? 'pending') !== 'pending') {
            $this->session->flash('error', $this->lang->t('admin.order_not_pending'));

            return Http::redirect($response, '/admin/richieste/' . (int) $order['id']);
        }

        return $this->renderOrderEdit($response, $order);
    }

    /**
     * Form di modifica; dopo un errore riprende i valori appena scritti.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed>|null $posted corpo POST rifiutato
     */
    private function renderOrderEdit(Response $response, array $order, ?array $posted = null, ?string $error = null): Response
    {
        $snapshot = json_decode(is_string($order['cart_snapshot'] ?? null) ? $order['cart_snapshot'] : '[]', true);
        $lines = is_array($snapshot) && is_array($snapshot['lines'] ?? null) ? array_values($snapshot['lines']) : [];

        // stock corrente per taglia, mostrato accanto a ogni riga
        $stock = [];
        foreach ($lines as $line) {
            $sku = is_array($line) ? (string) ($line['sku'] ?? '') : '';
            if ($sku !== '' && !isset($stock[$sku])) {
                foreach ($this->products->sizesForSku($sku) as $size) {
                    $stock[$sku][$size['size_eu']] = $size['quantity'];
                }
            }
        }

        // valori del form: salvati, oppure quelli appena scritti e rifiutati
        $text = static fn (mixed $value): string => is_scalar($value) ? (string) $value : '';
        $rows = [];
        foreach ($lines as $i => $line) {
            $sent = is_array($posted['line_discount'][$i] ?? null) ? $posted['line_discount'][$i] : null;
            $rows[] = [
                'list_price' => Discount::listPrice($line),
                'cost' => is_numeric($line['offer_price'] ?? null) ? (string) $line['offer_price'] : null,
                'qty' => $text($posted['qty'][$i] ?? $line['qty'] ?? 0),
                'type' => $text($sent['type'] ?? $line['discount_type'] ?? '') === 'amount' ? 'amount' : 'percent',
                'value' => $sent !== null
                    ? $text($sent['value'] ?? '')
                    : (isset($line['discount_value']) ? TwigExtension::formatRate($line['discount_value']) : ''),
            ];
        }
        $savedType = (string) ($order['discount_type'] ?? 'none');

        return $this->view->render($error !== null ? $response->withStatus(422) : $response, 'admin/order_edit.twig', [
            'order' => $order,
            'lines' => $lines,
            'rows' => $rows,
            'discount' => [
                'type' => $text($posted['discount_type'] ?? $savedType),
                'value' => $text($posted['discount_value'] ?? ($savedType === 'none' ? '' : TwigExtension::formatRate($order['discount_value']))),
                'label' => $text($posted['discount_label'] ?? $order['discount_label'] ?? ''),
            ],
            'renotify' => $posted === null || ($posted['renotify'] ?? '') === '1',
            'error' => $error,
            'stock' => $stock,
            'shipping' => $this->shipping->quote((int) ($order['total_items'] ?? 0)),
        ]);
    }

    /** @param array<string, string> $args */
    public function orderEditSave(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);
        $quantities = is_array($body['qty'] ?? null) ? $body['qty'] : [];
        $renotify = ($body['renotify'] ?? '') === '1';

        $field = static fn (string $key): string => is_string($body[$key] ?? null) ? $body[$key] : '';

        $result = $this->orderService->adminUpdate(
            $id,
            $quantities,
            $renotify,
            is_array($body['line_discount'] ?? null) ? $body['line_discount'] : [],
            isset($body['discount_type'])
                ? ['type' => $field('discount_type'), 'value' => $field('discount_value'), 'label' => $field('discount_label')]
                : null,
        );
        if (!$result['ok']) {
            $order = $this->orders->find($id);
            if ($order !== null && ($order['status'] ?? 'pending') === 'pending') {
                return $this->renderOrderEdit($response, $order, $body, (string) $result['error']);
            }
            $this->session->flash('error', (string) $result['error']);

            return Http::redirect($response, '/admin/richieste/' . $id . '/modifica');
        }
        if ($result['email_sent'] === false) {
            $this->session->flash('error', $this->lang->t('admin.edit_saved_email_failed'));
        } else {
            $this->session->flash('success', $this->lang->t(
                $result['email_sent'] === true ? 'admin.edit_saved_notified' : 'admin.edit_saved'
            ));
        }

        return Http::redirect($response, '/admin/richieste/' . $id);
    }

    /** @param array<string, string> $args */
    public function orderCancel(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $result = $this->orderService->cancel($id);
        if (!$result['ok']) {
            $this->session->flash('error', (string) $result['error']);
        } else {
            $this->session->flash('success', $this->lang->t('admin.order_cancelled'));
        }

        return Http::redirect($response, '/admin/richieste/' . $id);
    }

    /** @param array<string, string> $args */
    public function orderDetail(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->find((int) ($args['id'] ?? 0));
        if ($order === null) {
            $this->session->flash('error', $this->lang->t('admin.order_not_found'));

            return Http::redirect($response, '/admin/richieste');
        }
        $snapshot = json_decode(is_string($order['cart_snapshot'] ?? null) ? $order['cart_snapshot'] : '[]', true);
        $lines = is_array($snapshot) && is_array($snapshot['lines'] ?? null) ? $snapshot['lines'] : [];

        // margine: totale netto di listino - costo fornitore (solo vista admin)
        $totalCost = 0.0;
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            $cost = $line['offer_price'] ?? null;
            if (is_numeric($cost)) {
                $totalCost += (float) $cost * (int) ($line['qty'] ?? 0);
            }
        }

        return $this->view->render($response, 'admin/order_detail.twig', [
            'order' => $order,
            'ship' => ShippingAddress::forOrder($order),
            'documents' => $this->transportDocuments->forSource(TransportDocumentRepository::KIND_ORDER, (int) $order['id']),
            'lines' => $lines,
            'total_cost' => number_format($totalCost, 2, '.', ''),
            'margin' => number_format((float) ($order['total_amount'] ?? 0) - (float) ($order['discount_amount'] ?? 0) - $totalCost, 2, '.', ''),
            'dropship_enabled' => $this->dropship->isEnabled(),
            'dropship_is_simulation' => $this->dropship->isSimulation(),
            'dropship_orders' => $this->dropship->isEnabled()
                ? $this->dropshipOrders->findByOrderRequest((int) $order['id'])
                : [],
        ]);
    }

    // ── Sync feed ────────────────────────────────────────────────────

    public function syncLogs(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'admin/sync.twig', [
            'logs' => $this->syncLogs->recent(30),
            'sync_health' => $this->syncHealth->report(),
        ]);
    }

    public function syncRun(Request $request, Response $response): Response
    {
        set_time_limit(300);
        $result = $this->feedSync->run();
        if ($result['status'] === 'ok') {
            $this->session->flash('success', $this->lang->t('admin.sync_ok', [
                'read' => $result['rows_read'],
                'created' => $result['products_created'],
                'updated' => $result['products_updated'],
                'deactivated' => $result['products_deactivated'],
            ]));
        } else {
            $this->session->flash('error', $this->lang->t('admin.sync_failed', ['error' => (string) $result['message']]));
        }

        return Http::redirect($response, '/admin/sync');
    }

    // ── Gestione margini (regole, default, aliquote VAT) ─────────────

    public function margins(Request $request, Response $response): Response
    {
        $rules = [];
        foreach ($this->marginRules->all() as $rule) {
            $rule['matching_products'] = $this->marginRules->matchingProductsCount($rule['match_type'], $rule['match_value']);
            $rules[] = $rule;
        }
        $floors = $this->priceFloors->all();
        $query = $request->getQueryParams();
        $previewSku = mb_substr(trim(is_string($query['anteprima'] ?? null) ? $query['anteprima'] : ''), 0, 64);
        $preview = $previewSku !== '' ? $this->marginPreview->forSku($previewSku) : null;

        return $this->view->render($response, 'admin/margins.twig', [
            'preview_sku' => $previewSku,
            'preview' => $preview,
            'rules' => $rules,
            'size_categories' => SizeCategory::ALL,
            'default_margin_type' => $this->settings->get('default_margin_type', 'percent'),
            'default_margin_value' => $this->settings->get('default_margin_value', '30'),
            // valori "di fabbrica": alimentano i bottoni Ripristina lato client
            'factory_margin' => SettingsRepository::FACTORY_DEFAULT_MARGIN,
            'price_floors' => $floors,
            'floor_counts' => $this->priceFloors->matchingCounts($floors),
            'standard_vat_rates' => VatRateRepository::STANDARD_RATES,
            'vat_rates' => $this->vatRates->all(),
            'brands' => $this->products->activeBrands(),
        ]);
    }

    public function marginRuleCreate(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $matchType = is_string($body['match_type'] ?? null) ? $body['match_type'] : '';
        $matchValue = is_string($body['match_value'] ?? null) ? trim(mb_substr($body['match_value'], 0, 255)) : '';
        $marginType = is_string($body['margin_type'] ?? null) ? $body['margin_type'] : '';
        $marginValue = $body['margin_value'] ?? null;
        $priority = is_numeric($body['priority'] ?? null) ? (int) $body['priority'] : 100;

        // il prezzo fisso è un prezzo di vendita: mai negativo (il margine sì)
        $minValue = $marginType === 'fixed_price' ? 0 : -100;

        if (!in_array($matchType, MarginRuleRepository::MATCH_TYPES, true)
            || $matchValue === ''
            || ($matchType === 'sku' && MarginRuleRepository::skuTokens($matchValue) === [])
            || ($matchType === 'size_category' && !in_array(mb_strtolower($matchValue), SizeCategory::ALL, true))
            || !in_array($marginType, PricingService::MARGIN_TYPES, true)
            || !is_numeric($marginValue)
            || (float) $marginValue < $minValue || (float) $marginValue > 10000) {
            $this->session->flash('error', $this->lang->t('margins.error_invalid'));

            return Http::redirect($response, '/admin/margini');
        }
        if ($matchType === 'size_category') {
            $matchValue = mb_strtolower($matchValue);
        }

        $this->marginRules->insert($priority, $matchType, $matchValue, $marginType, (float) $marginValue);
        $this->session->flash('success', $this->lang->t('margins.rule_saved'));

        return $this->repriceAndRedirect($response);
    }

    /** @param array<string, string> $args */
    public function marginRuleToggle(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $active = ($body['active'] ?? '') === '1';
        if (!$this->marginRules->setActive((int) ($args['id'] ?? 0), $active)) {
            $this->session->flash('error', $this->lang->t('admin.order_not_found'));

            return Http::redirect($response, '/admin/margini');
        }
        $this->session->flash('success', $this->lang->t('margins.rule_saved'));

        return $this->repriceAndRedirect($response);
    }

    /** @param array<string, string> $args */
    public function marginRuleDelete(Request $request, Response $response, array $args): Response
    {
        if (!$this->marginRules->delete((int) ($args['id'] ?? 0))) {
            $this->session->flash('error', $this->lang->t('admin.order_not_found'));

            return Http::redirect($response, '/admin/margini');
        }
        $this->session->flash('success', $this->lang->t('margins.rule_deleted'));

        return $this->repriceAndRedirect($response);
    }

    public function marginDefaultSave(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $type = is_string($body['margin_type'] ?? null) ? $body['margin_type'] : '';
        $value = $body['margin_value'] ?? null;

        // niente prezzo fisso come default: si applicherebbe a tutto il catalogo
        if (!in_array($type, PricingService::DEFAULT_MARGIN_TYPES, true)
            || !is_numeric($value)
            || (float) $value < -100 || (float) $value > 10000) {
            $this->session->flash('error', $this->lang->t('margins.error_invalid'));

            return Http::redirect($response, '/admin/margini');
        }

        $this->settings->set('default_margin_type', $type);
        $this->settings->set('default_margin_value', number_format((float) $value, 2, '.', ''));
        $this->session->flash('success', $this->lang->t('margins.default_saved'));

        return $this->repriceAndRedirect($response);
    }

    /** Nuovo prezzo minimo di listino: le condizioni compilate valgono tutte insieme. */
    public function priceFloorCreate(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $text = static fn (string $key): string => is_string($body[$key] ?? null) ? trim($body[$key]) : '';
        $price = $body['min_price'] ?? null;
        $category = $text('size_category');
        $skus = $text('skus');

        if (!is_numeric($price) || (float) $price <= 0 || (float) $price > 10000
            || mb_strlen($text('brand')) > 128 || mb_strlen($text('name_contains')) > 255 || mb_strlen($skus) > 255
            || ($category !== '' && !in_array($category, SizeCategory::ALL, true))) {
            $this->session->flash('error', $this->lang->t('margins.error_invalid'));

            return Http::redirect($response, '/admin/margini#minimi');
        }
        // senza condizioni varrebbe su tutto il catalogo
        if ($text('brand') === '' && $text('name_contains') === '' && $category === ''
            && trim($skus, "*, \t") === '') {
            $this->session->flash('error', $this->lang->t('margins.floor_error_empty'));

            return Http::redirect($response, '/admin/margini#minimi');
        }

        $this->priceFloors->insert((float) $price, $text('brand'), $text('name_contains'), $skus, $category);
        $this->session->flash('success', $this->lang->t('margins.floor_saved'));

        return $this->repriceAndRedirect($response);
    }

    /** @param array<string, string> $args */
    public function priceFloorToggle(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        if (!$this->priceFloors->setActive((int) ($args['id'] ?? 0), ($body['active'] ?? '') === '1')) {
            return Http::redirect($response, '/admin/margini#minimi');
        }
        $this->session->flash('success', $this->lang->t('margins.floor_saved'));

        return $this->repriceAndRedirect($response);
    }

    /** @param array<string, string> $args */
    public function priceFloorDelete(Request $request, Response $response, array $args): Response
    {
        if (!$this->priceFloors->delete((int) ($args['id'] ?? 0))) {
            return Http::redirect($response, '/admin/margini#minimi');
        }
        $this->session->flash('success', $this->lang->t('margins.floor_deleted'));

        return $this->repriceAndRedirect($response);
    }

    /**
     * Tutte le aliquote in un colpo solo: rates[CC] => valore. Si salvano
     * solo quelle cambiate; con un valore non valido non si salva nulla.
     */
    public function vatRatesSaveAll(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $posted = is_array($body['rates'] ?? null) ? $body['rates'] : [];
        $current = [];
        foreach ($this->vatRates->all() as $row) {
            $current[(string) $row['country_code']] = (float) $row['vat_rate'];
        }
        $changes = [];
        foreach ($posted as $country => $rate) {
            $country = strtoupper(trim((string) $country));
            if (!array_key_exists($country, $current)) {
                continue;
            }
            if (!is_numeric($rate) || (float) $rate < 0 || (float) $rate > 100) {
                $this->session->flash('error', $this->lang->t('margins.vat_invalid_country', ['country' => $country]));

                return Http::redirect($response, '/admin/margini');
            }
            if (abs((float) $rate - $current[$country]) >= 0.005) {
                $changes[$country] = (float) $rate;
            }
        }
        foreach ($changes as $country => $rate) {
            $this->vatRates->updateRate($country, $rate);
        }
        // le aliquote toccano solo il VAT a fine ordine: nessun reprice necessario
        $this->session->flash('success', $changes === []
            ? $this->lang->t('margins.vat_unchanged')
            : $this->lang->t('margins.vat_saved_all', ['n' => count($changes), 'countries' => implode(', ', array_keys($changes))]));

        return Http::redirect($response, '/admin/margini');
    }

    // ── Azzera / Ripristina (componenti UX di /admin/margini) ────────

    /** Elimina tutte le regole: resta il solo margine di default. */
    public function marginRulesClear(Request $request, Response $response): Response
    {
        $deleted = $this->marginRules->deleteAll();
        $this->session->flash('success', $this->lang->t('margins.rules_cleared', ['n' => $deleted]));

        return $this->repriceAndRedirect($response);
    }

    /** Rimette le regole di partenza indicate dal titolare (migrazione 0006). */
    public function marginRulesRestore(Request $request, Response $response): Response
    {
        $restored = $this->marginRules->restoreStartingRules();
        $this->session->flash('success', $this->lang->t('margins.rules_restored', ['n' => $restored]));

        return $this->repriceAndRedirect($response);
    }

    /** Margine di default ai valori di fabbrica (5%). */
    public function marginDefaultRestore(Request $request, Response $response): Response
    {
        $this->settings->set('default_margin_type', SettingsRepository::FACTORY_DEFAULT_MARGIN['type']);
        $this->settings->set('default_margin_value', SettingsRepository::FACTORY_DEFAULT_MARGIN['value']);
        $this->session->flash('success', $this->lang->t('margins.default_restored'));

        return $this->repriceAndRedirect($response);
    }

    /** Tutte le aliquote VAT a 0 (nessun reprice: il VAT non tocca il listino). */
    public function vatRatesClear(Request $request, Response $response): Response
    {
        $changed = $this->vatRates->zeroAllRates();
        $this->session->flash('success', $this->lang->t('margins.vat_cleared', ['n' => $changed]));

        return Http::redirect($response, '/admin/margini');
    }

    /** Tutte le aliquote VAT ai valori standard di legge. */
    public function vatRatesRestore(Request $request, Response $response): Response
    {
        $changed = $this->vatRates->restoreStandardRates();
        $this->session->flash('success', $this->lang->t('margins.vat_restored', ['n' => $changed]));

        return Http::redirect($response, '/admin/margini');
    }

    /** Ricalcola i prezzi con le regole aggiornate e torna a /admin/margini. */
    private function repriceAndRedirect(Response $response): Response
    {
        set_time_limit(300);
        $result = $this->feedSync->run(repriceOnly: true);
        if ($result['status'] === 'ok') {
            $this->session->flash('success', $this->lang->t('margins.repriced', ['n' => $result['rows_read']]));
        } else {
            $this->session->flash('error', $this->lang->t('admin.sync_failed', ['error' => (string) $result['message']]));
        }

        return Http::redirect($response, '/admin/margini');
    }

    // ── Ricevuta pro-forma (PDF rigenerato dallo snapshot) ───────────

    /** @param array<string, string> $args */
    public function receiptPdf(Request $request, Response $response, array $args): Response
    {
        $order = $this->orders->find((int) ($args['id'] ?? 0));
        if ($order === null) {
            $this->session->flash('error', $this->lang->t('admin.order_not_found'));

            return Http::redirect($response, '/admin/richieste');
        }
        $snapshot = json_decode(is_string($order['cart_snapshot'] ?? null) ? $order['cart_snapshot'] : '[]', true);
        $order['lines'] = is_array($snapshot) && is_array($snapshot['lines'] ?? null) ? $snapshot['lines'] : [];
        // la ricevuta è un documento per il cliente: MAI offer_price al suo interno
        $order = OrderMailer::stripCosts($order);

        $locale = is_string($order['locale'] ?? null) && $order['locale'] !== '' ? $order['locale'] : 'it';
        $pdf = $this->receipts->buildPdf($order, $locale);
        $response->getBody()->write($pdf);

        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="' . $this->receipts->fileName($order, $locale) . '"')
            ->withHeader('Content-Length', (string) strlen($pdf));
    }

    // ── Flag Recommended ─────────────────────────────────────────────

    public function recommended(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $sku = is_string($query['sku'] ?? null) ? trim($query['sku']) : '';
        $product = $sku !== '' ? $this->products->findActiveBySku($sku) : null;

        return $this->view->render($response, 'admin/recommended.twig', [
            'sku' => $sku,
            'product' => $product,
            'not_found' => $sku !== '' && $product === null,
            'recommended' => $this->products->recommendedProducts(),
        ]);
    }

    public function recommendedToggle(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $sku = is_string($body['sku'] ?? null) ? trim($body['sku']) : '';
        $flag = ($body['recommended'] ?? '') === '1';

        if ($sku !== '' && $this->products->setRecommended($sku, $flag)) {
            $this->session->flash('success', $this->lang->t('admin.recommended_saved', ['sku' => $sku]));
        } else {
            $this->session->flash('error', $this->lang->t('admin.order_not_found'));
        }

        // dall'elenco «già in evidenza» si torna all'elenco, non alla ricerca
        return Http::redirect($response, ($body['from'] ?? '') === 'list'
            ? '/admin/recommended'
            : '/admin/recommended?sku=' . rawurlencode($sku));
    }
}
