-- Siti collegati all'API catalogo (docs/10), un token per sito (12/2026).
--
-- Prima c'era un solo token, CATALOG_API_TOKEN nel .env, condiviso da tutti
-- i siti collegati: per cambiarlo bisognava toccare due .env insieme e non si
-- poteva spegnere un sito senza spegnerli tutti. Ora ogni sito ha il suo
-- token, creato e ruotato da /admin/integrazioni.
--
-- - Del token si salva solo l'hash SHA-256 (token_hash) e le ultime 4 cifre
--   (token_hint) per riconoscerlo: il token in chiaro si mostra una volta sola.
-- - Rotazione con sovrapposizione: il token precedente resta valido fino a
--   previous_valid_until, così il sito si aggiorna senza buchi.
-- - CATALOG_API_TOKEN del .env si importa da solo come primo sito
--   (from_env = 1) alla prima chiamata o alla prima apertura della pagina:
--   per ignaziodalto non cambia nulla.
-- - Le statistiche di lettura (prima in api_clients) stanno sulla riga del
--   sito; api_clients resta per le chiamate con token sconosciuto.
-- - alert_state: ultimo stato notificato via email (ok/error), per mandare
--   un'email solo quando cambia.

CREATE TABLE IF NOT EXISTS linked_sites (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    url VARCHAR(255) NULL,
    token_hash CHAR(64) NOT NULL,
    token_hint VARCHAR(8) NOT NULL,
    previous_token_hash CHAR(64) NULL,
    previous_valid_until DATETIME NULL,
    status ENUM('active','suspended') NOT NULL DEFAULT 'active',
    from_env TINYINT(1) NOT NULL DEFAULT 0,
    stale_minutes SMALLINT UNSIGNED NULL,
    alerts_enabled TINYINT(1) NOT NULL DEFAULT 1,
    alert_email VARCHAR(255) NULL,
    alert_state ENUM('ok','error') NOT NULL DEFAULT 'ok',
    alert_sent_at DATETIME NULL,
    last_request_at DATETIME NULL,
    last_status SMALLINT NULL,
    last_ok_at DATETIME NULL,
    last_unauthorized_at DATETIME NULL,
    ok_requests INT UNSIGNED NOT NULL DEFAULT 0,
    full_responses INT UNSIGNED NOT NULL DEFAULT 0,
    last_user_agent VARCHAR(255) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    rotated_at DATETIME NULL,
    UNIQUE KEY uq_linked_sites_token (token_hash),
    KEY idx_linked_sites_previous (previous_token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
