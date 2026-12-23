<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\MailingRepository;
use App\Repository\NewsletterRepository;
use App\Repository\UserRepository;
use App\Support\AddressList;
use App\Support\Config;
use App\Support\Lang;
use App\Support\SmtpMailer;
use Psr\Log\LoggerInterface;
use Twig\Environment;

/**
 * Email libere (/admin/email, docs/14): l'admin scrive l'HTML (editor visuale o
 * codice) e lo manda a indirizzi singoli, clienti e liste salvate. Usa la coda
 * e il cron della newsletter.
 *
 * Due tipi, da scegliere ogni volta:
 *  - service: comunicazione di servizio, parte verso tutti i destinatari;
 *  - promo: solo a chi ha dato il consenso e non si è disiscritto, con il link
 *    di disiscrizione. Per i clienti vale la scelta sulla newsletter; per gli
 *    altri il consenso lo dichiara il titolare (sulla lista o sul messaggio).
 */
final class MailingService
{
    public const PURPOSE_SERVICE = 'service';
    public const PURPOSE_PROMO = 'promo';
    /** Testo dentro la grafica del sito. */
    public const LAYOUT_BRAND = 'brand';
    /** Tutto l'HTML è dell'admin. */
    public const LAYOUT_HTML = 'html';

    public const MAX_HTML = 500000;

    /** Stili dati agli elementi che non ne hanno: i programmi di posta non leggono i CSS del sito. */
    private const DEFAULT_STYLES = [
        'p' => 'margin:0 0 16px;',
        'h1' => "font-family:'Archivo Variable','Arial Black',Arial,sans-serif;font-stretch:125%;font-size:36px;line-height:1.1;font-weight:900;letter-spacing:-0.02em;margin:0 0 18px;",
        'h2' => "font-family:'Archivo Variable',Arial,sans-serif;font-stretch:112%;font-size:24px;line-height:1.25;letter-spacing:-0.02em;margin:8px 0 12px;",
        'h3' => 'font-size:18px;line-height:1.3;margin:8px 0 10px;',
        'ul' => 'margin:0 0 16px;padding-left:22px;',
        'ol' => 'margin:0 0 16px;padding-left:22px;',
        'li' => 'margin:0 0 6px;',
        'a' => 'color:#b45309;text-decoration:underline;',
        'img' => 'max-width:100%;height:auto;border:0;',
        'hr' => 'border:0;border-top:1px solid #DDD9CF;margin:24px 0;',
    ];

