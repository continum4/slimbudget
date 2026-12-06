ALTER TABLE category_groups
  ADD icon VARCHAR(20) NULL COMMENT 'Icon shown beside its name, a key of App\\Services\\Icons; NULL: none' AFTER kind;

-- Groups named as in the starter lists get the same icon; the rest are picked in the catalog
UPDATE category_groups SET icon = CASE name
  WHEN 'Vivienda' THEN 'house' WHEN 'Housing' THEN 'house'
  WHEN 'Comida' THEN 'cart' WHEN 'Food' THEN 'cart'
  WHEN 'Deuda' THEN 'card' WHEN 'Debt' THEN 'card'
  WHEN 'Servicios' THEN 'bolt' WHEN 'Utilities' THEN 'bolt'
  WHEN 'Transporte' THEN 'car' WHEN 'Transport' THEN 'car'
  WHEN 'Salud' THEN 'health' WHEN 'Health' THEN 'health'
  WHEN 'Suscripciones' THEN 'screen' WHEN 'Subscriptions' THEN 'screen'
  WHEN 'Personal' THEN 'shirt'
  WHEN 'Ocio' THEN 'ticket' WHEN 'Leisure' THEN 'ticket'
  WHEN 'Ahorro' THEN 'bank' WHEN 'Savings' THEN 'bank'
  WHEN 'Otros' THEN 'dots' WHEN 'Other' THEN 'dots'
END
WHERE icon IS NULL;
