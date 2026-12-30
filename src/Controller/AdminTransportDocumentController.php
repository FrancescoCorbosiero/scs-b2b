<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\TransportDocumentRepository;
use App\Service\TransportDocumentService;
use App\Support\Config;
use App\Support\Http;
use App\Support\Lang;
use App\Support\Session;
use App\Support\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * /admin/ddt: documenti di trasporto (docs/06). Registro con ricerca,
 * creazione da una pro-forma o da una richiesta d'ordine, dati del trasporto,
 * PDF, invio al cliente, annullamento.
 */
final class AdminTransportDocumentController
{
    private const PER_PAGE = 25;

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Lang $lang,
        private readonly TransportDocumentService $transport,
        private readonly TransportDocumentRepository $documents,
        private readonly Config $config,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $q = is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 100) : '';
        $page = max(1, (int) ($query['page'] ?? 1));
        $result = $this->documents->paginate($page, self::PER_PAGE, $q);

        return $this->view->render($response, 'admin/ddt_list.twig', [
            'documents' => $result['items'],
            'page' => $page,
            'total_pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE)),
            'q' => $q,
        ]);
    }

    /** @param array<string, string> $args id della pro-forma */
    public function createForReceipt(Request $request, Response $response, array $args): Response
    {
        return $this->create($response, TransportDocumentRepository::KIND_RECEIPT, (int) ($args['id'] ?? 0));
    }

    /** @param array<string, string> $args id della richiesta d'ordine */
    public function createForOrder(Request $request, Response $response, array $args): Response
    {
        return $this->create($response, TransportDocumentRepository::KIND_ORDER, (int) ($args['id'] ?? 0));
    }

    private function create(Response $response, string $kind, int $sourceId): Response
    {
        $source = $this->transport->source($kind, $sourceId);
        if ($source === null) {
            return $this->notFound($response);
        }
        if (($source['status'] ?? '') === 'cancelled') {
            $this->session->flash('error', $this->lang->t('ddt.source_cancelled'));

            return Http::redirect($response, $source['url']);
        }
        $ddt = $this->documents->find($this->transport->createFor($kind, $sourceId));
        $this->session->flash('success', $this->lang->t('ddt.created', ['number' => (string) ($ddt['ddt_number'] ?? '')]));

        return Http::redirect($response, '/admin/ddt/' . ($ddt['id'] ?? 0) . '/modifica');
    }

    /** @param array<string, string> $args */
    public function editForm(Request $request, Response $response, array $args): Response
    {
        [$ddt, $source] = $this->load($args);
        if ($ddt === null || $source === null) {
            return $this->notFound($response);
        }
        if ($ddt['status'] !== TransportDocumentRepository::STATUS_ISSUED) {
            return $this->cannotEdit($response, $source);
        }

        return $this->renderForm($response, $ddt, $source, $ddt, []);
    }

    /** @param array<string, string> $args */
    public function update(Request $request, Response $response, array $args): Response
    {
        [$ddt, $source] = $this->load($args);
        if ($ddt === null || $source === null) {
            return $this->notFound($response);
        }
        $result = $this->transport->validate((array) ($request->getParsedBody() ?? []), $ddt);
        if (!$result['ok']) {
            return $this->renderForm($response->withStatus(422), $ddt, $source, $result['data'], $result['errors']);
        }
        if (!$this->documents->update($ddt['id'], $result['data'])) {
            return $this->cannotEdit($response, $source);
        }
        $this->session->flash('success', $this->lang->t('ddt.updated', ['number' => (string) $ddt['ddt_number']]));

        return Http::redirect($response, $source['url']);
    }

    /** @param array<string, string> $args */
    public function pdf(Request $request, Response $response, array $args): Response
    {
        [$ddt, $source] = $this->load($args);
        if ($ddt === null || $source === null) {
            return $this->notFound($response);
        }
        $pdf = $this->transport->pdf($ddt, $source);
        $response->getBody()->write($pdf['content']);

        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="' . $pdf['name'] . '"')
            ->withHeader('Content-Length', (string) strlen($pdf['content']));
    }

    /** @param array<string, string> $args */
    public function send(Request $request, Response $response, array $args): Response
    {
        [$ddt, $source] = $this->load($args);
        if ($ddt === null || $source === null) {
            return $this->notFound($response);
        }
        $result = $this->transport->send($ddt, $source);
        if ($result['ok']) {
            $this->session->flash('success', $this->lang->t('ddt.sent', ['number' => (string) $ddt['ddt_number'], 'email' => (string) $source['email']]));
        } else {
            $this->session->flash('error', (string) $result['error']);
        }

        return Http::redirect($response, $source['url']);
    }

    /** @param array<string, string> $args */
    public function cancel(Request $request, Response $response, array $args): Response
    {
        [$ddt, $source] = $this->load($args);
        if ($ddt === null || $source === null) {
            return $this->notFound($response);
        }
        if ($this->documents->cancel($ddt['id'])) {
            $this->session->flash('success', $this->lang->t('ddt.cancelled', ['number' => (string) $ddt['ddt_number']]));
        }

        return Http::redirect($response, $source['url']);
    }

    /**
     * @param array<string, string> $args
     * @return array{array<string, mixed>|null, array<string, mixed>|null} DDT e documento collegato
     */
    private function load(array $args): array
    {
        $ddt = $this->documents->find((int) ($args['id'] ?? 0));

        return [$ddt, $ddt !== null ? $this->transport->source($ddt['kind'], $ddt['source_id']) : null];
    }

    /**
     * @param array<string, mixed> $ddt
     * @param array<string, mixed> $source
     * @param array<string, mixed> $form valori dei campi
     * @param list<string> $errors
     */
    private function renderForm(Response $response, array $ddt, array $source, array $form, array $errors): Response
    {
        return $this->view->render($response, 'admin/ddt_form.twig', [
            'ddt' => $ddt,
            'source' => $source,
            'form' => $form,
            'errors' => $errors,
            'rows' => TransportDocumentService::rows($source['lines']),
            'reasons' => TransportDocumentService::REASONS,
            'transport_by' => TransportDocumentService::TRANSPORT_BY,
            'ports' => TransportDocumentService::PORTS,
            'missing' => $this->transport->missing($ddt, $source),
            'default_departure' => $this->config->str('CONTACT_ADDRESS'),
            'default_delivery' => TransportDocumentService::deliveryAddress($source, $this->lang),
        ]);
    }

    /** @param array<string, mixed> $source */
    private function cannotEdit(Response $response, array $source): Response
    {
        $this->session->flash('error', $this->lang->t('ddt.cannot_edit'));

        return Http::redirect($response, $source['url']);
    }

    private function notFound(Response $response): Response
    {
        $this->session->flash('error', $this->lang->t('ddt.not_found'));

        return Http::redirect($response, '/admin/ddt');
    }
}
