-- 0079 - a partly received purchase order can be closed short (DR-07 A13, David 2026-10-22: "Allow with a reason",
-- storage "New line status + qty", budget "Charge what was received").
--
-- Until now the page let a fulfiller move a Partially Received order to Closed as a plain status - no reason, the
-- missing quantities nowhere, and the department budget never charged (it is charged on Fully Received only) - while
-- REST refused the same step. Both now go through wcc_po_close_short() (inc/procurement.php): a reason is required, each
-- line still owed records what never came here, and the budget is charged for what was received.
--
-- received_qty + not_received_qty never exceed what was ordered; existing rows have not_received_qty 0.

ALTER TABLE po_items
    MODIFY COLUMN status ENUM('Pending','Received','Backordered','Quarantined','Not Received') DEFAULT 'Pending',
    ADD COLUMN IF NOT EXISTS not_received_qty INT(11) NOT NULL DEFAULT 0 AFTER received_qty;

ALTER TABLE po_items
    ADD CONSTRAINT chk_po_items_qty CHECK (received_qty >= 0 AND not_received_qty >= 0 AND received_qty + not_received_qty <= ordered_qty);
