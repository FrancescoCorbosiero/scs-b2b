-- DDT anche dalle richieste d'ordine e invio separato (docs/06 § /admin/ddt,
-- richieste del titolare del 29/12/2026).
--  - Un DDT appartiene a una pro-forma manuale OPPURE a una richiesta d'ordine:
--    è valorizzata una sola delle due colonne (TransportDocumentRepository).
--  - email_sent_*: ultimo invio al cliente, da solo o allegato alla pro-forma o
--    alla conferma dell'ordine. I DDT già partiti con la pro-forma restano senza
--    data: prima non si registrava.

ALTER TABLE transport_documents MODIFY COLUMN manual_receipt_id INT UNSIGNED NULL;
ALTER TABLE transport_documents ADD COLUMN order_request_id INT UNSIGNED NULL AFTER manual_receipt_id;
ALTER TABLE transport_documents ADD COLUMN email_sent_at DATETIME NULL AFTER notes;
ALTER TABLE transport_documents ADD COLUMN email_sent_to VARCHAR(255) NULL AFTER email_sent_at;
ALTER TABLE transport_documents ADD KEY idx_transport_documents_order (order_request_id);
ALTER TABLE transport_documents ADD CONSTRAINT fk_transport_documents_order FOREIGN KEY (order_request_id) REFERENCES order_requests (id);
