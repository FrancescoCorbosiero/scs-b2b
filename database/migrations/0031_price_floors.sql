-- Prezzi minimi di listino a regole (docs/04): prezzo + condizioni su marca,
-- nome, SKU e categoria di taglia (vuota = non filtra; valgono tutte insieme).
-- Sostituisce le impostazioni floor_price/floor_categories.
--
-- Regola in vigore dal 31/12/2026 su indicazione del titolare: 82 EUR netti
-- solo sulle New Balance 9060 GS. Le altre GS tornano al prezzo normale.
-- I prezzi si riallineano col sync che chiude il deploy.

CREATE TABLE IF NOT EXISTS price_floors (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    min_price DECIMAL(10,2) NOT NULL,
    brand VARCHAR(128) NOT NULL DEFAULT '',
    name_contains VARCHAR(255) NOT NULL DEFAULT '',
    skus VARCHAR(255) NOT NULL DEFAULT '',
    size_category VARCHAR(16) NOT NULL DEFAULT '',
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO price_floors (min_price, brand, name_contains, size_category, is_active, created_at, updated_at)
VALUES (82.00, 'New Balance', '9060', 'gs', 1, NOW(), NOW());

DELETE FROM settings WHERE setting_key IN ('floor_price', 'floor_categories');
