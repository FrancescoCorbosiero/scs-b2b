<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\SizeCategory;
use PDO;

/**
 * Database SQLite in-memory con lo stesso schema logico di MySQL,
 * per testare i repository senza un server MySQL.
 */
final class TestDb
{
    public static function create(): PDO
    {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $pdo->exec('CREATE TABLE products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sku TEXT NOT NULL UNIQUE,
            source TEXT NOT NULL DEFAULT "feed",
            name TEXT NOT NULL,
            brand TEXT NOT NULL DEFAULT "",
            size_mapper TEXT NULL,
            size_category TEXT NOT NULL DEFAULT "adult",
            image_url TEXT NULL,
            is_recommended INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            total_quantity INTEGER NOT NULL DEFAULT 0,
            min_price NUMERIC NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            last_seen_at TEXT NULL
        )');

        $pdo->exec('CREATE TABLE product_sizes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            product_id INTEGER NOT NULL REFERENCES products (id) ON DELETE CASCADE,
            size_eu TEXT NOT NULL,
            size_us TEXT NULL,
            barcode TEXT NULL,
            quantity INTEGER NOT NULL DEFAULT 0,
            offer_price NUMERIC NOT NULL,
            price NUMERIC NOT NULL DEFAULT 0,
            supplier_size_id INTEGER NULL,
            UNIQUE (product_id, size_eu)
        )');

        // magazzino: inventario locale, indipendente da products (docs/06)
        $pdo->exec('CREATE TABLE warehouse_products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sku TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            brand TEXT NOT NULL DEFAULT "",
            size_category TEXT NOT NULL DEFAULT "adult",
            image_url TEXT NULL,
            location TEXT NOT NULL DEFAULT "",
            notes TEXT NOT NULL DEFAULT "",
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');
        $pdo->exec('CREATE TABLE warehouse_sizes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            product_id INTEGER NOT NULL REFERENCES warehouse_products (id) ON DELETE CASCADE,
            size_eu TEXT NOT NULL,
            size_us TEXT NOT NULL DEFAULT "",
            barcode TEXT NOT NULL DEFAULT "",
            quantity INTEGER NOT NULL DEFAULT 0,
            cost NUMERIC NULL,
            price NUMERIC NULL,
            UNIQUE (product_id, size_eu)
        )');
        $pdo->exec('CREATE TABLE warehouse_movements (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            product_id INTEGER NULL REFERENCES warehouse_products (id) ON DELETE SET NULL,
            sku TEXT NOT NULL,
            name TEXT NOT NULL,
            size_eu TEXT NOT NULL,
            delta INTEGER NOT NULL,
            quantity_after INTEGER NOT NULL,
            source TEXT NOT NULL,
            created_at TEXT NOT NULL
        )');

        // la tiene bin/migrate.php
        $pdo->exec('CREATE TABLE migrations (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            filename TEXT NOT NULL UNIQUE,
            applied_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT NOT NULL UNIQUE,
            password_hash TEXT NULL,
            name TEXT NOT NULL,
            company TEXT NULL,
            phone TEXT NULL,
            vat_number TEXT NULL,
            address_street TEXT NULL,
            address_city TEXT NULL,
            address_zip TEXT NULL,
            country_code TEXT NOT NULL DEFAULT "IT",
            locale TEXT NOT NULL DEFAULT "it",
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            last_login_at TEXT NULL,
            discount_percent NUMERIC NOT NULL DEFAULT 0,
            newsletter_opt_in INTEGER NOT NULL DEFAULT 0,
            newsletter_opt_in_at TEXT NULL,
            newsletter_opt_in_source TEXT NULL,
            newsletter_opt_in_note TEXT NULL,
            newsletter_opt_out_at TEXT NULL,
            newsletter_invited_at TEXT NULL,
            newsletter_token TEXT NULL UNIQUE
        )');

        $pdo->exec('CREATE TABLE user_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL REFERENCES users (id) ON DELETE CASCADE,
            token_hash TEXT NOT NULL UNIQUE,
            purpose TEXT NOT NULL,
            expires_at TEXT NOT NULL,
            used_at TEXT NULL,
            created_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE order_requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NULL,
            created_at TEXT NOT NULL,
            customer_name TEXT NOT NULL,
            company TEXT NULL,
            email TEXT NOT NULL,
            phone TEXT NOT NULL,
            address_street TEXT NULL,
            address_city TEXT NULL,
            address_zip TEXT NULL,
            notes TEXT NULL,
            status TEXT NOT NULL DEFAULT "pending",
            confirmed_at TEXT NULL,
            cancelled_at TEXT NULL,
            plan TEXT NULL,
            locale TEXT NOT NULL DEFAULT "it",
            country_code TEXT NOT NULL DEFAULT "IT",
            vat_number TEXT NULL,
            vat_scheme TEXT NOT NULL DEFAULT "domestic",
            vat_rate NUMERIC NOT NULL DEFAULT 0,
            vat_amount NUMERIC NOT NULL DEFAULT 0,
            total_gross NUMERIC NOT NULL DEFAULT 0,
            receipt_number TEXT NULL,
            total_items INTEGER NOT NULL,
            total_amount NUMERIC NOT NULL,
            discount_type TEXT NOT NULL DEFAULT "none",
            discount_value NUMERIC NOT NULL DEFAULT 0,
            discount_amount NUMERIC NOT NULL DEFAULT 0,
            discount_label TEXT NULL,
            shipping_amount NUMERIC NOT NULL DEFAULT 0,
            cart_snapshot TEXT NOT NULL,
            email_admin_sent INTEGER NOT NULL DEFAULT 0,
            email_customer_sent INTEGER NOT NULL DEFAULT 0,
            ship_to TEXT NOT NULL DEFAULT "reseller",
            recipient_name TEXT NULL,
            recipient_street TEXT NULL,
            recipient_city TEXT NULL,
            recipient_zip TEXT NULL,
            recipient_country TEXT NULL,
            recipient_phone TEXT NULL,
            client_provides_label INTEGER NOT NULL DEFAULT 0,
            ip_address TEXT NOT NULL,
            user_agent TEXT NULL,
            terms_version TEXT NULL
        )');

        $pdo->exec('CREATE TABLE account_requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            created_at TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT "pending",
            reviewed_at TEXT NULL,
            user_id INTEGER NULL,
            company TEXT NOT NULL,
            vat_number TEXT NULL,
            name TEXT NOT NULL,
            email TEXT NOT NULL,
            phone TEXT NOT NULL,
            address_street TEXT NOT NULL,
            address_city TEXT NOT NULL,
            address_zip TEXT NOT NULL,
            country_code TEXT NOT NULL DEFAULT "IT",
            locale TEXT NOT NULL DEFAULT "it",
            notes TEXT NULL,
            ip_address TEXT NOT NULL,
            user_agent TEXT NULL,
            newsletter_opt_in INTEGER NOT NULL DEFAULT 0
        )');

        $pdo->exec('CREATE TABLE sync_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind TEXT NOT NULL DEFAULT "feed",
            started_at TEXT NOT NULL,
            finished_at TEXT NULL,
            status TEXT NOT NULL,
            rows_read INTEGER NOT NULL DEFAULT 0,
            products_created INTEGER NOT NULL DEFAULT 0,
            products_updated INTEGER NOT NULL DEFAULT 0,
            products_deactivated INTEGER NOT NULL DEFAULT 0,
            message TEXT NULL
        )');

        $pdo->exec('CREATE TABLE api_clients (
            name TEXT NOT NULL PRIMARY KEY,
            last_request_at TEXT NULL,
            last_status INTEGER NULL,
            last_ok_at TEXT NULL,
            last_unauthorized_at TEXT NULL,
            ok_requests INTEGER NOT NULL DEFAULT 0,
            full_responses INTEGER NOT NULL DEFAULT 0,
            last_user_agent TEXT NULL
        )');

        $pdo->exec('CREATE TABLE linked_sites (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            url TEXT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            token_hint TEXT NOT NULL,
            previous_token_hash TEXT NULL,
            previous_valid_until TEXT NULL,
            status TEXT NOT NULL DEFAULT \'active\',
            from_env INTEGER NOT NULL DEFAULT 0,
            stale_minutes INTEGER NULL,
            alerts_enabled INTEGER NOT NULL DEFAULT 1,
            alert_email TEXT NULL,
            alert_state TEXT NOT NULL DEFAULT \'ok\',
            alert_sent_at TEXT NULL,
            last_request_at TEXT NULL,
            last_status INTEGER NULL,
            last_ok_at TEXT NULL,
            last_unauthorized_at TEXT NULL,
            ok_requests INTEGER NOT NULL DEFAULT 0,
            full_responses INTEGER NOT NULL DEFAULT 0,
            last_user_agent TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            rotated_at TEXT NULL
        )');

        $pdo->exec('CREATE TABLE login_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ip_address TEXT NOT NULL,
            scope TEXT NOT NULL,
            attempted_at TEXT NOT NULL,
            success INTEGER NOT NULL DEFAULT 0
        )');

        $pdo->exec('CREATE TABLE dropship_orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_request_id INTEGER NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            mode TEXT NOT NULL,
            api TEXT NOT NULL DEFAULT "dropship",
            status TEXT NOT NULL,
            vendor_order_id INTEGER NULL,
            dropship_package_id INTEGER NULL,
            total_price NUMERIC NULL,
            shipping_cost NUMERIC NULL,
            currency TEXT NOT NULL DEFAULT "EUR",
            payment_status TEXT NULL,
            is_paid INTEGER NULL,
            request_payload TEXT NOT NULL,
            lines_snapshot TEXT NULL,
            response_payload TEXT NULL,
            tracking_numbers TEXT NULL,
            details_payload TEXT NULL,
            label_uploaded_at TEXT NULL,
            label_file_name TEXT NULL
        )');

        $pdo->exec('CREATE TABLE margin_rules (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            priority INTEGER NOT NULL DEFAULT 100,
            match_type TEXT NOT NULL,
            match_value TEXT NOT NULL,
            margin_type TEXT NOT NULL,
            margin_value NUMERIC NOT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE price_floors (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            min_price NUMERIC NOT NULL,
            brand TEXT NOT NULL DEFAULT "",
            name_contains TEXT NOT NULL DEFAULT "",
            skus TEXT NOT NULL DEFAULT "",
            size_category TEXT NOT NULL DEFAULT "",
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE settings (
            setting_key TEXT PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE vat_rates (
            country_code TEXT PRIMARY KEY,
            vat_rate NUMERIC NOT NULL,
            is_eu INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 100,
            updated_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE receipt_counters (
            year INTEGER PRIMARY KEY,
            last_number INTEGER NOT NULL DEFAULT 0
        )');

        $pdo->exec('CREATE TABLE manual_receipts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            receipt_number TEXT NOT NULL UNIQUE,
            status TEXT NOT NULL DEFAULT "issued",
            user_id INTEGER NULL,
            locale TEXT NOT NULL DEFAULT "it",
            customer_name TEXT NOT NULL,
            company TEXT NULL,
            email TEXT NULL,
            phone TEXT NULL,
            address_street TEXT NULL,
            address_city TEXT NULL,
            address_zip TEXT NULL,
            country_code TEXT NOT NULL DEFAULT "IT",
            vat_number TEXT NOT NULL,
            vat_scheme TEXT NOT NULL,
            vat_rate NUMERIC NOT NULL DEFAULT 0,
            vat_amount NUMERIC NOT NULL DEFAULT 0,
            vat_reason TEXT NULL,
            lines_json TEXT NOT NULL,
            total_items INTEGER NOT NULL DEFAULT 0,
            total_amount NUMERIC NOT NULL DEFAULT 0,
            discount_type TEXT NOT NULL DEFAULT "none",
            discount_value NUMERIC NOT NULL DEFAULT 0,
            discount_amount NUMERIC NOT NULL DEFAULT 0,
            discount_label TEXT NULL,
            shipping_amount NUMERIC NOT NULL DEFAULT 0,
            total_gross NUMERIC NOT NULL DEFAULT 0,
            notes TEXT NULL,
            show_bank INTEGER NOT NULL DEFAULT 1,
            email_sent_at TEXT NULL,
            email_sent_to TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            cancelled_at TEXT NULL
        )');

        $pdo->exec('CREATE TABLE ddt_counters (
            year INTEGER PRIMARY KEY,
            last_number INTEGER NOT NULL DEFAULT 0
        )');

        $pdo->exec('CREATE TABLE transport_documents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            ddt_number TEXT NOT NULL UNIQUE,
            status TEXT NOT NULL DEFAULT "issued",
            manual_receipt_id INTEGER NULL REFERENCES manual_receipts (id),
            order_request_id INTEGER NULL REFERENCES order_requests (id),
            doc_date TEXT NOT NULL,
            reason TEXT NOT NULL DEFAULT "sale",
            reason_other TEXT NULL,
            transport_by TEXT NULL,
            carrier TEXT NULL,
            departure_place TEXT NULL,
            delivery_place TEXT NULL,
            departure_date TEXT NULL,
            departure_time TEXT NULL,
            packages INTEGER NULL,
            weight_kg TEXT NULL,
            appearance TEXT NULL,
            port TEXT NULL,
            notes TEXT NULL,
            email_sent_at TEXT NULL,
            email_sent_to TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            cancelled_at TEXT NULL
        )');

        $pdo->exec('CREATE TABLE newsletter_campaigns (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind TEXT NOT NULL DEFAULT "newsletter",
            template TEXT NOT NULL DEFAULT "personalizzato",
            params TEXT NULL,
            status TEXT NOT NULL DEFAULT "draft",
            subject_it TEXT NOT NULL,
            body_it TEXT NOT NULL,
            subject_en TEXT NULL,
            body_en TEXT NULL,
            product_skus TEXT NULL,
            button_label_it TEXT NULL,
            button_label_en TEXT NULL,
            button_url TEXT NULL,
            recipients_total INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            queued_at TEXT NULL,
            finished_at TEXT NULL
        )');

        $pdo->exec('CREATE TABLE newsletter_sends (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            campaign_id INTEGER NOT NULL REFERENCES newsletter_campaigns (id) ON DELETE CASCADE,
            user_id INTEGER NULL REFERENCES users (id) ON DELETE SET NULL,
            email TEXT NOT NULL,
            name TEXT NULL,
            locale TEXT NOT NULL DEFAULT "it",
            status TEXT NOT NULL DEFAULT "pending",
            error TEXT NULL,
            created_at TEXT NOT NULL,
            sent_at TEXT NULL,
            UNIQUE (campaign_id, user_id)
        )');

        $pdo->exec('CREATE TABLE mailing_lists (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            consent_note TEXT NULL,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE mailing_list_members (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            list_id INTEGER NOT NULL REFERENCES mailing_lists (id) ON DELETE CASCADE,
            email TEXT NOT NULL,
            name TEXT NULL,
            UNIQUE (list_id, email)
        )');

        $pdo->exec('CREATE TABLE mailing_contacts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT NOT NULL UNIQUE,
            token TEXT NOT NULL UNIQUE,
            consent_note TEXT NULL,
            consent_at TEXT NULL,
            opted_out_at TEXT NULL,
            created_at TEXT NOT NULL
        )');

        self::seedDefaults($pdo);

        return $pdo;
    }

    /** Margine di default e aliquote VAT minime (le stesse chiavi della migrazione 0003). */
    private static function seedDefaults(PDO $pdo): void
    {
        $now = date('Y-m-d H:i:s');
        $settings = $pdo->prepare('INSERT INTO settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?)');
        $settings->execute(['default_margin_type', 'percent', $now]);
        $settings->execute(['default_margin_value', '30', $now]);

        $rates = $pdo->prepare('INSERT INTO vat_rates (country_code, vat_rate, is_eu, sort_order, updated_at) VALUES (?, ?, ?, ?, ?)');
        foreach ([
            ['IT', '22.00', 1, 1], ['AT', '20.00', 1, 100], ['BE', '21.00', 1, 100], ['BG', '20.00', 1, 100],
            ['CY', '19.00', 1, 100], ['CZ', '21.00', 1, 100], ['DE', '19.00', 1, 100], ['DK', '25.00', 1, 100],
            ['EE', '24.00', 1, 100], ['ES', '21.00', 1, 100], ['FI', '25.50', 1, 100], ['FR', '20.00', 1, 100],
            ['GR', '24.00', 1, 100], ['HR', '25.00', 1, 100], ['HU', '27.00', 1, 100], ['IE', '23.00', 1, 100],
            ['LT', '21.00', 1, 100], ['LU', '17.00', 1, 100], ['LV', '21.00', 1, 100], ['MT', '18.00', 1, 100],
            ['NL', '21.00', 1, 100], ['PL', '23.00', 1, 100], ['PT', '23.00', 1, 100], ['RO', '21.00', 1, 100],
            ['SE', '25.00', 1, 100], ['SI', '22.00', 1, 100], ['SK', '23.00', 1, 100],
            ['GB', '20.00', 0, 200], ['CH', '8.10', 0, 200],
        ] as [$code, $rate, $isEu, $sort]) {
            $rates->execute([$code, $rate, $isEu, $sort, $now]);
        }
    }

    /**
     * Inserisce un prodotto con taglie (prezzo netto già calcolato). La
     * categoria di taglia, se non forzata, è quella che dedurrebbe il sync;
     * $source 'custom' = prodotto proprio importato da /admin.
     *
     * @param list<array{size_eu: string, size_us?: string, quantity: int,
     *   offer_price?: string, price?: string}> $sizes
     */
    public static function seedProduct(
        PDO $pdo,
        string $sku,
        string $name,
        string $brand,
        array $sizes,
        bool $recommended = false,
        ?string $sizeCategory = null,
        string $source = 'feed',
    ): int {
        $now = date('Y-m-d H:i:s');
        $total = 0;
        $minPrice = null;
        foreach ($sizes as $size) {
            $total += $size['quantity'];
            $price = (float) ($size['price'] ?? '100.00');
            $minPrice = $minPrice === null ? $price : min($minPrice, $price);
        }
        $category = $sizeCategory ?? SizeCategory::classify($name, null, array_column($sizes, 'size_eu'));
        $stmt = $pdo->prepare(
            'INSERT INTO products (sku, source, name, brand, size_category, is_recommended, is_active, total_quantity,
                min_price, created_at, updated_at, last_seen_at)
             VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$sku, $source, $name, $brand, $category, $recommended ? 1 : 0, $total, $minPrice, $now, $now, $now]);
        $productId = (int) $pdo->lastInsertId();

        $sizeStmt = $pdo->prepare(
            'INSERT INTO product_sizes (product_id, size_eu, size_us, barcode, quantity, offer_price, price)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($sizes as $size) {
            $sizeStmt->execute([
                $productId,
                $size['size_eu'],
                $size['size_us'] ?? '',
                'BC' . $size['size_eu'],
                $size['quantity'],
                $size['offer_price'] ?? '50.00',
                $size['price'] ?? '100.00',
            ]);
        }

        return $productId;
    }
}
