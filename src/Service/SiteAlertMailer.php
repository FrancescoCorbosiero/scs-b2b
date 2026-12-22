<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\LinkedSiteRepository;
use App\Support\Config;
use App\Support\SmtpMailer;
use Psr\Log\LoggerInterface;

/**
 * Email all'admin quando un sito collegato smette di leggere il listino
 * (stato rosso: fermo oltre la sua tolleranza o con un token non più valido)
 * e quando riprende. Una email per cambio di stato, mai a ogni controllo:
 * linked_sites.alert_state ricorda l'ultimo stato notificato.
 *
 * Gira da bin/check-sites.php (sidecar cron, ogni 10 minuti). Destinatario:
 * l'email avvisi del sito, se vuota SYNC_ALERT_EMAIL, se vuota ADMIN_EMAIL;
 * SYNC_ALERT_EMAIL=off spegne quelle senza un'email propria. Avvisi spenti
 * per il sito o sito sospeso: nessuna email. In italiano (email admin).
 */
final class SiteAlertMailer
{
    public function __construct(
        private readonly LinkedSiteRepository $sites,
        private readonly LinkedSiteService $linkedSites,
        private readonly SmtpMailer $smtp,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return int email tentate (inviate o fallite) */
    public function checkAll(?int $now = null): int
    {
        $now ??= time();
        $this->linkedSites->importEnvToken();
        $attempts = 0;
        foreach ($this->sites->all() as $site) {
            try {
                $attempts += $this->check($site, $now);
            } catch (\Throwable $e) {
                $this->logger->error('Avviso sito collegato non valutato', ['site' => $site['id'], 'error' => $e->getMessage()]);
            }
        }

        return $attempts;
    }

    /** @param array<string, mixed> $site */
    private function check(array $site, int $now): int
    {
        $id = (int) $site['id'];
        $notified = (string) $site['alert_state'];
        $health = $this->linkedSites->health($site, $now);

        // sospeso o avvisi spenti: si azzera senza scrivere a nessuno
        if ($health['state'] === 'off' || !(int) $site['alerts_enabled']) {
            if ($notified === 'error') {
                $this->sites->setAlertState($id, 'ok');
            }

            return 0;
        }

        if ($health['state'] === 'error' && $notified !== 'error') {
            $this->sites->setAlertState($id, 'error');

            return $this->send($site, $this->downMessage($site, $health));
        }
        if ($health['state'] === 'ok' && $notified === 'error') {
            $this->sites->setAlertState($id, 'ok');

            return $this->send($site, $this->restoredMessage($site));
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $site
     * @param array<string, mixed> $health da LinkedSiteService::health()
     * @return array{subject: string, html: string}
     */
    public function downMessage(array $site, array $health): array
    {
        $why = $health['reason'] === 'unauthorized'
            ? 'Le sue chiamate vengono rifiutate (401): usa un token non più valido, per esempio dopo una rotazione'
                . ' senza aggiornare il suo .env.'
            : 'Non legge il listino da più di ' . (int) $health['stale_minutes'] . ' minuti: il sito è giù o non'
                . ' raggiunge l\'API.';
        $last = $health['last_ok_at'] !== null
            ? 'Ultima lettura riuscita: ' . self::e((string) $health['last_ok_at']) . '.'
            : 'Non ha mai letto il listino.';

        return $this->message($site, 'Sito collegato FERMO: ' . $site['name'], '<p>Il sito collegato <strong>' . self::e((string) $site['name']) . '</strong> non è aggiornato.</p>'
            . '<p>' . self::e($why) . '</p><p>' . $last . '</p>'
            . '<p>I suoi clienti vedono l\'ultimo listino che ha scaricato. Non arriveranno altre email finché non'
            . ' riprende a leggere.</p>');
    }

    /**
     * @param array<string, mixed> $site
     * @return array{subject: string, html: string}
     */
    public function restoredMessage(array $site): array
    {
        return $this->message(
            $site,
            'Sito collegato ripristinato: ' . $site['name'],
            '<p>Il sito collegato <strong>' . self::e((string) $site['name']) . '</strong> è tornato a leggere il listino'
            . ' dall\'API catalogo.</p>',
        );
    }

    /**
     * @param array<string, mixed> $site
     * @return array{subject: string, html: string}
     */
    private function message(array $site, string $subject, string $body): array
    {
        $url = rtrim($this->config->str('APP_URL', 'https://b2b.shoesclothingstore.com'), '/')
            . '/admin/integrazioni#sito-' . (int) $site['id'];

        return ['subject' => '[B2B] ' . $subject, 'html' => $body . '<p><a href="' . self::e($url) . '">Apri Integrazioni</a></p>'];
    }

    /**
     * @param array<string, mixed> $site
     * @param array{subject: string, html: string} $message
     */
    private function send(array $site, array $message): int
    {
        $to = trim((string) ($site['alert_email'] ?? ''));
        if ($to === '') {
            $to = $this->config->str('SYNC_ALERT_EMAIL');
            if (strtolower($to) === 'off') {
                return 0;
            }
            if ($to === '') {
                $to = $this->config->str('ADMIN_EMAIL', 'info@shoesclothingstore.com');
            }
        }

        try {
            $this->smtp->send($to, $message['subject'], $message['html']);
        } catch (\Throwable $e) {
            $this->logger->error('Email di avviso sito collegato non inviata', ['site' => $site['id'], 'error' => $e->getMessage()]);
        }

        return 1;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
