-- 0075 - an order line keeps the name its part had when it was raised (DR-01, David 2026-10-22: "Copy name into order lines").
--
-- A part's name became editable (DR-01). Order lines already kept their price and currency, but their name was read
-- live from inventory_parts, so renaming "Bearing 6204" would have changed how last year's requisitions and printed
-- orders read. The line now stores it; existing lines are filled from today's names - what they showed until now.

ALTER TABLE po_items ADD COLUMN IF NOT EXISTS part_name VARCHAR(100) NULL AFTER part_id;

UPDATE po_items pi JOIN inventory_parts p ON p.part_id = pi.part_id
   SET pi.part_name = p.part_name
 WHERE pi.part_name IS NULL;
