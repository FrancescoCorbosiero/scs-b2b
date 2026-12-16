<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\ApiClientRepository;
use App\Repository\LinkedSiteRepository;
use App\Repository\SettingsRepository;
use App\Service\LinkedSiteService;
use App\Service\SiteAlertMailer;
use App\Support\Config;
use App\Support\SmtpMailer;
use App\Tests\Support\TestDb;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Avvisi email per sito collegato: una email quando il sito smette di leggere
 * il listino e una quando riprende, mai a ogni controllo.
 */
final class SiteAlertMailerTest extends TestCase
{
    private PDO $pdo;
    private TestHandler $handler;
    private LinkedSiteRepository $sites;
    private int $now;

    protected function setUp(): void
    {
        $this->pdo = TestDb::create();
        $this->handler = new TestHandler();
        $this->sites = new LinkedSiteRepository($this->pdo);
        $this->now = (int) strtotime('2026-12-15 12:00:00');
    }

    /** @param array<string, string> $env */
    private function mailer(array $env = []): SiteAlertMailer
    {
        // senza SMTP l'invio fallisce e si logga: così si contano i tentativi
        $config = new Config($env + ['SYNC_ALERT_EMAIL' => 'admin@example.com']);
        $service = new LinkedSiteService($this->sites, new ApiClientRepository($this->pdo), new SettingsRepository($this->pdo), $config);

        return new SiteAlertMailer($this->sites, $service, new SmtpMailer($config), $config, new Logger('t', [$this->handler]));
    }

    private function sent(): int
    {
        return count(array_filter(
            $this->handler->getRecords(),
            static fn ($r): bool => $r->message === 'Email di avviso sito collegato non inviata',
        ));
    }

    private function readAt(int $id, string $when): void
    {
        $this->pdo->prepare('UPDATE linked_sites SET last_ok_at = ? WHERE id = ?')->execute([$when, $id]);
    }

    public function testOneEmailWhenItStopsAndOneWhenItComesBack(): void
    {
        $id = $this->sites->create(['name' => 'shop.example'], str_repeat('a', 64), 'aaaa');
        $this->readAt($id, '2026-12-15 11:55:00');
        self::assertSame(0, $this->mailer()->checkAll($this->now), 'legge: niente');

        $this->readAt($id, '2026-12-15 11:00:00');
        self::assertSame(1, $this->mailer()->checkAll($this->now), 'fermo da 60 min > 30');
        self::assertSame(0, $this->mailer()->checkAll($this->now + 600), 'ancora fermo: nessuna nuova email');
        self::assertSame(1, $this->sent());

        $this->readAt($id, date('Y-m-d H:i:s', $this->now + 1100));
        self::assertSame(1, $this->mailer()->checkAll($this->now + 1200), 'ripreso');
        self::assertSame(2, $this->sent());
    }

    public function testPerSiteToleranceAndSwitches(): void
    {
        $slow = $this->sites->create(['name' => 'lento', 'stale_minutes' => 120], str_repeat('b', 64), 'bbbb');
        $quiet = $this->sites->create(['name' => 'muto', 'alerts_enabled' => false], str_repeat('c', 64), 'cccc');
        $paused = $this->sites->create(['name' => 'sospeso'], str_repeat('d', 64), 'dddd');
        $this->sites->setStatus($paused, 'suspended');
        foreach ([$slow, $quiet, $paused] as $id) {
            $this->readAt($id, '2026-12-15 11:00:00');
        }
        self::assertSame(0, $this->mailer()->checkAll($this->now), 'tolleranza 120, avvisi spenti, sospeso');
    }

    public function testNeverReadIsOnlyAWarningAndOffSilencesDefaultRecipient(): void
    {
        $this->sites->create(['name' => 'nuovo'], str_repeat('e', 64), 'eeee');
        self::assertSame(0, $this->mailer()->checkAll($this->now), 'mai letto: giallo, nessuna email');

        $id = $this->sites->create(['name' => 'fermo'], str_repeat('f', 64), 'ffff');
        $this->readAt($id, '2026-12-15 10:00:00');
        self::assertSame(0, $this->mailer(['SYNC_ALERT_EMAIL' => 'off'])->checkAll($this->now));
        $row = $this->sites->find($id);
        self::assertSame('error', $row['alert_state'] ?? null, 'stato ricordato anche senza email');
    }
}
