<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Repository\OrderRequestRepository;
use App\Service\ShippingAddress;
use App\Tests\Support\TestDb;
use PHPUnit\Framework\TestCase;

/** Indirizzo mostrato all'admin in /admin/clienti e nel dettaglio richiesta. */
final class ShippingAddressTest extends TestCase
{
    private const USER = [
        'name' => 'Anna Bianchi', 'company' => 'Bianchi Srl', 'phone' => '333', 'country_code' => 'IT',
        'address_street' => 'Via Roma 1', 'address_zip' => '35100', 'address_city' => 'Padova',
    ];

    private const ORDER = [
        'id' => 12, 'customer_name' => 'Anna Bianchi', 'company' => null, 'phone' => '444', 'country_code' => 'FR',
        'address_street' => 'Rue A 2', 'address_zip' => '75001', 'address_city' => 'Paris',
    ];

    public function testProfileAddressWins(): void
    {
        $ship = ShippingAddress::forCustomer(self::USER, self::ORDER);
        self::assertSame('profile', $ship['source']);
        self::assertTrue($ship['complete']);
        self::assertSame('Via Roma 1', $ship['street']);
    }

    public function testIncompleteProfileFallsBackToLastOrder(): void
    {
        $user = ['address_zip' => null] + self::USER;
        $ship = ShippingAddress::forCustomer($user, self::ORDER);
        self::assertSame('order', $ship['source']);
        self::assertSame(12, $ship['order_id']);
        self::assertSame('Paris', $ship['city']);

        $ship = ShippingAddress::forCustomer($user);
        self::assertSame('profile', $ship['source']);
        self::assertFalse($ship['complete']);
    }

    public function testOrderShipsToFinalCustomerWhenAsked(): void
    {
        self::assertSame('Rue A 2', ShippingAddress::forOrder(self::ORDER)['street']);

        $ship = ShippingAddress::forOrder([
            'ship_to' => 'customer', 'recipient_name' => 'Carlo Verdi', 'recipient_street' => 'Via Po 3',
            'recipient_zip' => '10100', 'recipient_city' => 'Torino', 'recipient_country' => 'IT', 'recipient_phone' => '555',
        ] + self::ORDER);
        self::assertSame('recipient', $ship['source']);
        self::assertSame(['Carlo Verdi', '', 'Via Po 3', '555'], [$ship['name'], $ship['company'], $ship['street'], $ship['phone']]);
    }

    public function testLastAddressByUserSkipsOrdersWithoutAddress(): void
    {
        $pdo = TestDb::create();
        $now = date('Y-m-d H:i:s');
        $user = $pdo->prepare('INSERT INTO users (email, name, created_at, updated_at) VALUES (?, ?, ?, ?)');
        $user->execute(['a@example.it', 'A', $now, $now]);
        $user->execute(['b@example.it', 'B', $now, $now]);
        $order = $pdo->prepare(
            'INSERT INTO order_requests (user_id, created_at, customer_name, email, phone, address_street, address_city, address_zip,
                total_items, total_amount, cart_snapshot, ip_address)
             VALUES (?, ?, "A", "a@example.it", "1", ?, ?, ?, 5, 100, "{}", "127.0.0.1")'
        );
        $order->execute([1, $now, 'Via Vecchia 1', 'Bari', '70100']);
        $order->execute([1, $now, 'Via Nuova 2', 'Lecce', '73100']);
        $order->execute([1, $now, null, null, null]);
        $order->execute([null, $now, 'Via Ospite 3', 'Roma', '00100']);

        $last = (new OrderRequestRepository($pdo))->lastAddressByUser();
        self::assertSame([1], array_keys($last));
        self::assertSame('Via Nuova 2', $last[1]['address_street']);
    }
}
