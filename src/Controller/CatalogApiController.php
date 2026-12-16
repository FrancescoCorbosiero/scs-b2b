<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ApiClientRepository;
use App\Repository\LinkedSiteRepository;
use App\Repository\ProductRepository;
use App\Repository\SyncLogRepository;
use App\Service\LinkedSiteService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * API catalogo in sola lettura per i siti collegati (docs/10), es. il
 * catalogo di ignaziodalto.alpacode.it che ricarica il proprio margine sul
 * nostro listino.
 *
 * - Solo prodotti del feed, con il prezzo NETTO DI LISTINO già calcolato
 *   con le regole margine: offer_price non esce mai (Regola d'oro n.1).
 * - Il listino è riservato (Regola d'oro n.2): l'endpoint risponde solo a
 *   chi presenta il token di un sito collegato attivo (`Authorization:
 *   Bearer …`), creato da /admin/integrazioni; CATALOG_API_TOKEN del .env
 *   diventa da solo il primo sito (LinkedSiteService). Senza siti attivi
 *   l'API è spenta (404), come se non esistesse.
 * - ETag sul contenuto: chi ripete la richiesta con If-None-Match riceve un
 *   304 vuoto finché il listino non cambia (sync o modifica dei margini).
 *   Confronto debole (RFC 9110): nginx comprime il JSON e trasforma l'ETag in
 *   W/"…", che il client ci rimanda così; prima non combaciava mai.
 * - Ogni chiamata si registra sul sito che l'ha fatta (token sconosciuti in
 *   ApiClientRepository): la dashboard admin mostra quando ogni sito ha letto
 *   il listino l'ultima volta.
 */
final class CatalogApiController
{
    public const VERSION = 1;

    public function __construct(
        private readonly ProductRepository $products,
        private readonly SyncLogRepository $syncLogs,
        private readonly LinkedSiteService $linkedSites,
        private readonly LinkedSiteRepository $sites,
        private readonly ApiClientRepository $clients,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function catalog(Request $request, Response $response): Response
    {
        $this->linkedSites->importEnvToken();
        $auth = $this->linkedSites->authenticate(self::bearer($request));
        if ($auth === null || !$auth['ok']) {
            if ($auth === null && !$this->linkedSites->apiEnabled()) {
                return self::error($response, 404, 'not_found');
            }
            // token di un sito ma non valido (sospeso / vecchio scaduto): si
            // registra sul sito, così l'admin vede chi usa ancora il token vecchio
            $this->recordHit(401, $request, $auth !== null ? (int) $auth['site']['id'] : null);

            return self::error($response, 401, 'unauthorized')
                ->withHeader('WWW-Authenticate', 'Bearer realm="catalog"');
        }
        $siteId = (int) $auth['site']['id'];

        $products = $this->products->feedCatalogForApi();
        // solo i download del feed: un reprice non rende il listino più fresco
        $lastSync = $this->syncLogs->latestFeedOk();

        // ETag sui dati, non sull'orario di generazione: cambia solo col listino
        $etag = '"' . sha1((string) json_encode($products)) . '"';
        $response = $response
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', 'private, no-cache')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');

        if (self::matches($etag, $request->getHeaderLine('If-None-Match'))) {
            $this->recordHit(304, $request, $siteId);

            return $response->withStatus(304);
        }
        $this->recordHit(200, $request, $siteId);

        $payload = [
            'version' => self::VERSION,
            'generated_at' => gmdate('c'),
            'synced_at' => $lastSync !== null && $lastSync['finished_at'] !== null
                ? gmdate('c', (int) strtotime((string) $lastSync['finished_at']))
                : null,
            'currency' => 'EUR',
            // prezzi netti di listino: VAT esclusa, come in tutto il catalogo
            'vat_included' => false,
            'count' => count($products),
            'products' => $products,
        ];
        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
    }

    /** If-None-Match contiene l'ETag attuale? Confronto debole: W/"x" = "x". */
    public static function matches(string $etag, string $ifNoneMatch): bool
    {
        if (trim($ifNoneMatch) === '*') {
            return true;
        }
        $strip = static fn (string $tag): string => (string) preg_replace('#^W/#i', '', trim($tag));
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            if ($strip($candidate) === $strip($etag)) {
                return true;
            }
        }

        return false;
    }

    /** Il registro non deve mai rompere l'API: un errore si logga e basta. */
    private function recordHit(int $status, Request $request, ?int $siteId): void
    {
        $userAgent = mb_substr($request->getHeaderLine('User-Agent'), 0, 255);
        try {
            if ($siteId !== null) {
                $this->sites->recordHit($siteId, $status, $userAgent);
            } else {
                $this->clients->record(ApiClientRepository::CATALOG, $status, $userAgent);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('API catalogo: registro chiamata fallito', ['error' => $e->getMessage()]);
        }
    }

    private static function bearer(Request $request): string
    {
        $header = $request->getHeaderLine('Authorization');
        if (preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    private static function error(Response $response, int $status, string $code): Response
    {
        $response->getBody()->write((string) json_encode(['error' => $code]));

        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow');
    }
}
