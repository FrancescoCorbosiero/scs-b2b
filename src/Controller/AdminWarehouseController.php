<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ProductRepository;
use App\Repository\WarehouseRepository;
use App\Service\CatalogFilters;
use App\Service\CustomProductService;
use App\Service\SizeCategory;
use App\Service\WarehouseService;
use App\Support\Config;
use App\Support\Http;
use App\Support\Lang;
use App\Support\Session;
use App\Support\View;
use App\Support\XlsxWriter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

/**
 * /admin/magazzino (docs/06): inventario locale del titolare, con la stessa
 * esperienza del catalogo (filtri, griglia, scheda rapida) ma dati propri.
 * Solo area admin: nessuna pagina cliente e nessuna API lo legge.
 */
final class AdminWarehouseController
{
    private const PATH = '/admin/magazzino';
    private const SORTS = ['recenti', 'nome', 'prezzo_asc', 'prezzo_desc', 'disponibilita'];
    /** Soglie di disponibilità di un magazzino locale (quelle del catalogo sono da grossista). */
    private const HIGH_MIN = 10;
    private const LOW_MAX = 3;
    private const EXPORT_MAX = 20000;
    private const MOVEMENTS_PER_PAGE = 50;
    private const ERRORS_KEY = 'warehouse_import_errors';

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Lang $lang,
        private readonly Config $config,
        private readonly WarehouseRepository $warehouse,
        private readonly ProductRepository $products,
        private readonly WarehouseService $service,
        private readonly CatalogFilters $filters,
        private readonly XlsxWriter $xlsx,
    ) {
    }

    // ── Elenco ───────────────────────────────────────────────────────

    public function index(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $filters = $this->filters->parse($query, sorts: self::SORTS);
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, $this->config->int('PRODUCTS_PER_PAGE', 24));
        $result = $this->warehouse->search($filters, $page, $perPage, self::HIGH_MIN, self::LOW_MAX);
        $totalPages = max(1, (int) ceil($result['total'] / $perPage));

        $data = $this->cardData($result['items']) + [
            'total' => $result['total'],
            'page' => min($page, $totalPages),
            'total_pages' => $totalPages,
            'filters' => $filters,
            'brand_base_qs' => $this->filters->queryString($query, ['page', 'brand']),
        ];
        if (($query['fragment'] ?? '') === '1') {
            return $this->view->render($response, 'warehouse/_cards.twig', $data);
        }

        return $this->view->render($response, 'warehouse/index.twig', $data + [
            'warehouse' => true,
            'showcase' => false,
            'price_label' => $this->lang->t('warehouse.filter_price'),
            'brands' => $this->warehouse->brands(),
            'size_facets' => $this->warehouse->sizeFacets(),
            'size_category_facets' => $this->warehouse->sizeCategoryCounts(),
            'sorts' => self::SORTS,
            'active_filters' => $this->filters->chips($query, $filters, self::PATH),
            'query_string' => $this->filters->queryString($query, ['page']),
            'reset_url' => self::PATH,
            'stats' => $this->warehouse->stats(),
            // un barcode letto con lo scanner apre subito la scheda dell'unico articolo trovato
            'open_barcode' => $result['total'] === 1 && preg_match('/^\d{8,14}$/', $filters['q']) === 1 ? $filters['q'] : '',
        ]);
    }

    /**
     * Card aggiornata dopo una modifica dalla scheda rapida.
     *
     * @param array<string, string> $args
     */
    public function card(Request $request, Response $response, array $args): Response
    {
        $item = $this->warehouse->find((int) $args['id']);
        if ($item === null) {
            return $response->withStatus(404);
        }

        return $this->view->render($response, 'warehouse/_cards.twig', $this->cardData([$item]) + ['brand_base_qs' => '']);
    }

    /**
     * Carico/scarico dalla scheda rapida (JSON).
     *
     * @param array<string, string> $args
     */
    public function adjust(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $int = static fn (string $key): ?int => is_string($body[$key] ?? null) && preg_match('/^-?\d{1,6}$/', $body[$key]) === 1
            ? (int) $body[$key]
            : null;
        $result = $this->service->adjust((int) $args['id'], $int('delta'), $int('quantity'));

        return Http::json($response, $result + ['stats' => $this->liveStats()], $result['ok'] ? 200 : ($result['quantity'] === null ? 404 : 409));
    }

    // ── Dal catalogo live ────────────────────────────────────────────

    /** Catalogo live da cui scegliere cosa caricare in magazzino (senza prezzi). */
    public function catalog(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $path = self::PATH . '/catalogo';
        // come in vetrina: niente filtri né ordinamenti per prezzo
        $filters = $this->filters->parse($query, showcase: true);
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, $this->config->int('PRODUCTS_PER_PAGE', 24));
        $highMin = $this->config->int('AVAILABILITY_HIGH_MIN', 60);
        $lowMax = $this->config->int('AVAILABILITY_LOW_MAX', 20);
        $result = $this->products->search($filters, $page, $perPage, $highMin, $lowMax);
        $totalPages = max(1, (int) ceil($result['total'] / $perPage));
        $data = [
            'items' => array_map(static fn (array $i): array => array_diff_key($i, ['price_from' => null]), $result['items']),
            'pairs_by_sku' => $this->warehouse->pairsBySku(array_map(static fn (array $i): string => (string) $i['sku'], $result['items'])),
        ];
        if (($query['fragment'] ?? '') === '1') {
            return $this->view->render($response, 'warehouse/_pick_cards.twig', $data);
        }

        return $this->view->render($response, 'warehouse/catalog.twig', $data + [
            'warehouse' => true,
            'showcase' => true,
            'catalog_path' => $path,
            'reset_url' => $path,
            'total' => $result['total'],
            'page' => min($page, $totalPages),
            'total_pages' => $totalPages,
            'filters' => $filters,
            'brands' => $this->products->activeBrandsWithCounts(),
            'size_facets' => $this->products->activeSizesWithCounts(),
            'size_category_facets' => $this->products->activeSizeCategoryCounts(),
            'sorts' => array_values(array_diff(CatalogFilters::SORTS, CatalogFilters::PRICE_SORTS)),
            'availability_high_min' => $highMin,
            'availability_low_max' => $lowMax,
            'active_filters' => $this->filters->chips($query, $filters, $path),
            'query_string' => $this->filters->queryString($query, ['page']),
            'brand_base_qs' => $this->filters->queryString($query, ['page', 'brand']),
        ]);
    }

    /** Taglie di un prodotto live per la finestra «Aggiungi al magazzino» (JSON, mai prezzi). */
    public function catalogItem(Request $request, Response $response): Response
    {
        $sku = $request->getQueryParams()['sku'] ?? '';
        $item = is_string($sku) ? $this->service->catalogItem($sku) : null;

        return $item === null
            ? Http::json($response, ['ok' => false, 'error' => $this->lang->t('warehouse.add_not_found')], 404)
            : Http::json($response, ['ok' => true, 'product' => $item]);
    }

    public function addFromCatalog(Request $request, Response $response): Response
    {
        $result = $this->service->addFromCatalog((array) ($request->getParsedBody() ?? []));
        if ($result['id'] === null) {
            return Http::json($response, ['ok' => false, 'error' => $result['error']], 422);
        }
        $product = $this->warehouse->find($result['id']);

        return Http::json($response, [
            'ok' => true,
            'product_id' => $result['id'],
            'pairs' => (int) ($product['total_quantity'] ?? 0),
            'message' => $this->lang->t($result['added'] === 1 ? 'warehouse.add_done_one' : 'warehouse.add_done', ['n' => $result['added']]),
            'stats' => $this->liveStats(),
        ]);
    }

    // ── Modulo articolo ──────────────────────────────────────────────

    public function createForm(Request $request, Response $response): Response
    {
        $sku = $request->getQueryParams()['sku'] ?? '';

        return $this->renderForm($response, null, ['sku' => is_string($sku) ? $sku : '']);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->saveForm($request, $response, null);
    }

    /** @param array<string, string> $args */
    public function editForm(Request $request, Response $response, array $args): Response
    {
        $product = $this->warehouse->find((int) $args['id']);
        if ($product === null) {
            return $this->notFound($response);
        }
        $lines = [];
        foreach ($this->warehouse->sizesFor([(int) $product['id']])[(int) $product['id']] ?? [] as $size) {
            $lines[] = [
                'size_eu' => $size['size_eu'], 'size_us' => $size['size_us'], 'barcode' => $size['barcode'],
                'qty' => (string) $size['quantity'],
                'cost' => str_replace('.', ',', (string) $size['cost']),
                'price' => str_replace('.', ',', (string) $size['price']),
                'size_was' => $size['size_eu'], 'qty_was' => (string) $size['quantity'],
            ];
        }

        return $this->renderForm($response, $product, $product + [
            'lines' => $lines,
            'known' => array_column($lines, 'size_eu'),
        ]);
    }

    /** @param array<string, string> $args */
    public function update(Request $request, Response $response, array $args): Response
    {
        $product = $this->warehouse->find((int) $args['id']);

        return $product === null ? $this->notFound($response) : $this->saveForm($request, $response, $product);
    }

    /** @param array<string, string> $args */
    public function delete(Request $request, Response $response, array $args): Response
    {
        if (!$this->service->delete((int) $args['id'])) {
            return $this->notFound($response);
        }
        $this->session->flash('success', $this->lang->t('warehouse.deleted'));

        return Http::redirect($response, self::PATH);
    }

    /** Dati di uno SKU del catalogo per compilare il modulo (JSON, mai prezzi). */
    public function lookup(Request $request, Response $response): Response
    {
        $sku = $request->getQueryParams()['sku'] ?? '';
        $product = is_string($sku) ? $this->service->lookup($sku) : null;
        if ($product === null) {
            return Http::json($response, ['ok' => false, 'error' => $this->lang->t('warehouse.lookup_not_found')], 404);
        }

        return Http::json($response, ['ok' => true, 'product' => $product]);
    }

    // ── Movimenti ────────────────────────────────────────────────────

    public function movements(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $q = is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 100) : '';
        $page = max(1, (int) ($query['page'] ?? 1));
        $result = $this->warehouse->movements($q, null, $page, self::MOVEMENTS_PER_PAGE);

        return $this->view->render($response, 'warehouse/movements.twig', [
            'movements' => $result['items'],
            'q' => $q,
            'page' => $page,
            'total' => $result['total'],
            'total_pages' => max(1, (int) ceil($result['total'] / self::MOVEMENTS_PER_PAGE)),
        ]);
    }

    // ── Import / export ──────────────────────────────────────────────

    public function importForm(Request $request, Response $response): Response
    {
        $errors = $this->session->get(self::ERRORS_KEY);
        $this->session->remove(self::ERRORS_KEY);

        return $this->view->render($response, 'warehouse/import.twig', [
            'import_errors' => is_array($errors) ? array_values(array_filter($errors, is_string(...))) : [],
            'columns' => WarehouseService::COLUMNS,
            'required_columns' => WarehouseService::REQUIRED_COLUMNS,
            'max_mb' => CustomProductService::MAX_BYTES / 1024 / 1024,
        ]);
    }

    public function import(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $file = $request->getUploadedFiles()['file'] ?? null;
        $mb = CustomProductService::MAX_BYTES / 1024 / 1024;
        $name = $file instanceof UploadedFileInterface ? (string) $file->getClientFilename() : '';
        $problem = match (true) {
            !$file instanceof UploadedFileInterface => 'custom.file_required',
            in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true),
            (int) $file->getSize() > CustomProductService::MAX_BYTES => 'custom.error_too_big',
            $file->getError() !== UPLOAD_ERR_OK => 'custom.file_required',
            !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['json', 'csv', 'txt'], true) => 'custom.error_bad_type',
            default => null,
        };
        if ($problem !== null || !$file instanceof UploadedFileInterface) {
            $this->session->flash('error', $this->lang->t($problem ?? 'custom.file_required', ['mb' => $mb]));

            return Http::redirect($response, self::PATH . '/importa');
        }

        $result = $this->service->import((string) $file->getStream(), $name, ($body['mode'] ?? '') === 'add');
        if ($result['errors'] !== []) {
            $this->session->flash('error', $this->lang->t('warehouse.import_failed'));
            $this->session->set(self::ERRORS_KEY, $result['errors']);

            return Http::redirect($response, self::PATH . '/importa');
        }
        $this->session->flash('success', $this->lang->t('warehouse.import_done', [
            'created' => $result['created'], 'updated' => $result['updated'], 'pairs' => $result['pairs'],
        ]));

        return Http::redirect($response, self::PATH);
    }

    /** Excel del risultato filtrato, una riga per taglia (comprese quelle finite). */
    public function export(Request $request, Response $response): Response
    {
        $filters = $this->filters->parse($request->getQueryParams(), sorts: self::SORTS);
        $items = $this->warehouse->search($filters, 1, self::EXPORT_MAX, self::HIGH_MIN, self::LOW_MAX)['items'];
        $sizes = $this->warehouse->sizesFor(array_map(static fn (array $i): int => (int) $i['id'], $items));
        $rows = [];
        foreach ($items as $item) {
            foreach ($sizes[(int) $item['id']] ?? [] as $size) {
                $rows[] = [
                    (string) $item['sku'], (string) $item['name'], (string) $item['brand'],
                    $this->lang->t('catalog.size_category_' . SizeCategory::normalize((string) $item['size_category'])),
                    $size['size_eu'], $size['size_us'], $size['barcode'], $size['quantity'],
                    $size['cost'] !== null ? (float) $size['cost'] : null,
                    $size['price'] !== null ? (float) $size['price'] : null,
                    (string) $item['location'], (string) $item['notes'],
                ];
            }
        }
        $headers = ['SKU', ...array_map(fn (string $key): string => $this->lang->t($key), [
            'export.product', 'export.brand', 'export.size_category', 'export.size_eu', 'export.size_us', 'export.barcode',
            'export.quantity', 'warehouse.field_cost', 'warehouse.field_price', 'warehouse.field_location', 'warehouse.field_notes',
        ])];
        $path = $this->xlsx->write($this->lang->t('warehouse.title'), $headers, $rows);
        $content = (string) file_get_contents($path);
        @unlink($path);

        return $this->download($response, $content, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'magazzino-' . date('Ymd-Hi') . '.xlsx');
    }

    /** Tutto il magazzino nel formato dell'import: si corregge in Excel e si ricarica. */
    public function csv(Request $request, Response $response): Response
    {
        return $this->download($response, $this->service->csv(), 'text/csv; charset=utf-8', 'magazzino-' . date('Ymd-Hi') . '.csv');
    }

    // ── Interni ──────────────────────────────────────────────────────

    /** @return array<string, string> riepilogo da aggiornare a pagina aperta */
    private function liveStats(): array
    {
        return array_map(strval(...), array_intersect_key(
            $this->warehouse->stats(),
            array_flip(['models', 'pairs', 'cost_value', 'price_value']),
        ));
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function cardData(array $items): array
    {
        return [
            'items' => $items,
            // articoli ancora nel catalogo: se ne possono aggiungere altre taglie
            'in_catalog' => $this->products->sourcesBySku(array_map(static fn (array $i): string => (string) $i['sku'], $items)),
            'sizes_by_product' => $this->warehouse->sizesFor(array_map(static fn (array $i): int => (int) $i['id'], $items)),
            'catalog_path' => self::PATH,
            'availability_high_min' => self::HIGH_MIN,
            'availability_low_max' => self::LOW_MAX,
        ];
    }

    /** @param array<string, mixed>|null $product in modifica; null = nuovo */
    private function saveForm(Request $request, Response $response, ?array $product): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $result = $this->service->save($product !== null ? (int) $product['id'] : null, $body);
        if ($result['errors'] !== []) {
            return $this->renderForm($response->withStatus(422), $product, $body, $result['errors']);
        }
        $this->session->flash('success', $this->lang->t($product === null ? 'warehouse.created' : 'warehouse.saved'));

        return Http::redirect($response, ($body['next'] ?? '') === 'new' ? self::PATH . '/nuovo' : self::PATH);
    }

    /**
     * @param array<string, mixed>|null $product
     * @param array<string, mixed> $form
     * @param list<string> $errors
     */
    private function renderForm(Response $response, ?array $product, array $form, array $errors = []): Response
    {
        $text = static fn (string $key): string => is_scalar($form[$key] ?? null) ? (string) $form[$key] : '';
        $strings = static fn (mixed $row): array => array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', is_array($row) ? $row : []);

        return $this->view->render($response, 'warehouse/form.twig', [
            'product' => $product,
            'errors' => $errors,
            'form' => [
                'sku' => $text('sku'), 'name' => $text('name'), 'brand' => $text('brand'), 'location' => $text('location'),
                'notes' => $text('notes'), 'image_url' => $text('image_url'), 'size_category' => $text('size_category'),
            ],
            'lines' => array_map($strings, array_values(is_array($form['lines'] ?? null) ? $form['lines'] : [])),
            'known' => array_values($strings($form['known'] ?? [])),
            'brands' => array_column($this->warehouse->brands(), 'brand'),
            'categories' => SizeCategory::ALL,
            'movements' => $product !== null ? $this->warehouse->movements('', (int) $product['id'], 1, 15)['items'] : [],
        ]);
    }

    private function notFound(Response $response): Response
    {
        $this->session->flash('error', $this->lang->t('warehouse.not_found'));

        return Http::redirect($response, self::PATH);
    }

    private function download(Response $response, string $content, string $type, string $fileName): Response
    {
        $response->getBody()->write($content);

        return $response
            ->withHeader('Content-Type', $type)
            ->withHeader('Content-Disposition', 'attachment; filename="' . $fileName . '"')
            ->withHeader('Content-Length', (string) strlen($content));
    }
}
