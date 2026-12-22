<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\NewsletterRepository;
use App\Repository\UserRepository;
use App\Support\Config;
use App\Support\Lang;
use App\Support\SmtpMailer;
use Psr\Log\LoggerInterface;
use Twig\Environment;

/**
 * Newsletter (docs/11): editor delle campagne, rendering dell'email nel
 * locale del cliente, coda di invio a blocchi (cron) e consenso.
 *
 * Il testo si scrive come una normale email: niente HTML. Riga vuota = nuovo
 * paragrafo, **parola** = grassetto, "# Titolo" = titoletto, righe che
 * iniziano con "- " = elenco, i link incollati diventano cliccabili e
 * {nome} diventa il nome del cliente. Tutto il resto viene escapato.
 *
 * Nelle email non c'è MAI un prezzo (decisione del titolare 12/2026).
 */
final class NewsletterService
{
    public const MAX_PRODUCTS = 6;
    /** Destinatari di una prova: partono subito, durante la richiesta (niente coda). */
    public const MAX_TEST_RECIPIENTS = 10;

    public function __construct(
        private readonly NewsletterRepository $newsletters,
        private readonly UserRepository $users,
        private readonly SmtpMailer $smtp,
        private readonly Environment $twig,
        private readonly Lang $lang,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    // ── Editor ───────────────────────────────────────────────────────

    /** @return array<string, string> */
    public function emptyForm(): array
    {
        return [
            'subject_it' => '', 'body_it' => '', 'subject_en' => '', 'body_en' => '',
            'product_skus' => '', 'button_label_it' => '', 'button_label_en' => '', 'button_url' => '',
        ];
    }

    /**
     * @param array<string, mixed> $campaign
     * @return array<string, string>
     */
    public function formFromCampaign(array $campaign): array
    {
        $form = [];
        foreach (array_keys($this->emptyForm()) as $field) {
            $form[$field] = (string) ($campaign[$field] ?? '');
        }

        return $form;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, data: array<string, string|null>|null, errors: list<string>, form: array<string, string>}
     */
    public function validate(array $input): array
    {
        $str = static fn (string $key, int $max): string => mb_substr(
            trim(str_replace("\r\n", "\n", is_string($input[$key] ?? null) ? $input[$key] : '')),
            0,
            $max,
        );
        $form = [
            'subject_it' => $str('subject_it', 200),
            'body_it' => $str('body_it', 20000),
            'subject_en' => $str('subject_en', 200),
            'body_en' => $str('body_en', 20000),
            'product_skus' => implode("\n", $this->parseSkus($str('product_skus', 2000))),
            'button_label_it' => $str('button_label_it', 60),
            'button_label_en' => $str('button_label_en', 60),
            'button_url' => $str('button_url', 500),
        ];

        $errors = [];
        if ($form['subject_it'] === '') {
            $errors[] = $this->lang->t('newsletter.error_subject');
        }
        if ($form['body_it'] === '') {
            $errors[] = $this->lang->t('newsletter.error_body');
        }
        // inglese: o tutto o niente, per non mandare email a metà
        if (($form['subject_en'] === '') !== ($form['body_en'] === '')) {
            $errors[] = $this->lang->t('newsletter.error_english_incomplete');
        }
        if ($form['button_url'] !== '' && $this->absoluteUrl($form['button_url']) === null) {
            $errors[] = $this->lang->t('newsletter.error_button_url');
        }
        if ($form['button_url'] !== '' && $form['button_label_it'] === '') {
            $errors[] = $this->lang->t('newsletter.error_button_label');
        }
        if (count($this->parseSkus($form['product_skus'])) > self::MAX_PRODUCTS) {
            $errors[] = $this->lang->t('newsletter.error_too_many_products', ['max' => (string) self::MAX_PRODUCTS]);
        }
        if ($errors !== []) {
            return ['ok' => false, 'data' => null, 'errors' => $errors, 'form' => $form];
        }

        $data = array_map(static fn (string $v): ?string => $v === '' ? null : $v, $form);
        $data['subject_it'] = $form['subject_it'];
        $data['body_it'] = $form['body_it'];
        if ($form['button_url'] === '') {
            // niente link → niente bottone, anche se è rimasta l'etichetta
            $data['button_label_it'] = null;
            $data['button_label_en'] = null;
        }

        return ['ok' => true, 'data' => $data, 'errors' => [], 'form' => $form];
    }

    /** Duplica una campagna (anche già inviata) come nuova bozza. */
    public function duplicate(int $campaignId): ?int
    {
        $campaign = $this->newsletters->findCampaign($campaignId);
        if ($campaign === null || $campaign['kind'] !== NewsletterRepository::KIND_NEWSLETTER) {
            return null;
        }
        $data = [];
        foreach ($this->formFromCampaign($campaign) as $field => $value) {
            $data[$field] = $value === '' ? null : $value;
        }

        return $this->newsletters->insertCampaign($data);
    }

    /** @return list<array{sku: string, name: string, brand: string, image_url: string, total_quantity: int}> */
    public function productsFor(?string $productSkus): array
    {
        return $this->newsletters->productsBySkus($this->parseSkus((string) $productSkus));
    }

    // ── Rendering ────────────────────────────────────────────────────

    /**
     * Email pronta per un destinatario: oggetto e HTML nel suo locale.
     * $token null = anteprima/prova (link di disiscrizione finto).
     *
     * @param array<string, mixed> $campaign
     * @return array{subject: string, html: string}
     */
    public function render(array $campaign, string $locale, string $name, ?string $token): array
    {
        $locale = in_array($locale, Lang::LOCALES, true) ? $locale : 'it';
        $isInvite = ($campaign['kind'] ?? '') === NewsletterRepository::KIND_INVITE;
        $company = $this->config->str('CONTACT_COMPANY_NAME', 'SHOES & CLOTHING RESELLING');
        $base = $this->appUrl();
        $unsubscribeUrl = $base . '/newsletter/disiscrivi/' . ($token ?? 'anteprima');
        $subscribeUrl = $base . '/newsletter/iscriviti/' . ($token ?? 'anteprima');

        if ($isInvite) {
            $subject = $this->lang->tIn($locale, 'newsletter_email.invite_subject', ['company' => $company]);
            $bodyHtml = '';
            $button = ['label' => $this->lang->tIn($locale, 'newsletter_email.invite_cta'), 'url' => $subscribeUrl];
            $products = [];
        } else {
            // inglese facoltativo: senza, anche i clienti EN ricevono l'italiano
            $useEn = $locale === 'en' && trim((string) ($campaign['subject_en'] ?? '')) !== '';
            $subject = (string) ($useEn ? $campaign['subject_en'] : $campaign['subject_it']);
            $bodyHtml = self::formatBody((string) ($useEn ? $campaign['body_en'] : $campaign['body_it']), $name);
            $subject = str_replace(['{nome}', '{name}'], $name, $subject);
            $button = null;
            $buttonUrl = $this->absoluteUrl((string) ($campaign['button_url'] ?? ''));
            if ($buttonUrl !== null) {
                $label = trim((string) ($useEn && ($campaign['button_label_en'] ?? '') !== '' ? $campaign['button_label_en'] : ($campaign['button_label_it'] ?? '')));
                if ($label !== '') {
                    $button = ['label' => $label, 'url' => $buttonUrl];
                }
            }
            $products = array_map(fn (array $p): array => $p + [
                'url' => $base . '/vetrina?q=' . rawurlencode($p['sku']),
                'image' => str_starts_with($p['image_url'], 'https://') ? $p['image_url'] : '',
            ], $this->productsFor((string) ($campaign['product_skus'] ?? '')));
        }

        $previous = $this->lang->locale();
        $this->lang->setLocale($locale);
        try {
            $html = $this->twig->render('emails/newsletter.twig', [
                'is_invite' => $isInvite,
                'subject' => $subject,
                'name' => $name,
                'body_html' => $bodyHtml,
                'button' => $button,
                'products' => $products,
                'company_name' => $company,
                'app_url' => $base,
                'logo_url' => $base . '/logo.png',
                'catalog_url' => $base . '/catalogo',
                'unsubscribe_url' => $unsubscribeUrl,
                'locale' => $locale,
                'contact_email' => $this->config->str('CONTACT_EMAIL'),
                'contact_address' => $this->config->str('CONTACT_ADDRESS'),
            ]);
        } finally {
            $this->lang->setLocale($previous);
        }

        return ['subject' => $subject, 'html' => $html];
    }

    /**
     * Testo semplice → HTML sicuro per email (stili inline). Vedi l'intestazione
     * della classe per le regole; nessun HTML scritto a mano passa.
     */
    public static function formatBody(string $text, string $name = ''): string
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($text === '') {
            return '';
        }
        $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $inline = static function (string $line) use ($safeName): string {
            $html = htmlspecialchars($line, ENT_QUOTES, 'UTF-8');
            $html = (string) preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $html);
            $html = (string) preg_replace_callback(
                '~\bhttps?://[^\s<]+[^\s<.,;:!?)\]\'"]~u',
                static fn (array $m): string => '<a href="' . $m[0] . '" style="color:#b45309;text-decoration:underline;">' . $m[0] . '</a>',
                $html,
            );

            return str_replace(['{nome}', '{name}'], $safeName, $html);
        };

