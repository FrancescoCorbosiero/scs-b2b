-- Stato del sync visibile in dashboard (12/2026). Il sync del feed si era
-- fermato per ore senza che nessuno se ne accorgesse, e il catalogo di
-- ignaziodalto mostrava il listino vecchio.
--
-- 1. sync_logs.kind: download del feed o solo reprice. Prima un reprice da
--    /admin/margini scriveva un «ok» che nascondeva un feed fermo e spostava
--    in avanti il synced_at dell'API catalogo.
-- 2. api_clients: una riga per sito collegato, aggiornata a ogni chiamata
--    dell'API catalogo (docs/10): quando ha letto il listino l'ultima volta.

ALTER TABLE sync_logs ADD COLUMN kind ENUM('feed','reprice') NOT NULL DEFAULT 'feed' AFTER id;
UPDATE sync_logs SET kind = 'reprice' WHERE message LIKE 'Reprice%';

CREATE TABLE IF NOT EXISTS api_clients (
    name VARCHAR(32) NOT NULL PRIMARY KEY,
    last_request_at DATETIME NULL,
    last_status SMALLINT NULL,
    last_ok_at DATETIME NULL,
    last_unauthorized_at DATETIME NULL,
    ok_requests INT UNSIGNED NOT NULL DEFAULT 0,
    full_responses INT UNSIGNED NOT NULL DEFAULT 0,
    last_user_agent VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
