# The data

One MariaDB database holds everything of all modules. `schema.sql` is the shape of a new installation; a running site is
the same plus its own migrations. When you need a table's exact shape, ask the working copy's database (`DESCRIBE`).

## What the main tables mean

| Subject | Tables | Good to know |
|---|---|---|
| People | `users`, `role_definitions` | a role is a row with its permissions as JSON; `users.permissions_json` holds only a person's exceptions |
| Sign-in | `user_devices`, `rate_limit`, `module_api_keys`, `module_sessions` | paired phones, throttling, keys of PPR and PPCL. `users.api_key` and the picture passcode are encrypted with the install key |
| Machines | `equipment`, `equipment_categories`, `equipment_bom`, `equipment_documents`, `equipment_status_history` | a machine keeps the category's name; rename one only through `inc/equipment_categories.php` |
| Toolings | `toolings`, `tooling_bom`, `tooling_documents` | a register of its own, not a kind of equipment |
| Plant | `workshops`, `production_lines`, `line_equipment_slots` | a machine sits in one slot at most |
| Tickets | `active_tickets`, `ticket_actions`, `ticket_comments`, `ticket_attachments` | closed tickets stay in `active_tickets`; `VOIDED` counts in no figure |
| Work orders and PM | `work_orders`, `wo_attachments`, `wo_step_times`, `pm_schedules`, `pm_checklists`, `pm_checklist_items`, `maintenance_levels`, `pm_plan_jobs` | an order keeps the tasks it was made with; a later change to the checklist does not touch it |
| Stock | `inventory_parts`, `inventory_ledger`, `inventory_checks`, `inventory_check_items` | every change of a quantity has a ledger row |
| Purchasing | `purchase_orders`, `po_items`, `po_status_logs`, `po_documents`, `vendors_suppliers`, `currencies`, `exchange_rates`, `departments` | request and order are one row; its exchange rate is fixed at approval |
| Production | `ppr_*` | `ppr_production_logs` is one WorkBlock per row |
| Process checklists | `ppcl_s_*` | `ppcl_s_records` are quality records: never updated, only voided with a note |
| Competence | `pcm_*`, `pto_requests`, `pto_logs`, `user_pto_balances` | signatures and approvals are rows of their own |
| Boards | `boards`, `board_members`, `board_points`, `board_point_*` | |
| For all | `app_settings`, `audit_log`, `notifications`, `client_actions`, `schema_migrations` | one audit log for every module; `client_actions` makes a late entry from a phone count once |

## Rules that hold everywhere

1. **Not in strict mode.** An unknown `ENUM` value becomes `''`, a long text is cut, both silently. `CHECK` constraints
   protect the important columns.
2. **Deleting is mostly marking.** Many tables have `deleted_at`; reads must leave those rows out.
3. **One writer per rule.** Roles and exceptions: `inc/user_access.php`. Closing a ticket: `inc/ticket_close.php`. Stock
   in and out: with a row in `inventory_ledger`. A direct `UPDATE` beside them breaks the figures or the audit.
4. **The database's clock** stamps records (`NOW()`). PHP and the database must keep the same time.
5. **A migration is recorded by its file name** in `schema_migrations`. Do not rename one by hand.

<!-- generated below this line: php _ai_ctxt/generate-context.php -->

## Every table

116 tables. The columns are in `schema.sql`.

