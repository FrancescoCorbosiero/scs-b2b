<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\LegalPages;
use App\Support\Config;
use App\Support\Session;
use App\Support\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;

/** Privacy, cookie e condizioni di vendita (docs/12-legal.md): pubbliche, noindex. */
final class LegalController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Config $config,
        private readonly LegalPages $legal,
    ) {
    }

    public function privacy(Request $request, Response $response): Response
    {
        return $this->show($request, $response, 'privacy');
    }

    public function cookie(Request $request, Response $response): Response
    {
        return $this->show($request, $response, 'cookie');
    }

    public function terms(Request $request, Response $response): Response
    {
        return $this->show($request, $response, 'terms');
    }

    private function show(Request $request, Response $response, string $name): Response
    {
        $published = LegalPages::isPublished($this->config);
        if (!$published && !$this->session->isAdminAuthed()) {
            throw new HttpNotFoundException($request);
        }

        return $this->view->render($response, 'legal/page.twig', [
            'public_page' => true,
            'doc' => $this->legal->document($name),
            'draft' => !$published,
            'version' => LegalPages::VERSION,
        ]);
    }
}