        $out = [];
        foreach (preg_split('/\n\s*\n/', $text) ?: [] as $block) {
            $lines = array_values(array_filter(array_map('rtrim', explode("\n", trim($block))), static fn (string $l): bool => $l !== ''));
            if ($lines === []) {
                continue;
            }
            // dentro un blocco: titoletti, righe "- " consecutive (elenco) e
            // righe normali (paragrafo, a capo con <br>) anche senza riga vuota
            // in mezzo, come scrive di solito chi non conosce la sintassi
            $paragraph = [];
            $list = [];
            $flush = static function () use (&$paragraph, &$list, &$out, $inline): void {
                if ($paragraph !== []) {
                    $out[] = '<p style="margin:0 0 16px;">' . implode('<br>', array_map($inline, $paragraph)) . '</p>';
                    $paragraph = [];
                }
                if ($list !== []) {
                    $items = array_map(static fn (string $l): string => '<li style="margin:0 0 6px;">' . $inline($l) . '</li>', $list);
                    $out[] = '<ul style="margin:0 0 16px;padding-left:22px;">' . implode('', $items) . '</ul>';
                    $list = [];
                }
            };
            foreach ($lines as $line) {
                $trimmed = ltrim($line);
                if (str_starts_with($trimmed, '# ')) {
                    $flush();
                    $out[] = '<h2 style="font-size:20px;line-height:1.3;margin:24px 0 8px;color:#171717;">' . $inline(substr($trimmed, 2)) . '</h2>';
                } elseif (str_starts_with($trimmed, '- ')) {
                    if ($paragraph !== []) {
                        $flush();
                    }
                    $list[] = substr($trimmed, 2);
                } else {
                    if ($list !== []) {
                        $flush();
                    }
                    $paragraph[] = $line;
                }
            }
            $flush();
        }