| Table | Columns | Links |
|---|---|---|
| `active_tickets` | 20 | `equip_id` → `equipment` |
| `analytics_logs` | 4 |  |
| `app_settings` | 4 |  |
| `audit_log` | 21 |  |
| `batch_runs` | 10 | `actor_user_id` → `users` |
| `board_members` | 5 | `added_by` → `users`, `board_id` → `boards`, `user_id` → `users` |
| `board_point_comments` | 5 | `point_id` → `board_points`, `user_id` → `users` |
| `board_point_links` | 6 | `added_by` → `users`, `point_id` → `board_points` |
| `board_point_tasks` | 8 | `created_by` → `users`, `done_by` → `users`, `point_id` → `board_points` |
| `board_points` | 18 | `assignee_id` → `users`, `author_id` → `users`, `board_id` → `boards`, `done_by` → `users`, `locked_by` → `users` |
| `boards` | 12 | `created_by` → `users`, `owner_id` → `users` |
| `client_actions` | 21 | `dismissed_by` → `users`, `user_id` → `users` |
| `currencies` | 7 | `created_by` → `users` |
| `department_budget_logs` | 7 | `dept_id` → `departments`, `changed_by` → `users` |
| `departments` | 4 |  |
| `donation_prompt_prefs` | 5 | `user_id` → `users` |
| `equipment` | 40 |  |
| `equipment_bom` | 4 | `equip_id` → `equipment` |
| `equipment_categories` | 8 | `created_by` → `users` |
| `equipment_documents` | 7 | `equip_id` → `equipment` |
| `equipment_status_history` | 5 | `equip_id` → `equipment` |
| `exchange_rates` | 8 | `currency_code` → `currencies`, `plant_currency` → `currencies`, `entered_by` → `users` |
| `inventory_check_items` | 19 | `check_id` → `inventory_checks` |
| `inventory_checks` | 13 |  |
| `inventory_ledger` | 10 | `part_id` → `inventory_parts` |
| `inventory_parts` | 35 |  |
| `line_equipment_slots` | 6 | `allocated_equip_id` → `equipment`, `line_id` → `production_lines` |
| `maintenance_levels` | 6 |  |
| `module_api_keys` | 11 |  |
| `module_attachments` | 12 |  |
| `module_sessions` | 5 |  |
| `module_webhook_deliveries` | 9 |  |
| `module_webhooks` | 12 |  |
| `notifications` | 10 | `user_id` → `users` |
| `pcm_assignments` | 11 | `user_id` → `users`, `version_id` → `pcm_doc_versions` |
| `pcm_credential_types` | 10 |  |
| `pcm_credentials` | 23 | `decided_by` → `users`, `revoked_by` → `users`, `submitted_by` → `users`, `supersedes_id` → `pcm_credentials`, `type_id` → `pcm_credential_types`, `user_id` → `users` |
| `pcm_doc_comments` | 6 | `version_id` → `pcm_doc_versions` |
| `pcm_doc_images` | 8 | `version_id` → `pcm_doc_versions` |
| `pcm_doc_skills` | 3 | `skill_id` → `pcm_skills`, `version_id` → `pcm_doc_versions` |
| `pcm_doc_versions` | 18 | `document_id` → `pcm_documents` |
| `pcm_documents` | 8 | `owner_id` → `users` |
| `pcm_experience` | 10 | `user_id` → `users` |
| `pcm_gate_overrides` | 11 | `user_id` → `users` |
| `pcm_person_skills` | 9 | `skill_id` → `pcm_skills`, `user_id` → `users` |
| `pcm_responsibilities` | 12 | `user_id` → `users` |
| `pcm_signatures` | 19 | `assignment_id` → `pcm_assignments`, `version_id` → `pcm_doc_versions` |
| `pcm_skill_events` | 9 | `skill_id` → `pcm_skills`, `user_id` → `users` |
| `pcm_skill_prereqs` | 2 | `skill_id` → `pcm_skills`, `type_id` → `pcm_credential_types` |
| `pcm_skills` | 16 |  |
| `pm_action_codes` | 8 |  |
| `pm_checklist_includes` | 2 | `checklist_id` → `pm_checklists`, `level_id` → `maintenance_levels` |
| `pm_checklist_items` | 5 | `checklist_id` → `pm_checklists`, `action_id` → `pm_action_codes` |
| `pm_checklist_standards` | 8 | `category_id` → `equipment_categories`, `checklist_id` → `pm_checklists`, `level_id` → `maintenance_levels`, `equipment_id` → `equipment` |
| `pm_checklists` | 8 |  |
| `pm_overlaps` | 16 | `decided_by` → `users`, `covering_schedule_id` → `pm_schedules`, `schedule_id` → `pm_schedules`, `equipment_id` → `equipment` |
| `pm_plan_closures` | 5 | `group_id` → `pm_plan_groups` |
| `pm_plan_group_members` | 4 | `group_id` → `pm_plan_groups`, `line_id` → `production_lines`, `workshop_id` → `workshops` |
| `pm_plan_groups` | 7 |  |
| `pm_plan_jobs` | 13 | `changed_by` → `users`, `schedule_id` → `pm_schedules` |
| `pm_schedules` | 16 |  |
| `po_documents` | 7 | `po_id` → `purchase_orders` |
| `po_items` | 12 | `po_id` → `purchase_orders`, `part_id` → `inventory_parts` |
| `po_status_logs` | 8 | `po_id` → `purchase_orders`, `changed_by` → `users` |
| `ppcl_s_buildings` | 5 |  |
| `ppcl_s_config_pins` | 3 | `process_id` → `ppcl_s_processes`, `user_id` → `users` |
| `ppcl_s_config_templates` | 10 |  |
| `ppcl_s_drafts` | 8 | `process_id` → `ppcl_s_processes`, `user_id` → `users` |
| `ppcl_s_override_requests` | 30 | `decided_by` → `users`, `previous_request_id` → `ppcl_s_override_requests`, `requester_id` → `users` |
| `ppcl_s_printers` | 10 | `created_by` → `users` |
| `ppcl_s_processes` | 19 | `product_id` → `ppcl_s_products`, `source_template_id` → `ppcl_s_config_templates` |
| `ppcl_s_product_families` | 6 | `project_id` → `ppcl_s_projects` |
| `ppcl_s_production_lines` | 7 | `building_id` → `ppcl_s_buildings` |
| `ppcl_s_products` | 6 | `product_family_id` → `ppcl_s_product_families` |
| `ppcl_s_projects` | 6 | `building_id` → `ppcl_s_buildings` |
| `ppcl_s_record_void_notes` | 7 | `record_id` → `ppcl_s_records` |
| `ppcl_s_records` | 15 |  |
| `ppr_breaks` | 7 | `shift_id` → `ppr_shifts` |
| `ppr_lines` | 10 | `project_id` → `ppr_projects` |
| `ppr_production_logs` | 46 | `line_id` → `ppr_lines`, `product_id` → `ppr_products`, `project_id` → `ppr_projects`, `shift_id` → `ppr_shifts` |
| `ppr_products` | 15 | `project_id` → `ppr_projects` |
| `ppr_projects` | 9 |  |
| `ppr_reason_codes` | 8 |  |
| `ppr_schedule_rows` | 12 | `line_id` → `ppr_lines`, `product_id` → `ppr_products`, `shift_id` → `ppr_shifts` |
| `ppr_shift_line_state` | 6 | `line_id` → `ppr_lines`, `shift_id` → `ppr_shifts` |
| `ppr_shift_plans` | 9 | `line_id` → `ppr_lines`, `product_id` → `ppr_products`, `shift_id` → `ppr_shifts` |
| `ppr_shifts` | 9 |  |
| `ppr_workblock_exceptions` | 13 |  |
| `production_lines` | 8 | `workshop_id` → `workshops` |
| `pto_logs` | 11 | `request_id` → `pto_requests`, `user_id` → `users` |
| `pto_requests` | 14 | `decided_by` → `users`, `user_id` → `users` |
| `purchase_orders` | 18 | `plant_currency` → `currencies`, `transaction_currency` → `currencies`, `vendor_id` → `vendors_suppliers`, `created_by` → `users`, `dept_id` → `departments` |
| `rate_limit` | 5 |  |
| `role_definitions` | 5 |  |
| `schema_migrations` | 3 |  |
| `ticket_actions` | 19 | `tech_user_id` → `users` |
| `ticket_attachments` | 10 | `ticket_id` → `active_tickets` |
| `ticket_comments` | 8 |  |
| `tooling_bom` | 6 |  |
| `tooling_documents` | 7 |  |
| `toolings` | 26 |  |
| `user_devices` | 10 | `user_id` → `users` |
| `user_drafts` | 7 | `ticket_id` → `active_tickets`, `user_id` → `users`, `wo_id` → `work_orders` |
| `user_pto_balances` | 4 |  |
| `user_registration_config` | 8 |  |
| `user_schedules` | 8 |  |
| `users` | 29 |  |
| `uuid_rules` | 9 |  |
| `vendors_suppliers` | 13 |  |
| `wo_attachments` | 10 |  |
| `wo_step_times` | 17 | `user_id` → `users`, `verdict_by` → `users`, `wo_id` → `work_orders` |
| `wo_time_periods` | 4 |  |
| `wo_time_proposals` | 17 | `decided_by` → `users`, `period_id` → `wo_time_periods` |
| `work_order_levels` | 5 | `wo_id` → `work_orders` |
| `work_orders` | 21 |  |
| `workshops` | 5 |  |
