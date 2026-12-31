<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\MailingRepository;
use App\Repository\NewsletterRepository;
use App\Repository\UserRepository;
use App\Service\MailingService;
use App\Support\AddressList;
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
 * Email libere (docs/14): indirizzi incollati, destinatari e consenso, HTML,
 * coda separata da quella della newsletter, disiscrizione.
 */
final class MailingServiceTest extends TestCase
{
    private PDO $pdo;
    private string $root;
    private NewsletterRepository $messages;
    private MailingRepository $mailings;
    private MailingService $service;

    protected function setUp(): void
    {
        $this->pdo = TestDb::create();
        $this->root = sys_get_temp_dir() . '/scs-mailing-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        $templates = dirname(__DIR__, 2);
        $config = new Config([
            'ROOT_PATH' => $this->root, 'APP_ENV' => 'testing', 'MAIL_TRANSPORT' => 'file',
            'APP_URL' => 'https://b2b.example.test', 'CONTACT_COMPANY_NAME' => 'SHOES & CLOTHING DISTRIBUTION (B2B)',
        ]);
        $lang = new Lang($templates);
        $twig = new Environment(new FilesystemLoader($templates . '/templates'), ['autoescape' => 'html']);
        $twig->addExtension(new TwigExtension($lang));
        $this->messages = new NewsletterRepository($this->pdo);
        $this->mailings = new MailingRepository($this->pdo);
        $this->service = new MailingService(
            $this->messages, $this->mailings, new UserRepository($this->pdo), new SmtpMailer($config), $twig, $lang, $config, new NullLogger(),
        );
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->root . '/var/mail/*') ?: []);
        @rmdir($this->root . '/var/mail');
        @rmdir($this->root . '/var');
        @rmdir($this->root);
    }

    private function user(string $email, bool $optIn = false, bool $optOut = false): int
    {
        $now = date('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO users (email, name, created_at, updated_at, newsletter_opt_in, newsletter_opt_out_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$email, 'Cliente ' . $email, $now, $now, (int) $optIn, $optOut ? $now : null]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, mixed> $input */
    private function message(array $input = []): int
    {
        $result = $this->service->validate($input + ['subject' => 'Ciao {nome}', 'html' => '<p>Ciao {nome}, testo</p>', 'purpose' => 'service', 'layout' => 'brand']);
        self::assertSame([], $result['errors']);
        self::assertNotNull($result['data']);

        return $this->service->create($result['data']);
    }

    /** @return array<string, string> destinatario => email salvata su file */
    private function mails(): array
    {
        $mails = [];
        foreach (glob($this->root . '/var/mail/*') ?: [] as $file) {
            $content = (string) file_get_contents($file);
            preg_match('/^To: (.+)$/m', $content, $m);
            $mails[$m[1] ?? ''] = $content;
        }

        return $mails;
    }

    // ── Indirizzi ────────────────────────────────────────────────────

    public function testAddressesFromAnySource(): void
    {
        $parsed = AddressList::parse("Rossi, Mario <Mario@Example.com>\nanna@example.com;Anna Bianchi\r\na@example.com, b@example.com c@example.com\n\"Luca\" <luca@example.com>; Eva <eva@example.com>\nMARIO@example.com");

        self::assertSame([], $parsed['invalid']);
        self::assertSame([
            'mario@example.com' => 'Rossi Mario', 'anna@example.com' => 'Anna Bianchi',
            'a@example.com' => '', 'b@example.com' => '', 'c@example.com' => '',
            'luca@example.com' => 'Luca', 'eva@example.com' => 'Eva',
        ], $parsed['valid']);
        self::assertSame($parsed['valid'], AddressList::parse(AddressList::format($parsed['valid']))['valid']);
    }

    public function testWrongAddressesAreReported(): void
    {
        self::assertSame(['mario@', 'pippo'], AddressList::parse("mario@, ok@example.com\npippo")['invalid']);
        self::assertFalse($this->service->validate(['subject' => 'x', 'html' => 'y', 'purpose' => 'service', 'emails' => 'mario@@x'])['ok']);
    }

    // ── Destinatari ──────────────────────────────────────────────────

    public function testServiceEmailReachesEveryoneOnce(): void
    {
        $user = $this->user('cliente@example.com');
        $list = $this->mailings->saveList(null, 'Lista', '', ['cliente@example.com' => '', 'lista@example.com' => 'Lia']);
        $id = $this->message(['user_ids' => (string) $user, 'list_ids' => [(string) $list], 'emails' => 'LISTA@example.com, solo@example.com']);

        self::assertSame(3, $this->service->start($id)['count']);
        self::assertSame(['sent' => 3, 'failed' => 0, 'skipped' => 0], $this->service->processQueue(10));
        $mails = $this->mails();
        self::assertStringContainsString('Subject: Ciao Lia', $mails['lista@example.com']);
        self::assertStringContainsString('Ciao, testo', $mails['solo@example.com']);
        self::assertStringNotContainsString('disiscrivi', implode('', $mails));
        self::assertStringNotContainsString('List-Unsubscribe', implode('', $mails));
        self::assertSame('sent', $this->messages->findFree($id)['status'] ?? null);
    }

    public function testPromoOnlyReachesConsentingRecipients(): void
    {
        $this->user('si@example.com', true);
        $this->user('mai@example.com');
        $this->user('no@example.com', false, true);
        $withNote = $this->mailings->saveList(null, 'Fiera', 'Modulo in fiera', ['fiera@example.com' => '', 'mai@example.com' => '']);
        $noNote = $this->mailings->saveList(null, 'Altri', '', ['altri@example.com' => '']);
        $form = $this->service->form(['subject_it' => 'x', 'body_it' => 'y', 'params' => json_encode([
            'purpose' => 'promo', 'layout' => 'brand', 'emails' => 'si@example.com, no@example.com', 'list_ids' => [$withNote, $noNote],
            // la nota sul messaggio non vale né per i clienti né per la lista senza nota
            'consent_note' => 'Al telefono',
        ])]);

        $audience = $this->service->resolve($form);

        self::assertSame(['fiera@example.com', 'si@example.com'], array_column($audience['recipients'], 'email'));
        self::assertEqualsCanonicalizing(['mai@example.com', 'altri@example.com', 'no@example.com'], array_column($audience['excluded'], 'email'));
    }

    public function testContactCanUnsubscribeForever(): void
    {
        $input = ['purpose' => 'promo', 'emails' => 'esterno@example.com', 'consent_note' => 'Al telefono'];
        $this->service->start($this->message($input));
        $this->service->processQueue(10);
        $mail = $this->mails()['esterno@example.com'];
        self::assertSame(1, preg_match('~List-Unsubscribe: <https://b2b\.example\.test/newsletter/disiscrivi/([a-f0-9]{32})>~', $mail, $m));
        self::assertStringContainsString('href="https://b2b.example.test/newsletter/disiscrivi/' . $m[1] . '"', $mail);

        // già in coda quando si disiscrive: non la riceve
        $queued = $this->message($input);
        $this->service->start($queued);
        self::assertNotNull($this->service->unsubscribeContact($m[1]));
        self::assertSame(1, $this->service->processQueue(10)['skipped']);

        // e un nuovo consenso dichiarato non lo rimette dentro
        self::assertFalse($this->service->start($this->message($input))['ok']);
        // una comunicazione di servizio invece arriva
        self::assertTrue($this->service->start($this->message(['purpose' => 'service'] + $input))['ok']);
    }

    // ── HTML ─────────────────────────────────────────────────────────

    public function testDangerousMarkupIsRemoved(): void
    {
        $html = $this->service->readForm(['html' => '<p onclick="x()">Ciao</p><script>alert(1)</script><a href="javascript:x()">a</a><iframe src="//x"></iframe>'])['html'];

        self::assertSame('<p>Ciao</p><a href="#">a</a>', $html);
    }

    public function testNameIsEscapedAndLinksAreAbsolute(): void
    {
        $form = $this->service->readForm(['subject' => 'Per {nome}', 'html' => '<p>{nome} <a href="/catalogo">qui</a></p>', 'purpose' => 'service']);
        $message = $this->service->render($form, 'Anna <b>');

        self::assertSame('Per Anna <b>', $message['subject']);
        self::assertStringContainsString('Anna &lt;b&gt;', $message['html']);
        self::assertStringContainsString('href="https://b2b.example.test/catalogo"', $message['html']);
    }

    public function testFullDocumentKeepsItsOwnMarkup(): void
    {
        $document = '<!DOCTYPE html><html><head><style>p{color:red}</style></head><body><!--[if mso]>x<![endif]--><p>Testo</p></body></html>';
        $form = $this->service->readForm(['html' => $document, 'layout' => 'brand', 'purpose' => 'service']);
        self::assertSame('html', $form['layout']);
        self::assertSame($document, $this->service->render($form, 'Anna')['html']);

        $promo = $this->service->render(['purpose' => 'promo'] + $form, 'Anna')['html'];
        self::assertSame(1, substr_count($promo, '/newsletter/disiscrivi/'));
        $placed = $this->service->render(['purpose' => 'promo', 'html' => '<a href="{disiscrizione}">Basta</a>'] + $form, 'Anna')['html'];
        self::assertSame(1, substr_count($placed, '/newsletter/disiscrivi/'));
    }

    public function testMessageNeedsSubjectBodyAndPurpose(): void
    {
        self::assertCount(3, $this->service->validate(['html' => '<p>&nbsp;<br></p>'])['errors']);
        self::assertFalse($this->service->validate(['subject' => 'x', 'html' => '{disiscrizione}', 'purpose' => 'service'])['ok']);
    }

    // ── Separazione dalla newsletter ─────────────────────────────────

    public function testFreeEmailsStayOutOfTheNewsletter(): void
    {
        $id = $this->message(['emails' => 'a@example.com']);
        self::assertNull($this->messages->findCampaign($id));
        self::assertSame([], $this->messages->listCampaigns());
        self::assertCount(1, $this->messages->listCampaigns(true));

        $this->service->start($id);
        self::assertSame([], $this->messages->nextPending(10));
        self::assertCount(1, $this->messages->nextPending(10, true));
        self::assertFalse($this->service->start($id)['ok'], 'un doppio clic non la accoda due volte');
    }

    public function testDuplicateKeepsRecipientsAndOptions(): void
    {
        $id = $this->message(['emails' => 'a@example.com', 'reply_to' => 'info@example.com']);
        $copy = $this->service->duplicate($id);
        self::assertNotNull($copy);
        self::assertSame($this->service->form($this->messages->findFree($id) ?? []), $this->service->form($this->messages->findFree($copy) ?? []));
    }
}
