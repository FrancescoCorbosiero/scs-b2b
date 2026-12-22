<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\LegalPages;
use App\Support\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Privacy, cookie e condizioni di vendita (docs/13-legal.md): pubbliche, noindex. */
final class LegalController
{
    public function __construct(
        private readonly View $view,
        private readonly LegalPages $legal,
    ) {
    }

    public function privacy(Request $request, Response $response): Response
    {
        return $this->show($response, 'privacy');
    }

    public function cookie(Request $request, Response $response): Response
    {
        return $this->show($response, 'cookie');
    }

    public function terms(Request $request, Response $response): Response
    {
        return $this->show($response, 'terms');
    }

    private function show(Response $response, string $name): Response
    {
        return $this->view->render($response, 'legal/page.twig', [
            'public_page' => true,
            'doc' => $this->legal->document($name),
            'version' => LegalPages::VERSION,
        ]);
    }
}
