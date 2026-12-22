<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\NewsletterRepository;
use App\Service\NewsletterService;
use App\Service\NewsletterTemplates;
use App\Support\Config;
use App\Support\Http;
use App\Support\Lang;
use App\Support\Session;
use App\Support\SmtpMailer;
use App\Support\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * /admin/newsletter (docs/11): pensato per chi non è tecnico. Si scrive la
 * newsletter, si guarda l'anteprima, ci si manda una prova e si invia a tutti
 * gli iscritti; il cron la spedisce a blocchi e la pagina mostra l'avanzamento.
 * La sezione "Dettagli tecnici" (destinatari falliti, coda) è per lo sviluppatore.
 */
final class AdminNewsletterController
{
    private const TEST_EMAILS_KEY = 'newsletter_test_emails';

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Lang $lang,
        private readonly NewsletterService $newsletter,
        private readonly NewsletterRepository $repository,
        private readonly Config $config,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'admin/newsletter_list.twig', [
            'campaigns' => $this->repository->listCampaigns(),
            'audience' => $this->repository->audienceCounts(),
            'existing' => $this->repository->customersBeforeNewsletter(),
            'started_at' => $this->repository->startedAt(),
        ]);
    }

    public function createForm(Request $request, Response $response): Response
    {
        $template = $request->getQueryParams()['modello'] ?? null;
        if (!is_string($template) || !NewsletterTemplates::exists($template)) {
            return $this->view->render($response, 'admin/newsletter_templates.twig', [
                'templates' => NewsletterTemplates::keys(),
            ]);
        }

        return $this->renderForm($response, $this->newsletter->newForm($template), [], null);
    }

    public function create(Request $request, Response $response): Response
    {
        $result = $this->newsletter->validate((array) ($request->getParsedBody() ?? []));
        if (!$result['ok'] || $result['data'] === null) {
            return $this->renderForm($response->withStatus(422), $result['form'], $result['errors'], null);
        }
        $id = $this->repository->insertCampaign($result['data']);
        $this->session->flash('success', $this->lang->t('newsletter.saved'));

        return Http::redirect($response, '/admin/newsletter/' . $id);
    }

    /** @param array<string, string> $args */
    public function show(Request $request, Response $response, array $args): Response
    {
        $campaign = $this->repository->findCampaign((int) ($args['id'] ?? 0));
        if ($campaign === null) {
            return $this->notFound($response);
        }
        $stats = $this->repository->sendStats($campaign['id']);
        $audience = $this->repository->audienceCounts();
        $isInvite = $campaign['kind'] === NewsletterRepository::KIND_INVITE;
        $retryEmails = $this->session->get(self::TEST_EMAILS_KEY);
        $this->session->remove(self::TEST_EMAILS_KEY);

        return $this->view->render($response, 'admin/newsletter_detail.twig', [
            'campaign' => $campaign,
            'is_invite' => $isInvite,
            'stats' => $stats,
            'done' => $stats['sent'] + $stats['failed'] + $stats['skipped'],
            'audience' => $audience,
            'will_receive' => $isInvite ? $audience['invitable'] : $audience['subscribed'],
            'products' => $this->newsletter->productsFor((string) ($campaign['product_skus'] ?? '')),
            'template' => NewsletterTemplates::normalize((string) ($campaign['template'] ?? '')),
            'has_english' => $this->newsletter->hasEnglish($campaign),
            'problems' => $this->repository->problemSends($campaign['id']),
            'test_emails' => is_string($retryEmails) ? $retryEmails : (SmtpMailer::recipients($this->config->str('ADMIN_EMAIL'))[0] ?? ''),
            'per_minute' => $this->perMinute(),
        ]);
    }

    /** @param array<string, string> $args */
    public function editForm(Request $request, Response $response, array $args): Response
    {
        $campaign = $this->editableCampaign($args);
        if ($campaign === null) {
            return $this->cannotEdit($response, (int) ($args['id'] ?? 0));
        }

        return $this->renderForm($response, $this->newsletter->formFromCampaign($campaign), [], $campaign);
    }

    /** @param array<string, string> $args */
    public function update(Request $request, Response $response, array $args): Response
    {
        $campaign = $this->editableCampaign($args);
        if ($campaign === null) {
            return $this->cannotEdit($response, (int) ($args['id'] ?? 0));
        }
        $result = $this->newsletter->validate((array) ($request->getParsedBody() ?? []));
        if (!$result['ok'] || $result['data'] === null) {
            return $this->renderForm($response->withStatus(422), $result['form'], $result['errors'], $campaign);
        }
        $this->repository->updateCampaign($campaign['id'], $result['data']);
        $this->session->flash('success', $this->lang->t('newsletter.saved'));

        return Http::redirect($response, '/admin/newsletter/' . $campaign['id']);
    }

    /**
     * Anteprima a pagina intera (nuova scheda): l'HTML esatto dell'email.
     * Ha una CSP propria perché le email usano stili inline e immagini esterne,
     * ma nessuno script.
     *
     * @param array<string, string> $args
     */
    public function preview(Request $request, Response $response, array $args): Response
    {
        $campaign = $this->repository->findCampaign((int) ($args['id'] ?? 0));
        if ($campaign === null) {
            return $this->notFound($response);
        }
        $locale = ($request->getQueryParams()['lingua'] ?? 'it') === 'en' ? 'en' : 'it';

        return $this->emailPage($response, $this->newsletter->render($campaign, $locale, $this->lang->tIn($locale, 'newsletter_email.sample_name'), null)['html']);
    }

    /**
     * Esempio di un modello, dalla pagina in cui si sceglie.
     *
     * @param array<string, string> $args
     */
    public function templatePreview(Request $request, Response $response, array $args): Response
    {
        $template = (string) ($args['modello'] ?? '');
        if (!NewsletterTemplates::exists($template)) {
            return $this->notFound($response);
        }
        $locale = ($request->getQueryParams()['lingua'] ?? 'it') === 'en' ? 'en' : 'it';

        return $this->emailPage($response, $this->newsletter->renderSample($template, $locale)['html']);
    }

    private function emailPage(Response $response, string $html): Response
    {
        $response->getBody()->write($html);

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('X-Robots-Tag', 'noindex, nofollow')
            ->withHeader('Content-Security-Policy', "default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline'; font-src 'self'; frame-ancestors 'none'; form-action 'none'");
    }

    /** @param array<string, string> $args */
    public function test(Request $request, Response $response, array $args): Response
    {
        $campaign = $this->repository->findCampaign((int) ($args['id'] ?? 0));
        if ($campaign === null) {
            return $this->notFound($response);
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $emails = is_string($body['emails'] ?? null) ? $body['emails'] : '';
        $locale = ($body['locale'] ?? 'it') === 'en' ? 'en' : 'it';
        $result = $this->newsletter->sendTest($campaign, $emails, $locale);
        if ($result['sent'] !== []) {
            $this->session->flash('success', $this->lang->t('newsletter.test_sent', ['emails' => implode(', ', $result['sent'])]));
        }
        if (!$result['ok']) {
            $this->session->flash('error', (string) $result['error']);
            // il campo si ripresenta com'era (o solo con chi non l'ha ricevuta),
            // per correggere e riprovare senza riscrivere tutto
            $this->session->set(self::TEST_EMAILS_KEY, $result['sent'] === [] ? $emails : implode(', ', $result['failed']));
        }

        return Http::redirect($response, '/admin/newsletter/' . $campaign['id']);
    }

    /** @param array<string, string> $args */
    public function send(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $result = $this->newsletter->start($id);
        if ($result['ok']) {
            $this->session->flash('success', $this->lang->t('newsletter.started', ['count' => (string) $result['count']]));
        } else {
            $this->session->flash('error', (string) $result['error']);
        }

        return Http::redirect($response, '/admin/newsletter/' . $id);
    }

    public function invite(Request $request, Response $response): Response
    {
        $result = $this->newsletter->startInvite();
        if ($result['ok']) {
            $this->session->flash('success', $this->lang->t('newsletter.invite_started', ['count' => (string) $result['count']]));
        } else {
            $this->session->flash('error', (string) $result['error']);
        }

        return Http::redirect($response, '/admin/newsletter');
    }

    /** Clienti di prima della newsletter: consenso dichiarato dal titolare (docs/11). */
    public function enroll(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);
        $ids = array_map('intval', array_filter((array) ($body['users'] ?? []), 'is_numeric'));
        $note = $body['note'] ?? '';
        $result = $this->newsletter->enrollExisting(array_values($ids), is_string($note) ? $note : '');
        if ($result['ok']) {
            $this->session->flash('success', $this->lang->t('newsletter.enrolled', ['count' => (string) $result['count']]));
        } else {
            $this->session->flash('error', (string) $result['error']);
        }

        return Http::redirect($response, '/admin/newsletter');
    }

    /** @param array<string, string> $args */
    public function stop(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        if ($this->repository->cancel($id)) {
            $this->session->flash('success', $this->lang->t('newsletter.stopped'));
        }

        return Http::redirect($response, '/admin/newsletter/' . $id);
    }

    /** @param array<string, string> $args */
    public function retry(Request $request, Response $response, array $args): Response
    {
        $id = (int) ($args['id'] ?? 0);
        $count = $this->repository->retryFailed($id);
        $this->session->flash('success', $this->lang->t('newsletter.retried', ['count' => (string) $count]));

        return Http::redirect($response, '/admin/newsletter/' . $id);
    }

    /** @param array<string, string> $args */
    public function duplicate(Request $request, Response $response, array $args): Response
    {
        $newId = $this->newsletter->duplicate((int) ($args['id'] ?? 0));
        if ($newId === null) {
            return $this->notFound($response);
        }
        $this->session->flash('success', $this->lang->t('newsletter.duplicated'));

        return Http::redirect($response, '/admin/newsletter/' . $newId . '/modifica');
    }

    /** @param array<string, string> $args */
    public function delete(Request $request, Response $response, array $args): Response
    {
        if ($this->repository->deleteDraft((int) ($args['id'] ?? 0))) {
            $this->session->flash('success', $this->lang->t('newsletter.deleted'));
        }

        return Http::redirect($response, '/admin/newsletter');
    }

    /** Ricerca prodotti per l'editor: nome, brand, immagine e stock. MAI prezzi. */
    public function products(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams()['q'] ?? '';

        return Http::json($response, [
            'products' => is_string($q) ? $this->repository->searchProducts(mb_substr($q, 0, 100)) : [],
        ]);
    }

    /**
     * @param array<string, string> $form
     * @param list<string> $errors
     * @param array<string, mixed>|null $campaign
     */
    private function renderForm(Response $response, array $form, array $errors, ?array $campaign): Response
    {
        return $this->view->render($response, 'admin/newsletter_form.twig', [
            'form' => $form,
            'errors' => $errors,
            'campaign' => $campaign,
            'selected_products' => $this->newsletter->productsFor($form['product_skus']),
            'max_products' => NewsletterService::MAX_PRODUCTS,
            'template' => NewsletterTemplates::get($form['template']),
            'english_defaults' => $form['template'] === NewsletterTemplates::CUSTOM ? [] : [
                'subject' => $this->newsletter->templateText($form['template'], 'subject', 'en'),
                'title' => $this->newsletter->templateText($form['template'], 'title', 'en'),
                'message' => $this->newsletter->templateText($form['template'], 'message', 'en'),
            ],
        ]);
    }

    /**
     * @param array<string, string> $args
     * @return array<string, mixed>|null
     */
    private function editableCampaign(array $args): ?array
    {
        $campaign = $this->repository->findCampaign((int) ($args['id'] ?? 0));

        return $campaign !== null
            && $campaign['status'] === NewsletterRepository::STATUS_DRAFT
            && $campaign['kind'] === NewsletterRepository::KIND_NEWSLETTER ? $campaign : null;
    }

    private function cannotEdit(Response $response, int $id): Response
    {
        $this->session->flash('error', $this->lang->t('newsletter.cannot_edit'));

        return Http::redirect($response, $id > 0 ? '/admin/newsletter/' . $id : '/admin/newsletter');
    }

    private function notFound(Response $response): Response
    {
        $this->session->flash('error', $this->lang->t('newsletter.not_found'));

        return Http::redirect($response, '/admin/newsletter');
    }

    private function perMinute(): int
    {
        return max(1, $this->config->int('NEWSLETTER_PER_MINUTE', 60));
    }
}