        return implode("\n", $out);
    }

    // ── Invio ────────────────────────────────────────────────────────

    /**
     * Email di prova, con un nome d'esempio al posto di {nome}. Accetta più
     * indirizzi separati da virgola: ognuno riceve un'email separata, così
     * nessuno vede gli altri. Un indirizzo sbagliato (o troppi) ferma tutto
     * prima di spedire; un invio che fallisce non ferma i successivi.
     *
     * @param array<string, mixed> $campaign
     * @return array{ok: bool, error: string|null, sent: list<string>, failed: list<string>}
     */
    public function sendTest(array $campaign, string $emails, string $locale): array
    {
        [$valid, $invalid] = self::parseTestEmails($emails);
        $error = match (true) {
            $invalid !== [] => $this->lang->t('newsletter.error_test_email_invalid', ['emails' => self::shortList($invalid)]),
            $valid === [] => $this->lang->t('newsletter.error_test_email'),
            count($valid) > self::MAX_TEST_RECIPIENTS => $this->lang->t('newsletter.error_test_too_many', [
                'max' => (string) self::MAX_TEST_RECIPIENTS,
                'count' => (string) count($valid),
            ]),
            default => null,
        };
        if ($error !== null) {
            return ['ok' => false, 'error' => $error, 'sent' => [], 'failed' => []];
        }

        $message = $this->render($campaign, $locale, $this->lang->tIn($locale, 'newsletter_email.sample_name'), null);
        $sent = [];
        $failed = [];
        $reason = '';
        foreach ($valid as $email) {
            try {
                $this->smtp->send($email, '[PROVA] ' . $message['subject'], $message['html']);
                $sent[] = $email;
            } catch (\Throwable $e) {
                $this->logger->error('Invio prova newsletter fallito', ['campaign_id' => $campaign['id'] ?? null, 'error' => $e->getMessage()]);
                $failed[] = $email;
                $reason = $e->getMessage();
            }
        }
        if ($failed !== []) {
            $error = $sent === []
                ? $this->lang->t('newsletter.error_send_failed', ['error' => $reason])
                : $this->lang->t('newsletter.error_test_partial', ['emails' => implode(', ', $failed), 'error' => $reason]);
        }

        return ['ok' => $failed === [], 'error' => $error, 'sent' => $sent, 'failed' => $failed];
    }

    /**
     * Indirizzi separati da virgola (anche punto e virgola o a capo), senza
     * spazi attorno né doppioni (maiuscole ignorate).
     *
     * @return array{0: list<string>, 1: list<string>} validi, non validi
     */
    private static function parseTestEmails(string $emails): array
    {
        $valid = [];
        $invalid = [];
        foreach (preg_split('/[,;\r\n]+/', $emails) ?: [] as $email) {
            $email = trim($email);
            if ($email === '') {
                continue;
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $invalid[] = $email;
            } else {
                $valid[mb_strtolower($email)] ??= $email;
            }
        }

        return [array_values($valid), array_values(array_unique($invalid))];
    }

    /**
     * Elenco per un messaggio d'errore: al massimo 5 voci, accorciate.
     *
     * @param list<string> $items
     */
    private static function shortList(array $items): string
    {
        $shown = array_map(static fn (string $i): string => mb_strimwidth($i, 0, 80, '…'), array_slice($items, 0, 5));

        return implode(', ', $shown) . (count($items) > 5 ? '…' : '');
    }

    /**
     * "Invia a tutti": la campagna passa in coda, il cron la spedisce a blocchi.
     *
     * @return array{ok: bool, error: string|null, count: int}
     */
    public function start(int $campaignId): array
    {
        $campaign = $this->newsletters->findCampaign($campaignId);
        if ($campaign === null || $campaign['status'] !== NewsletterRepository::STATUS_DRAFT) {
            return ['ok' => false, 'error' => $this->lang->t('newsletter.error_not_draft'), 'count' => 0];
        }
        $recipients = $campaign['kind'] === NewsletterRepository::KIND_INVITE
            ? $this->newsletters->inviteAudience()
            : $this->newsletters->subscribers();
        if ($recipients === []) {
            return ['ok' => false, 'error' => $this->lang->t('newsletter.error_no_recipients'), 'count' => 0];
        }
        if (!$this->newsletters->queue($campaignId, $recipients)) {
            return ['ok' => false, 'error' => $this->lang->t('newsletter.error_not_draft'), 'count' => 0];
        }
        $this->logger->info('Newsletter in coda', ['campaign_id' => $campaignId, 'recipients' => count($recipients)]);

        return ['ok' => true, 'error' => null, 'count' => count($recipients)];
    }

    /**
     * Invito una tantum a iscriversi, per i clienti registrati prima che la
     * newsletter esistesse: testo fisso, ognuno lo riceve al massimo una volta.
     *
     * @return array{ok: bool, error: string|null, count: int}
     */
    public function startInvite(): array
    {
        if ($this->newsletters->inviteAudience() === []) {
            return ['ok' => false, 'error' => $this->lang->t('newsletter.error_no_invitable'), 'count' => 0];
        }
        $id = $this->newsletters->insertCampaign([
            'subject_it' => $this->lang->tIn('it', 'newsletter_email.invite_subject', [
                'company' => $this->config->str('CONTACT_COMPANY_NAME', 'SHOES & CLOTHING RESELLING'),
            ]),
            'body_it' => '-',
        ], NewsletterRepository::KIND_INVITE);

        return $this->start($id);
    }

    /**
     * Un giro del cron: spedisce al massimo $limit email in coda.
     *
     * @return array{sent: int, failed: int, skipped: int}
     */
    public function processQueue(int $limit): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $campaigns = [];
        foreach ($this->newsletters->nextPending($limit) as $row) {
            if (!$this->newsletters->claim($row['id'])) {
                continue;
            }
            $campaign = $campaigns[$row['campaign_id']] ??= $this->newsletters->findCampaign($row['campaign_id']);
            $user = $row['user_id'] !== null ? $this->users->find($row['user_id']) : null;
            $isInvite = ($campaign['kind'] ?? '') === NewsletterRepository::KIND_INVITE;

            // il consenso si ricontrolla all'ultimo: chi si è disiscritto
            // mentre la campagna era in coda non la riceve
            $skip = match (true) {
                $campaign === null || $user === null => 'Account eliminato',
                !(bool) $user['is_active'] => 'Account disattivato',
                !$isInvite && !(bool) $user['newsletter_opt_in'] => 'Disiscritto prima dell\'invio',
                $isInvite && (bool) $user['newsletter_opt_in'] => 'Già iscritto',
                default => null,
            };
            if ($skip !== null || $campaign === null || $user === null) {
                $this->newsletters->markSkipped($row['id'], (string) $skip);
                $result['skipped']++;
                continue;
            }

            try {
                $token = $this->newsletters->tokenFor((int) $user['id']);
                $message = $this->render($campaign, (string) $user['locale'], (string) $user['name'], $token);
                $headers = [];
                if (!$isInvite) {
                    // disiscrizione con un clic dal client di posta (RFC 8058),
                    // richiesta da Gmail/Yahoo per gli invii massivi
                    $headers['List-Unsubscribe'] = '<' . $this->appUrl() . '/newsletter/disiscrivi/' . $token . '>';
                    $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
                }
                $this->smtp->send((string) $user['email'], $message['subject'], $message['html'], null, null, $headers);
                $this->newsletters->markSent($row['id']);
                if ($isInvite) {
                    $this->newsletters->markInvited((int) $user['id']);
                }
                $result['sent']++;
            } catch (\Throwable $e) {
                $this->newsletters->markFailed($row['id'], $e->getMessage());
                $this->logger->error('Invio newsletter fallito', ['send_id' => $row['id'], 'error' => $e->getMessage()]);
                $result['failed']++;
            }
        }
        $this->newsletters->finishCompleted();

        return $result;
    }

    // ── Consenso (link nelle email) ──────────────────────────────────

    /** @return array<string, mixed>|null l'utente del link, se valido */
    public function userForToken(string $token): ?array
    {
        return $this->newsletters->findUserByToken($token);
    }

    /** @return array<string, mixed>|null l'utente del link, se valido */
    public function unsubscribe(string $token): ?array
    {
        $user = $this->newsletters->findUserByToken($token);
        if ($user !== null) {
            $this->newsletters->setOptIn((int) $user['id'], false);
            $this->logger->info('Newsletter: disiscrizione', ['user_id' => $user['id']]);
        }

        return $user;
    }

    /** @return array<string, mixed>|null l'utente del link, se valido */
    public function subscribe(string $token): ?array
    {
        $user = $this->newsletters->findUserByToken($token);
        if ($user !== null && (bool) $user['is_active']) {
            $this->newsletters->setOptIn((int) $user['id'], true);
            $this->logger->info('Newsletter: iscrizione da link', ['user_id' => $user['id']]);

            return $user;
        }

        return null;
    }

    // ── Utilità ──────────────────────────────────────────────────────

    /** @return list<string> SKU distinti, nell'ordine scritto */
    public function parseSkus(string $text): array
    {
        $skus = [];
        foreach (preg_split('/[\s,;]+/', $text) ?: [] as $sku) {
            $sku = mb_substr(trim($sku), 0, 64);
            if ($sku !== '' && !in_array($sku, $skus, true)) {
                $skus[] = $sku;
            }
        }

        return $skus;
    }

    /** Link del bottone: https://… oppure un percorso del sito ("/catalogo"). */
    public function absoluteUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return $this->appUrl() . $url;
        }
        if (preg_match('~^https?://[^\s/$.?#][^\s]*$~i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false) {
            return $url;
        }

        return null;
    }

    private function appUrl(): string
    {
        return rtrim($this->config->str('APP_URL', 'https://b2b.shoesclothingstore.com'), '/');
    }
}
