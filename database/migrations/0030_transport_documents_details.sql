-- DDT più completo (docs/06 § /admin/ddt, richiesta del titolare del 30/12/2026).
--  - reason_other: la causale scritta a mano quando reason = 'other' (deposito,
--    comodato, riparazione, omaggio…): serve per i trasporti che non sono vendite.
--  - packages, weight_kg, appearance, port: colli, peso, aspetto esteriore dei
--    beni e porto. Facoltativi: vuoti si stampano come righe da compilare a penna.

ALTER TABLE transport_documents ADD COLUMN reason_other VARCHAR(120) NULL AFTER reason;
ALTER TABLE transport_documents ADD COLUMN packages SMALLINT UNSIGNED NULL AFTER departure_time;
ALTER TABLE transport_documents ADD COLUMN weight_kg DECIMAL(8,2) NULL AFTER packages;
ALTER TABLE transport_documents ADD COLUMN appearance VARCHAR(60) NULL AFTER weight_kg;
ALTER TABLE transport_documents ADD COLUMN port VARCHAR(16) NULL AFTER appearance;
