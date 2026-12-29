-- Sconti flessibili (12/2026, richiesta del titolare; docs/04 § Sconti).
--
-- order_requests: sconto sul totale merce, stessi campi e significati delle
-- pro-forma manuali (0021): total_amount resta il totale delle righe PRIMA
-- dello sconto; imponibile = total_amount - discount_amount + shipping_amount.
-- Gli sconti di riga stanno nel cart_snapshot (list_price, discount_type,
-- discount_value; unit_price è già scontato), come in manual_receipts.lines_json.
ALTER TABLE order_requests
    ADD COLUMN discount_type VARCHAR(10) NOT NULL DEFAULT 'none' AFTER total_amount,
    ADD COLUMN discount_value DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER discount_type,
    ADD COLUMN discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0 AFTER discount_value,
    ADD COLUMN discount_label VARCHAR(255) NULL AFTER discount_amount;

-- users: sconto fisso del cliente (percentuale), applicato da solo alle sue
-- nuove richieste d'ordine e proposto nelle pro-forma manuali.
ALTER TABLE users
    ADD COLUMN discount_percent DECIMAL(5,2) NOT NULL DEFAULT 0;
