<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\NewsletterRepository;
use App\Repository\UserRepository;
use App\Service\NewsletterService;
use App\Service\NewsletterTemplates;
use App\Support\Config;
use App\Support\Lang;
use App\Support\SmtpMailer;
use App\Support\TwigExtension;
use App\Tests\Support\TestDb;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Newsletter (docs/11): formattazione del testo, validazione dell'editor,
 * destinatari solo con consenso, coda a blocchi, disiscrizione dai link e
 * nessun prezzo nelle email.
 *
 * Le email vanno su file (MAIL_TRANSPORT=file in una cartella temporanea).
 */
final class NewsletterServiceTest extends TestCase
{
    private PDO $pdo;
    private string $root;
    private NewsletterRepository $repository;
    private NewsletterService $service;

    protected function setUp(): void
    {
        $this->pdo = TestDb::create();
        $this->root = sys_get_temp_dir() . '/scs-newsletter-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        $this->service = $this->makeService(['MAIL_TRANSPORT' => 'file']);
        $this->repository = new NewsletterRepository($this->pdo);
    }

    protected function tearDown(): void
    {
        foreach ($this->mails() as $file) {
            unlink($file);
        }
        @rmdir($this->root . '/var/mail');
        @rmdir($this->root . '/var');
        @rmdir($this->root);
    }

    /** @param array<string, string> $env */
    private function makeService(array $env): NewsletterService
    {
        $templatesRoot = dirname(__DIR__, 2);
        $config = new Config($env + [
            'ROOT_PATH' => $this->root,
            'APP_ENV' => 'testing',
            'APP_URL' => 'https://b2b.example.test',
            'CONTACT_COMPANY_NAME' => 'SHOES & CLOTHING DISTRIBUTION (B2B)',
        ]);
        $lang = new Lang($templatesRoot);
        $twig = new Environment(new FilesystemLoader($templatesRoot . '/templates'), ['autoescape' => 'html', 'strict_variables' => false]);
        $twig->addExtension(new TwigExtension($lang));

        return new NewsletterService(
            new NewsletterRepository($this->pdo),
            new UserRepository($this->pdo),
            new SmtpMailer($config),
            $twig,
            $lang,
            $config,
            new NullLogger(),
        );
    }

    // ── Testo → HTML ─────────────────────────────────────────────────

