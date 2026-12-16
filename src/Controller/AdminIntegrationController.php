<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ApiClientRepository;
use App\Repository\LinkedSiteRepository;
use App\Service\LinkedSiteService;
use App\Support\Http;
use App\Support\Session;
use App\Support\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * /admin/integrazioni: i siti collegati all'API catalogo (docs/10), un token
 * per sito. Crea, modifica, ruota il token (con sovrapposizione), sospendi,
 * elimina (solo se sospeso). Il token in chiaro si mostra una volta sola,
 * subito dopo la creazione o la rotazione: poi resta solo l'hash.
 * Area admin: testi solo in italiano (come il resto dell'admin).
 */
final class AdminIntegrationController
{
    private const NEW_TOKEN_KEY = 'linked_site_new_token';
    private const PATH = '/admin/integrazioni';

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly LinkedSiteService $service,
        private readonly LinkedSiteRepository $sites,
        private readonly ApiClientRepository $clients,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        $health = [];
        foreach ($this->service->healthAll() as $row) {
            $health[$row['id']] = $row;
        }
        $newToken = $this->session->get(self::NEW_TOKEN_KEY);
        $this->session->remove(self::NEW_TOKEN_KEY);

        $query = $request->getQueryParams();

        return $this->view->render($response->withHeader('Cache-Control', 'no-store'), 'admin/integrations.twig', [
            'sites' => $this->sites->all(),
            'health' => $health,
            'new_token' => is_array($newToken) ? $newToken : null,
            'unknown' => $this->clients->find(ApiClientRepository::CATALOG),
            'overlaps' => LinkedSiteService::OVERLAP_HOURS,
            'default_stale' => $this->service->defaultStaleMinutes(),
            'edit_id' => (int) ($query['modifica'] ?? 0),
            'api_url' => '/api/v1/catalogo',
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        $data = $this->input((array) ($request->getParsedBody() ?? []));
        if (is_string($data)) {
            $this->session->flash('error', $data);

            return Http::redirect($response, self::PATH . '#nuovo');
        }
        $created = $this->service->create($data);
        $this->rememberToken($created['id'], $data['name'], $created['token'], 'created');

        return Http::redirect($response, self::PATH);
    }

    /** @param array<string, string> $args */
    public function update(Request $request, Response $response, array $args): Response
    {
        $site = $this->site($args);
        if ($site === null) {
            return Http::redirect($response, self::PATH);
        }
        $data = $this->input((array) ($request->getParsedBody() ?? []));
        if (is_string($data)) {
            $this->session->flash('error', $data);

            return Http::redirect($response, self::PATH . '?modifica=' . $site['id'] . '#sito-' . $site['id']);
        }
        $this->sites->update((int) $site['id'], $data);
        $this->session->flash('success', 'Sito «' . $data['name'] . '» aggiornato.');

        return Http::redirect($response, self::PATH . '#sito-' . $site['id']);
    }

    /** @param array<string, string> $args */
    public function rotate(Request $request, Response $response, array $args): Response
    {
        $site = $this->site($args);
        if ($site === null) {
            return Http::redirect($response, self::PATH);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $hours = (int) ($body['overlap'] ?? 24);
        if (!in_array($hours, LinkedSiteService::OVERLAP_HOURS, true)) {
            $hours = 24;
        }
        $token = $this->service->rotate((int) $site['id'], $hours);
        $this->rememberToken((int) $site['id'], (string) $site['name'], $token, 'rotated', $hours);

        return Http::redirect($response, self::PATH . '#sito-' . $site['id']);
    }

    /** @param array<string, string> $args */
    public function revokePrevious(Request $request, Response $response, array $args): Response
    {
        $site = $this->site($args);
        if ($site !== null) {
            $this->sites->revokePrevious((int) $site['id']);
            $this->session->flash('success', 'Il token precedente di «' . $site['name'] . '» non vale più.');
        }

        return Http::redirect($response, self::PATH . ($site !== null ? '#sito-' . $site['id'] : ''));
    }

    /** @param array<string, string> $args */
    public function toggle(Request $request, Response $response, array $args): Response
    {
        $site = $this->site($args);
        if ($site !== null) {
            $suspend = $site['status'] === 'active';
            $this->sites->setStatus((int) $site['id'], $suspend ? 'suspended' : 'active');
            $this->session->flash('success', $suspend
                ? 'Sito «' . $site['name'] . '» sospeso: le sue chiamate ricevono 401 da subito.'
                : 'Sito «' . $site['name'] . '» riattivato con lo stesso token.');
        }

        return Http::redirect($response, self::PATH . ($site !== null ? '#sito-' . $site['id'] : ''));
    }

    /** @param array<string, string> $args */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $site = $this->site($args);
        if ($site === null) {
            return Http::redirect($response, self::PATH);
        }
        if ($site['status'] === 'active') {
            $this->session->flash('error', 'Sospendi il sito prima di eliminarlo.');

            return Http::redirect($response, self::PATH . '#sito-' . $site['id']);
        }
        $this->sites->delete((int) $site['id']);
        $this->session->flash('success', 'Sito «' . $site['name'] . '» eliminato: il suo token non vale più.');

        return Http::redirect($response, self::PATH);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{name: string, url: ?string, stale_minutes: ?int, alerts_enabled: bool, alert_email: ?string}|string
     */
    private function input(array $body): array|string
    {
        $name = trim((string) ($body['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            return 'Indica un nome per il sito (massimo 100 caratteri).';
        }
        $url = trim((string) ($body['url'] ?? ''));
        if ($url !== '') {
            if (!preg_match('#^https?://#i', $url)) {
                $url = 'https://' . $url;
            }
            if (mb_strlen($url) > 255 || filter_var($url, FILTER_VALIDATE_URL) === false) {
                return 'Indirizzo del sito non valido.';
            }
        }
        $staleRaw = trim((string) ($body['stale_minutes'] ?? ''));
        $stale = null;
        if ($staleRaw !== '') {
            if (!ctype_digit($staleRaw) || (int) $staleRaw < 5 || (int) $staleRaw > 1440) {
                return 'La tolleranza va da 5 a 1440 minuti (lascia vuoto per il valore predefinito).';
            }
            $stale = (int) $staleRaw;
        }
        $email = trim((string) ($body['alert_email'] ?? ''));
        if ($email !== '' && (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            return 'Email per gli avvisi non valida.';
        }

        return [
            'name' => $name,
            'url' => $url !== '' ? $url : null,
            'stale_minutes' => $stale,
            'alerts_enabled' => ($body['alerts_enabled'] ?? '') === '1',
            'alert_email' => $email !== '' ? $email : null,
        ];
    }

    /**
     * @param array<string, string> $args
     * @return array<string, mixed>|null
     */
    private function site(array $args): ?array
    {
        $site = $this->sites->find((int) ($args['id'] ?? 0));
        if ($site === null) {
            $this->session->flash('error', 'Sito non trovato.');
        }

        return $site;
    }

    /** Il token in chiaro passa in sessione per UNA visualizzazione, mai nell'URL. */
    private function rememberToken(int $id, string $name, string $token, string $event, int $overlap = 0): void
    {
        $this->session->set(self::NEW_TOKEN_KEY, [
            'id' => $id,
            'name' => $name,
            'token' => $token,
            'event' => $event,
            'overlap' => $overlap,
        ]);
    }
}
