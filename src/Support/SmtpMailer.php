<?php

declare(strict_types=1);

namespace App\Support;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Invio SMTP condiviso (PHPMailer): usato da OrderMailer e AccountMailer.
 * Configurazione da .env (vedi README § Email via AWS SES).
 *
 * $to accetta anche PIÙ indirizzi separati da virgola (es. ADMIN_EMAIL con
 * admin + collaboratori): partono come un'unica email con più destinatari.
 */
final class SmtpMailer
{
    /** Email trattenute da capture() (null = si spedisce davvero). @var list<array<string, mixed>>|null */
    private ?array $captured = null;

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * Indirizzi validi da una stringa con separatore virgola (o punto e
     * virgola). Gli invalidi vengono scartati: un refuso in ADMIN_EMAIL non
     * deve far perdere l'email anche agli altri destinatari.
     *
     * @return list<string>
     */
    public static function recipients(string $to): array
    {
        $list = [];
        foreach (preg_split('/[,;]+/', $to) ?: [] as $address) {
            $address = trim($address);
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                $list[] = $address;
            }
        }

        return array_values(array_unique($list));
    }

    /**
     * Esegue $send trattenendo le email invece di spedirle: serve alla prova
     * email dell'admin (EmailTestService), che così mostra esattamente ciò che
     * producono i mailer veri, senza template né testi duplicati.
     *
     * @param callable(): void $send
     * @return list<array{to: string, subject: string, html: string, reply_to: string|null, attachments: list<array{content: string, name: string}>}>
     */
    public function capture(callable $send): array
    {
        $previous = $this->captured;
        $this->captured = [];
        try {
            $send();

            /** @var list<array{to: string, subject: string, html: string, reply_to: string|null, attachments: list<array{content: string, name: string}>}> */
            return $this->captured;
        } finally {
            $this->captured = $previous;
        }
    }

    /** Versione solo testo che accompagna l'HTML (senza il CSS e il titolo dell'intestazione). */
    public static function plainText(string $html): string
    {
        $html = (string) preg_replace('~<(head|style|script)\b.*?</\1>~is', ' ', $html);

        return trim(html_entity_decode((string) preg_replace('/\s+/', ' ', strip_tags($html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * Prova il collegamento al server di posta (connessione, TLS e
     * credenziali) senza spedire nulla. Lancia un'eccezione se non riesce.
     */
    public function checkConnection(): void
    {
        $mailer = $this->connection();
        $mailer->Timeout = 15;
        if (!$mailer->smtpConnect()) {
            throw new \RuntimeException($mailer->ErrorInfo !== '' ? $mailer->ErrorInfo : 'Il server SMTP non risponde');
        }
        $mailer->smtpClose();
    }

    /**
     * @param list<array{content: string, name: string}> $attachments PDF
     * @param array<string, string> $headers header aggiuntivi (es. List-Unsubscribe della newsletter)
     */
    public function send(string $to, string $subject, string $html, ?string $replyTo = null, array $attachments = [], array $headers = []): void
    {
        if ($this->captured !== null) {
            $this->captured[] = ['to' => $to, 'subject' => $subject, 'html' => $html, 'reply_to' => $replyTo, 'attachments' => $attachments];

            return;
        }

        // solo sviluppo/test: MAIL_TRANSPORT=file salva le email in var/mail
        // invece di spedirle (in produzione l'opzione è ignorata)
        if ($this->config->str('MAIL_TRANSPORT') === 'file' && !$this->config->isProduction()) {
            $this->writeToFile($to, $subject, $html, $headers);

            return;
        }

        $mailer = $this->connection();
        $mailer->CharSet = PHPMailer::CHARSET_UTF8;
        $mailer->setFrom(
            $this->config->str('MAIL_FROM_ADDRESS', 'noreply@shoesclothingstore.com'),
            $this->config->str('MAIL_FROM_NAME', 'SHOES & CLOTHING RESELLING'),
        );
        $recipients = self::recipients($to);
        if ($recipients === []) {
            throw new \RuntimeException("Nessun destinatario valido in \"{$to}\"");
        }
        foreach ($recipients as $address) {
            $mailer->addAddress($address);
        }
        if ($replyTo !== null) {
            $mailer->addReplyTo($replyTo);
        }
        foreach ($attachments as $attachment) {
            $mailer->addStringAttachment($attachment['content'], $attachment['name'], PHPMailer::ENCODING_BASE64, 'application/pdf');
        }
        foreach ($headers as $name => $value) {
            $mailer->addCustomHeader($name, $value);
        }
        $mailer->isHTML(true);
        $mailer->Subject = $subject;
        $mailer->Body = $html;
        $mailer->AltBody = self::plainText($html);
        $mailer->send();
    }

    /** PHPMailer già configurato sul server del .env, senza messaggio. */
    private function connection(): PHPMailer
    {
        $host = $this->config->str('SMTP_HOST');
        if ($host === '') {
            throw new \RuntimeException('SMTP non configurato (SMTP_HOST vuoto)');
        }

        $mailer = new PHPMailer(true);
        $mailer->isSMTP();
        $mailer->Host = $host;
        $mailer->Port = $this->config->int('SMTP_PORT', 587);
        $mailer->SMTPAuth = $this->config->str('SMTP_USER') !== '';
        if ($mailer->SMTPAuth) {
            $mailer->Username = $this->config->str('SMTP_USER');
            $mailer->Password = $this->config->str('SMTP_PASSWORD');
        }
        $mailer->SMTPSecure = $this->config->str('SMTP_ENCRYPTION', 'tls') === 'ssl'
            ? PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer::ENCRYPTION_STARTTLS;
        if (!$this->config->isProduction()) {
            // Mailpit e simili non hanno TLS
            $mailer->SMTPSecure = '';
            $mailer->SMTPAutoTLS = false;
        }

        return $mailer;
    }

    /** @param array<string, string> $headers */
    private function writeToFile(string $to, string $subject, string $html, array $headers): void
    {
        $dir = $this->config->rootPath() . '/var/mail';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Impossibile creare {$dir}");
        }
        $meta = ['To: ' . $to, 'Subject: ' . $subject];
        foreach ($headers as $name => $value) {
            $meta[] = $name . ': ' . $value;
        }
        $file = sprintf('%s/%s-%s.html', $dir, date('Ymd-His'), bin2hex(random_bytes(4)));
        file_put_contents($file, '<!--' . "\n" . implode("\n", $meta) . "\n-->\n" . $html);
    }
}
