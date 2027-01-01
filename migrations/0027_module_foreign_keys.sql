-- 0027_module_foreign_keys.sql
--
-- E1: the merged modules had ZERO foreign keys. 21 ppr_* tables, 17 ppcl_s_* tables and
-- 3 of 5 dtms_* tables carried none, while the CMMS core had 26. Every relationship
-- between them was a varchar(64) string join with nothing enforcing it, so a delete
-- silently orphaned children instead of being refused.
--
-- WHY NOW. The finding was deferred as "a schema redesign with a data-cleaning phase".
-- Half of that reason expired with the clean slate: these families currently hold ppr 30
-- rows, ppcl 6 and dtms 2, so there is no data to clean and every candidate verified with
-- ZERO orphans. That window shuts the moment real production data is loaded, which is
-- exactly why this is worth doing today rather than after go-live.
--
-- ON DELETE IS CHOSEN PER RELATIONSHIP, NOT UNIFORMLY. This is a manufacturing quality
-- system, and a blanket CASCADE would let deleting a master record erase the history that
-- proves what was built:
--
--   RESTRICT  transactional or quality data pointing at MASTER data. You must not be able
--             to delete a shift, line, project or product that has production logged
--             against it - the database refuses instead of orphaning the history. This is
--             the default here and it is a deliberate behaviour change: deletes that used
--             to succeed and orphan rows will now fail with a clear constraint error.
--   CASCADE   a child collection that is meaningless without its parent - a shift's plan
--             and schedule rows, a webhook's delivery log, a document's review comments.
--   SET NULL  ppcl_s_processes.source_template_id only: a process copied from a template
--             must survive that template being deleted, it just stops citing it.
--
-- WHAT IS DELIBERATELY LEFT WITHOUT A FOREIGN KEY, because the omission matters as much as
-- the additions and should be reviewable rather than invisible:
--
--   ppr_audit_log.entity_id, ppcl_s_audit_log.entity_id, audit_log.entity_id
--       An audit trail has to outlive the thing it describes. A CASCADE here would let
--       deleting an entity erase the evidence that it ever existed, which is the opposite
--       of what an audit trail is for. They stay soft references.
--   ppcl_s_records.production_line_id
--       A completed quality record must survive the retirement of a production line. The
--       module's own health endpoint reports retention_years: 15.
--   ppcl_s_attachments.entity_id, ppr_attachments.entity_id
--       Polymorphic: entity_type decides which table entity_id points at, so no single
--       foreign key can express it.
--   ppcl_s_records.order_id, routing_step_id
--       External identifiers (ERP order, routing step). No parent table exists in this
--       schema to point at.
--   every cross-module column (ppr_* referencing ppcl_*, ppcl_s_sessions.user_id, ...)
--       These are the string-keyed seams the module merge created. Binding them with hard
--       constraints is a coupling decision about whether the modules remain separately
--       deployable, not schema hygiene, so it is left alone on purpose.
--
-- Each constraint below was verified before generation (_audit/fk_candidates.php): child
-- and parent columns exist, the parent target is uniquely indexed, the two columns have
-- identical type AND collation, and the orphan count is zero - counting the empty string
-- as an orphan, because MySQL treats '' as a value that must exist in the parent and a
-- check that ignores it reports clean and then fails the ALTER.

ALTER TABLE `ppcl_s_projects`
    ADD CONSTRAINT `fk_ppcl_s_projects_building_id` FOREIGN KEY (`building_id`) REFERENCES `ppcl_s_buildings` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- a project sits in a building; do not orphan projects

ALTER TABLE `ppcl_s_product_families`
    ADD CONSTRAINT `fk_ppcl_s_product_families_project_id` FOREIGN KEY (`project_id`) REFERENCES `ppcl_s_projects` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- family belongs to a project

ALTER TABLE `ppcl_s_products`
    ADD CONSTRAINT `fk_ppcl_s_products_product_family_id` FOREIGN KEY (`product_family_id`) REFERENCES `ppcl_s_product_families` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- product belongs to a family

ALTER TABLE `ppcl_s_processes`
    ADD CONSTRAINT `fk_ppcl_s_processes_product_id` FOREIGN KEY (`product_id`) REFERENCES `ppcl_s_products` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- a process is defined for a product

ALTER TABLE `ppcl_s_production_lines`
    ADD CONSTRAINT `fk_ppcl_s_production_lines_building_id` FOREIGN KEY (`building_id`) REFERENCES `ppcl_s_buildings` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- a line sits in a building

ALTER TABLE `ppcl_s_drafts`
    ADD CONSTRAINT `fk_ppcl_s_drafts_process_id` FOREIGN KEY (`process_id`) REFERENCES `ppcl_s_processes` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE;   -- an unfinished draft of a process is meaningless without it

