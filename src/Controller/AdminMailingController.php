<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\MailingRepository;
use App\Repository\NewsletterRepository;
use App\Service\MailingService;
use App\Support\AddressList;
use App\Support\Config;
use App\Support\Http;
use App\Support\Lang;
use App\Support\Session;
use App\Support\SmtpMailer;
use App\Support\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * /admin/email (docs/14): scrive un'email libera, sceglie i destinatari
 * (indirizzi, clienti, liste), la controlla, la prova e la invia.
 */
final class AdminMailingController
{
    private const TEST_EMAILS_KEY = 'mailing_test_emails';

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Lang $lang,
        private readonly MailingService $mailing,
        private readonly MailingRepository $lists,
        private readonly NewsletterRepository $messages,
        private readonly Config $config,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'admin/mailing_index.twig', [
            'messages' => $this->messages->listCampaigns(true),
            'lists' => $this->lists->lists(),
        ]);
    }

    // ── Messaggio ────────────────────────────────────────────────────

    public function createForm(Request $request, Response $response): Response
    {
        $form = $this->mailing->emptyForm();
        $list = $request->getQueryParams()['lista'] ?? null;
        if (is_string($list) && ctype_digit($list)) {
            $form['list_ids'] = [(int) $list];
        }

        return $this->renderForm($response, $form, [], null);
    }

    public function create(Request $request, Response $response): Response
    {
        $result = $this->mailing->validate((array) ($request->getParsedBody() ?? []));
        if (!$result['ok'] || $result['data'] === null) {
            return $this->renderForm($response->withStatus(422), $result['form'], $result['errors'], null);
        }

        return Http::redirect($response, '/admin/email/' . $this->mailing->create($result['data']));
    }

    /** @param array<string, string> $args */
    public function editForm(Request $request, Response $response, array $args): Response
    {
        $message = $this->draft($args);

        return $message === null
            ? $this->cannotEdit($response, $args)
            : $this->renderForm($response, $this->mailing->form($message), [], $message['id']);
    }

    /** @param array<string, string> $args */
    public function update(Request $request, Response $response, array $args): Response
    {
        $message = $this->draft($args);
        if ($message === null) {
            return $this->cannotEdit($response, $args);
        }
        $result = $this->mailing->validate((array) ($request->getParsedBody() ?? []));
        if (!$result['ok'] || $result['data'] === null) {
            return $this->renderForm($response->withStatus(422), $result['form'], $result['errors'], $message['id']);
        }
        $this->messages->updateCampaign($message['id'], $result['data']);

        return Http::redirect($response, '/admin/email/' . $message['id']);
    }

    /** @param array<string, string> $args */
    public function show(Request $request, Response $response, array $args): Response
    {
        $message = $this->messages->findFree((int) ($args['id'] ?? 0));
        if ($message === null) {
            return $this->notFound($response);
        }
        $form = $this->mailing->form($message);
        $stats = $this->messages->sendStats($message['id']);
        $retryEmails = $this->session->get(self::TEST_EMAILS_KEY);
        $this->session->remove(self::TEST_EMAILS_KEY);

        return $this->view->render($response, 'admin/mailing_detail.twig', [
            'message' => $message,
            'form' => $form,
            'audience' => $message['status'] === NewsletterRepository::STATUS_DRAFT ? $this->mailing->resolve($form) : null,
            'stats' => $stats,
            'done' => $stats['sent'] + $stats['failed'] + $stats['skipped'],
            'problems' => $this->messages->problemSends($message['id']),
            'test_emails' => is_string($retryEmails) ? $retryEmails : (SmtpMailer::recipients($this->config->str('ADMIN_EMAIL'))[0] ?? ''),
            'per_minute' => max(1, $this->config->int('NEWSLETTER_PER_MINUTE', 60)),
        ]);
    }

    /** @param array<string, string> $args */
    public function preview(Request $request, Response $response, array $args): Response
    {
        $message = $this->messages->findFree((int) ($args['id'] ?? 0));
        if ($message === null) {
            return $this->notFound($response);
        }

        return $this->emailPage($response, $this->sample($this->mailing->form($message)));
    }

    /** Anteprima dell'email che si sta scrivendo, non ancora salvata. */
    public function previewDraft(Request $request, Response $response): Response
    {
        return $this->emailPage($response, $this->sample($this->mailing->readForm((array) ($request->getParsedBody() ?? []))));
    }

    /** Il foglio dell'editor visuale (iframe). */
    public function editorPage(Request $request, Response $response): Response
    {
        return $this->emailPage($response, $this->mailing->editorPage());
    }

    /** @param array<string, string> $args */
    public function test(Request $request, Response $response, array $args): Response
    {
        $message = $this->messages->findFree((int) ($args['id'] ?? 0));
        if ($message === null) {
            return $this->notFound($response);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $emails = is_string($body['emails'] ?? null) ? $body['emails'] : '';
        $result = $this->mailing->sendTest($this->mailing->form($message), $emails);
        if ($result['sent'] !== []) {
            $this->session->flash('success', $this->lang->t('newsletter.test_sent', ['emails' => implode(', ', $result['sent'])]));
        }
        if (!$result['ok']) {
            $this->session->flash('error', (string) $result['error']);
            $this->session->set(self::TEST_EMAILS_KEY, $result['sent'] === [] ? $emails : implode(', ', $result['failed']));
        }

        return Http::redirect($response, '/admin/email/' . $message['id']);
    }

    /** @param array<string, string> $args */
    public function send(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $result = $this->mailing->start($id);
        $this->session->flash(
            $result['ok'] ? 'success' : 'error',
            $result['ok'] ? $this->lang->t('mailing.started', ['count' => (string) $result['count']]) : (string) $result['error'],
        );

        return Http::redirect($response, '/admin/email/' . $id);
    }

    /** @param array<string, string> $args */
    public function stop(Request $request, Response $response, array $args): Response
    {
        $message = $this->messages->findFree((int) ($args['id'] ?? 0));
        if ($message === null) {
            return $this->notFound($response);
        }
        if ($this->messages->cancel($message['id'])) {
            $this->session->flash('success', $this->lang->t('newsletter.stopped'));
        }

        return Http::redirect($response, '/admin/email/' . $message['id']);
    }

    /** @param array<string, string> $args */
    public function retry(Request $request, Response $response, array $args): Response
    {
        $message = $this->messages->findFree((int) ($args['id'] ?? 0));
        if ($message === null) {
            return $this->notFound($response);
        }
        $count = $this->messages->retryFailed($message['id']);
        $this->session->flash('success', $this->lang->t('newsletter.retried', ['count' => (string) $count]));

        return Http::redirect($response, '/admin/email/' . $message['id']);
    }

    /** @param array<string, string> $args */
    public function duplicate(Request $request, Response $response, array $args): Response
    {
        $id = $this->mailing->duplicate((int) ($args['id'] ?? 0));
        if ($id === null) {
            return $this->notFound($response);
        }
        $this->session->flash('success', $this->lang->t('newsletter.duplicated'));

        return Http::redirect($response, '/admin/email/' . $id . '/modifica');
    }

    /** @param array<string, string> $args */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $message = $this->draft($args);
        if ($message !== null && $this->messages->deleteDraft($message['id'])) {
            $this->session->flash('success', $this->lang->t('newsletter.deleted'));
        }

        return Http::redirect($response, '/admin/email');
    }

    // ── Liste ────────────────────────────────────────────────────────

    public function listCreateForm(Request $request, Response $response): Response
    {
        return $this->renderList($response, null, ['name' => '', 'consent_note' => '', 'members' => ''], []);
    }

    /** @param array<string, string> $args */
    public function listEditForm(Request $request, Response $response, array $args): Response
    {
        $list = $this->lists->findList((int) ($args['id'] ?? 0));
        if ($list === null) {
            return $this->notFound($response);
        }

        return $this->renderList($response, $list['id'], [
            'name' => $list['name'],
            'consent_note' => $list['consent_note'],
            'members' => AddressList::format($this->lists->members($list['id'])),
        ], []);
    }

    /** @param array<string, string> $args */
    public function listSave(Request $request, Response $response, array $args): Response
    {
        $id = isset($args['id']) ? (int) $args['id'] : null;
        if ($id !== null && $this->lists->findList($id) === null) {
            return $this->notFound($response);
        }
        $result = $this->mailing->saveList($id, (array) ($request->getParsedBody() ?? []));
        if (!$result['ok']) {
            return $this->renderList($response->withStatus(422), $id, $result['form'], $result['errors']);
        }
        $this->session->flash('success', $this->lang->t('mailing.list_saved', ['name' => $result['form']['name'], 'count' => (string) $result['count']]));

        return Http::redirect($response, '/admin/email');
    }

    /** @param array<string, string> $args */
    public function listDelete(Request $request, Response $response, array $args): Response
    {
        if ($this->lists->deleteList((int) ($args['id'] ?? 0))) {
            $this->session->flash('success', $this->lang->t('mailing.list_deleted'));
        }

        return Http::redirect($response, '/admin/email');
    }

    // ── Utilità ──────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $form
     * @param list<string> $errors
     */
    private function renderForm(Response $response, array $form, array $errors, ?int $id): Response
    {
        return $this->view->render($response, 'admin/mailing_form.twig', [
            'form' => $form,
            'errors' => $errors,
            'id' => $id,
            'customers' => $this->activeCustomers(),
            'lists' => $this->lists->lists(),
        ]);
    }

    /**
     * @param array{name: string, consent_note: string, members: string} $form
     * @param list<string> $errors
     */
    private function renderList(Response $response, ?int $id, array $form, array $errors): Response
    {
        return $this->view->render($response, 'admin/mailing_list.twig', [
            'form' => $form,
            'errors' => $errors,
            'id' => $id,
            'customers' => $this->activeCustomers(),
        ]);
    }

    /** @return list<array{id: int, email: string, name: string, company: string, subscribed: bool}> */
    private function activeCustomers(): array
    {
        $active = array_filter($this->lists->customers(), static fn (array $c): bool => $c['active']);

        return array_values(array_map(static fn (array $c): array => [
            'id' => $c['id'],
            'email' => $c['email'],
            'name' => $c['name'],
            'company' => $c['company'],
            'subscribed' => $c['subscribed'],
        ], $active));
    }

    /** @param array<string, mixed> $form */
    private function sample(array $form): string
    {
        return $this->mailing->render($form, $this->lang->tIn('it', 'newsletter_email.sample_name'))['html'];
    }

    /**
     * HTML d'email in un riquadro del sito: stili inline ammessi, nessuno
     * script. frame-ancestors prevale su X-Frame-Options di nginx.
     */
    private function emailPage(Response $response, string $html): Response
    {
        $response->getBody()->write($html);

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Security-Policy', "default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline' https:; font-src 'self' https:; frame-ancestors 'self'; form-action 'none'; base-uri 'none'");
    }

    /**
     * @param array<string, string> $args
     * @return array<string, mixed>|null
     */
    private function draft(array $args): ?array
    {
        $message = $this->messages->findFree((int) ($args['id'] ?? 0));

        return $message !== null && $message['status'] === NewsletterRepository::STATUS_DRAFT ? $message : null;
    }

    /** @param array<string, string> $args */
    private function cannotEdit(Response $response, array $args): Response
    {
        $this->session->flash('error', $this->lang->t('mailing.cannot_edit'));

        return Http::redirect($response, '/admin/email/' . (int) ($args['id'] ?? 0));
    }

    private function notFound(Response $response): Response
    {
        $this->session->flash('error', $this->lang->t('mailing.not_found'));

        return Http::redirect($response, '/admin/email');
    }
}
