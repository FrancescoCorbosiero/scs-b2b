<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\EmailTestService;
use App\Support\Config;
use App\Support\Http;
use App\Support\Lang;
use App\Support\SmtpMailer;
use App\Support\View;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** /admin/prova-email — anteprima e invio di prova di tutte le email (docs/12). */
final class AdminEmailTestController
{
    public function __construct(
        private readonly View $view,
        private readonly EmailTestService $emails,
        private readonly Config $config,
        private readonly Lang $lang,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->view->render($response, 'admin/email_test.twig', [
            'groups' => $this->emails->groups(),
            'records' => $this->emails->allRecords(),
            'max_pairs' => EmailTestService::MAX_PAIRS,
            'default_recipients' => SmtpMailer::recipients($this->config->str('ADMIN_EMAIL'))[0] ?? '',
            'server' => [
                'host' => $this->config->str('SMTP_HOST'),
                'port' => $this->config->int('SMTP_PORT', 587),
                'from' => $this->config->str('MAIL_FROM_ADDRESS', 'noreply@shoesclothingstore.com'),
                'from_name' => $this->config->str('MAIL_FROM_NAME', 'SHOES & CLOTHING RESELLING'),
                'to_file' => $this->config->str('MAIL_TRANSPORT') === 'file' && !$this->config->isProduction(),
            ],
        ]);
    }

    /** Oggetto, allegato e versione testo dell'email scelta (JSON per la pagina). */
    public function details(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        try {
            $message = $this->emails->compose(self::type($query), $query);
        } catch (\InvalidArgumentException $e) {
            return Http::json($response, ['error' => $e->getMessage()], 422);
        }

        return Http::json($response, [
            'subject' => $message['subject'],
            'reply_to' => $message['reply_to'],
            'attachments' => array_column($message['attachments'], 'name'),
            'text' => SmtpMailer::plainText($message['html']),
        ]);
    }

    /**
     * L'HTML dell'email, per il riquadro della pagina o una scheda a parte.
     * CSP propria come l'anteprima newsletter (stili inline, nessuno script),
     * ma incorniciabile dal sito stesso: frame-ancestors prevale su
     * X-Frame-Options di nginx.
     */
    public function message(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        try {
            $html = $this->emails->compose(self::type($query), $query)['html'];
        } catch (\InvalidArgumentException $e) {
            $html = '<p style="font-family:Arial,sans-serif">' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
        }
        // solo nell'anteprima: i link si aprono in una scheda nuova, non nel riquadro
        $base = '<base target="_blank">';
        $html = stripos($html, '<head>') !== false
            ? (string) preg_replace('/<head>/i', '<head>' . $base, $html, 1)
            : '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">' . $base . '</head><body>' . $html . '</body></html>';
        $response->getBody()->write($html);

        return $response
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Security-Policy', "default-src 'none'; img-src 'self' https: data:; style-src 'unsafe-inline'; font-src 'self'; frame-ancestors 'self'; form-action 'none'");
    }

    /** PDF allegato, com'è nell'email (?allegato=N, da 0). */
    public function attachment(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        try {
            $attachment = $this->emails->compose(self::type($query), $query)['attachments'][(int) ($query['allegato'] ?? 0)] ?? null;
        } catch (\InvalidArgumentException) {
            $attachment = null;
        }
        if ($attachment === null) {
            return Http::redirect($response, '/admin/prova-email');
        }
        $response->getBody()->write($attachment['content']);

        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Disposition', 'inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '-', $attachment['name']) . '"');
    }

    /** Una email a un indirizzo; la pagina ripete per ogni coppia. */
    public function send(Request $request, Response $response): Response
    {
        $body = (array) ($request->getParsedBody() ?? []);

        return Http::json($response, $this->emails->send(self::type($body), $body));
    }

    public function connection(Request $request, Response $response): Response
    {
        $result = $this->emails->checkConnection();

        return Http::json($response, [
            'ok' => $result['ok'],
            'message' => $result['ok']
                ? $this->lang->t('emailtest.server_ok')
                : $this->lang->t('emailtest.server_failed', ['error' => (string) $result['error']]),
        ]);
    }

    /** @param array<mixed> $input */
    private static function type(array $input): string
    {
        return is_string($input['tipo'] ?? null) ? $input['tipo'] : '';
    }
}
