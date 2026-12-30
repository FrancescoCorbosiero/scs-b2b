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

    /** Campi di testo dei modelli grafici => testo pronto in lang (newsletter_tpl.*). */
    private const TEXT_FIELDS = ['subject' => 'subject', 'title' => 'title', 'body' => 'message'];
    /** Campi salvati nel JSON newsletter_campaigns.params. */
    private const PARAM_FIELDS = ['title_it', 'title_en', ...NewsletterTemplates::DATE_FIELDS];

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
            'template' => NewsletterTemplates::CUSTOM, 'title_it' => '', 'title_en' => '',
        ] + array_fill_keys(NewsletterTemplates::DATE_FIELDS, '');
    }

    /**
     * Form di una nuova newsletter: i modelli grafici partono coi testi già
     * pronti in italiano. L'inglese resta vuoto: finché l'italiano non cambia
     * vale il testo inglese del modello (vedi content()).
     *
     * @return array<string, string>
     */
    public function newForm(string $template): array
    {
        $form = ['template' => NewsletterTemplates::normalize($template)] + $this->emptyForm();
        if ($form['template'] !== NewsletterTemplates::CUSTOM) {
            foreach (self::TEXT_FIELDS as $field => $text) {
                $form[$field . '_it'] = $this->templateText($form['template'], $text, 'it');
            }
        }

        return $form;
    }

    /** Testo pronto di un modello: subject | title | message. */
    public function templateText(string $template, string $text, string $locale): string
    {
        return $this->lang->tIn($locale, "newsletter_tpl.{$template}.{$text}");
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
        $form['template'] = NewsletterTemplates::normalize($form['template']);

        return array_merge($form, self::params($campaign));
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
            'template' => NewsletterTemplates::normalize($str('template', 32)),
            'title_it' => $str('title_it', 120),
            'title_en' => $str('title_en', 120),
        ];
        $template = NewsletterTemplates::get($form['template']);
        $isCustom = $template['key'] === NewsletterTemplates::CUSTOM;
        foreach (NewsletterTemplates::DATE_FIELDS as $field) {
            $form[$field] = in_array($field, $template['dates'], true) ? $str($field, 10) : '';
        }
        if ($isCustom) {
            $form['title_it'] = $form['title_en'] = '';
        } else {
            // nei modelli grafici il bottone è fisso
            $form['button_label_it'] = $form['button_label_en'] = $form['button_url'] = '';
            if ($template['products'] === NewsletterTemplates::PRODUCTS_NONE) {
                $form['product_skus'] = '';
            }
        }

        $errors = $isCustom ? [] : $this->templateErrors($template, $form);
        if ($form['subject_it'] === '') {
            $errors[] = $this->lang->t('newsletter.error_subject');
        }
        if ($form['body_it'] === '') {
            $errors[] = $this->lang->t('newsletter.error_body');
        }
        // inglese: o tutto o niente, per non mandare email a metà
        if ($isCustom && ($form['subject_en'] === '') !== ($form['body_en'] === '')) {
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

        $data = self::toRow($form);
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

        return $this->newsletters->insertCampaign(self::toRow($this->formFromCampaign($campaign)));
    }

    /**
     * Form → colonne della campagna: i vuoti diventano NULL, titolo e date
     * finiscono nel JSON params.
     *
     * @param array<string, string> $form
     * @return array<string, string|null>
     */
    private static function toRow(array $form): array
    {
        $params = [];
        foreach (self::PARAM_FIELDS as $field) {
            if (($form[$field] ?? '') !== '') {
                $params[$field] = $form[$field];
            }
        }
        $row = array_map(static fn (string $v): ?string => $v === '' ? null : $v, array_diff_key($form, array_flip(self::PARAM_FIELDS)));
        $row['subject_it'] = $form['subject_it'];
        $row['body_it'] = $form['body_it'];
        $row['params'] = $params === [] ? null : json_encode($params, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return $row;
    }

    /**
     * @param array<string, mixed> $campaign
     * @return array<string, string> solo i parametri conosciuti
     */
    private static function params(array $campaign): array
    {
        $decoded = json_decode((string) ($campaign['params'] ?? ''), true);
        $params = [];
        foreach (self::PARAM_FIELDS as $field) {
            $params[$field] = is_array($decoded) && is_string($decoded[$field] ?? null) ? $decoded[$field] : '';
        }

        return $params;
    }

    /**
     * Controlli dei modelli grafici: titolo, prodotti e date.
     *
     * @param array{key: string, group: string, products: string, dates: list<string>, date_required: bool} $template
     * @param array<string, string> $form
     * @return list<string>
     */
    private function templateErrors(array $template, array $form): array
    {
        $errors = [];
        if ($form['title_it'] === '') {
            $errors[] = $this->lang->t('newsletter.error_title');
        }
        if ($template['products'] === NewsletterTemplates::PRODUCTS_REQUIRED && $form['product_skus'] === '') {
            $errors[] = $this->lang->t('newsletter.error_products_required');
        }
        $filled = array_filter(array_intersect_key($form, array_flip($template['dates'])), static fn (string $d): bool => $d !== '');
        foreach ($filled as $field => $date) {
            if (self::parseDate($date) === null) {
                $errors[] = $this->lang->t('newsletter.error_date', ['field' => $this->lang->t('newsletter.date_' . $field)]);
            }
        }
        if ($template['date_required'] && $filled === []) {
            $errors[] = $this->lang->t('newsletter.error_date_required');
        }
        if ($form['closed_from'] !== '' && $form['reopen_on'] !== '' && $form['reopen_on'] <= $form['closed_from']) {
            $errors[] = $this->lang->t('newsletter.error_date_order');
        }

        return $errors;
    }

    private static function parseDate(string $date): ?\DateTimeImmutable
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $parsed !== false && $parsed->format('Y-m-d') === $date ? $parsed : null;
    }

    /** @return list<array{sku: string, name: string, brand: string, image_url: string, total_quantity: int}> */
    public function productsFor(?string $productSkus): array
    {
        return $this->newsletters->productsBySkus($this->parseSkus((string) $productSkus));
    }

    // ── Rendering ────────────────────────────────────────────────────

    /**
     * I clienti EN ricevono l'inglese? Testo libero: solo se è stato scritto.
     * Modelli grafici: se ogni testo ha il suo inglese, scritto a mano o quello
     * pronto del modello (che vale solo finché l'italiano è rimasto quello
     * pronto). Altrimenti tutto in italiano: mai un'email mezza e mezza.
     *
     * @param array<string, mixed> $campaign
     */
    public function hasEnglish(array $campaign): bool
    {
        if (NewsletterTemplates::normalize((string) ($campaign['template'] ?? '')) === NewsletterTemplates::CUSTOM) {
            return trim((string) ($campaign['subject_en'] ?? '')) !== '';
        }

        return $this->englishTexts($campaign) !== null;
    }

    /**
     * @param array<string, mixed> $campaign
     * @return array{subject: string, title: string, body: string}|null
     */
    private function englishTexts(array $campaign): ?array
    {
        $form = $this->formFromCampaign($campaign);
        $texts = [];
        foreach (self::TEXT_FIELDS as $field => $text) {
            if ($form[$field . '_en'] !== '') {
                $texts[$field] = $form[$field . '_en'];
            } elseif ($form[$field . '_it'] === $this->templateText($form['template'], $text, 'it')) {
                $texts[$field] = $this->templateText($form['template'], $text, 'en');
            } else {
                return null;
            }
        }

        return ['subject' => $texts['subject'], 'title' => $texts['title'], 'body' => $texts['body']];
    }

    /**
     * Anteprima di un modello prima di sceglierlo: testi pronti, prodotti del
     * catalogo e date d'esempio.
     *
     * @return array{subject: string, html: string}
     */
    public function renderSample(string $template, string $locale, ?string $name = null): array
    {
        $form = $this->newForm($template);
        if ($form['template'] === NewsletterTemplates::CUSTOM) {
            foreach (['subject_it', 'body_it', 'subject_en', 'body_en'] as $field) {
                [$text, $textLocale] = explode('_', $field);
                $form[$field] = $this->templateText($form['template'], $text === 'body' ? 'message' : 'subject', $textLocale);
            }
        }
        $year = (int) date('Y');
        $sampleDates = match ($form['template']) {
            'anno-nuovo' => ['closed_from' => $year . '-12-31', 'reopen_on' => ($year + 1) . '-01-07'],
            'pasqua' => ['last_shipping' => $year . '-04-02', 'closed_from' => $year . '-04-03', 'reopen_on' => $year . '-04-08'],
            'estate' => ['last_shipping' => $year . '-08-06', 'closed_from' => $year . '-08-08', 'reopen_on' => $year . '-08-24'],
            default => [
                'last_shipping' => $year . '-12-22',
                'closed_from' => $year . '-12-24',
                'reopen_on' => ($year + 1) . '-01-07',
                'deadline' => date('Y-m-d', strtotime('+7 days')),
            ],
        };
        foreach (NewsletterTemplates::get($form['template'])['dates'] as $field) {
            $form[$field] = $sampleDates[$field];
        }
        if (NewsletterTemplates::get($form['template'])['products'] !== NewsletterTemplates::PRODUCTS_NONE) {
            $form['product_skus'] = implode("\n", array_column($this->newsletters->topProducts(4), 'sku'));
        }

        return $this->render(self::toRow($form), $locale, $name ?? $this->lang->tIn($locale, 'newsletter_email.sample_name'), null);
    }

    /**
     * Date del modello nella lingua del cliente, per i "foglietti" di calendario.
     *
     * @param array<string, string> $form
     * @return list<array{field: string, label: string, day: string, month: string, weekday: string}>
     */
    private function calendar(array $form, string $locale): array
    {
        $format = static fn (\DateTimeImmutable $date, string $pattern): string => (string) (new \IntlDateFormatter(
            $locale,
            \IntlDateFormatter::NONE,
            \IntlDateFormatter::NONE,
            $date->getTimezone(),
            null,
            $pattern,
        ))->format($date);
        $dates = [];
        foreach (NewsletterTemplates::get($form['template'])['dates'] as $field) {
            $date = self::parseDate($form[$field]);
            if ($date !== null) {
                $dates[] = [
                    'field' => $field,
                    'label' => $this->lang->tIn($locale, 'newsletter_email.date_' . $field),
                    'day' => $date->format('j'),
                    'month' => $format($date, 'LLLL'),
                    'weekday' => $format($date, 'EEEE'),
                ];
            }
        }

        return $dates;
    }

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
        $template = $isInvite ? NewsletterTemplates::CUSTOM : NewsletterTemplates::normalize((string) ($campaign['template'] ?? ''));
        $view = 'emails/newsletter.twig';
        $extra = [];
        $company = $this->config->str('CONTACT_COMPANY_NAME', 'SHOES & CLOTHING RESELLING');
        $base = $this->appUrl();
        $unsubscribeUrl = $base . '/newsletter/disiscrivi/' . ($token ?? 'anteprima');
        $subscribeUrl = $base . '/newsletter/iscriviti/' . ($token ?? 'anteprima');

        if ($isInvite) {
            $subject = $this->lang->tIn($locale, 'newsletter_email.invite_subject', ['company' => $company]);
            $bodyHtml = '';
            $button = ['label' => $this->lang->tIn($locale, 'newsletter_email.invite_cta'), 'url' => $subscribeUrl];
            $products = [];
        } elseif ($template !== NewsletterTemplates::CUSTOM) {
            $form = $this->formFromCampaign($campaign);
            $english = $locale === 'en' ? $this->englishTexts($campaign) : null;
            $textLocale = $english !== null ? 'en' : 'it';
            // testata, date e piè di pagina seguono la lingua dei testi
            $locale = $textLocale;
            $text = $english ?? ['subject' => $form['subject_it'], 'title' => $form['title_it'], 'body' => $form['body_it']];
            $year = (string) NewsletterTemplates::greetingYear(new \DateTimeImmutable());
            // prima l'anno, poi il nome: un nome non può contenere segnaposto da sostituire
            $text = str_replace(['{anno}', '{year}'], $year, $text);
            $personal = static fn (string $s): string => str_replace(['{nome}', '{name}'], $name, $s);
            $subject = $personal($text['subject']);
            $bodyHtml = self::formatBody($text['body'], $name, 'inherit');
            $button = null;
            $products = $this->emailProducts($form['product_skus']);
            $view = "emails/newsletter/{$template}.twig";
            $extra = [
                'title' => $personal($text['title']),
                'dates' => $this->calendar($form, $locale),
                'art_url' => $base . '/img/newsletter',
                'year' => $year,
            ];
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
            $products = $this->emailProducts((string) ($campaign['product_skus'] ?? ''));
        }

        $previous = $this->lang->locale();
        $this->lang->setLocale($locale);
        try {
            $html = $this->twig->render($view, $extra + [
                'is_invite' => $isInvite,
                'subject' => $subject,
                'name' => $name,
                'body_html' => $bodyHtml,
                // riga grigia accanto all'oggetto, nell'elenco delle email
                'preheader' => mb_strimwidth(trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $bodyHtml)), ENT_QUOTES, 'UTF-8'))), 0, 140, '…'),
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

    /** @return list<array<string, mixed>> prodotti col link alla vetrina e l'immagine, mai prezzi */
    private function emailProducts(string $productSkus): array
    {
        $base = $this->appUrl();

        return array_map(static fn (array $p): array => $p + [
            'url' => $base . '/vetrina?q=' . rawurlencode($p['sku']),
            'image' => str_starts_with($p['image_url'], 'https://') ? $p['image_url'] : '',
        ], $this->productsFor($productSkus));
    }

    /**
     * Testo semplice → HTML sicuro per email (stili inline). Vedi l'intestazione
     * della classe per le regole; nessun HTML scritto a mano passa.
     */
    public static function formatBody(string $text, string $name = '', string $linkColor = '#b45309'): string
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        if ($text === '') {
            return '';
        }
        $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $inline = static function (string $line) use ($safeName, $linkColor): string {
            $html = htmlspecialchars($line, ENT_QUOTES, 'UTF-8');
            $html = (string) preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $html);
            $html = (string) preg_replace_callback(
                '~\bhttps?://[^\s<]+[^\s<.,;:!?)\]\'"]~u',
                static fn (array $m): string => '<a href="' . $m[0] . '" style="color:' . $linkColor . ';text-decoration:underline;">' . $m[0] . '</a>',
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
                    $out[] = '<h2 style="font-family:\'Archivo Variable\',Arial,sans-serif;font-stretch:112%;font-size:24px;line-height:1.25;letter-spacing:-0.02em;margin:8px 0 12px;">' . $inline(substr($trimmed, 2)) . '</h2>';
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
     * nessuno vede gli altri. Un indirizzo sbagliato ferma tutto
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
     * Iscrive i clienti registrati prima della newsletter il cui consenso è
     * stato raccolto fuori dal sito: lo dichiara il titolare, scrivendo come.
     *
     * @param list<int> $userIds scelti nell'elenco; chi non ne fa più parte si ignora
     * @return array{ok: bool, error: string|null, count: int}
     */
    public function enrollExisting(array $userIds, string $note): array
    {
        $note = trim((string) preg_replace('/\s+/u', ' ', $note));
        if ($note === '') {
            return ['ok' => false, 'error' => $this->lang->t('newsletter.error_enroll_note'), 'count' => 0];
        }
        $eligible = array_column($this->newsletters->customersBeforeNewsletter(), 'id');
        $chosen = array_values(array_intersect($eligible, $userIds));
        if ($chosen === []) {
            return ['ok' => false, 'error' => $this->lang->t('newsletter.error_enroll_none'), 'count' => 0];
        }
        $count = 0;
        foreach ($chosen as $userId) {
            $count += $this->newsletters->declareOptIn($userId, mb_substr($note, 0, 500)) ? 1 : 0;
        }
        $this->logger->info('Newsletter: consenso dichiarato dal titolare', ['users' => $chosen, 'note' => $note]);

        return ['ok' => true, 'error' => null, 'count' => $count];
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
                $this->smtp->send((string) $user['email'], $message['subject'], $message['html'], null, [], $headers);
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
            $this->newsletters->setOptIn((int) $user['id'], true, null, NewsletterRepository::SOURCE_LINK);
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
