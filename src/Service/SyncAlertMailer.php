<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\SyncLogRepository;
use App\Support\Config;
use App\Support\SmtpMailer;
use Psr\Log\LoggerInterface;

/**
 * Email all'admin quando il download del feed cambia stato: al PRIMO
 * fallimento dopo un sync riuscito e quando torna a funzionare. Niente email
 * a ogni giro fallito (il cron gira ogni 2 ore): lo stato corrente si vede
 * in dashboard. Destinatari: SYNC_ALERT_EMAIL, se vuoto ADMIN_EMAIL;
 * SYNC_ALERT_EMAIL=off le spegne. In italiano, come tutte le email admin.
 */
final class SyncAlertMailer
{
    public function __construct(
        private readonly SyncLogRepository $syncLogs,
        private readonly SmtpMailer $smtp,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Da chiamare a sync del feed concluso (riga $logId già chiusa). Non lancia mai. */
    public function feedFinished(int $logId, string $status, ?string $message): void
    {
        try {
            $this->notify($logId, $status, $message);
        } catch (\Throwable $e) {
            $this->logger->error('Avviso sync non valutato', ['error' => $e->getMessage()]);
        }
    }

    private function notify(int $logId, string $status, ?string $message): void
    {
        $previous = $this->syncLogs->latestFeed($logId);
        $wasOk = $previous === null || $previous['status'] === 'ok';
        if ($status === 'ok' && !$wasOk) {
            $this->send($this->restoredMessage());
        } elseif ($status !== 'ok' && $wasOk) {
            $this->send($this->failedMessage((string) $message));
        }
    }

    /** @return array{subject: string, html: string} */
    public function restoredMessage(): array
    {
        return $this->message(
            'Sync feed ripristinato',
            '<p>Il download del feed GoldenSneakers è tornato a funzionare: il catalogo e i siti collegati '
            . '(API catalogo) sono di nuovo aggiornati.</p>',
        );
    }

    /** @return array{subject: string, html: string} */
    public function failedMessage(string $error): array
    {
        return $this->message(
            'Sync feed FALLITO — catalogo non aggiornato',
            '<p>Il download del feed GoldenSneakers è fallito. Il catalogo resta com\'era all\'ultimo sync '
            . 'riuscito e lo stesso listino (vecchio) esce verso i siti collegati, es. ignaziodalto.</p>'
            . '<p><strong>Errore:</strong></p><pre style="white-space:pre-wrap">'
            . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</pre>'
            . '<p>Il cron riprova da solo; non arriveranno altre email finché il sync non torna a funzionare.</p>',
        );
    }

    /** @return array{subject: string, html: string} */
    private function message(string $subject, string $body): array
    {
        $url = rtrim($this->config->str('APP_URL', 'https://b2b.shoesclothingstore.com'), '/') . '/admin/sync';

        return [
            'subject' => '[B2B] ' . $subject,
            'html' => $body . '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Storico dei sync</a></p>',
        ];
    }

    /** @param array{subject: string, html: string} $message */
    private function send(array $message): void
    {
        $to = $this->config->str('SYNC_ALERT_EMAIL');
        if (strtolower($to) === 'off') {
            return;
        }
        if ($to === '') {
            $to = $this->config->str('ADMIN_EMAIL', 'info@shoesclothingstore.com');
        }

        try {
            $this->smtp->send($to, $message['subject'], $message['html']);
        } catch (\Throwable $e) {
            // un'email non partita non deve far fallire il sync
            $this->logger->error('Email di avviso sync non inviata', ['error' => $e->getMessage()]);
        }
    }
}
