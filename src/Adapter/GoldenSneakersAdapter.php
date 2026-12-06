<?php

declare(strict_types=1);

namespace App\Adapter;

use App\Support\Config;
use Psr\Log\LoggerInterface;

/**
 * Feed GoldenSneakers (endpoint assortment-flat): una riga per SKU+taglia.
 *
 * Sorgenti:
 *  - FEED_SOURCE=fixture → legge FEED_FIXTURE_PATH (sviluppo senza token)
 *  - FEED_SOURCE=live    → GET FEED_BASE_URL+FEED_ENDPOINT con bearer token,
 *    timeout FEED_HTTP_TIMEOUT, un retry con backoff, User-Agent identificativo.
 *    Gestisce sia payload lista sia paginazione DRF ({results, next}).
 *
 * Ogni riga viene validata. Le righe invalide si SCARTANO (con avviso,
 * vedi skippedRows()) finché restano poche: una singola riga sporca del
 * fornitore non deve bloccare il sync di tutto il catalogo (è successo più
 * volte, es. taglie oltre la lunghezza attesa). Oltre MAX_INVALID_RATIO il
 * fetch fallisce TUTTO: tante righe invalide indicano un cambio di formato,
 * e meglio nessun aggiornamento che un catalogo corrotto.
 */
final class GoldenSneakersAdapter
{
    // dominio immagini: il fornitore ha già cambiato host una volta
    // (www.goldensneakers.net → media.goldensneakers.net, 08/2026), quindi
    // si accetta il dominio e QUALSIASI suo sottodominio — mai domini terzi
    public const IMAGE_DOMAIN = 'goldensneakers.net';
    private const MAX_PAGES = 200;
    // lunghezza massima delle taglie (product_sizes.size_eu/size_us, migr. 0017)
    public const SIZE_MAX_LENGTH = 32;
    // quota massima di righe invalide tollerate prima di abortire il fetch
    private const MAX_INVALID_RATIO = 0.02;
    // righe invalide sempre tollerate anche su feed piccoli
    private const MIN_INVALID_TOLERATED = 5;

    /** @var list<string> errori delle righe scartate nell'ultimo fetch() */
    private array $skipped = [];

    public function __construct(
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Righe normalizzate e validate del feed.
     *
     * @return list<array{sku: string, name: string, brand: string, size_mapper: string,
     *   size_eu: string, size_us: string, barcode: string, offer_price: string,
     *   quantity: int, image_url: string|null, supplier_size_id: int|null}>
     */
    public function fetch(): array
    {
        $source = $this->config->str('FEED_SOURCE', 'fixture');
        $rawRows = $source === 'live' ? $this->fetchLive() : $this->fetchFixture();

        $this->skipped = [];
        $rows = [];
        foreach ($rawRows as $index => $raw) {
            try {
                if (!is_array($raw)) {
                    throw new FeedException("Riga {$index} del feed non è un oggetto");
                }
                $rows[] = $this->normalizeRow($raw, (int) $index);
            } catch (FeedException $e) {
                $this->skipped[] = $e->getMessage();
            }
        }

        if ($this->skipped !== []) {
            $tolerated = max(self::MIN_INVALID_TOLERATED, (int) floor(count($rawRows) * self::MAX_INVALID_RATIO));
            if (count($this->skipped) > $tolerated || $rows === []) {
                throw new FeedException(sprintf(
                    'Troppe righe invalide nel feed (%d su %d), sync abortito. Prima: %s',
                    count($this->skipped),
                    count($rawRows),
                    $this->skipped[0],
                ));
            }
            $this->logger->warning('Righe del feed invalide scartate', [
                'skipped' => count($this->skipped),
                'rows' => count($rawRows),
                'errors' => array_slice($this->skipped, 0, 20),
            ]);
        }

        return $rows;
    }

    /**
     * Errori delle righe scartate nell'ultimo fetch() (vuoto se nessuna).
     *
     * @return list<string>
     */
    public function skippedRows(): array
    {
        return $this->skipped;
    }

    /** @return list<mixed> */
    private function fetchFixture(): array
    {
        $path = $this->config->str('FEED_FIXTURE_PATH', 'fixtures/goldensneakers-dev.json');
        if (!str_starts_with($path, '/')) {
            $path = $this->config->rootPath() . '/' . $path;
        }
        if (!is_file($path)) {
            throw new FeedException("Fixture non trovata: {$path}");
        }
        $json = file_get_contents($path);
        if ($json === false) {
            throw new FeedException("Impossibile leggere la fixture: {$path}");
        }

        return $this->decodeList($json, 'fixture');
    }

    /** @return list<mixed> */
    private function fetchLive(): array
    {
        $token = $this->config->str('FEED_BEARER_TOKEN');
        if ($token === '') {
            throw new FeedException('FEED_BEARER_TOKEN mancante: impossibile usare FEED_SOURCE=live');
        }
        $url = rtrim($this->config->str('FEED_BASE_URL', 'https://www.goldensneakers.net'), '/')
            . '/' . ltrim($this->config->str('FEED_ENDPOINT', '/api/assortment-flat/'), '/');

        $all = [];
        $pages = 0;
        while ($url !== null) {
            if (++$pages > self::MAX_PAGES) {
                throw new FeedException('Troppe pagine nel feed (possibile loop di paginazione)');
            }
            $body = $this->httpGet($url, $token);
            $decoded = json_decode($body, true);
            if (is_array($decoded) && array_is_list($decoded)) {
                // payload piatto non paginato
                foreach ($decoded as $row) {
                    $all[] = $row;
                }
                $url = null;
            } elseif (is_array($decoded) && isset($decoded['results']) && is_array($decoded['results'])) {
                // paginazione stile DRF: {count, next, previous, results}
                foreach ($decoded['results'] as $row) {
                    $all[] = $row;
                }
                $next = $decoded['next'] ?? null;
                $url = is_string($next) && $next !== '' ? $next : null;
            } else {
                throw new FeedException('Formato inatteso della risposta del feed (né lista né paginata)');
            }
        }
        $this->logger->info('Feed scaricato', ['rows' => count($all), 'pages' => $pages]);

        return $all;
    }

    private function httpGet(string $url, string $token): string
    {
        $timeout = max(5, $this->config->int('FEED_HTTP_TIMEOUT', 60));
        $attempts = 0;
        $lastError = '';
        while ($attempts < 2) {
            $attempts++;
            $ch = curl_init($url);
            if ($ch === false) {
                throw new FeedException('Inizializzazione cURL fallita');
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_USERAGENT => 'SCS-B2B-Catalog/1.0 (+https://b2b.shoesclothingstore.com)',
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $token,
                    'Accept: application/json',
                ],
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if (is_string($body) && $status >= 200 && $status < 300) {
                return $body;
            }
            // mai loggare il token: solo status e messaggio cURL
            $lastError = $curlError !== '' ? $curlError : "HTTP {$status}";
            $this->logger->warning('Download feed fallito, retry', ['attempt' => $attempts, 'error' => $lastError]);
            if ($attempts < 2) {
                sleep(5);
            }
        }

        throw new FeedException("Download del feed fallito: {$lastError}");
    }

    /** @return list<mixed> */
    private function decodeList(string $json, string $context): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new FeedException("Il payload {$context} non è una lista JSON valida");
        }

