-- Taglie più lunghe dal feed GoldenSneakers (12/2026): il sync falliva con
-- "campo size_eu oltre 10 caratteri" su etichette come "36 2/3 - 37 1/3"
-- o con suffissi di genere/regione. 10 caratteri erano un limite nostro, non
-- del fornitore: si porta size_eu/size_us a 32 (resta nell'indice unico
-- product_id + size_eu senza problemi di lunghezza della chiave).

ALTER TABLE product_sizes MODIFY size_eu VARCHAR(32) NOT NULL;
ALTER TABLE product_sizes MODIFY size_us VARCHAR(32) NULL;
