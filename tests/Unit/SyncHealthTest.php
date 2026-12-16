<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\ApiClientRepository;
use App\Repository\LinkedSiteRepository;
use App\Repository\SettingsRepository;
use App\Repository\SyncLogRepository;
use App\Service\SyncAlertMailer;
use App\Service\LinkedSiteService;
use App\Service\SyncHealth;
use App\Support\Config;
use App\Support\SmtpMailer;
use App\Tests\Support\TestDb;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Stato del sync in dashboard e email di avviso: un feed fermo o un sito
 * collegato che non legge più il listino devono vedersi, non scoprirsi dal cliente.
 */
final class SyncHealthTest extends TestCase
{
    private PDO $pdo;
    private int $now;

    protected function setUp(): void
    {
        $this->pdo = TestDb::create();
        $this->now = (int) strtotime('2026-12-15 12:00:00');
    }

    private function log(string $finishedAt, string $status, string $kind = 'feed', ?string $message = null): int
    {
        $this->pdo->prepare('INSERT INTO sync_logs (kind, started_at, finished_at, status, message) VALUES (?, ?, ?, ?, ?)')
            ->execute([$kind, $finishedAt, $finishedAt, $status, $message]);

        return (int) $this->pdo->lastInsertId();
    }

    /** @param array<string, string> $env */
    private function report(array $env = []): array
    {
        $config = new Config($env + ['FEED_SYNC_INTERVAL' => '7200', 'CATALOG_API_TOKEN' => 'tok']);

        return (new SyncHealth(new SyncLogRepository($this->pdo), $this->linkedSites($config), $config))
            ->report($this->now);
    }

    private function linkedSites(Config $config): LinkedSiteService
    {
        return new LinkedSiteService(
            new LinkedSiteRepository($this->pdo),
            new ApiClientRepository($this->pdo),
            new SettingsRepository($this->pdo),
            $config,
        );
    }

    /** Letture del sito nato dal token del .env. */
    private function apiClient(?string $okAt, ?string $deniedAt = null): void
    {
        $this->linkedSites(new Config(['CATALOG_API_TOKEN' => 'tok']))->importEnvToken();
        $this->pdo->prepare('UPDATE linked_sites SET last_ok_at = ?, last_unauthorized_at = ?, ok_requests = 1 WHERE from_env = 1')
            ->execute([$okAt, $deniedAt]);
    }

    public function testAllGreen(): void
    {
        $this->log('2026-12-15 11:00:00', 'ok');
        $this->apiClient('2026-12-15 11:55:00');
        $r = $this->report();
        self::assertSame('ok', $r['state']);
        self::assertSame(60, $r['feed']['age_minutes']);
        self::assertSame(5, $r['api']['sites'][0]['age_minutes']);
    }

    public function testOneFailureIsAWarningAStaleFeedIsAnError(): void
    {
        $this->log('2026-12-15 08:00:00', 'ok');
        $this->log('2026-12-15 10:00:00', 'error', message: 'campo size_eu oltre 10 caratteri');
        $this->apiClient('2026-12-15 11:55:00');
        $r = $this->report();
        self::assertSame('warn', $r['feed']['state']);
        self::assertSame(1, $r['feed']['failures']);
        self::assertSame('campo size_eu oltre 10 caratteri', $r['feed']['last_error']);

        // oltre 2 giri (4h) + 15 min senza un download riuscito: rosso
        $this->log('2026-12-15 12:00:00', 'error', message: 'timeout');
        $this->now = (int) strtotime('2026-12-15 12:20:00');
        $this->apiClient('2026-12-15 12:15:00');
        $r = $this->report();
        self::assertSame('error', $r['feed']['state']);
        self::assertSame('error', $r['state']);
        self::assertSame(2, $r['feed']['failures']);
    }

    public function testRepriceDoesNotHideAStoppedFeed(): void
    {
        $this->log('2026-12-14 08:00:00', 'ok');
        $this->log('2026-12-15 09:00:00', 'error');
        $this->log('2026-12-15 11:59:00', 'ok', 'reprice', 'Reprice (nessun download feed)');
        $this->apiClient('2026-12-15 11:55:00');
        $r = $this->report();
        self::assertSame('error', $r['feed']['state']);
        self::assertSame('2026-12-14 08:00:00', $r['feed']['last_ok_at']);
    }

    public function testLinkedSiteThatStoppedReadingIsAnError(): void
    {
        $this->log('2026-12-15 11:00:00', 'ok');
        self::assertSame('warn', $this->report()['api']['state'], 'mai letto');

        $this->apiClient('2026-12-15 11:00:00');
        $r = $this->report();
        self::assertSame('error', $r['api']['state']);
        self::assertSame('stale', $r['api']['sites'][0]['reason']);
        self::assertSame('ok', $this->report(['CATALOG_API_STALE_MINUTES' => '120'])['api']['state']);
    }

    public function testRejectedTokenAfterTheLastGoodReadIsAnError(): void
    {
        $this->log('2026-12-15 11:00:00', 'ok');
        $this->apiClient('2026-12-15 11:50:00', '2026-12-15 11:55:00');
        $r = $this->report();
        self::assertSame('error', $r['api']['state']);
        self::assertSame('unauthorized', $r['api']['sites'][0]['reason']);
    }

    public function testApiOffWithoutToken(): void
    {
        $this->log('2026-12-15 11:00:00', 'ok');
        $r = $this->report(['CATALOG_API_TOKEN' => '']);
        self::assertSame('off', $r['api']['state']);
        self::assertSame('ok', $r['state']);
    }

    public function testAlertEmailOnlyWhenTheFeedChangesState(): void
    {
        // senza SMTP l'invio fallisce e si logga: così si contano i tentativi
        $handler = new TestHandler();
        $config = new Config(['SYNC_ALERT_EMAIL' => 'admin@example.com']);
        $alerts = new SyncAlertMailer(
            new SyncLogRepository($this->pdo),
            new SmtpMailer($config),
            $config,
            new Logger('test', [$handler]),
        );
        $sent = static fn (): int => count(array_filter(
            $handler->getRecords(),
            static fn ($r): bool => $r->message === 'Email di avviso sync non inviata',
        ));

        $alerts->feedFinished($this->log('2026-12-15 08:00:00', 'ok'), 'ok', null);
        self::assertSame(0, $sent(), 'ok dopo nulla: niente email');

        $alerts->feedFinished($this->log('2026-12-15 10:00:00', 'error'), 'error', 'boom');
        self::assertSame(1, $sent(), 'primo fallimento');

        $this->log('2026-12-15 10:30:00', 'ok', 'reprice');
        $alerts->feedFinished($this->log('2026-12-15 12:00:00', 'error'), 'error', 'boom');
        self::assertSame(1, $sent(), 'fallimenti successivi (anche dopo un reprice): nessuna nuova email');

        $alerts->feedFinished($this->log('2026-12-15 14:00:00', 'ok'), 'ok', null);
        self::assertSame(2, $sent(), 'ripristino');

        $off = new SyncAlertMailer(new SyncLogRepository($this->pdo), new SmtpMailer($config),
            new Config(['SYNC_ALERT_EMAIL' => 'off']), new Logger('test', [$handler]));
        $off->feedFinished($this->log('2026-12-15 16:00:00', 'error'), 'error', 'boom');
        self::assertSame(2, $sent(), 'SYNC_ALERT_EMAIL=off');
    }
}
