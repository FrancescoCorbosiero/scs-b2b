-- Newsletter: da dove viene il consenso (docs/11-newsletter.md § Consenso).
--  - source: signup (casella del form), account (casella in /account),
--    link (bottone "Sì" dell'invito), admin (consenso raccolto fuori dal sito
--    e dichiarato dal titolare). NULL = iscrizione precedente a questa colonna.
--  - note: solo per admin, come è stato raccolto il consenso. In quel caso
--    newsletter_opt_in_at è la data della dichiarazione, non del consenso.

ALTER TABLE users ADD COLUMN newsletter_opt_in_source VARCHAR(16) NULL AFTER newsletter_opt_in_at;
ALTER TABLE users ADD COLUMN newsletter_opt_in_note VARCHAR(500) NULL AFTER newsletter_opt_in_source;
