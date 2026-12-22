-- Modelli grafici della newsletter (docs/11-newsletter.md).
--  - template: chiave di NewsletterTemplates; le campagne già scritte restano
--    'personalizzato' (testo libero), cioè identiche a prima.
--  - params: JSON coi parametri del modello (titolo IT/EN, date). Oggetto e
--    messaggio restano nelle colonne subject_*/body_*.

ALTER TABLE newsletter_campaigns
    ADD COLUMN template VARCHAR(32) NOT NULL DEFAULT 'personalizzato' AFTER kind,
    ADD COLUMN params TEXT NULL AFTER body_en;
