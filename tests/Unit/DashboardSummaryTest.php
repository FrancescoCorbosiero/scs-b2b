<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\OrderRequestRepository;
use App\Tests\Support\TestDb;
use PHPUnit\Framework\TestCase;

/** Numeri della dashboard admin «Da fare» (OrderRequestRepository::dashboardSummary). */
final class DashboardSummaryTest extends TestCase
{
    public function testSummaryCountsAndAmounts(): void
    {
        $pdo = TestDb::create();
        $repo = new OrderRequestRepository($pdo);

        $a = $repo->insert(self::order('100.00'));
        $b = $repo->insert(self::order('250.50'));
        $c = $repo->insert(self::order('40.00'));
        $d = $repo->insert(self::order('999.00'));
        $repo->markConfirmed($b, 'PF-2026-0001');
        $repo->markCancelled($d);
        $repo->markEmailSent($c, 'admin');
        $repo->markEmailSent($c, 'customer');
        // una conferma del mese scorso non conta nel mese
        $pdo->exec("UPDATE order_requests SET status = 'confirmed', confirmed_at = '2000-01-15 10:00:00' WHERE id = {$c}");
        $pdo->exec("UPDATE order_requests SET created_at = '2000-01-10 09:00:00' WHERE id = {$a}");

        $s = $repo->dashboardSummary(date('Y-m-01 00:00:00'));

        self::assertSame(1, $s['pending_count']);
        self::assertSame('100.00', $s['pending_amount']);
        self::assertSame('2000-01-10 09:00:00', $s['oldest_pending_at']);
        self::assertSame(1, $s['confirmed_count']);
        self::assertSame('250.50', $s['confirmed_amount']);
        self::assertSame(3, $s['requests_since']);
        // a e b senza email (c inviata, d annullata)
        self::assertSame(2, $s['emails_failed']);
    }

    public function testEmptyDatabase(): void
    {
        $s = (new OrderRequestRepository(TestDb::create()))->dashboardSummary(date('Y-m-01 00:00:00'));

        self::assertSame(0, $s['pending_count']);
        self::assertSame('0.00', $s['pending_amount']);
        self::assertNull($s['oldest_pending_at']);
        self::assertSame('0.00', $s['confirmed_amount']);
    }

    public function testPaginateSearchesNumberCustomerAndPeriod(): void
    {
        $pdo = TestDb::create();
        $repo = new OrderRequestRepository($pdo);
        $a = $repo->insert(['customer_name' => 'Anna Bianchi', 'company' => 'Kicks_100% SRL', 'email' => 'anna@kicks.it'] + self::order('10.00'));
        $b = $repo->insert(self::order('20.00'));
        $repo->markConfirmed($b, 'PF-2026-0042');
        $pdo->exec("UPDATE order_requests SET created_at = '2000-01-10 09:00:00' WHERE id = {$a}");

        $ids = static fn (array $r): array => array_map(static fn (array $o): int => (int) $o['id'], $r['items']);

        self::assertSame([$a], $ids($repo->paginate(1, 20, null, 'bianchi')));
        self::assertSame([$a], $ids($repo->paginate(1, 20, null, 'KICKS')));
        self::assertSame([$a], $ids($repo->paginate(1, 20, null, '_100%')));
        self::assertSame([], $ids($repo->paginate(1, 20, null, 'x_100')));
        self::assertSame([$b], $ids($repo->paginate(1, 20, null, 'pf-2026-0042')));
        self::assertSame([$b], $ids($repo->paginate(1, 20, null, '#' . $b)));
        self::assertSame([$b], $ids($repo->paginate(1, 20, null, null, date('Y-m-01 00:00:00'))));
        self::assertSame([$b], $ids($repo->paginate(1, 20, 'confirmed', 'rossi')));
        self::assertSame(0, $repo->paginate(1, 20, 'pending', 'rossi')['total']);
    }

    /** @return array<string, mixed> */
    private static function order(string $amount): array
    {
        return [
            'customer_name' => 'Mario Rossi', 'company' => 'Rossi SRL', 'email' => 'mario@example.it',
            'phone' => '+39 333 0000000', 'address_street' => 'Via Roma 1', 'address_city' => 'Milano',
            'address_zip' => '20100', 'notes' => null, 'locale' => 'it', 'country_code' => 'IT',
            'vat_number' => 'IT01234567890', 'vat_scheme' => 'domestic', 'vat_rate' => '22.00',
            'vat_amount' => '0.00', 'total_gross' => $amount, 'total_items' => 1, 'total_amount' => $amount,
            'cart_snapshot' => '[]', 'ip_address' => '127.0.0.1', 'user_agent' => null,
        ];
    }
}
