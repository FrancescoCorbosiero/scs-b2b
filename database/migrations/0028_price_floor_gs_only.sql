-- Il minimo di 82 EUR vale solo sui GS (titolare, 29/12/2026): se la prima
-- versione (GS + PS) era già stata salvata da /admin/margini si toglie PS.
-- Senza righe salvate vale già SettingsRepository::FACTORY_PRICE_FLOOR.
-- I prezzi si riallineano col sync che chiude il deploy.

UPDATE settings SET setting_value = 'gs', updated_at = NOW()
WHERE setting_key = 'floor_categories' AND setting_value = 'gs,ps';
