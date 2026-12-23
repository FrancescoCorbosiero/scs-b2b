<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\MailingService;
use App\Service\NewsletterService;
use App\Support\Lang;
use App\Support\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Link delle email della newsletter (docs/11): disiscrizione e iscrizione
 * senza login, col token segreto del cliente nell'URL.
 *
 * Il GET mostra solo una conferma: lo fa il POST, così gli antivirus che
 * "aprono" i link delle email non iscrivono né disiscrivono nessuno. Il POST
 * di disiscrizione è anche quello "con un clic" dei client di posta
 * (List-Unsubscribe-Post, RFC 8058): per questo /newsletter/* è fuori dal CSRF.
 *
 * La disiscrizione vale anche per chi non è cliente e ha ricevuto un'email
 * promozionale da /admin/email (docs/14).
 */
final class NewsletterController
{
    public function __construct(
        private readonly View $view,
        private readonly Lang $lang,
        private readonly NewsletterService $newsletter,
        private readonly MailingService $mailing,
    ) {
    }

    /** @param array<string, string> $args */
    public function unsubscribeForm(Request $request, Response $response, array $args): Response
    {
        $token = (string) ($args['token'] ?? '');
        $contact = $this->mailing->contactForToken($token);

        return $contact !== null
            ? $this->render($response, 'unsubscribe_confirm', $contact, $token)
            : $this->page($response, 'unsubscribe_confirm', $token);
    }

    /** @param array<string, string> $args */
    public function unsubscribe(Request $request, Response $response, array $args): Response
    {
        $token = (string) ($args['token'] ?? '');
        $contact = $this->mailing->unsubscribeContact($token);
        if ($contact !== null) {
            return $this->render($response, 'unsubscribed_contact', $contact, '');
        }
        $user = $this->newsletter->unsubscribe($token);

        return $this->render($response, $user === null ? 'invalid' : 'unsubscribed', $user, '');
    }

    /** @param array<string, string> $args */
    public function subscribeForm(Request $request, Response $response, array $args): Response
    {
        return $this->page($response, 'subscribe_confirm', (string) ($args['token'] ?? ''));
    }

    /** @param array<string, string> $args */
    public function subscribe(Request $request, Response $response, array $args): Response
    {
        $user = $this->newsletter->subscribe((string) ($args['token'] ?? ''));

        return $this->render($response, $user === null ? 'invalid' : 'subscribed', $user, '');
    }

    private function page(Response $response, string $state, string $token): Response
    {
        $user = $this->newsletter->userForToken($token);

        return $this->render($response, $user === null ? 'invalid' : $state, $user, $token);
    }

    /** @param array<string, mixed>|null $user */
    private function render(Response $response, string $state, ?array $user, string $token): Response
    {
        // la pagina parla la lingua del cliente, non quella della sessione
        if ($user !== null && is_string($user['locale'] ?? null)) {
            $this->lang->setLocale($user['locale']);
        }

        return $this->view->render($response->withStatus($state === 'invalid' ? 404 : 200), 'pages/newsletter.twig', [
            'state' => $state,
            'token' => $token,
            'public_page' => true,
            'name' => $user !== null ? (string) $user['name'] : '',
        ]);
    }
}
