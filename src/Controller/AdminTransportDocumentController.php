<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ManualReceiptRepository;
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
 * /admin/ddt: documenti di trasporto delle pro-forma (docs/06). Registro con
 * ricerca, creazione da una pro-forma, dati del trasporto, PDF, annullamento.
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
        private readonly ManualReceiptRepository $receipts,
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
    public function create(Request $request, Response $response, array $args): Response
    {
        $receipt = $this->receipts->find((int) ($args['id'] ?? 0));
        if ($receipt === null) {
            $this->session->flash('error', $this->lang->t('proforma.not_found'));

            return Http::redirect($response, '/admin/proforma');
        }
        if ($receipt['status'] !== ManualReceiptRepository::STATUS_ISSUED) {
            $this->session->flash('error', $this->lang->t('ddt.receipt_cancelled'));

            return Http::redirect($response, '/admin/proforma/' . $receipt['id']);
        }
        $ddt = $this->documents->find($this->transport->createFor($receipt['id']));
        $this->session->flash('success', $this->lang->t('ddt.created', ['number' => (string) ($ddt['ddt_number'] ?? '')]));

        return Http::redirect($response, '/admin/ddt/' . ($ddt['id'] ?? 0) . '/modifica');
    }

    /** @param array<string, string> $args */
    public function editForm(Request $request, Response $response, array $args): Response
    {
        [$ddt, $receipt] = $this->load($args);
        if ($ddt === null || $receipt === null) {
            return $this->notFound($response);
        }
        if ($ddt['status'] !== TransportDocumentRepository::STATUS_ISSUED) {
            return $this->cannotEdit($response, $receipt);
        }

        return $this->renderForm($response, $ddt, $receipt, $ddt, []);
    }

    /** @param array<string, string> $args */
    public function update(Request $request, Response $response, array $args): Response
    {
        [$ddt, $receipt] = $this->load($args);
        if ($ddt === null || $receipt === null) {
            return $this->notFound($response);
        }
        $result = $this->transport->validate((array) ($request->getParsedBody() ?? []), $ddt);
        if (!$result['ok']) {
            return $this->renderForm($response->withStatus(422), $ddt, $receipt, $result['data'], $result['errors']);
        }
        if (!$this->documents->update($ddt['id'], $result['data'])) {
            return $this->cannotEdit($response, $receipt);
        }
        $this->session->flash('success', $this->lang->t('ddt.updated', ['number' => (string) $ddt['ddt_number']]));

        return Http::redirect($response, '/admin/proforma/' . $receipt['id']);
    }

    /** @param array<string, string> $args */
    public function pdf(Request $request, Response $response, array $args): Response
    {
        [$ddt, $receipt] = $this->load($args);
        if ($ddt === null || $receipt === null) {
            return $this->notFound($response);
        }
        $pdf = $this->transport->pdf($ddt, $receipt);
        $response->getBody()->write($pdf['content']);

        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="' . $pdf['name'] . '"')
            ->withHeader('Content-Length', (string) strlen($pdf['content']));
    }

    /** @param array<string, string> $args */
    public function cancel(Request $request, Response $response, array $args): Response
    {
        [$ddt, $receipt] = $this->load($args);
        if ($ddt === null || $receipt === null) {
            return $this->notFound($response);
        }
        if ($this->documents->cancel($ddt['id'])) {
            $this->session->flash('success', $this->lang->t('ddt.cancelled', ['number' => (string) $ddt['ddt_number']]));
        }

        return Http::redirect($response, '/admin/proforma/' . $receipt['id']);
    }

    /**
     * @param array<string, string> $args
     * @return array{array<string, mixed>|null, array<string, mixed>|null} DDT e pro-forma collegata
     */
    private function load(array $args): array
    {
        $ddt = $this->documents->find((int) ($args['id'] ?? 0));

        return [$ddt, $ddt !== null ? $this->receipts->find($ddt['manual_receipt_id']) : null];
    }

    /**
     * @param array<string, mixed> $ddt
     * @param array<string, mixed> $receipt
     * @param array<string, mixed> $form valori dei campi
     * @param list<string> $errors
     */
    private function renderForm(Response $response, array $ddt, array $receipt, array $form, array $errors): Response
    {
        return $this->view->render($response, 'admin/ddt_form.twig', [
            'ddt' => $ddt,
            'receipt' => $receipt,
            'form' => $form,
            'errors' => $errors,
            'rows' => TransportDocumentService::rows($receipt['lines']),
            'reasons' => TransportDocumentService::REASONS,
            'transport_by' => TransportDocumentService::TRANSPORT_BY,
            'default_departure' => $this->config->str('CONTACT_ADDRESS'),
            'default_delivery' => TransportDocumentService::recipientAddress($receipt, $this->lang),
        ]);
    }

    /** @param array<string, mixed> $receipt */
    private function cannotEdit(Response $response, array $receipt): Response
    {
        $this->session->flash('error', $this->lang->t('ddt.cannot_edit'));

        return Http::redirect($response, '/admin/proforma/' . $receipt['id']);
    }

    private function notFound(Response $response): Response
    {
        $this->session->flash('error', $this->lang->t('ddt.not_found'));

        return Http::redirect($response, '/admin/ddt');
    }
}
