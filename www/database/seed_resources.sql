INSERT INTO resources (category_id, sort_order, name, is_standard_cabin)
SELECT rc.id, initial_resource.sort_order, initial_resource.name, initial_resource.is_standard_cabin
FROM (
    SELECT 'pitch' AS category_code, 0 AS sort_order, CONVERT(0x506C61747A20312053C3BC64 USING utf8mb4) AS name, 1 AS is_standard_cabin
    UNION ALL SELECT 'pitch', 1, 'Platz 1 Nord', 1
    UNION ALL SELECT 'pitch', 2, 'Platz 2', 1
    UNION ALL SELECT 'pitch', 3, 'Platz 3', 1
    UNION ALL SELECT 'pitch', 4, 'Platz 4 Ost (5vs5)', 1
    UNION ALL SELECT 'pitch', 5, 'Platz 4 West (7vs7)', 1
    UNION ALL SELECT 'pitch', 6, 'Platz 5', 1
    UNION ALL SELECT 'bus', 0, 'Vereinsbus', 1
    UNION ALL SELECT 'cabin', 0, 'Kabine 1', 1
    UNION ALL SELECT 'cabin', 1, 'Kabine 2', 1
    UNION ALL SELECT 'cabin', 2, 'Kabine 3', 1
    UNION ALL SELECT 'cabin', 3, 'Kabine 4', 1
    UNION ALL SELECT 'cabin', 4, 'Kabine 5', 1
    UNION ALL SELECT 'cabin', 5, 'Kabine 6', 1
    UNION ALL SELECT 'cabin', 6, 'SZ Kabine 1', 0
    UNION ALL SELECT 'cabin', 7, 'SZ Kabine 2', 0
    UNION ALL SELECT 'cabin', 8, 'SZ Kabine 3', 0
    UNION ALL SELECT 'cabin', 9, 'SZ Kabine 4', 0
    UNION ALL SELECT 'cabin', 10, 'SZ Kabine 5', 0
    UNION ALL SELECT 'cabin', 11, 'SZ Kabine 6', 0
) AS initial_resource
JOIN resource_categories rc ON rc.code = initial_resource.category_code
WHERE NOT EXISTS (SELECT 1 FROM resources)
ON DUPLICATE KEY UPDATE name = VALUES(name);
