-- Condizioni di vendita accettate alla richiesta d'ordine (docs/13-legal.md):
-- versione dei testi (LegalPages::VERSION); la data è quella della richiesta.
-- NULL = richieste inviate quando le condizioni non erano pubblicate.

ALTER TABLE order_requests ADD COLUMN terms_version VARCHAR(20) NULL;