    public function __construct(
        private readonly NewsletterRepository $messages,
        private readonly MailingRepository $mailings,
        private readonly UserRepository $users,
        private readonly SmtpMailer $smtp,
        private readonly Environment $twig,
        private readonly Lang $lang,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    // ── Editor ───────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function emptyForm(): array
    {
        return [
            'subject' => '',
            'html' => '<p>' . $this->lang->t('mailing.starter') . '</p><p><br></p>',
            'layout' => self::LAYOUT_BRAND,
            'purpose' => '',
            'reply_to' => $this->config->str('CONTACT_EMAIL'),
            'emails' => '',
            'user_ids' => [],
            'list_ids' => [],
            'consent_note' => '',
        ];
    }

    /**
     * @param array<string, mixed> $message riga di newsletter_campaigns (kind free)
     * @return array<string, mixed>
     */
    public function form(array $message): array
    {
        $params = json_decode((string) ($message['params'] ?? ''), true);
        $form = ['subject' => (string) $message['subject_it'], 'html' => (string) $message['body_it']];
        foreach (['layout', 'purpose', 'reply_to', 'emails', 'user_ids', 'list_ids', 'consent_note'] as $key) {
            $form[$key] = is_array($params) ? ($params[$key] ?? '') : '';
        }
        $form['user_ids'] = self::ids($form['user_ids']);
        $form['list_ids'] = self::ids($form['list_ids']);

        return $form;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, data: array<string, string|null>|null, errors: list<string>, form: array<string, mixed>}
     */
    public function validate(array $input): array
    {
        $form = $this->readForm($input);
        $errors = [];
        if ($form['subject'] === '') {
            $errors[] = $this->lang->t('mailing.error_subject');
        }
        if (self::isEmptyHtml($form['html'])) {
            $errors[] = $this->lang->t('mailing.error_body');
        }
        if (mb_strlen($form['html']) > self::MAX_HTML) {
            $errors[] = $this->lang->t('mailing.error_too_long');
        }
        if ($form['purpose'] === '') {
            $errors[] = $this->lang->t('mailing.error_purpose');
        }
        if ($form['purpose'] === self::PURPOSE_SERVICE && str_contains($form['html'], '{disiscrizione}')) {
            $errors[] = $this->lang->t('mailing.error_unsubscribe_tag');
        }
        if ($form['reply_to'] !== '' && filter_var($form['reply_to'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = $this->lang->t('mailing.error_reply_to');
        }
        $invalid = AddressList::parse($form['emails'])['invalid'];
        if ($invalid !== []) {
            $errors[] = $this->lang->t('mailing.error_emails', ['emails' => self::shortList($invalid)]);
        }
        if ($errors !== []) {
            return ['ok' => false, 'data' => null, 'errors' => $errors, 'form' => $form];
        }

        return ['ok' => true, 'data' => self::toRow($form), 'errors' => [], 'form' => $form];
    }

    /**
     * Form grezzo → valori puliti, senza controlli (serve anche all'anteprima
     * di un'email non ancora salvata).
     *
     * @param array<string, mixed> $input
     * @return array{subject: string, html: string, layout: string, purpose: string, reply_to: string, emails: string, user_ids: list<int>, list_ids: list<int>, consent_note: string}
     */
    public function readForm(array $input): array
    {
        $str = static fn (string $key): string => trim(str_replace("\r\n", "\n", is_string($input[$key] ?? null) ? $input[$key] : ''));
        $line = static fn (string $key, int $max): string => mb_substr((string) preg_replace('/\s+/u', ' ', $str($key)), 0, $max);
        $html = self::cleanHtml($str('html'));
        $users = $input['user_ids'] ?? [];

        return [
            'subject' => $line('subject', 200),
            'html' => $html,
            // un documento completo ha già la sua grafica: non sta dentro la nostra
            'layout' => $str('layout') === self::LAYOUT_HTML || self::isFullDocument($html) ? self::LAYOUT_HTML : self::LAYOUT_BRAND,
            'purpose' => in_array($str('purpose'), [self::PURPOSE_SERVICE, self::PURPOSE_PROMO], true) ? $str('purpose') : '',
            'reply_to' => $line('reply_to', 255),
            'emails' => $str('emails'),
            // i clienti arrivano in un campo solo ("3,8,12"): con migliaia di
            // caselle PHP ne taglierebbe una parte (max_input_vars)
            'user_ids' => self::ids(is_string($users) ? explode(',', $users) : $users),
            'list_ids' => self::ids($input['list_ids'] ?? []),
            'consent_note' => $line('consent_note', 500),
        ];
    }

    /** @param array<string, string|null> $data */
    public function create(array $data): int
    {
        return $this->messages->insertCampaign($data, NewsletterRepository::KIND_FREE);
    }

    public function duplicate(int $id): ?int
    {
        $message = $this->messages->findFree($id);

        return $message === null ? null : $this->create(self::toRow($this->form($message)));
    }

    /**
     * @param array<string, mixed> $form
     * @return array<string, string|null>
     */
    private static function toRow(array $form): array
    {
        $params = $form;
        unset($params['subject'], $params['html']);

        return [
            'subject_it' => $form['subject'],
            'body_it' => $form['html'],
            'params' => json_encode($params, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    // ── Destinatari ──────────────────────────────────────────────────

    /**
     * Chi riceve l'email e chi no, col motivo. Ogni indirizzo compare una volta
     * sola anche se arriva da più parti.
     *
     * @param array<string, mixed> $form
     * @return array{recipients: list<array{id: int|null, email: string, name: string, locale: string, note: string}>, excluded: list<array{email: string, name: string, reason: string}>}
     */
    public function resolve(array $form): array
    {
        $byEmail = [];
        $byId = [];
        foreach ($this->mailings->customers() as $customer) {
            $byEmail[mb_strtolower($customer['email'])] = $customer;
            $byId[$customer['id']] = $customer;
        }

        /** @var array<string, array{name: string, note: string}> $wanted */
        $wanted = [];
        $add = static function (string $email, string $name, string $note) use (&$wanted): void {
            $current = $wanted[$email] ?? ['name' => '', 'note' => ''];
            $wanted[$email] = [
                'name' => $current['name'] !== '' ? $current['name'] : $name,
                'note' => $current['note'] !== '' ? $current['note'] : $note,
            ];
        };
        foreach ($form['user_ids'] as $id) {
            if (isset($byId[$id]) && $byId[$id]['active']) {
                $add(mb_strtolower($byId[$id]['email']), $byId[$id]['name'], '');
            }
        }
        foreach ($form['list_ids'] as $id) {
            $list = $this->mailings->findList($id);
            foreach ($list === null ? [] : $this->mailings->members($id) as $email => $name) {
                $add((string) $email, $name, $list['consent_note'] ?? '');
            }
        }
        foreach (AddressList::parse((string) $form['emails'])['valid'] as $email => $name) {
            $add((string) $email, $name, (string) $form['consent_note']);
        }

        $promo = $form['purpose'] !== self::PURPOSE_SERVICE;
        $optedOut = $promo ? $this->mailings->optedOut() : [];
        $recipients = [];
        $excluded = [];
        foreach ($wanted as $email => $data) {
            $email = (string) $email;
            $customer = $byEmail[$email] ?? null;
            $name = $customer['name'] ?? $data['name'];
            $reason = !$promo ? null : match (true) {
                isset($optedOut[$email]) || ($customer['opted_out'] ?? false) => 'mailing.excluded_opted_out',
                $customer !== null && !$customer['active'] => 'mailing.excluded_inactive',
                $customer !== null && !$customer['subscribed'] => 'mailing.excluded_not_subscribed',
                $customer === null && $data['note'] === '' => 'mailing.excluded_no_consent',
                default => null,
            };
            if ($reason !== null) {
                $excluded[] = ['email' => $email, 'name' => $name, 'reason' => $this->lang->t($reason)];
                continue;
            }
            $recipients[] = [
                'id' => $customer['id'] ?? null,
                'email' => $customer['email'] ?? $email,
                'name' => $name,
                'locale' => $customer['locale'] ?? 'it',
                'note' => $customer === null ? $data['note'] : '',
            ];
        }

        return ['recipients' => $recipients, 'excluded' => $excluded];
    }

    // ── Rendering ────────────────────────────────────────────────────

    /**
     * L'email per un destinatario. $unsubscribeUrl null = link finto
     * (anteprima e prova); nelle comunicazioni di servizio non c'è mai.
     *
     * @param array<string, mixed> $form
     * @return array{subject: string, html: string}
     */
    public function render(array $form, string $name, string $locale = 'it', ?string $unsubscribeUrl = null, bool $isCustomer = true): array
    {
        $locale = in_array($locale, Lang::LOCALES, true) ? $locale : 'it';
        $promo = $form['purpose'] === self::PURPOSE_PROMO;
        $unsubscribeUrl ??= $this->appUrl() . '/newsletter/disiscrivi/anteprima';
        $subject = trim(self::personalize((string) $form['subject'], $name));
        $html = self::personalize($this->absoluteLinks((string) $form['html']), htmlspecialchars($name, ENT_QUOTES, 'UTF-8'));

        if ($form['layout'] === self::LAYOUT_BRAND) {
            $html = str_replace('{disiscrizione}', $unsubscribeUrl, $html);

            return ['subject' => $subject, 'html' => $this->brandPage($subject, self::defaultStyles($html), $locale, $promo, $unsubscribeUrl, $isCustomer)];
        }

        if (!self::isFullDocument($html)) {
            $html = '<!DOCTYPE html><html lang="' . $locale . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
                . htmlspecialchars($subject, ENT_QUOTES, 'UTF-8') . '</title></head><body>' . $html . '</body></html>';
        }
        if ($promo) {
            if (str_contains($html, '{disiscrizione}')) {
                $html = str_replace('{disiscrizione}', $unsubscribeUrl, $html);
            } else {
                // senza un posto scelto dall'admin il link va comunque in fondo
                $footer = '<p style="margin:24px 0;text-align:center;font-family:Arial,sans-serif;font-size:12px;color:#6F6C66;"><a href="'
                    . $unsubscribeUrl . '" style="color:#6F6C66;text-decoration:underline;">'
                    . htmlspecialchars($this->lang->tIn($locale, 'newsletter_email.unsubscribe'), ENT_QUOTES, 'UTF-8') . '</a></p>';
                $end = strripos($html, '</body>');
                $html = $end === false ? $html . $footer : substr($html, 0, $end) . $footer . substr($html, $end);
            }
        }

        return ['subject' => $subject, 'html' => $html];
    }

    /** La grafica del sito con il testo modificabile: è il foglio dell'editor visuale. */
    public function editorPage(): string
    {
        $styles = '';
        foreach (self::DEFAULT_STYLES as $tag => $style) {
            $styles .= "#editor {$tag}:not([style]){{$style}}";
        }

        return str_replace(
            '</head>',
            "<style>{$styles}#editor{min-height:260px;outline:none;}</style></head>",
            $this->brandPage('', '', 'it', false, '', true, true),
        );
    }

    private function brandPage(string $subject, string $bodyHtml, string $locale, bool $promo, string $unsubscribeUrl, bool $isCustomer, bool $editor = false): string
    {
        $previous = $this->lang->locale();
        $this->lang->setLocale($locale);
        try {
            return $this->twig->render('emails/free.twig', [
                'subject' => $subject,
                'body_html' => $bodyHtml,
                'editor' => $editor,
                'promo' => $promo,
                'is_customer' => $isCustomer,
                'preheader' => mb_strimwidth(SmtpMailer::plainText(str_replace('<', ' <', $bodyHtml)), 0, 140, '…'),
                'company_name' => $this->config->str('CONTACT_COMPANY_NAME', 'SHOES & CLOTHING RESELLING'),
                'app_url' => $this->appUrl(),
                'logo_url' => $this->appUrl() . '/logo.png',
                'unsubscribe_url' => $unsubscribeUrl,
                'locale' => $locale,
                'contact_email' => $this->config->str('CONTACT_EMAIL'),
                'contact_address' => $this->config->str('CONTACT_ADDRESS'),
            ]);
        } finally {
            $this->lang->setLocale($previous);
        }
    }

    /** {nome} → nome; senza nome sparisce con lo spazio prima ("Ciao {nome}," → "Ciao,"). */
    private static function personalize(string $text, string $name): string
    {
        if ($name === '') {
            return (string) preg_replace('/(?:\s|&nbsp;)*\{(?:nome|name)\}/u', '', $text);
        }

        return str_replace(['{nome}', '{name}'], $name, $text);
    }

    /** I percorsi del sito (/catalogo) in un'email hanno bisogno dell'indirizzo completo. */
    private function absoluteLinks(string $html): string
    {
        return (string) preg_replace('~\b(href|src)=(["\'])/(?!/)~i', '$1=$2' . $this->appUrl() . '/', $html);
    }

    private static function defaultStyles(string $html): string
    {
        return (string) preg_replace_callback(
            '~<(p|h1|h2|h3|ul|ol|li|a|img|hr)(\s[^>]*)?>~i',
            static function (array $m): string {
                $attributes = $m[2] ?? '';

                return preg_match('/\sstyle\s*=/i', $attributes) === 1
                    ? $m[0]
                    : '<' . $m[1] . ' style="' . self::DEFAULT_STYLES[strtolower($m[1])] . '"' . $attributes . '>';
            },
            $html,
        );
    }

    /**
     * Toglie ciò che nessun programma di posta esegue e che fa finire l'email
     * nello spam (script, moduli incorporati, on…=). A proteggere le anteprime
     * è la loro CSP, che non ammette script.
     */
    private static function cleanHtml(string $html): string
    {
        $html = (string) preg_replace('~<(script|iframe|object)\b.*?</\1\s*>~is', '', $html);
        $html = (string) preg_replace('~<(?:/?(?:script|iframe|object|embed|base)\b[^>]*|meta\b[^>]*http-equiv\s*=\s*["\']?refresh[^>]*)>~i', '', $html);

        return (string) preg_replace_callback('~<[a-z][^>]*>~i', static function (array $m): string {
            $tag = (string) preg_replace('~\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $m[0]);

            return (string) preg_replace('~\b(href|src)\s*=\s*(["\']?)\s*javascript:[^"\'\s>]*~i', '$1=$2#', $tag);
        }, $html);
    }

    private static function isFullDocument(string $html): bool
    {
        return preg_match('/<(?:!doctype|html|body)\b/i', $html) === 1;
    }

    private static function isEmptyHtml(string $html): bool
    {
        return SmtpMailer::plainText(str_replace(['&nbsp;', "\u{a0}"], ' ', $html)) === '' && stripos($html, '<img') === false;
    }

    // ── Invio ────────────────────────────────────────────────────────

    /**
     * Email di prova: [PROVA] nell'oggetto e un nome d'esempio, un'email
     * separata per ogni indirizzo. Un indirizzo sbagliato ferma tutto prima.
     *
     * @param array<string, mixed> $form
     * @return array{ok: bool, error: string|null, sent: list<string>, failed: list<string>}
     */
    public function sendTest(array $form, string $emails): array
    {
        $parsed = AddressList::parse($emails);
        $error = match (true) {
            $parsed['invalid'] !== [] => $this->lang->t('newsletter.error_test_email_invalid', ['emails' => self::shortList($parsed['invalid'])]),
            $parsed['valid'] === [] => $this->lang->t('newsletter.error_test_email'),
            default => null,
        };
        if ($error !== null) {
            return ['ok' => false, 'error' => $error, 'sent' => [], 'failed' => []];
        }
        $message = $this->render($form, $this->lang->tIn('it', 'newsletter_email.sample_name'));
        $sent = [];
        $failed = [];
        $reason = '';
        foreach (array_keys($parsed['valid']) as $email) {
            $email = (string) $email;
            try {
                $this->smtp->send($email, '[PROVA] ' . $message['subject'], $message['html'], self::replyTo($form));
                $sent[] = $email;
            } catch (\Throwable $e) {
                $this->logger->error('Invio prova email libera fallito', ['error' => $e->getMessage()]);
                $failed[] = $email;
                $reason = $e->getMessage();
            }
        }
        if ($failed !== []) {
            $error = $this->lang->t('newsletter.error_test_partial', ['emails' => implode(', ', $failed), 'error' => $reason]);
        }

        return ['ok' => $failed === [], 'error' => $error, 'sent' => $sent, 'failed' => $failed];
    }

    /** @return array{ok: bool, error: string|null, count: int} */
    public function start(int $id): array
    {
        $message = $this->messages->findFree($id);
        if ($message === null || $message['status'] !== NewsletterRepository::STATUS_DRAFT) {
            return ['ok' => false, 'error' => $this->lang->t('mailing.cannot_edit'), 'count' => 0];
        }
        $form = $this->form($message);
        $recipients = $this->resolve($form)['recipients'];
        if ($recipients === []) {
            return ['ok' => false, 'error' => $this->lang->t('mailing.no_recipients'), 'count' => 0];
        }
        if ($form['purpose'] === self::PURPOSE_PROMO) {
            foreach ($recipients as $r) {
                if ($r['id'] === null) {
                    $this->mailings->saveConsent($r['email'], $r['note']);
                }
            }
        }
        if (!$this->messages->queue($id, $recipients)) {
            return ['ok' => false, 'error' => $this->lang->t('mailing.cannot_edit'), 'count' => 0];
        }
        $this->logger->info('Email libera in coda', ['campaign_id' => $id, 'purpose' => $form['purpose'], 'recipients' => count($recipients)]);

        return ['ok' => true, 'error' => null, 'count' => count($recipients)];
    }

    /**
     * Un giro del cron: al massimo $limit email libere in coda.
     *
     * @return array{sent: int, failed: int, skipped: int}
     */
    public function processQueue(int $limit): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $forms = [];
        foreach ($this->messages->nextPending($limit, true) as $row) {
            if (!$this->messages->claim($row['id'])) {
                continue;
            }
            $form = $forms[$row['campaign_id']] ??= $this->form($this->messages->findFree($row['campaign_id']) ?? ['subject_it' => '', 'body_it' => '']);
            $headers = [];
            $unsubscribeUrl = null;
            if ($form['purpose'] !== self::PURPOSE_SERVICE) {
                // il consenso si ricontrolla all'ultimo, come per la newsletter
                $token = $this->consentToken($row['user_id'], $row['email']);
                if ($token === null) {
                    $this->messages->markSkipped($row['id'], 'Disiscritto prima dell\'invio');
                    $result['skipped']++;
                    continue;
                }
                $unsubscribeUrl = $this->appUrl() . '/newsletter/disiscrivi/' . $token;
                $headers = ['List-Unsubscribe' => '<' . $unsubscribeUrl . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
            }
            try {
                $message = $this->render($form, $row['name'], $row['locale'], $unsubscribeUrl, $row['user_id'] !== null);
                $this->smtp->send($row['email'], $message['subject'], $message['html'], self::replyTo($form), null, $headers);
                $this->messages->markSent($row['id']);
                $result['sent']++;
            } catch (\Throwable $e) {
                $this->messages->markFailed($row['id'], $e->getMessage());
                $this->logger->error('Invio email libera fallito', ['send_id' => $row['id'], 'error' => $e->getMessage()]);
                $result['failed']++;
            }
        }
        $this->messages->finishCompleted();

        return $result;
    }

    /** Token di disiscrizione di chi può ancora ricevere promozioni; null = non più. */
    private function consentToken(?int $userId, string $email): ?string
    {
        if ($userId !== null) {
            $user = $this->users->findActive($userId);

            return $user !== null && (bool) $user['newsletter_opt_in'] ? $this->messages->tokenFor($userId) : null;
        }
        $contact = $this->mailings->findContact($email);

        return $contact !== null && $contact['opted_out_at'] === null ? $contact['token'] : null;
    }

    // ── Disiscrizione di chi non è cliente ───────────────────────────

    /** @return array{name: string}|null il contatto del link, se valido */
    public function contactForToken(string $token): ?array
    {
        $contact = $this->mailings->findContactByToken($token);

        return $contact === null ? null : ['name' => $contact['email']];
    }

    /** @return array{name: string}|null il contatto del link, se valido */
    public function unsubscribeContact(string $token): ?array
    {
        $contact = $this->mailings->findContactByToken($token);
        if ($contact === null) {
            return null;
        }
        $this->mailings->optOut($contact['id']);
        // nel frattempo può essere diventato cliente: il "no" vale anche lì
        $user = $this->users->findByEmail($contact['email']);
        if ($user !== null) {
            $this->messages->setOptIn((int) $user['id'], false);
        }
        $this->logger->info('Email libere: disiscrizione', ['contact_id' => $contact['id']]);

        return ['name' => $contact['email']];
    }

    // ── Liste ────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, id: int|null, count: int, errors: list<string>, form: array{name: string, consent_note: string, members: string}}
     */
    public function saveList(?int $id, array $input): array
    {
        $str = static fn (string $key): string => trim(is_string($input[$key] ?? null) ? $input[$key] : '');
        $form = [
            'name' => mb_substr($str('name'), 0, 120),
            'consent_note' => mb_substr($str('consent_note'), 0, 500),
            'members' => $str('members'),
        ];
        $parsed = AddressList::parse($form['members']);
        $errors = [];
        if ($form['name'] === '') {
            $errors[] = $this->lang->t('mailing.error_list_name');
        }
        if ($parsed['invalid'] !== []) {
            $errors[] = $this->lang->t('mailing.error_emails', ['emails' => self::shortList($parsed['invalid'])]);
        } elseif ($parsed['valid'] === []) {
            $errors[] = $this->lang->t('mailing.error_list_empty');
        }
        if ($errors !== []) {
            return ['ok' => false, 'id' => $id, 'count' => 0, 'errors' => $errors, 'form' => $form];
        }
        $id = $this->mailings->saveList($id, $form['name'], $form['consent_note'], $parsed['valid']);

        return ['ok' => true, 'id' => $id, 'count' => count($parsed['valid']), 'errors' => [], 'form' => $form];
    }

    // ── Utilità ──────────────────────────────────────────────────────

    /** @param array<string, mixed> $form */
    private static function replyTo(array $form): ?string
    {
        return $form['reply_to'] !== '' ? (string) $form['reply_to'] : null;
    }

    /** @return list<int> */
    private static function ids(mixed $values): array
    {
        $ids = array_map('intval', array_filter(is_array($values) ? $values : [], 'is_numeric'));

        return array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
    }

    /** @param list<string> $items */
    private static function shortList(array $items): string
    {
        return implode(', ', array_slice($items, 0, 5)) . (count($items) > 5 ? '…' : '');
    }

    private function appUrl(): string
    {
        return rtrim($this->config->str('APP_URL', 'https://b2b.shoesclothingstore.com'), '/');
    }
}
