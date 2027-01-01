-- 0093 - find a ticket's machine-check item by the ticket (OP-98 F): inc/kpi.php wcc_kpi_sql_machine_check() asks this per ticket.

ALTER TABLE `inventory_check_items` ADD INDEX IF NOT EXISTS `idx_invc_item_ticket` (`ticket_id`);
