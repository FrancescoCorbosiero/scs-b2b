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
     * @param array{content: string, name: string}|null $attachment
     * @param array<string, string> $headers header aggiuntivi (es. List-Unsubscribe della newsletter)
     */
    public function send(string $to, string $subject, string $html, ?string $replyTo = null, ?array $attachment = null, array $headers = []): void
    {
        // solo sviluppo/test: MAIL_TRANSPORT=file salva le email in var/mail
        // invece di spedirle (in produzione l'opzione è ignorata)
        if ($this->config->str('MAIL_TRANSPORT') === 'file' && !$this->config->isProduction()) {
            $this->writeToFile($to, $subject, $html, $headers);

            return;
        }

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
        if ($attachment !== null) {
            $mailer->addStringAttachment($attachment['content'], $attachment['name'], PHPMailer::ENCODING_BASE64, 'application/pdf');
        }
        foreach ($headers as $name => $value) {
            $mailer->addCustomHeader($name, $value);
        }
        $mailer->isHTML(true);
        $mailer->Subject = $subject;
        $mailer->Body = $html;
        $mailer->AltBody = trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));
        $mailer->send();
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
