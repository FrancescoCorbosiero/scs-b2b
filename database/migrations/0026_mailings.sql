-- Email libere da /admin/email (docs/14-email-libere.md).
--  - Stanno nelle tabelle della newsletter (kind = 'free'): stessa coda, stesso
--    cron. subject_it/body_it = oggetto e HTML, params = opzioni e destinatari.
--  - MEDIUMTEXT: un'email HTML completa o un elenco incollato superano i 64 KB.
--  - name: nome del destinatario, che può non essere un cliente registrato.

ALTER TABLE newsletter_campaigns
    MODIFY COLUMN body_it MEDIUMTEXT NOT NULL,
    MODIFY COLUMN params MEDIUMTEXT NULL;
ALTER TABLE newsletter_sends ADD COLUMN name VARCHAR(190) NULL AFTER email;

-- Liste salvate di indirizzi. consent_note: come è stato raccolto il consenso
-- di chi non è cliente (serve solo per le email promozionali).
CREATE TABLE IF NOT EXISTS mailing_lists (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    consent_note VARCHAR(500) NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS mailing_list_members (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    list_id INT UNSIGNED NOT NULL,
    email VARCHAR(255) NOT NULL,
    name VARCHAR(190) NULL,
    UNIQUE KEY uq_mailing_list_members (list_id, email),
    CONSTRAINT fk_mailing_list_members_list FOREIGN KEY (list_id) REFERENCES mailing_lists (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chi non è cliente e ha ricevuto un'email promozionale: consenso dichiarato e
-- disiscrizione. Resta anche se la lista viene eliminata, così il "no" vale sempre.
CREATE TABLE IF NOT EXISTS mailing_contacts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    token CHAR(32) NOT NULL,
    consent_note VARCHAR(500) NULL,
    consent_at DATETIME NULL,
    opted_out_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_mailing_contacts_email (email),
    UNIQUE KEY uq_mailing_contacts_token (token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
