<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\OrderRequestRepository;
use App\Repository\UserRepository;
use App\Repository\VatRateRepository;
use App\Service\Discount;
use App\Service\ShippingAddress;
use App\Service\UserService;
use App\Support\Http;
use App\Support\Lang;
use App\Support\Session;
use App\Support\TwigExtension;
use App\Support\View;
use App\Support\XlsxWriter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * /admin/clienti: creazione account con invito via email (link monouso per
 * impostare la password — mai password in chiaro), reinvio link, attiva/disattiva,
 * dati di spedizione, export XLSX della lista.
 */
final class AdminUserController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly UserService $userService,
        private readonly UserRepository $users,
        private readonly VatRateRepository $vatRates,
        private readonly Lang $lang,
        private readonly XlsxWriter $xlsx,
        private readonly OrderRequestRepository $orders,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        $lastAddress = $this->orders->lastAddressByUser();
        $users = array_map(static fn (array $user): array => $user + [
            'ship' => ShippingAddress::forCustomer($user, $lastAddress[(int) $user['id']] ?? null),
        ], $this->users->all());

        return $this->view->render($response, 'admin/users.twig', [
            'users' => $users,
            'vat_countries' => $this->vatRates->all(),
        ]);
    }

    /** Download XLSX di tutti gli account (stesse colonne/stato della lista). */
    public function export(Request $request, Response $response): Response
    {
        $table = $this->userService->exportTable();
        $path = $this->xlsx->write('Clienti', $table['headers'], $table['rows']);
        $content = (string) file_get_contents($path);
        @unlink($path);

        $response->getBody()->write($content);

        return $response
            ->withHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->withHeader('Content-Disposition', 'attachment; filename="clienti-' . date('Ymd-Hi') . '.xlsx"')
            ->withHeader('Content-Length', (string) strlen($content))
            ->withHeader('Cache-Control', 'no-store');
    }

    public function create(Request $request, Response $response): Response
    {
        $result = $this->userService->create((array) ($request->getParsedBody() ?? []));
        if (!$result['ok']) {
            foreach ($result['errors'] as $error) {
                $this->session->flash('error', $error);
            }
        } elseif ($result['email_sent']) {
            $this->session->flash('success', $this->lang->t('users.created_invited'));
        } else {
            $this->session->flash('error', $this->lang->t('users.created_email_failed'));
        }

        return Http::redirect($response, '/admin/clienti');
    }

    /**
     * Sconto fisso del cliente in percentuale; vuoto o 0 = nessuno sconto.
     *
     * @param array<string, string> $args
     */
    public function saveDiscount(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $raw = is_string($body['discount_percent'] ?? null) ? trim($body['discount_percent']) : '';
        $percent = Discount::isBlank($raw) ? 0.0 : Discount::parse('percent', $raw);
        $user = $this->users->find((int) ($args['id'] ?? 0));
        if ($user === null) {
            $this->session->flash('error', $this->lang->t('admin.order_not_found'));
        } elseif ($percent === null) {
            $this->session->flash('error', $this->lang->t('proforma.error_discount_percent'));
        } else {
            $this->users->setDiscount((int) $user['id'], $percent);
            $this->session->flash('success', $this->lang->t($percent > 0 ? 'users.discount_saved' : 'users.discount_removed', [
                'name' => (string) $user['name'],
                'percent' => TwigExtension::formatRate($percent),
            ]));
        }

        return Http::redirect($response, '/admin/clienti');
    }

    /** @param array<string, string> $args */
    public function saveShipping(Request $request, Response $response, array $args): Response
    {
        $user = $this->users->find((int) ($args['id'] ?? 0));
        if ($user === null) {
            $this->session->flash('error', $this->lang->t('admin.order_not_found'));

            return Http::redirect($response, '/admin/clienti');
        }
        $result = $this->userService->updateShipping((int) $user['id'], (array) ($request->getParsedBody() ?? []));
        foreach ($result['errors'] as $error) {
            $this->session->flash('error', $error);
        }
        if ($result['ok']) {
            $this->session->flash('success', $this->lang->t('users.shipping_saved', ['name' => (string) $user['name']]));
        }

        return Http::redirect($response, '/admin/clienti');
    }

    /** Reinvia il link di accesso (invito se senza password, altrimenti reset). */
    /** @param array<string, string> $args */
    public function sendLink(Request $request, Response $response, array $args): Response
    {
        $userId = (int) ($args['id'] ?? 0);
        if ($this->users->find($userId) === null) {
            $this->session->flash('error', $this->lang->t('admin.order_not_found'));
        } elseif ($this->userService->sendAccessLink($userId)) {
            $this->session->flash('success', $this->lang->t('users.link_sent'));
        } else {
            $this->session->flash('error', $this->lang->t('users.link_failed'));
        }

        return Http::redirect($response, '/admin/clienti');
    }

    /** @param array<string, string> $args */
    public function toggleActive(Request $request, Response $response, array $args): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $active = ($body['active'] ?? '') === '1';
        if ($this->users->setActive((int) ($args['id'] ?? 0), $active)) {
            $this->session->flash('success', $this->lang->t($active ? 'users.activated' : 'users.deactivated'));
        } else {
            $this->session->flash('error', $this->lang->t('admin.order_not_found'));
        }

        return Http::redirect($response, '/admin/clienti');
    }
}
