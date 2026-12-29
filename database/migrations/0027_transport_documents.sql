-- DDT, documenti di trasporto allegati alle pro-forma manuali (docs/06 §
-- /admin/ddt, richiesta del titolare del 12/2026).
--  - Serie propria DDT-<anno>-<NNNN> (ddt_counters), distinta dalla serie PF:
--    il numero si assegna alla creazione e non cambia più.
--  - Destinatario e merce NON sono copiati qui: si leggono dalla pro-forma, così
--    i due documenti allegati alla stessa email non possono divergere.
--  - Un solo DDT emesso per pro-forma: per rifarlo si annulla il precedente,
--    che conserva il numero (mai cancellato).
--  - I campi del trasporto lasciati vuoti si stampano come righe da compilare a
--    penna, come sul modulo cartaceo.

CREATE TABLE IF NOT EXISTS ddt_counters (
    year SMALLINT UNSIGNED NOT NULL PRIMARY KEY,
    last_number INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS transport_documents (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ddt_number VARCHAR(20) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'issued',       -- issued | cancelled
    manual_receipt_id INT UNSIGNED NOT NULL,
    doc_date DATE NOT NULL,
    reason VARCHAR(20) NOT NULL DEFAULT 'sale',         -- return | consignment | sale
    transport_by VARCHAR(16) NULL,                      -- sender | recipient | carrier
    carrier VARCHAR(255) NULL,
    departure_place VARCHAR(255) NULL,                  -- NULL = sede del mittente
    delivery_place VARCHAR(255) NULL,                   -- NULL = indirizzo del cliente
    departure_date DATE NULL,
    departure_time VARCHAR(5) NULL,                     -- HH:MM
    notes VARCHAR(500) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    cancelled_at DATETIME NULL,
    UNIQUE KEY uq_transport_documents_number (ddt_number),
    KEY idx_transport_documents_receipt (manual_receipt_id),
    CONSTRAINT fk_transport_documents_receipt FOREIGN KEY (manual_receipt_id) REFERENCES manual_receipts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
