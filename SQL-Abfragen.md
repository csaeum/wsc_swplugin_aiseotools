-- Findet Hauptartikel mit Varianten, deren Canonical-Verhalten in der Standardsprache
-- NICHT explizit auf "active" oder "inactive" gesetzt ist (NULL, leer oder "inherit").
-- Rein lesend (SELECT) - ändert nichts an den Daten.

SELECT
LOWER(HEX(p.id))                                                          AS hauptartikel_id,
p.product_number                                                          AS artikelnummer,
pt.name                                                                   AS name,
COALESCE(
JSON_UNQUOTE(JSON_EXTRACT(pt.custom_fields, '$.wsc_ai_seo_canonical_behavior')),
'(nicht gesetzt)'
)                                                                          AS canonical_standardsprache,
p.child_count                                                             AS anzahl_varianten,
EXISTS (
SELECT 1
FROM product_translation other
WHERE other.product_id = p.id
AND other.product_version_id = p.version_id
AND other.language_id != UNHEX('2fbb5fe2e29a4d70aa5854ce7ce3e20b')
AND (
JSON_UNQUOTE(JSON_EXTRACT(other.custom_fields, '$.wsc_ai_seo_canonical_behavior')) IN ('active', 'inactive')
OR IFNULL(JSON_UNQUOTE(JSON_EXTRACT(other.custom_fields, '$.wsc_ai_seo_canonical_custom_url')), '') != ''
)
)                                                                          AS vermutlich_vergessen
FROM product p
LEFT JOIN product_translation pt
ON pt.product_id = p.id
AND pt.product_version_id = p.version_id
AND pt.language_id = UNHEX('2fbb5fe2e29a4d70aa5854ce7ce3e20b')
WHERE p.version_id = UNHEX('0fa91ce3e96a4bc2be4bd9ce752c3425')
AND p.parent_id IS NULL
AND p.child_count > 0
AND p.active = 1
AND (
pt.custom_fields IS NULL
OR JSON_EXTRACT(pt.custom_fields, '$.wsc_ai_seo_canonical_behavior') IS NULL
OR JSON_UNQUOTE(JSON_EXTRACT(pt.custom_fields, '$.wsc_ai_seo_canonical_behavior')) = 'inherit'
)
ORDER BY vermutlich_vergessen DESC, p.auto_increment;



----


SELECT
LOWER(HEX(l.id)) AS language_id,
l.name,
LOWER(HEX(l.parent_id)) AS parent_language_id,
IF(l.id = UNHEX('2fbb5fe2e29a4d70aa5854ce7ce3e20b'), 'JA', 'NEIN') AS ist_shopware_system_sprache
FROM language l
ORDER BY l.name;

Das zeigt uns alle Sprachen, deren Eltern-Beziehung (für das Kettensymbol) und vor allem: ob "Deutsch" wirklich die technische System-Sprache ist, auf die sich unser Plugin-Code aktuell verlässt.