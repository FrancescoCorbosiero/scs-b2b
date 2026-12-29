<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\NewsletterRepository;
use App\Repository\OrderRequestRepository;
use App\Repository\UserRepository;
use App\Service\EmailTestService;
use App\Service\NewsletterTemplates;
use App\Support\Config;
use App\Support\SmtpMailer;
use App\Tests\Support\TestDb;
use DI\Container;
use DI\ContainerBuilder;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Prova email (docs/12): ogni email si compone con dati d'esempio e veri,
 * non cambia nulla a DB, non perde i costi fornitore e parte solo verso
 * l'indirizzo scritto.
 */
final class EmailTestServiceTest extends TestCase
{
    private PDO $pdo;
    private string $root;
    private Container $container;
    private EmailTestService $service;

    protected function setUp(): void
    {
        $this->pdo = TestDb::create();
        // cartella propria per le email su file, col codice vero dentro
        $this->root = sys_get_temp_dir() . '/scs-emailtest-' . bin2hex(random_bytes(4));
        mkdir($this->root);
        foreach (['templates', 'lang', 'public'] as $dir) {
            symlink(dirname(__DIR__, 2) . '/' . $dir, $this->root . '/' . $dir);
        }
        $this->container = $this->container(['MAIL_TRANSPORT' => 'file']);
        $this->service = $this->container->get(EmailTestService::class);
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->mails());
        foreach (['templates', 'lang', 'public'] as $dir) {
            unlink($this->root . '/' . $dir);
        }
        @rmdir($this->root . '/var/mail');
        @rmdir($this->root . '/var');
        rmdir($this->root);
    }

    /** @param array<string, string> $env */
    private function container(array $env): Container
    {
        $config = new Config($env + [
            'ROOT_PATH' => $this->root,
            'APP_ENV' => 'testing',
            'APP_URL' => 'https://b2b.example.test',
            'ADMIN_EMAIL_SHOW_COST' => '1',
        ]);
        $builder = new ContainerBuilder();
        $builder->addDefinitions(require dirname(__DIR__, 2) . '/config/container.php', [
            Config::class => $config,
            PDO::class => $this->pdo,
            LoggerInterface::class => new NullLogger(),
        ]);

        return $builder->build();
    }

    /** @return list<string> */
    private function mails(): array
    {
        return glob($this->root . '/var/mail/*.html') ?: [];
    }

    /** @return list<string> */
    private function types(): array
    {
        return array_column(array_merge(...array_values($this->service->groups())), 'key');
    }

    /** @return array<string, string> impronta di ogni tabella */
    private function snapshot(): array
    {
        $out = [];
        foreach ($this->pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $out[$table] = md5(serialize($this->pdo->query("SELECT * FROM \"{$table}\"")->fetchAll()));
        }

        return $out;
    }

    private function insertOrder(): int
    {
        return $this->container->get(OrderRequestRepository::class)->insert([
            'user_id' => null, 'customer_name' => 'Cliente Vero', 'company' => 'Negozio Vero', 'email' => 'vero@example.org',
            'phone' => '1', 'address_street' => 'Via 1', 'address_city' => 'Roma', 'address_zip' => '00100', 'notes' => null,
            'locale' => 'en', 'country_code' => 'IT', 'vat_number' => 'IT01234567890', 'vat_scheme' => 'domestic',
            'vat_rate' => '0.00', 'vat_amount' => '0.00', 'total_gross' => '200.00', 'total_items' => 2, 'total_amount' => '200.00',
            'cart_snapshot' => (string) json_encode(['lines' => [[
                'sku' => 'REAL-1', 'name' => 'Scarpa vera', 'size_eu' => '42', 'size_us' => '9', 'barcode' => '1', 'qty' => 2,
                'unit_price' => '100.00', 'subtotal' => '200.00', 'offer_price' => '61.37',
            ]]]),
            'ip_address' => '127.0.0.1', 'user_agent' => null,
        ]);
    }

    public function testEveryEmailComposesInBothLanguagesWithoutTouchingTheDatabase(): void
    {
        $before = $this->snapshot();
        self::assertGreaterThanOrEqual(20, count($this->types()));
        foreach ($this->types() as $type) {
            foreach (['it', 'en'] as $locale) {
                $message = $this->service->compose($type, ['lingua' => $locale]);
                self::assertNotSame('', $message['subject'], $type);
                self::assertNotSame('', SmtpMailer::plainText($message['html']), $type);
                // chiavi di traduzione mancanti restano a video come "email.qualcosa"
                self::assertDoesNotMatchRegularExpression('/\b(email|receipt|vat|payment|newsletter_email|newsletter_tpl|emailtest)\.[a-z_]{3,}/', $message['subject'] . SmtpMailer::plainText($message['html']), $type);
            }
        }
        self::assertSame($before, $this->snapshot());
        self::assertSame([], $this->mails(), 'comporre non spedisce');
    }

    public function testEveryNewsletterTemplateIsListed(): void
    {
        foreach (NewsletterTemplates::keys() as $key) {
            self::assertContains('newsletter_' . $key, $this->types());
        }
    }

    public function testSampleOptionsChangeTheOrder(): void
    {
        $html = $this->service->compose('order_customer', ['nome' => 'Anna <b>', 'paese' => 'DE', 'paia' => '7'])['html'];
        self::assertStringContainsString('Anna &lt;b&gt;', $html);
        self::assertStringContainsString('<strong>7</strong>', $html);
        self::assertNotSame($html, $this->service->compose('order_customer', ['nome' => 'Anna <b>', 'paese' => 'CH', 'paia' => '7'])['html']);
    }

    public function testReceiptsAreAttachedWithoutConsumingANumber(): void
    {
        foreach (['order_confirmed', 'proforma'] as $type) {
            $attachments = $this->service->compose($type, [])['attachments'];
            // la pro-forma porta con sé anche il DDT
            self::assertCount($type === 'proforma' ? 2 : 1, $attachments);
            foreach ($attachments as $attachment) {
                self::assertStringStartsWith('%PDF', $attachment['content']);
                self::assertStringContainsString('-0000.pdf', $attachment['name']);
            }
        }
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM ddt_counters')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM receipt_counters')->fetchColumn());
    }

    public function testRealOrderUsesItsLanguageAndNeverShowsSupplierCosts(): void
    {
        $id = $this->insertOrder();
        $before = $this->snapshot();

        $own = $this->service->compose('order_customer', ['record' => (string) $id]);
        self::assertStringContainsString('Scarpa vera', $own['html']);
        $italian = $this->service->compose('order_customer', ['record' => (string) $id, 'lingua' => 'it']);
        self::assertNotSame($own['subject'], $italian['subject'], 'la lingua scelta vince su quella del cliente');

        foreach (['order_customer', 'order_updated', 'order_confirmed', 'order_admin'] as $type) {
            self::assertStringNotContainsString('61,37', $this->service->compose($type, ['record' => (string) $id])['html'], $type);
        }
        self::assertSame($before, $this->snapshot());
    }

    public function testInviteForARealCustomerUsesAFakeLink(): void
    {
        $id = $this->container->get(UserRepository::class)->insert([
            'email' => 'cliente@example.org', 'name' => 'Cliente', 'company' => 'Negozio', 'phone' => null, 'country_code' => 'IT',
            'vat_number' => null, 'address_street' => null, 'address_city' => null, 'address_zip' => null, 'locale' => 'it',
        ]);
        foreach (['account_invite', 'account_reset'] as $type) {
            self::assertStringContainsString('token=anteprima', $this->service->compose($type, ['record' => (string) $id])['html']);
        }
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM user_tokens')->fetchColumn());
    }

    public function testOwnNewsletterAppearsOnceWritten(): void
    {
        self::assertNotContains('newsletter_campaign', $this->types());
        $this->container->get(NewsletterRepository::class)->insertCampaign(['subject_it' => 'Ciao {nome}', 'body_it' => 'Testo mio']);
        self::assertContains('newsletter_campaign', $this->types());
        $message = $this->service->compose('newsletter_campaign', ['nome' => 'Anna']);
        self::assertSame('Ciao Anna', $message['subject']);
        self::assertStringContainsString('Testo mio', $message['html']);
    }

    public function testSendGoesOnlyToTheGivenAddress(): void
    {
        $id = $this->insertOrder();
        $result = $this->service->send('order_customer', ['record' => (string) $id, 'email' => ' prova@example.com ', 'prefisso' => '1']);
        self::assertSame(['ok' => true, 'error' => null], $result);
        self::assertCount(1, $this->mails());
        $mail = (string) file_get_contents($this->mails()[0]);
        self::assertStringContainsString("To: prova@example.com\nSubject: [PROVA] ", $mail);
        self::assertStringNotContainsString('vero@example.org', $mail);

        $this->service->send('sync_failed', ['email' => 'altra@example.com', 'prefisso' => '0']);
        self::assertStringNotContainsString('[PROVA]', implode('', array_map(
            static fn (string $f): string => str_contains((string) file_get_contents($f), 'altra@') ? (string) file_get_contents($f) : '',
            $this->mails(),
        )));
    }

    public function testErrorsAreReported(): void
    {
        self::assertFalse($this->service->send('order_customer', ['email' => 'a@example.com, b@example.com'])['ok']);
        self::assertFalse($this->service->send('non-esiste', ['email' => 'a@example.com'])['ok']);
        self::assertFalse($this->service->send('order_customer', ['email' => 'a@example.com', 'record' => '999'])['ok']);
        self::assertSame([], $this->mails());

        $noSmtp = $this->container([])->get(EmailTestService::class);
        self::assertStringContainsString('SMTP_HOST', (string) $noSmtp->send('order_customer', ['email' => 'a@example.com'])['error']);
        self::assertFalse($noSmtp->checkConnection()['ok']);
    }

    public function testPlainTextLeavesOutTheStylesheet(): void
    {
        self::assertSame('Ciao & a presto', SmtpMailer::plainText('<html><head><title>x</title><style>.a{color:red}</style></head><body><p>Ciao &amp;</p> <p>a presto</p></body></html>'));
    }
}
