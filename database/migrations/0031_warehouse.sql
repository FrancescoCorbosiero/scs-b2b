-- Magazzino (docs/06 § /admin/magazzino): inventario locale delle sneakers che
-- il titolare ha fisicamente in sede. Sezione indipendente: nessuna colonna di
-- `products` cambia e niente qui dentro raggiunge catalogo, vetrina, ordini o
-- API dei siti collegati. Lo stesso SKU può esistere anche nel feed.
--  - quantity è con segno (INT, non UNSIGNED): lo scarico sotto zero lo ferma
--    l'applicazione, un UNSIGNED darebbe un errore SQL nel confronto;
--  - cost e price sono facoltativi (NULL = non indicato), per taglia;
--  - i movimenti hanno lo snapshot di SKU, nome e taglia: restano leggibili
--    anche dopo l'eliminazione dell'articolo.

CREATE TABLE warehouse_products (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    sku VARCHAR(64) NOT NULL,
    name VARCHAR(255) NOT NULL,
    brand VARCHAR(128) NOT NULL DEFAULT '',
    size_category ENUM('adult','gs','ps') NOT NULL DEFAULT 'adult',
    image_url VARCHAR(512) NULL,
    location VARCHAR(64) NOT NULL DEFAULT '',
    notes VARCHAR(500) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_warehouse_products_sku (sku),
    INDEX idx_warehouse_products_brand (brand)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE warehouse_sizes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id INT UNSIGNED NOT NULL,
    size_eu VARCHAR(32) NOT NULL,
    size_us VARCHAR(32) NOT NULL DEFAULT '',
    barcode VARCHAR(32) NOT NULL DEFAULT '',
    quantity INT NOT NULL DEFAULT 0,
    cost DECIMAL(10,2) NULL,
    price DECIMAL(10,2) NULL,
    UNIQUE KEY uq_warehouse_sizes (product_id, size_eu),
    INDEX idx_warehouse_sizes_barcode (barcode),
    CONSTRAINT fk_warehouse_sizes_product FOREIGN KEY (product_id) REFERENCES warehouse_products (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE warehouse_movements (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    product_id INT UNSIGNED NULL,
    sku VARCHAR(64) NOT NULL,
    name VARCHAR(255) NOT NULL,
    size_eu VARCHAR(32) NOT NULL,
    delta INT NOT NULL,
    quantity_after INT NOT NULL,
    source ENUM('quick','form','import','delete') NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_warehouse_movements_product (product_id, id),
    CONSTRAINT fk_warehouse_movements_product FOREIGN KEY (product_id) REFERENCES warehouse_products (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