        return $decoded;
    }

    /**
     * Valida e normalizza UNA riga nel formato assortment-flat. È pubblica
     * perché lo stesso formato vale per l'import dei prodotti propri
     * (/admin/prodotti-propri): un prodotto proprio è una riga di feed come
     * le altre, validata dalle stesse regole.
     *
     * @param array<mixed> $raw
     * @param int $index posizione riportata nei messaggi d'errore
     * @param list<string> $imageDomains domini (e sottodomini) ammessi per le immagini
     * @return array{sku: string, name: string, brand: string, size_mapper: string,
     *   size_eu: string, size_us: string, barcode: string, offer_price: string,
     *   quantity: int, image_url: string|null, supplier_size_id: int|null}
     * @throws FeedException riga non valida
     */
    public function normalizeRow(array $raw, int $index, array $imageDomains = [self::IMAGE_DOMAIN]): array
    {
        $sku = $this->requireString($raw, 'sku', $index, 64);
        $name = $this->requireString($raw, 'product_name', $index, 255);
        // taglie SEMPRE stringhe: esistono valori frazionari tipo "36 2/3"
        $sizeEu = $this->requireString($raw, 'size_eu', $index, self::SIZE_MAX_LENGTH);

        $offer = $raw['offer_price'] ?? null;
        if (!is_int($offer) && !is_float($offer) && !(is_string($offer) && is_numeric($offer))) {
            throw new FeedException("Riga {$index} (sku {$sku}): offer_price non numerico");
        }
        $offerFloat = (float) $offer;
        if ($offerFloat < 0 || $offerFloat > 100000) {
            throw new FeedException("Riga {$index} (sku {$sku}): offer_price fuori range");
        }

        $quantity = $raw['available_quantity'] ?? null;
        if (!is_int($quantity) && !(is_string($quantity) && ctype_digit($quantity))) {
            throw new FeedException("Riga {$index} (sku {$sku}): available_quantity non intero");
        }
        $quantity = max(0, (int) $quantity);

        // "id" del feed = riga SKU+taglia presso il fornitore: è il size_id
        // dell'API ordini dropship (docs/09). Opzionale per retrocompatibilità.
        $supplierSizeId = $raw['id'] ?? null;
        if (!is_int($supplierSizeId) && !(is_string($supplierSizeId) && ctype_digit($supplierSizeId))) {
            $supplierSizeId = null;
        } else {
            $supplierSizeId = (int) $supplierSizeId;
            if ($supplierSizeId <= 0) {
                $supplierSizeId = null;
            }
        }

        return [
            'sku' => $sku,
            'name' => $name,
            'brand' => $this->optionalString($raw, 'brand_name', 128),
            'size_mapper' => $this->optionalString($raw, 'size_mapper_name', 128),
            'size_eu' => $sizeEu,
            'size_us' => $this->optionalString($raw, 'size_us', self::SIZE_MAX_LENGTH),
            'barcode' => $this->optionalString($raw, 'barcode', 32),
            'offer_price' => number_format($offerFloat, 2, '.', ''),
            'quantity' => $quantity,
            'image_url' => $this->imageUrl($raw, $imageDomains),
            'supplier_size_id' => $supplierSizeId,
        ];
    }

    /**
     * @param array<mixed> $raw
     * @param list<string> $imageDomains
     */
    private function imageUrl(array $raw, array $imageDomains): ?string
    {
        // il feed usa image_full_url quando c'è, altrimenti image: su alcune
        // righe il primo è vuoto e solo il secondo porta il percorso
        $base = $raw['image_full_url'] ?? null;
        if (!is_string($base) || trim($base) === '') {
            $base = $raw['image'] ?? null;
        }
        $file = $raw['image_name'] ?? null;
        if (!is_string($base) || !is_string($file)) {
            return null;
        }
        $base = trim($base);
        $file = trim($file);
        if ($base === '' || $file === '') {
            return null;
        }
        $base = $this->absoluteImageUrl($base);
        if ($base === null) {
            return null;
        }
        // Due formati del feed:
        //  - storico (fino a 08/2026): image_full_url = cartella base
        //    ("https://www.../images/SKU/main/") da unire a image_name;
        //  - attuale: image_full_url è GIÀ l'URL completo del file
        //    ("https://media.../raw/c67b5534062a.png") e image_name è solo
        //    il nome. Concatenare anche qui duplicherebbe il file name
        //    (".../x.png/x.png" → 404 su tutto il catalogo).
        $file = ltrim($file, '/');
        $basePath = (string) parse_url($base, PHP_URL_PATH);
        $url = basename($basePath) === $file
            ? $base
            : rtrim($base, '/') . '/' . rawurlencode($file);
        $host = parse_url($url, PHP_URL_HOST);
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if ($scheme !== 'https' || !is_string($host)) {
            return null;
        }
        $host = strtolower($host);
        $allowed = false;
        foreach ($imageDomains as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            return null;
        }

        return strlen($url) <= 512 ? $url : null;
    }

    /**
     * Il feed non è coerente: alcune righe mandano un URL assoluto
     * ("https://media.goldensneakers.net/products/images/…"), altre un
     * percorso relativo senza host ("/images/IH6001/main/"). Il fornitore non
     * lo sistemerà, quindi il percorso relativo si risolve qui contro
     * FEED_BASE_URL; la whitelist del dominio resta a valle e vale comunque.
     */
    private function absoluteImageUrl(string $candidate): ?string
    {
        if (preg_match('~^[a-z][a-z0-9+.\-]*://~i', $candidate) === 1) {
            return $candidate;
        }
        if (str_starts_with($candidate, '//')) {
            // protocol-relative: manca solo lo schema
            return 'https:' . $candidate;
        }
        $base = rtrim($this->config->str('FEED_BASE_URL', 'https://www.goldensneakers.net'), '/');
        if ($base === '' || parse_url($base, PHP_URL_HOST) === null) {
            return null;
        }

        return $base . '/' . ltrim($candidate, '/');
    }

    /** @param array<mixed> $raw */
    private function requireString(array $raw, string $key, int $index, int $maxLength): string
    {
        $value = $raw[$key] ?? null;
        // il feed reale può mandare valori numerici (SKU/barcode/taglie): si castano
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || trim($value) === '') {
            throw new FeedException("Riga {$index}: campo {$key} mancante o vuoto");
        }
        $value = trim($value);
        if (mb_strlen($value) > $maxLength) {
            // sku e valore (troncato) nel messaggio: senza, dal log sync non
            // si capisce quale riga il fornitore ha mandato sporca
            $sku = $raw['sku'] ?? null;
            $skuInfo = is_string($sku) || is_int($sku) ? ' (sku ' . mb_substr(trim((string) $sku), 0, 64) . ')' : '';
            $preview = mb_substr($value, 0, 40) . (mb_strlen($value) > 40 ? '…' : '');
            throw new FeedException("Riga {$index}{$skuInfo}: campo {$key} oltre {$maxLength} caratteri (\"{$preview}\")");
        }

        return $value;
    }

    /** @param array<mixed> $raw */
    private function optionalString(array $raw, string $key, int $maxLength): string
    {
        $value = $raw[$key] ?? '';
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return '';
        }

        return mb_substr(trim($value), 0, $maxLength);
    }
}