    public function testBodyIsEscapedAndFormatted(): void
    {
        $html = NewsletterService::formatBody(
            "# Nuovi arrivi\n\nCiao {nome}, guarda **questi** modelli:\n- Uno\n- Due\n\nhttps://b2b.example.test/catalogo\n\n<script>alert(1)</script>",
            'Anna <b>',
        );

        self::assertStringContainsString('<h2', $html);
        self::assertStringContainsString('Nuovi arrivi</h2>', $html);
        self::assertStringContainsString('Ciao Anna &lt;b&gt;, guarda <strong>questi</strong> modelli:', $html);
        self::assertStringContainsString('<ul', $html);
        self::assertStringContainsString('>Due</li>', $html);
        self::assertStringContainsString('<a href="https://b2b.example.test/catalogo"', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testLinkDoesNotSwallowTrailingPunctuation(): void
    {
        $html = NewsletterService::formatBody('Vai su https://example.com/pagina.');

        self::assertStringContainsString('href="https://example.com/pagina"', $html);
    }

    // ── Editor ───────────────────────────────────────────────────────

    public function testValidationRequiresSubjectAndBody(): void
    {
        $result = $this->service->validate([]);

        self::assertFalse($result['ok']);
        self::assertCount(2, $result['errors']);
    }

    public function testEnglishMustBeCompleteOrEmpty(): void
    {
        $result = $this->service->validate(['subject_it' => 'Ciao', 'body_it' => 'Testo', 'subject_en' => 'Hi']);

        self::assertFalse($result['ok']);
    }

    public function testButtonLinkMustBeASitePathOrHttpUrl(): void
    {
        $base = ['subject_it' => 'Ciao', 'body_it' => 'Testo', 'button_label_it' => 'Vai'];

        self::assertFalse($this->service->validate($base + ['button_url' => 'javascript:alert(1)'])['ok']);
        self::assertFalse($this->service->validate($base + ['button_url' => '//evil.example'])['ok']);
        self::assertTrue($this->service->validate($base + ['button_url' => '/catalogo'])['ok']);
        self::assertTrue($this->service->validate($base + ['button_url' => 'https://shoesclothingstore.com/'])['ok']);
    }

    public function testAtMostSixProducts(): void
    {
        $result = $this->service->validate([
            'subject_it' => 'Ciao', 'body_it' => 'Testo', 'product_skus' => "A1\nA2\nA3\nA4\nA5\nA6\nA7",
        ]);

        self::assertFalse($result['ok']);
    }

    // ── Destinatari: solo con consenso ───────────────────────────────

    public function testOnlyActiveSubscribersAreQueued(): void
    {
        $this->user('iscritto@example.com', optIn: true);
        $this->user('non-iscritto@example.com', optIn: false);
        $this->user('disattivato@example.com', optIn: true, active: false);
        $id = $this->campaign();

        $result = $this->service->start($id);

        self::assertTrue($result['ok']);
        self::assertSame(1, $result['count']);
        self::assertSame(['iscritto@example.com'], array_column($this->sends($id), 'email'));
        // un secondo "Invia" non accoda di nuovo
        self::assertFalse($this->service->start($id)['ok']);
    }

    public function testNoSubscribersMeansNothingToSend(): void
    {
        $this->user('non-iscritto@example.com', optIn: false);

        self::assertFalse($this->service->start($this->campaign())['ok']);
    }

    // ── Modelli grafici ──────────────────────────────────────────────

    public function testEveryTemplateRendersInBothLanguagesWithoutPrices(): void
    {
        foreach (['A1', 'A2', 'A3'] as $sku) {
            $this->product($sku, 'Modello ' . $sku, offerPrice: '4321.98', price: '8765.43');
        }

        foreach (NewsletterTemplates::keys() as $key) {
            foreach (['it' => 'Non voglio più ricevere', 'en' => 'I no longer want to receive'] as $locale => $unsubscribe) {
                $message = $this->service->renderSample($key, $locale);
                $html = $message['html'];
                self::assertNotSame('', $message['subject']);
                self::assertStringContainsString($unsubscribe, $html, $key);
                self::assertStringContainsString('/newsletter/disiscrivi/anteprima', $html, $key);
                self::assertStringNotContainsString('newsletter_', strip_tags($html), "Testo mancante in {$key} {$locale}");
                self::assertStringNotContainsString('{nome}', $html . $message['subject'], $key);
                self::assertStringNotContainsString('4321', $html, $key);
                self::assertStringNotContainsString('8765', $html, $key);
                self::assertStringNotContainsString('€', $html, $key);
                self::assertSame(NewsletterTemplates::get($key)['products'] !== NewsletterTemplates::PRODUCTS_NONE, str_contains($html, 'Modello A1'), $key);
            }
        }
    }

    public function testTemplateImagesExist(): void
    {
        $dir = dirname(__DIR__, 2) . '/public/img/newsletter/';
        foreach (NewsletterTemplates::keys() as $key) {
            self::assertFileExists($dir . "modello-{$key}.png");
            preg_match_all('~/img/newsletter/([\w.-]+)~', $this->service->renderSample($key, 'it')['html'], $m);
            foreach ($m[1] as $file) {
                self::assertFileExists($dir . $file);
            }
        }
    }

    public function testTemplateIsReadyToSendWithItsOwnTexts(): void
    {
        $this->user('it@example.com', optIn: true, locale: 'it', name: 'Mario <b>');
        $this->user('en@example.com', optIn: true, locale: 'en', name: 'John');
        $id = $this->campaign(['closed_from' => '2026-12-24', 'reopen_on' => '2027-01-07'] + $this->service->newForm('natale'));
        self::assertTrue($this->service->hasEnglish((array) $this->repository->findCampaign($id)));

        $this->service->start($id);
        $this->service->processQueue(10);

        $mails = $this->mailsByRecipient();
        self::assertStringContainsString('Subject: Buone feste, Mario', $mails['it@example.com']);
        self::assertStringContainsString('Ciao Mario &lt;b&gt;', $mails['it@example.com']);
        self::assertStringContainsString('giovedì', $mails['it@example.com']);
        self::assertStringContainsString('gennaio', $mails['it@example.com']);
        self::assertStringNotContainsString('Ultime spedizioni', $mails['it@example.com']);
        self::assertStringContainsString('Subject: Happy holidays, John', $mails['en@example.com']);
        self::assertStringContainsString('January', $mails['en@example.com']);
        self::assertStringContainsString('We reopen', $mails['en@example.com']);
    }

    public function testGreetingYearIsTheOneAboutToStart(): void
    {
        self::assertSame(2027, NewsletterTemplates::greetingYear(new \DateTimeImmutable('2026-12-31 23:59')));
        self::assertSame(2027, NewsletterTemplates::greetingYear(new \DateTimeImmutable('2027-01-01 00:00')));
        self::assertSame(2027, NewsletterTemplates::greetingYear(new \DateTimeImmutable('2027-06-30')));
    }

    public function testNewYearTemplateShowsTheYearInEveryText(): void
    {
        $year = (string) NewsletterTemplates::greetingYear(new \DateTimeImmutable());
        // un nome che contiene un segnaposto resta com'è
        $campaign = (array) $this->repository->findCampaign($this->campaign($this->service->newForm('anno-nuovo')));
        self::assertTrue($this->service->hasEnglish($campaign));

        foreach (['it' => 'Buon ', 'en' => 'Happy '] as $locale => $greeting) {
            $message = $this->service->render($campaign, $locale, 'Bar {anno}', null);
            self::assertSame($greeting . $year . ', Bar {anno}', $message['subject']);
            self::assertStringContainsString('>' . $year . '</p>', $message['html']);
            self::assertSame(1, substr_count($message['subject'], $year));
        }
    }

    public function testEveryTemplateIsInOneGroupWithItsTexts(): void
    {
        $grouped = NewsletterTemplates::grouped();
        self::assertSame(NewsletterTemplates::GROUPS, array_keys($grouped));
        self::assertEqualsCanonicalizing(NewsletterTemplates::keys(), array_merge(...array_values($grouped)));

        $lang = new Lang(dirname(__DIR__, 2));
        foreach (NewsletterTemplates::keys() as $key) {
            foreach (["newsletter.template_{$key}", "newsletter.template_{$key}_text", "emailtest.type_newsletter_{$key}"] as $text) {
                self::assertNotSame($text, $lang->tIn('it', $text));
            }
        }
    }

    public function testChangedItalianTextWithoutTranslationGoesOutAllInItalian(): void
    {
        $form = ['closed_from' => '2026-12-24', 'title_it' => 'Chiusi per inventario'] + $this->service->newForm('orari');
        $campaign = (array) $this->repository->findCampaign($this->campaign($form));

        self::assertFalse($this->service->hasEnglish($campaign));
        $html = $this->service->render($campaign, 'en', 'John', null)['html'];
        self::assertStringContainsString('Chiusi per inventario', $html);
        self::assertStringContainsString('dicembre', $html);
        self::assertStringNotContainsString('December', $html);

        $translated = (array) $this->repository->findCampaign($this->campaign(['title_en' => 'Closed for stocktaking'] + $form));
        self::assertTrue($this->service->hasEnglish($translated));
        self::assertStringContainsString('Closed for stocktaking', $this->service->render($translated, 'en', 'John', null)['html']);
    }

    public function testTemplateParametersAreValidated(): void
    {
        $holidays = $this->service->newForm('orari');
        self::assertFalse($this->service->validate($holidays)['ok'], 'Serve almeno una data');
        self::assertFalse($this->service->validate(['closed_from' => '2026-02-31'] + $holidays)['ok']);
        self::assertFalse($this->service->validate(['closed_from' => '2026-12-24', 'reopen_on' => '2026-12-24'] + $holidays)['ok']);
        self::assertTrue($this->service->validate(['last_shipping' => '2026-12-22'] + $holidays)['ok']);

        $arrivals = $this->service->newForm('nuovi-arrivi');
        self::assertFalse($this->service->validate($arrivals)['ok'], 'Serve almeno un prodotto');
        self::assertFalse($this->service->validate(['title_it' => '', 'product_skus' => 'A1'] + $arrivals)['ok']);
        // i campi che il modello non prevede si ignorano
        $result = $this->service->validate(['product_skus' => 'A1', 'closed_from' => 'boh', 'button_url' => 'javascript:x'] + $arrivals);
        self::assertTrue($result['ok']);
        self::assertSame(['title_it' => 'Appena arrivate'], json_decode((string) ($result['data']['params'] ?? ''), true));
    }

    public function testDuplicateKeepsTemplateAndParameters(): void
    {
        $id = $this->campaign(['last_shipping' => '2026-12-22', 'title_it' => 'Date'] + $this->service->newForm('orari'));

        $copy = (array) $this->repository->findCampaign((int) $this->service->duplicate($id));

        self::assertSame('orari', $copy['template']);
        self::assertSame('2026-12-22', $this->service->formFromCampaign($copy)['last_shipping']);
        self::assertSame('Date', $this->service->formFromCampaign($copy)['title_it']);
    }

    public function testUnknownTemplateFallsBackToCustom(): void
    {
        $campaign = (array) $this->repository->findCampaign($this->campaign(['template' => '../../etc/passwd']));

        self::assertSame(NewsletterTemplates::CUSTOM, $campaign['template']);
        self::assertStringContainsString('ecco le novità', $this->service->render($campaign, 'it', 'Mario', null)['html']);
    }

    // ── Prova ────────────────────────────────────────────────────────

    public function testTestEmailGoesToASingleAddressAndIsNotARealSend(): void
    {
        $id = $this->campaign();

        $result = $this->sendTest($id, ' io@example.com ');

        self::assertSame(['ok' => true, 'error' => null, 'sent' => ['io@example.com'], 'failed' => []], $result);
        $mail = $this->mailsByRecipient()['io@example.com'];
        self::assertStringContainsString('Subject: [PROVA] Nuovi arrivi', $mail);
        self::assertStringContainsString('Ciao Mario Rossi', $mail);
        self::assertSame([], $this->sends($id));
        self::assertSame('draft', $this->repository->findCampaign($id)['status']);
    }

    public function testTestEmailToMoreAddressesIsSentSeparately(): void
    {
        $id = $this->campaign();

        // spazi, separatori misti, virgola finale e doppioni
        $result = $this->sendTest($id, " a@example.com,b@example.com ;\r\n c@example.com, A@Example.com, b@example.com, ");

        self::assertTrue($result['ok']);
        self::assertSame(['a@example.com', 'b@example.com', 'c@example.com'], $result['sent']);
        // un file per email: ogni destinatario vede solo il proprio indirizzo
        self::assertCount(3, $this->mails());
        $mails = $this->mailsByRecipient();
        self::assertEqualsCanonicalizing($result['sent'], array_keys($mails));
        self::assertStringNotContainsString('b@example.com', $mails['a@example.com']);
        self::assertStringNotContainsString('a@example.com', $mails['b@example.com']);
        self::assertSame([], $this->sends($id));
    }

    public function testTestEmailUsesTheChosenLanguage(): void
    {
        $id = $this->campaign(['subject_en' => 'New arrivals', 'body_en' => 'Hello {nome}!']);

        self::assertTrue($this->sendTest($id, 'a@example.com, b@example.com', 'en')['ok']);

        foreach ($this->mailsByRecipient() as $mail) {
            self::assertStringContainsString('Subject: [PROVA] New arrivals', $mail);
            self::assertStringContainsString('Hello John Smith!', $mail);
        }
    }

    public function testOneInvalidTestAddressStopsEverything(): void
    {
        $result = $this->sendTest($this->campaign(), 'a@example.com, non-valido, b@example, c@example.com d@example.com');

        self::assertFalse($result['ok']);
        self::assertSame([], $result['sent']);
        self::assertStringContainsString('non-valido, b@example, c@example.com d@example.com', (string) $result['error']);
        self::assertStringNotContainsString('a@example.com,', (string) $result['error']);
        self::assertSame([], $this->mails());
    }

    public function testEmptyTestAddressesAreRejected(): void
    {
        foreach (['', '  ', ' , ; '] as $input) {
            $result = $this->sendTest($this->campaign(), $input);
            self::assertFalse($result['ok']);
            self::assertStringContainsString('almeno un indirizzo', (string) $result['error']);
        }
        self::assertSame([], $this->mails());
    }

    public function testTestRecipientsHaveNoLimit(): void
    {
        $addresses = array_map(static fn (int $i): string => "p{$i}@example.com", range(1, 60));

        self::assertSame($addresses, $this->sendTest($this->campaign(), implode(', ', $addresses))['sent']);
        self::assertCount(60, $this->mails());
    }

    public function testTestEmailReportsSmtpFailure(): void
    {
        $id = $this->campaign();
        $result = $this->makeService([])->sendTest((array) $this->repository->findCampaign($id), 'a@example.com, b@example.com', 'it');

        self::assertFalse($result['ok']);
        self::assertSame([], $result['sent']);
        self::assertSame(['a@example.com', 'b@example.com'], $result['failed']);
        self::assertStringContainsString('SMTP non configurato', (string) $result['error']);
    }

    // ── Coda ─────────────────────────────────────────────────────────

    public function testQueueIsSentInBatchesWithUnsubscribeHeader(): void
    {
        $this->user('a@example.com', optIn: true);
        $this->user('b@example.com', optIn: true);
        $this->user('c@example.com', optIn: true);
        $id = $this->campaign();
        $this->service->start($id);

        $first = $this->service->processQueue(2);
        self::assertSame(2, $first['sent']);
        self::assertSame('sending', $this->repository->findCampaign($id)['status']);

        $second = $this->service->processQueue(2);
        self::assertSame(1, $second['sent']);
        self::assertSame('sent', $this->repository->findCampaign($id)['status']);

        $mails = $this->mails();
        self::assertCount(3, $mails);
        $mail = (string) file_get_contents($mails[0]);
        self::assertMatchesRegularExpression('~List-Unsubscribe: <https://b2b\.example\.test/newsletter/disiscrivi/[a-f0-9]{32}>~', $mail);
        self::assertStringContainsString('List-Unsubscribe-Post: List-Unsubscribe=One-Click', $mail);
    }

    public function testEverySubscriberReceivesItWhateverTheirNumber(): void
    {
        for ($i = 1; $i <= 250; $i++) {
            $this->user("c{$i}@example.com", optIn: true);
        }
        $id = $this->campaign();
        self::assertSame(250, $this->service->start($id)['count']);

        // il blocco del cron regola la velocità, non quanti la ricevono
        for ($sent = 0, $round = 0; $round < 5; $round++) {
            $sent += $this->service->processQueue(60)['sent'];
        }

        self::assertSame(250, $sent);
        self::assertCount(250, $this->mails());
        self::assertSame('sent', $this->repository->findCampaign($id)['status']);
    }

    public function testUnsubscribedWhileQueuedIsSkipped(): void
    {
        $userId = $this->user('a@example.com', optIn: true);
        $id = $this->campaign();
        $this->service->start($id);
        $this->repository->setOptIn($userId, false);

        $result = $this->service->processQueue(10);

        self::assertSame(['sent' => 0, 'failed' => 0, 'skipped' => 1], $result);
        self::assertSame([], $this->mails());
    }

    public function testSmtpFailureIsRecordedAndCanBeRetried(): void
    {
        $this->user('a@example.com', optIn: true);
        // SMTP non configurato e niente MAIL_TRANSPORT=file: l'invio fallisce
        $failing = $this->makeService([]);
        $id = $this->campaign();
        $failing->start($id);

        self::assertSame(1, $failing->processQueue(10)['failed']);
        self::assertSame('sent', $this->repository->findCampaign($id)['status']);
        self::assertSame('failed', $this->sends($id)[0]['status']);

        self::assertSame(1, $this->repository->retryFailed($id));
        self::assertSame('sending', $this->repository->findCampaign($id)['status']);
        self::assertSame(1, $this->service->processQueue(10)['sent']);
    }

    public function testStopSkipsWhoHasNotReceivedItYet(): void
    {
        $this->user('a@example.com', optIn: true);
        $this->user('b@example.com', optIn: true);
        $id = $this->campaign();
        $this->service->start($id);
        $this->service->processQueue(1);

        self::assertTrue($this->repository->cancel($id));
        self::assertSame(0, $this->service->processQueue(10)['sent']);
        self::assertSame(['sent', 'skipped'], array_column($this->sends($id), 'status'));
    }

    public function testInterruptedRowsAreMarkedFailedNotResent(): void
    {
        $this->user('a@example.com', optIn: true);
        $id = $this->campaign();
        $this->service->start($id);
        $this->repository->claim($this->sends($id)[0]['id']);

        self::assertSame(1, $this->repository->failInterrupted());
        self::assertSame(0, $this->service->processQueue(10)['sent']);
        self::assertSame('failed', $this->sends($id)[0]['status']);
    }

    // ── Contenuto: lingua, prodotti, MAI prezzi ──────────────────────

    public function testEmailUsesCustomerLanguageAndNeverShowsPrices(): void
    {
        $this->product('NK1001', 'Nike Dunk Low Panda', offerPrice: '4321.98', price: '8765.43');
        $this->user('it@example.com', optIn: true, locale: 'it', name: 'Mario');
        $this->user('en@example.com', optIn: true, locale: 'en', name: 'John');
        $id = $this->campaign([
            'subject_en' => 'New arrivals', 'body_en' => 'Hello {nome}!',
            'product_skus' => "NK1001\nNON-ESISTE",
        ]);
        $this->service->start($id);
        $this->service->processQueue(10);

        $mails = array_map(static fn (string $f): string => (string) file_get_contents($f), $this->mails());
        $byRecipient = [];
        foreach ($mails as $mail) {
            preg_match('/^To: (.+)$/m', $mail, $m);
            $byRecipient[$m[1]] = $mail;
        }

        self::assertStringContainsString('Subject: Nuovi arrivi', $byRecipient['it@example.com']);
        self::assertStringContainsString('Ciao Mario', $byRecipient['it@example.com']);
        self::assertStringContainsString('Subject: New arrivals', $byRecipient['en@example.com']);
        self::assertStringContainsString('Hello John!', $byRecipient['en@example.com']);
        foreach ($byRecipient as $mail) {
            self::assertStringContainsString('Nike Dunk Low Panda', $mail);
            self::assertStringContainsString('/vetrina?q=NK1001', $mail);
            self::assertStringNotContainsString('NON-ESISTE', $mail);
            self::assertStringNotContainsString('4321', $mail, 'offer_price nell\'email');
            self::assertStringNotContainsString('8765', $mail, 'prezzo di listino nell\'email');
            self::assertStringNotContainsString('€', $mail);
        }
    }

    public function testEnglishCustomersGetItalianWhenNoTranslation(): void
    {
        $this->user('en@example.com', optIn: true, locale: 'en', name: 'John');
        $id = $this->campaign();
        $this->service->start($id);
        $this->service->processQueue(10);

        $mail = (string) file_get_contents($this->mails()[0]);
        self::assertStringContainsString('Subject: Nuovi arrivi', $mail);
        // il resto dell'email (piè di pagina) resta nella lingua del cliente
        self::assertStringContainsString('I no longer want to receive these emails', $mail);
    }

    public function testProductSearchNeverReturnsPrices(): void
    {
        $this->product('NK1001', 'Nike Dunk Low Panda', offerPrice: '4321.98', price: '8765.43');

        $found = $this->repository->searchProducts('dunk');

        self::assertCount(1, $found);
        self::assertSame(['sku', 'name', 'brand', 'image_url', 'total_quantity'], array_keys($found[0]));
    }

    public function testProductSearchTreatsWildcardsAsText(): void
    {
        $this->product('NK1001', 'Sconto 50% Dunk!', offerPrice: '10.00', price: '20.00');
        $this->product('NK1002', 'Air Force', offerPrice: '10.00', price: '20.00');

        self::assertSame(['NK1001'], array_column($this->repository->searchProducts('50%'), 'sku'));
        self::assertSame(['NK1001'], array_column($this->repository->searchProducts('dunk!'), 'sku'));
        self::assertSame([], $this->repository->searchProducts('_'));
    }

    // ── Invito una tantum e link ─────────────────────────────────────

    public function testInviteGoesOnlyOnceToCustomersWhoHaveNotChosen(): void
    {
        $this->user('iscritto@example.com', optIn: true);
        $invitable = $this->user('nuovo@example.com', optIn: false);
        $optedOut = $this->user('uscito@example.com', optIn: true);
        $this->repository->setOptIn($optedOut, false);

        $result = $this->service->startInvite();
        self::assertTrue($result['ok']);
        self::assertSame(1, $result['count']);
        $this->service->processQueue(10);

        $mail = (string) file_get_contents($this->mails()[0]);
        self::assertStringContainsString('To: nuovo@example.com', $mail);
        self::assertMatchesRegularExpression('~/newsletter/iscriviti/[a-f0-9]{32}~', $mail);
        self::assertStringNotContainsString('List-Unsubscribe', $mail);
        self::assertNotNull((new UserRepository($this->pdo))->find($invitable)['newsletter_invited_at']);

        // chi è già stato invitato non lo è di nuovo
        self::assertFalse($this->service->startInvite()['ok']);
    }

    public function testLinksSubscribeAndUnsubscribeByToken(): void
    {
        $userId = $this->user('a@example.com', optIn: false);
        $token = $this->repository->tokenFor($userId);
        self::assertSame($token, $this->repository->tokenFor($userId), 'Il token non cambia');

        self::assertNotNull($this->service->subscribe($token));
        self::assertSame(1, (int) (new UserRepository($this->pdo))->find($userId)['newsletter_opt_in']);

        self::assertNotNull($this->service->unsubscribe($token));
        $user = (new UserRepository($this->pdo))->find($userId);
        self::assertSame(0, (int) $user['newsletter_opt_in']);
        self::assertNotNull($user['newsletter_opt_out_at']);

        self::assertNull($this->service->unsubscribe(str_repeat('0', 32)));
        self::assertNull($this->service->unsubscribe('non-un-token'));
    }

    // ── Clienti di prima della newsletter ────────────────────────────

    public function testOnlyCustomersFromBeforeTheNewsletterWhoNeverAnsweredCanBeEnrolled(): void
    {
        $old = $this->existing('vecchio@example.com');
        $refused = $this->existing('rifiuta@example.com');
        $this->repository->setOptIn($refused, false); // "no" salvato da /account senza essere iscritto
        $left = $this->existing('uscito@example.com');
        $this->repository->setOptIn($left, true);
        $this->repository->setOptIn($left, false);
        $this->repository->markInvited($this->existing('invitato@example.com'));
        (new UserRepository($this->pdo))->setActive($this->existing('spento@example.com'), false);
        $this->existing('nuovo@example.com', '2026-12-23 09:00:00');
        // richiesta di prima, approvata dopo: vale la data della richiesta
        $late = $this->existing('approvato@example.com', '2026-12-23 09:00:00');
        $this->pdo->exec("INSERT INTO account_requests (created_at, status, company, name, email, phone, address_street, address_city, address_zip, country_code, locale, ip_address, user_id)
            VALUES ('2026-12-01 09:00:00', 'approved', 'X', 'X', 'approvato@example.com', '1', 'v', 'c', '1', 'IT', 'it', '127.0.0.1', {$late})");

        self::assertSame([], $this->repository->customersBeforeNewsletter(), 'Senza la data di arrivo non si propone nessuno');
        $this->newsletterStarted();

        $customers = array_column($this->repository->customersBeforeNewsletter(), 'from_signup', 'id');
        ksort($customers);
        self::assertSame([$old => false, $late => true], $customers);
    }

    public function testEnrollingRecordsOwnerDeclarationAndTodayNotAPastConsent(): void
    {
        $this->newsletterStarted();
        $chosen = $this->existing('si@example.com');
        $unchecked = $this->existing('no@example.com');
        $refused = $this->existing('rifiuta@example.com');
        $this->repository->setOptIn($refused, false);
        $before = date('Y-m-d H:i:s');

        self::assertFalse($this->service->enrollExisting([$chosen], '  ')['ok'], 'Serve sapere come è stato raccolto');
        self::assertFalse($this->service->enrollExisting([$refused], 'a voce')['ok']);
        self::assertSame([], $this->repository->subscribers());

        $result = $this->service->enrollExisting([$chosen, $refused], ' A voce  in negozio ');

        self::assertSame(['ok' => true, 'error' => null, 'count' => 1], $result);
        self::assertSame([$chosen], array_column($this->repository->subscribers(), 'id'));
        $user = (new UserRepository($this->pdo))->find($chosen);
        self::assertSame('admin', $user['newsletter_opt_in_source']);
        self::assertSame('A voce in negozio', $user['newsletter_opt_in_note']);
        self::assertGreaterThanOrEqual($before, $user['newsletter_opt_in_at']);
        self::assertSame([$unchecked], array_column($this->repository->customersBeforeNewsletter(), 'id'));

        // la disiscrizione vale come per tutti e non si può annullare da qui
        $this->service->unsubscribe($this->repository->tokenFor($chosen));
        self::assertFalse($this->service->enrollExisting([$chosen], 'a voce')['ok']);
    }

    // ── Helper ───────────────────────────────────────────────────────

    /** @return array{ok: bool, error: string|null, sent: list<string>, failed: list<string>} */
    private function sendTest(int $campaignId, string $emails, string $locale = 'it'): array
    {
        return $this->service->sendTest((array) $this->repository->findCampaign($campaignId), $emails, $locale);
    }

    /** @return array<string, string> indirizzo => email salvata */
    private function mailsByRecipient(): array
    {
        $byRecipient = [];
        foreach ($this->mails() as $file) {
            $mail = (string) file_get_contents($file);
            preg_match('/^To: (.+)$/m', $mail, $m);
            $byRecipient[$m[1]] = $mail;
        }

        return $byRecipient;
    }

    private function newsletterStarted(): void
    {
        $this->pdo->exec("INSERT INTO migrations (filename, applied_at) VALUES ('0022_newsletter.sql', '2026-12-22 04:00:00')");
    }

    private function existing(string $email, string $createdAt = '2026-10-01 10:00:00'): int
    {
        $id = $this->user($email, optIn: false);
        $this->pdo->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([$createdAt, $id]);

        return $id;
    }

    private function user(string $email, bool $optIn, bool $active = true, string $locale = 'it', string $name = 'Cliente'): int
    {
        $users = new UserRepository($this->pdo);
        $id = $users->insert([
            'email' => $email, 'name' => $name, 'company' => null, 'phone' => null,
            'vat_number' => 'IT01234567890', 'country_code' => 'IT', 'locale' => $locale,
        ]);
        if ($optIn) {
            $this->repository->setOptIn($id, true);
        }
        if (!$active) {
            $users->setActive($id, false);
        }

        return $id;
    }

    /** @param array<string, string> $overrides */
    private function campaign(array $overrides = []): int
    {
        $result = $this->service->validate($overrides + ['subject_it' => 'Nuovi arrivi', 'body_it' => 'Ciao {nome}, ecco le novità.']);
        self::assertTrue($result['ok'], implode(' ', $result['errors']));

        return $this->repository->insertCampaign((array) $result['data']);
    }

    private function product(string $sku, string $name, string $offerPrice, string $price): void
    {
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare(
            'INSERT INTO products (sku, name, brand, image_url, total_quantity, min_price, created_at, updated_at)
             VALUES (?, ?, ?, ?, 10, ?, ?, ?)'
        )->execute([$sku, $name, 'Nike', 'https://www.goldensneakers.net/img/' . $sku . '.jpg', $price, $now, $now]);
        $productId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO product_sizes (product_id, size_eu, quantity, offer_price, price) VALUES (?, ?, 10, ?, ?)'
        )->execute([$productId, '42', $offerPrice, $price]);
    }

    /** @return list<array<string, mixed>> */
    private function sends(int $campaignId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM newsletter_sends WHERE campaign_id = ? ORDER BY id');
        $stmt->execute([$campaignId]);

        return array_map(static function (array $r): array {
            $r['id'] = (int) $r['id'];

            return $r;
        }, $stmt->fetchAll());
    }

    /** @return list<string> */
    private function mails(): array
    {
        $files = glob($this->root . '/var/mail/*.html') ?: [];
        sort($files);

        return $files;
    }
}
