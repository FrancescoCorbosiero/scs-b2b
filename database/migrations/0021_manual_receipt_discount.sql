-- Pro-forma manuali: sconto a scelta dell'admin (12/2026, richiesta del
-- titolare).
--
-- discount_type: none | percent | amount. Lo sconto si applica al totale
-- MERCE (righe), prima dell'IVA: riduce l'imponibile come uno sconto in
-- fattura; la spedizione resta fuori.
--  - discount_value: il valore scritto dall'admin (10 = 10% oppure 10,00 €)
--  - discount_amount: lo sconto in euro calcolato e salvato (mai > merce)
--  - discount_label: descrizione facoltativa stampata accanto allo sconto
-- total_amount resta il totale delle righe PRIMA dello sconto; imponibile =
-- total_amount - discount_amount + shipping_amount.

ALTER TABLE manual_receipts
    ADD COLUMN discount_type VARCHAR(10) NOT NULL DEFAULT 'none' AFTER total_amount,
    ADD COLUMN discount_value DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER discount_type,
    ADD COLUMN discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER discount_value,
    ADD COLUMN discount_label VARCHAR(255) NULL AFTER discount_amount;
