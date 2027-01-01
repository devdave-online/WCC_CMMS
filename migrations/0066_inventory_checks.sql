-- 0066 - Inventory checks (OP-44), David's decisions of 2026-10-14: a check of MACHINES (the walk-round) or of SPARE
-- PARTS (a blind stock count), scoped to the plant, a workshop or a line, open for a time window, kept as history.
-- Replaces migration 0054's machinery (one flag on equipment + three app_settings rows describing ONE global check).
-- Driven by inc/inventory_checks.php; the page is _mgmt/inventory_checks.php, the JSON API api/inventory_check.php.
--
-- inventory_checks        one row per check, never deleted. status:
--                           open     inside its window, being worked
--                           closed   closed by a manager with nothing left unchecked
--                           expired  the window ended first: flagged and REPORTED AS IT STANDS (the items still
--                                    'pending' are the list of what was not checked/counted)
--                           aborted  given up by a manager (password re-check), also reported as it stands
--                         scope_label is the workshop / line name AT START, so the history still reads after a
--                         rename or a delete. Times are on the database clock. ended_by is NULL for an expiry.
-- inventory_check_items   what the check covers, fixed when it starts. Changed by DR-05 (2026-10-21): a machine
--                         created while a machine check covering it is open joins it as pending
--                         (inc/inventory_checks.php invc_join_new_machine).
--                         Machines: pending -> found | missing (a missing machine carries the comment and the
--                         ticket raised for it). Parts: pending -> counted (within tolerance, stock untouched)
--                         | awaiting_approval (outside it) -> approved (stock corrected by the difference, through
--                         the inventory ledger: ledger_id). Expected quantity, difference and the tolerance used
--                         are stored with the count, so the record does not move when the part's tolerance does.
-- inventory_parts.count_tolerance_pct  how far a count may be off and still be accepted, in % of the expected
--                         quantity (screws counted by weight: 3). 0 = it must match exactly. Set per part on the
--                         Inventory checks page by a manage_inventory holder.
--
-- equipment.equipment_checked_ok (0054) is KEPT: api/get_equipment.php, REST v1 /equipment and the companion's
-- scan lookup return SELECT * of equipment, so the column is part of their responses. The new machinery keeps it
-- meaning what it meant: starting a machine check sets it to 0 for the machines in scope, "found" sets it to 1,
-- and a machine not found (pending at the end, or missing) keeps its 0.
--
-- A legacy check that is still open (equipment_check_confirmed = '0') becomes an open plant-wide machine check with
-- a 7-day window; its machines already flagged 1 are carried over as found. Then the three 0054 settings rows go.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS, ADD COLUMN IF NOT EXISTS, and the legacy carry-over only runs while the
-- legacy row says open (it is deleted at the end).