ALTER TABLE `ppcl_s_webhook_deliveries`
    ADD CONSTRAINT `fk_ppcl_s_webhook_deliveries_webhook_id` FOREIGN KEY (`webhook_id`) REFERENCES `ppcl_s_webhooks` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE;   -- delivery log belongs to its webhook

ALTER TABLE `ppcl_s_processes`
    ADD CONSTRAINT `fk_ppcl_s_processes_source_template_id` FOREIGN KEY (`source_template_id`) REFERENCES `ppcl_s_config_templates` (`id`)
    ON DELETE SET NULL ON UPDATE CASCADE;   -- a process copied from a template must survive the template being deleted

ALTER TABLE `ppr_products`
    ADD CONSTRAINT `fk_ppr_products_project_id` FOREIGN KEY (`project_id`) REFERENCES `ppr_projects` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- product belongs to a project

ALTER TABLE `ppr_lines`
    ADD CONSTRAINT `fk_ppr_lines_project_id` FOREIGN KEY (`project_id`) REFERENCES `ppr_projects` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- a line is scoped to a project

ALTER TABLE `ppr_breaks`
    ADD CONSTRAINT `fk_ppr_breaks_shift_id` FOREIGN KEY (`shift_id`) REFERENCES `ppr_shifts` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE;   -- a shift break belongs to the shift

ALTER TABLE `ppr_production_logs`
    ADD CONSTRAINT `fk_ppr_production_logs_shift_id` FOREIGN KEY (`shift_id`) REFERENCES `ppr_shifts` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- production history blocks deleting the shift

ALTER TABLE `ppr_production_logs`
    ADD CONSTRAINT `fk_ppr_production_logs_line_id` FOREIGN KEY (`line_id`) REFERENCES `ppr_lines` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- production history blocks deleting the line

ALTER TABLE `ppr_production_logs`
    ADD CONSTRAINT `fk_ppr_production_logs_project_id` FOREIGN KEY (`project_id`) REFERENCES `ppr_projects` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- production history blocks deleting the project

ALTER TABLE `ppr_production_logs`
    ADD CONSTRAINT `fk_ppr_production_logs_product_id` FOREIGN KEY (`product_id`) REFERENCES `ppr_products` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- production history blocks deleting the product

ALTER TABLE `ppr_shift_plans`
    ADD CONSTRAINT `fk_ppr_shift_plans_shift_id` FOREIGN KEY (`shift_id`) REFERENCES `ppr_shifts` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE;   -- a plan belongs to its shift

ALTER TABLE `ppr_shift_plans`
    ADD CONSTRAINT `fk_ppr_shift_plans_line_id` FOREIGN KEY (`line_id`) REFERENCES `ppr_lines` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- points at master line data

ALTER TABLE `ppr_shift_plans`
    ADD CONSTRAINT `fk_ppr_shift_plans_product_id` FOREIGN KEY (`product_id`) REFERENCES `ppr_products` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- points at master product data

ALTER TABLE `ppr_schedule_rows`
    ADD CONSTRAINT `fk_ppr_schedule_rows_shift_id` FOREIGN KEY (`shift_id`) REFERENCES `ppr_shifts` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE;   -- a schedule row belongs to its shift

ALTER TABLE `ppr_schedule_rows`
    ADD CONSTRAINT `fk_ppr_schedule_rows_line_id` FOREIGN KEY (`line_id`) REFERENCES `ppr_lines` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- points at master line data

ALTER TABLE `ppr_schedule_rows`
    ADD CONSTRAINT `fk_ppr_schedule_rows_product_id` FOREIGN KEY (`product_id`) REFERENCES `ppr_products` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- points at master product data

ALTER TABLE `ppr_shift_line_state`
    ADD CONSTRAINT `fk_ppr_shift_line_state_shift_id` FOREIGN KEY (`shift_id`) REFERENCES `ppr_shifts` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE;   -- per-shift state belongs to the shift

ALTER TABLE `ppr_shift_line_state`
    ADD CONSTRAINT `fk_ppr_shift_line_state_line_id` FOREIGN KEY (`line_id`) REFERENCES `ppr_lines` (`id`)
    ON DELETE RESTRICT ON UPDATE CASCADE;   -- points at master line data

ALTER TABLE `ppr_shift_nags`
    ADD CONSTRAINT `fk_ppr_shift_nags_shift_id` FOREIGN KEY (`shift_id`) REFERENCES `ppr_shifts` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE;   -- per-shift bookkeeping belongs to the shift

ALTER TABLE `dtms_document_comments`
    ADD CONSTRAINT `fk_dtms_document_comments_doc_id` FOREIGN KEY (`doc_id`) REFERENCES `dtms_documents` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE;   -- review comments belong to the document

ALTER TABLE `dtms_document_approvals`
    ADD CONSTRAINT `fk_dtms_document_approvals_doc_id` FOREIGN KEY (`doc_id`) REFERENCES `dtms_documents` (`id`)
    ON DELETE CASCADE ON UPDATE CASCADE;   -- approval rounds belong to the document
