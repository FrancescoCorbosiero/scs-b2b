-- Newsletter gestita dalla piattaforma (docs/11-newsletter.md).
--  - Solo clienti registrati che hanno dato il consenso (opt-in esplicito,
--    casella NON spuntata di default): al form "richiedi accesso" o dal
--    proprio account. Mai iscrizioni decise dall'admin.
--  - newsletter_token: segreto casuale per i link "disiscriviti"/"iscrivimi"
--    nelle email (valgono senza login). Si genera al primo invio.
--  - Mai prezzi nelle email (decisione del titolare 12/2026): i prodotti
--    citati portano alla vetrina/catalogo, dove i prezzi restano dietro login.

ALTER TABLE users ADD COLUMN newsletter_opt_in TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN newsletter_opt_in_at DATETIME NULL;
ALTER TABLE users ADD COLUMN newsletter_opt_out_at DATETIME NULL;
ALTER TABLE users ADD COLUMN newsletter_invited_at DATETIME NULL;
ALTER TABLE users ADD COLUMN newsletter_token CHAR(32) NULL;
ALTER TABLE users ADD UNIQUE KEY uq_users_newsletter_token (newsletter_token);

-- consenso dato al form pubblico: passa all'account all'approvazione
ALTER TABLE account_requests ADD COLUMN newsletter_opt_in TINYINT(1) NOT NULL DEFAULT 0;

-- Una newsletter (o l'invito una tantum a iscriversi, kind = 'invite').
-- Testo IT obbligatorio, EN facoltativo (vuoto = i clienti EN ricevono l'IT).
CREATE TABLE IF NOT EXISTS newsletter_campaigns (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind VARCHAR(16) NOT NULL DEFAULT 'newsletter',   -- newsletter | invite
    status VARCHAR(16) NOT NULL DEFAULT 'draft',      -- draft | sending | sent | cancelled
    subject_it VARCHAR(200) NOT NULL,
    body_it TEXT NOT NULL,
    subject_en VARCHAR(200) NULL,
    body_en TEXT NULL,
    product_skus TEXT NULL,                           -- SKU in evidenza, uno per riga
    button_label_it VARCHAR(60) NULL,
    button_label_en VARCHAR(60) NULL,
    button_url VARCHAR(500) NULL,
    recipients_total INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    queued_at DATETIME NULL,
    finished_at DATETIME NULL,
    KEY idx_newsletter_campaigns_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Coda di invio: una riga per destinatario, fotografata al momento di "Invia".
-- Il cron (bin/send-newsletter.php) le spedisce a blocchi.
CREATE TABLE IF NOT EXISTS newsletter_sends (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    campaign_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    email VARCHAR(255) NOT NULL,
    locale VARCHAR(5) NOT NULL DEFAULT 'it',
    status VARCHAR(16) NOT NULL DEFAULT 'pending',    -- pending | sending | sent | failed | skipped
    error VARCHAR(500) NULL,
    created_at DATETIME NOT NULL,
    sent_at DATETIME NULL,
    UNIQUE KEY uq_newsletter_sends_campaign_user (campaign_id, user_id),
    KEY idx_newsletter_sends_status (status, campaign_id),
    CONSTRAINT fk_newsletter_sends_campaign FOREIGN KEY (campaign_id) REFERENCES newsletter_campaigns (id) ON DELETE CASCADE,
    CONSTRAINT fk_newsletter_sends_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