CREATE TABLE IF NOT EXISTS inventory_checks (
    check_id     INT NOT NULL AUTO_INCREMENT,
    kind         ENUM('machines', 'parts') NOT NULL,
    scope_type   ENUM('plant', 'workshop', 'line') NOT NULL DEFAULT 'plant',
    scope_id     INT NULL COMMENT 'workshops.workshop_id or production_lines.line_id; NULL for the whole plant',
    scope_label  VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'the scope name at start, for the history',
    note         VARCHAR(255) NULL,
    status       ENUM('open', 'closed', 'expired', 'aborted') NOT NULL DEFAULT 'open',
    started_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    started_by   INT NULL,
    ends_at      DATETIME NOT NULL COMMENT 'end of the time window, set at start (database clock)',
    ended_at     DATETIME NULL,
    ended_by     INT NULL COMMENT 'NULL when the window expired',
    origin       VARCHAR(20) NULL COMMENT 'legacy_0054 for a check carried over from the old single global check',
    PRIMARY KEY (check_id),
    KEY idx_invc_status (status, kind),
    KEY idx_invc_ends (ends_at),
    CONSTRAINT chk_invc_kind   CHECK (kind <> ''),
    CONSTRAINT chk_invc_scope  CHECK (scope_type <> '' AND (scope_type = 'plant' OR scope_id IS NOT NULL)),
    CONSTRAINT chk_invc_status CHECK (status <> ''),
    CONSTRAINT chk_invc_window CHECK (ends_at > started_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS inventory_check_items (
    item_id          INT NOT NULL AUTO_INCREMENT,
    check_id         INT NOT NULL,
    equip_id         INT NULL,
    part_id          INT NULL,
    label            VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'machine name / part name and code at start',
    location         VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'workshop / line, or the store location, at start',
    state            ENUM('pending', 'found', 'missing', 'counted', 'awaiting_approval', 'approved') NOT NULL DEFAULT 'pending',
    done_by          INT NULL COMMENT 'who confirmed / marked missing / counted',
    done_at          DATETIME NULL,
    missing_comment  VARCHAR(500) NULL,
    ticket_id        VARCHAR(50) NULL COMMENT 'the follow-up ticket raised when a machine was marked missing',
    expected_qty     INT NULL COMMENT 'stock_level at the moment the count was submitted',
    counted_qty      INT NULL,
    difference       INT NULL COMMENT 'counted - expected',
    tolerance_pct    DECIMAL(5,2) NULL COMMENT 'the part tolerance used for this count',
    within_tolerance TINYINT(1) NULL,
    approved_by      INT NULL,
    approved_at      DATETIME NULL,
    ledger_id        INT NULL COMMENT 'inventory_ledger row written on approval',
    PRIMARY KEY (item_id),
    UNIQUE KEY uq_invc_item_equip (check_id, equip_id),
    UNIQUE KEY uq_invc_item_part (check_id, part_id),
    KEY idx_invc_item_equip (equip_id),
    KEY idx_invc_item_part (part_id),
    CONSTRAINT fk_invc_item_check FOREIGN KEY (check_id) REFERENCES inventory_checks (check_id) ON DELETE CASCADE,
    CONSTRAINT chk_invc_item_one   CHECK ((equip_id IS NULL) <> (part_id IS NULL)),
    CONSTRAINT chk_invc_item_state CHECK (state <> ''),
    CONSTRAINT chk_invc_item_missing CHECK (state <> 'missing' OR ticket_id IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE inventory_parts
    ADD COLUMN IF NOT EXISTS count_tolerance_pct DECIMAL(5,2) NOT NULL DEFAULT 0.00
        COMMENT 'stock count: % a count may differ from the expected quantity and still be accepted (0 = exact)'
        CHECK (count_tolerance_pct >= 0 AND count_tolerance_pct <= 100);

-- the legacy check, if one is open: carried over, not lost
INSERT INTO inventory_checks (kind, scope_type, scope_id, scope_label, note, status, started_at, started_by, ends_at, origin)
SELECT 'machines', 'plant', NULL, '', 'Carried over from the single global check (migration 0054)', 'open',
       COALESCE(STR_TO_DATE(NULLIF(a.setting_value, ''), '%Y-%m-%d %H:%i:%s'), NOW()),
       CAST(NULLIF(b.setting_value, '') AS UNSIGNED),
       GREATEST(NOW(), COALESCE(STR_TO_DATE(NULLIF(a.setting_value, ''), '%Y-%m-%d %H:%i:%s'), NOW())) + INTERVAL 7 DAY,
       'legacy_0054'
  FROM app_settings c
  LEFT JOIN app_settings a ON a.setting_key = 'equipment_check_started_at'
  LEFT JOIN app_settings b ON b.setting_key = 'equipment_check_started_by'
 WHERE c.setting_key = 'equipment_check_confirmed' AND c.setting_value = '0'
   AND NOT EXISTS (SELECT 1 FROM inventory_checks x WHERE x.origin = 'legacy_0054');

INSERT INTO inventory_check_items (check_id, equip_id, label, location, state, done_at)
SELECT ic.check_id, e.equip_id, e.equip_name,
       TRIM(BOTH ' / ' FROM CONCAT(COALESCE(w.name, ''), ' / ', COALESCE(l.name, ''))),
       IF(e.equipment_checked_ok = 1, 'found', 'pending'),
       IF(e.equipment_checked_ok = 1, NOW(), NULL)
  FROM inventory_checks ic
  JOIN equipment e ON e.deleted_at IS NULL
  LEFT JOIN workshops w ON w.workshop_id = e.workshop_id
  LEFT JOIN production_lines l ON l.line_id = e.line_id
 WHERE ic.origin = 'legacy_0054' AND ic.status = 'open'
   AND NOT EXISTS (SELECT 1 FROM inventory_check_items i WHERE i.check_id = ic.check_id);

DELETE FROM app_settings
 WHERE setting_key IN ('equipment_check_confirmed', 'equipment_check_started_at', 'equipment_check_started_by');
