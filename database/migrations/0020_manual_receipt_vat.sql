-- Pro-forma manuali: IVA impostata a mano dall'admin (12/2026, richiesta del
-- titolare: "massima flessibilità" sul campo IVA).
--
-- Nel form di /admin/proforma il "Regime IVA" può essere:
--  - automatico  → come prima: schema da paese + P.IVA (VatService);
--  - 0%          → nessuna IVA (non imponibile, esente, dichiarazione
--                  d'intento, ... a giudizio del titolare);
--  - personalizzata → aliquota libera da 0 a 100%.
-- Le due scelte manuali si salvano con vat_scheme = 'manual' e l'aliquota in
-- vat_rate; vat_reason è la motivazione facoltativa, stampata sulla
-- pro-forma al posto della nota IVA standard. Le richieste d'ordine dei
-- clienti restano sempre automatiche.

ALTER TABLE manual_receipts ADD COLUMN vat_reason VARCHAR(500) NULL AFTER vat_amount;
