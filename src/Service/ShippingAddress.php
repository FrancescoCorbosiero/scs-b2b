<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Indirizzo di spedizione da mostrare all'admin (/admin/clienti e dettaglio
 * richiesta): un solo formato, pronto anche da copiare sull'etichetta.
 */
final class ShippingAddress
{
    /**
     * Cliente: vale l'indirizzo del profilo; se non è completo si usa quello
     * dell'ultima richiesta d'ordine (source = 'order'), se c'è.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed>|null $lastOrder ultima richiesta con un indirizzo
     * @return array{source: string, order_id: int|null, complete: bool, name: string, company: string,
     *   street: string, zip: string, city: string, country: string, phone: string}
     */
    public static function forCustomer(array $user, ?array $lastOrder = null): array
    {
        $profile = self::build('profile', $user, [
            'name' => 'name', 'company' => 'company', 'street' => 'address_street', 'zip' => 'address_zip',
            'city' => 'address_city', 'country' => 'country_code', 'phone' => 'phone',
        ]);
        if ($profile['complete'] || $lastOrder === null) {
            return $profile;
        }
        $order = self::fromOrder($lastOrder);
        if (!$order['complete']) {
            return $profile;
        }

        return ['source' => 'order', 'order_id' => (int) ($lastOrder['id'] ?? 0)] + $order;
    }

    /**
     * Richiesta d'ordine: il destinatario finale se il rivenditore ha chiesto
     * la consegna al suo cliente, altrimenti il rivenditore stesso.
     *
     * @param array<string, mixed> $order
     * @return array{source: string, order_id: int|null, complete: bool, name: string, company: string,
     *   street: string, zip: string, city: string, country: string, phone: string}
     */
    public static function forOrder(array $order): array
    {
        if (($order['ship_to'] ?? 'reseller') !== 'customer') {
            return self::fromOrder($order);
        }

        return self::build('recipient', $order, [
            'name' => 'recipient_name', 'street' => 'recipient_street', 'zip' => 'recipient_zip',
            'city' => 'recipient_city', 'country' => 'recipient_country', 'phone' => 'recipient_phone',
        ]);
    }

    /**
     * @param array<string, mixed> $order
     * @return array{source: string, order_id: int|null, complete: bool, name: string, company: string,
     *   street: string, zip: string, city: string, country: string, phone: string}
     */
    private static function fromOrder(array $order): array
    {
        return self::build('reseller', $order, [
            'name' => 'customer_name', 'company' => 'company', 'street' => 'address_street', 'zip' => 'address_zip',
            'city' => 'address_city', 'country' => 'country_code', 'phone' => 'phone',
        ]);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, string> $columns campo => colonna di $row
     * @return array{source: string, order_id: int|null, complete: bool, name: string, company: string,
     *   street: string, zip: string, city: string, country: string, phone: string}
     */
    private static function build(string $source, array $row, array $columns): array
    {
        $get = static fn (string $field): string => isset($columns[$field])
            ? trim((string) ($row[$columns[$field]] ?? '')) : '';
        $street = $get('street');
        $zip = $get('zip');
        $city = $get('city');

        return [
            'source' => $source,
            'order_id' => null,
            'complete' => $street !== '' && $zip !== '' && $city !== '',
            'name' => $get('name'),
            'company' => $get('company'),
            'street' => $street,
            'zip' => $zip,
            'city' => $city,
            'country' => strtoupper($get('country')) ?: 'IT',
            'phone' => $get('phone'),
        ];
    }
}
