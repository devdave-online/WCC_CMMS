-- 0067 - Multi-currency procurement (OP-47, register finding P3-46), David's decisions of 2026-10-14.
--
-- Before: inventory_parts.currency and po_items.currency were free text, purchase_orders.total_amount was the plain
-- sum of its lines whatever their currencies, and the auto-approve limit (po_auto_approve_limit, 0 = off) was compared
-- with that mixed sum. Now (code: inc/currency.php, page: _logi/currencies.php, permission manage_currencies, 0063):
--
--   currencies      the currency master: ISO 4217 code, label, active, approve_limit (the per-currency
--                   auto-approve limit, NULL = an order in it always goes to a person).
--   exchange_rates  "1 currency_code = rate plant_currency" from effective_date, entered_by / entered_at. Only ever
--                   inserted: a correction is a newer row. The rate in force on a date is the latest effective_date on
--                   or before it (same date: the later entry). Rates are kept per plant currency, so after a change of
--                   plant currency the old ones stay in the history and are not used.
--   purchase_orders transaction_currency (the request's / order's currency), total_amount = total IN it (NULL while a
--                   needed rate is missing), plant_currency + total_plant (the plant amount and the plant currency it is
--                   in), fx_rate_to_plant, fx_rate_date (the day whose rates were used), fx_state, fx_fixed_at (when the
--                   amounts became binding - at approval, DB clock), fx_note (what was converted, or what is missing).
--   po_items        keep unit_price + currency (the source) and get fx_rate_to_txn + line_total_txn.
--   app_settings    plant_currency (set here from the parts master when it uses exactly one valid code, else USD) and
--                   po_auto_approve_mode = 'plant' (one limit in the plant currency, the meaning the old limit had).
--
-- fx_state: 'fixed' (binding, never recomputed), 'indicative' (not approved yet, recomputed and fixed at approval),
-- 'rate_missing' (not approved yet, a conversion was refused), 'legacy' (stored before 0067 in one currency that was
-- never converted to the plant currency), 'legacy_mixed' (stored before 0067 with lines in several currencies: the old
-- plain sum stays in total_amount, nothing is converted, no transaction currency). The column default is 'legacy', so a
-- row written by anything that does not know about currencies is honest about it.
--
-- Existing orders: one line currency -> it becomes the transaction currency; if that is the plant currency the plant
-- amount is the total at rate 1, otherwise there is no plant amount (no rate existed - nothing is invented). Several
-- line currencies -> legacy_mixed. An order with no lines gets the plant currency.

CREATE TABLE IF NOT EXISTS currencies (
    currency_code  CHAR(3)       NOT NULL,
    label          VARCHAR(60)   NULL,
    is_active      TINYINT(1)    NOT NULL DEFAULT 1,
    approve_limit  DECIMAL(14,2) NULL COMMENT 'auto-approve limit in this currency (per-currency mode), NULL = always a person',
    created_by     INT           NULL,
    created_at     TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (currency_code),
    CONSTRAINT fk_currencies_user FOREIGN KEY (created_by) REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT chk_currencies_code  CHECK (CAST(currency_code AS BINARY) REGEXP '^[A-Z]{3}$'),
    CONSTRAINT chk_currencies_limit CHECK (approve_limit IS NULL OR approve_limit > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS exchange_rates (
    rate_id         INT           NOT NULL AUTO_INCREMENT,
    currency_code   CHAR(3)       NOT NULL,
    plant_currency  CHAR(3)       NOT NULL COMMENT 'the plant currency the rate converts into, when it was entered',
    rate            DECIMAL(20,10) NOT NULL COMMENT '1 currency_code = rate plant_currency',
    effective_date  DATE          NOT NULL,
    note            VARCHAR(255)  NULL,
    entered_by      INT           NULL,
    entered_at      TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (rate_id),
    KEY idx_fx_in_force (currency_code, plant_currency, effective_date, rate_id),
    CONSTRAINT fk_fx_currency FOREIGN KEY (currency_code) REFERENCES currencies (currency_code),
    CONSTRAINT fk_fx_plant    FOREIGN KEY (plant_currency) REFERENCES currencies (currency_code),
    CONSTRAINT fk_fx_user     FOREIGN KEY (entered_by) REFERENCES users (user_id) ON DELETE SET NULL,
    CONSTRAINT chk_fx_rate    CHECK (rate > 0),
    CONSTRAINT chk_fx_pair    CHECK (currency_code <> plant_currency)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE purchase_orders
    MODIFY COLUMN total_amount DECIMAL(12,2) NULL DEFAULT NULL COMMENT 'total in transaction_currency (sum of po_items.line_total_txn), NULL while a needed rate is missing, legacy_mixed: the old plain sum',
    ADD COLUMN transaction_currency CHAR(3) NULL COMMENT 'the request / order currency, NULL = stored before 0067 with mixed line currencies' AFTER total_amount,
    ADD COLUMN plant_currency CHAR(3) NULL COMMENT 'the plant currency total_plant is in' AFTER transaction_currency,
    ADD COLUMN total_plant DECIMAL(14,2) NULL COMMENT 'total_amount in plant_currency' AFTER plant_currency,
    ADD COLUMN fx_rate_to_plant DECIMAL(20,10) NULL COMMENT '1 transaction_currency = this many plant_currency' AFTER total_plant,
    ADD COLUMN fx_rate_date DATE NULL COMMENT 'the day whose rates were used' AFTER fx_rate_to_plant,
    ADD COLUMN fx_state VARCHAR(16) NOT NULL DEFAULT 'legacy' AFTER fx_rate_date,
    ADD COLUMN fx_fixed_at DATETIME NULL COMMENT 'when the amounts became binding (approval), DB clock' AFTER fx_state,
    ADD COLUMN fx_note VARCHAR(255) NULL AFTER fx_fixed_at,
    ADD CONSTRAINT fk_po_txn_currency   FOREIGN KEY (transaction_currency) REFERENCES currencies (currency_code),
    ADD CONSTRAINT fk_po_plant_currency FOREIGN KEY (plant_currency) REFERENCES currencies (currency_code),
    ADD CONSTRAINT chk_po_fx_state CHECK (fx_state IN ('fixed', 'indicative', 'rate_missing', 'legacy', 'legacy_mixed'));

ALTER TABLE po_items
    ADD COLUMN fx_rate_to_txn DECIMAL(20,10) NULL COMMENT '1 unit of the line currency = this many units of the order transaction currency' AFTER currency,
    ADD COLUMN line_total_txn DECIMAL(14,2) NULL COMMENT 'ordered_qty x unit_price converted into the transaction currency' AFTER fx_rate_to_txn;

-- ---------------------------------------------------------------- settings
CREATE TEMPORARY TABLE tmp_iso0067 (code CHAR(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL PRIMARY KEY) ENGINE=MEMORY;

INSERT INTO tmp_iso0067 (code) VALUES
    ('AED'),('AFN'),('ALL'),('AMD'),('ANG'),('AOA'),('ARS'),('AUD'),('AWG'),('AZN'),('BAM'),('BBD'),('BDT'),('BGN'),('BHD'),('BIF'),
    ('BMD'),('BND'),('BOB'),('BRL'),('BSD'),('BTN'),('BWP'),('BYN'),('BZD'),('CAD'),('CDF'),('CHF'),('CLP'),('CNY'),('COP'),('CRC'),
    ('CUP'),('CVE'),('CZK'),('DJF'),('DKK'),('DOP'),('DZD'),('EGP'),('ERN'),('ETB'),('EUR'),('FJD'),('FKP'),('GBP'),('GEL'),('GHS'),
    ('GIP'),('GMD'),('GNF'),('GTQ'),('GYD'),('HKD'),('HNL'),('HTG'),('HUF'),('IDR'),('ILS'),('INR'),('IQD'),('IRR'),('ISK'),('JMD'),
    ('JOD'),('JPY'),('KES'),('KGS'),('KHR'),('KMF'),('KPW'),('KRW'),('KWD'),('KYD'),('KZT'),('LAK'),('LBP'),('LKR'),('LRD'),('LSL'),
    ('LYD'),('MAD'),('MDL'),('MGA'),('MKD'),('MMK'),('MNT'),('MOP'),('MRU'),('MUR'),('MVR'),('MWK'),('MXN'),('MYR'),('MZN'),('NAD'),
    ('NGN'),('NIO'),('NOK'),('NPR'),('NZD'),('OMR'),('PAB'),('PEN'),('PGK'),('PHP'),('PKR'),('PLN'),('PYG'),('QAR'),('RON'),('RSD'),
    ('RUB'),('RWF'),('SAR'),('SBD'),('SCR'),('SDG'),('SEK'),('SGD'),('SHP'),('SLE'),('SLL'),('SOS'),('SRD'),('SSP'),('STN'),('SVC'),
    ('SYP'),('SZL'),('THB'),('TJS'),('TMT'),('TND'),('TOP'),('TRY'),('TTD'),('TWD'),('TZS'),('UAH'),('UGX'),('USD'),('UYU'),('UZS'),
    ('VED'),('VES'),('VND'),('VUV'),('WST'),('XAF'),('XCD'),('XCG'),('XOF'),('XPF'),('YER'),('ZAR'),('ZMW'),('ZWG');

INSERT IGNORE INTO app_settings (category, setting_key, setting_value)
SELECT 'Procurement', 'plant_currency',
       IF(COUNT(DISTINCT UPPER(TRIM(p.currency))) = 1 AND MIN(UPPER(TRIM(p.currency))) IN (SELECT code FROM tmp_iso0067),
          MIN(UPPER(TRIM(p.currency))), 'USD')
  FROM inventory_parts p
 WHERE p.currency IS NOT NULL AND TRIM(p.currency) <> '';

INSERT IGNORE INTO app_settings (category, setting_key, setting_value) VALUES ('Procurement', 'po_auto_approve_mode', 'plant');

INSERT IGNORE INTO app_settings (category, setting_key, setting_value) VALUES ('Procurement', 'po_auto_approve_limit', '0');

SET @plant := (SELECT setting_value FROM app_settings WHERE setting_key = 'plant_currency');

-- ---------------------------------------------------------------- the currency master
INSERT IGNORE INTO currencies (currency_code, is_active) VALUES (@plant, 1);

INSERT IGNORE INTO currencies (currency_code, is_active)
SELECT DISTINCT UPPER(TRIM(p.currency)), 1
  FROM inventory_parts p JOIN tmp_iso0067 i ON i.code = UPPER(TRIM(p.currency));

INSERT IGNORE INTO currencies (currency_code, is_active)
SELECT DISTINCT UPPER(TRIM(pi.currency)), 1
  FROM po_items pi JOIN tmp_iso0067 i ON i.code = UPPER(TRIM(pi.currency));

-- ---------------------------------------------------------------- orders stored before 0067
CREATE TEMPORARY TABLE tmp_fx0067 (
    po_id INT NOT NULL PRIMARY KEY,
    n_cur INT NOT NULL,
    cur   VARCHAR(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL
) ENGINE=MEMORY;

INSERT INTO tmp_fx0067 (po_id, n_cur, cur)
SELECT po_id,
       COUNT(DISTINCT UPPER(TRIM(COALESCE(NULLIF(TRIM(currency), ''), 'USD')))),
       MIN(UPPER(TRIM(COALESCE(NULLIF(TRIM(currency), ''), 'USD'))))
  FROM po_items
 GROUP BY po_id;

-- one line currency that is a currency: it is the transaction currency
UPDATE purchase_orders p
  JOIN tmp_fx0067 t ON t.po_id = p.po_id
  JOIN currencies c ON c.currency_code = t.cur
   SET p.transaction_currency = t.cur
 WHERE t.n_cur = 1 AND p.transaction_currency IS NULL;

-- no lines at all: the plant currency
UPDATE purchase_orders p
  LEFT JOIN tmp_fx0067 t ON t.po_id = p.po_id
   SET p.transaction_currency = @plant
 WHERE t.po_id IS NULL AND p.transaction_currency IS NULL;

-- within one currency every line converts at 1
UPDATE po_items i
  JOIN purchase_orders p ON p.po_id = i.po_id
   SET i.fx_rate_to_txn = 1, i.line_total_txn = ROUND(i.ordered_qty * i.unit_price, 2)
 WHERE p.transaction_currency IS NOT NULL AND i.line_total_txn IS NULL;

-- in the plant currency: the plant amount is the total, binding unless still awaiting approval
UPDATE purchase_orders
   SET plant_currency = @plant,
       total_plant = total_amount,
       fx_rate_to_plant = 1,
       fx_rate_date = DATE(created_at),
       fx_state = IF(status IN ('Draft', 'Pending Approval'), 'indicative', 'fixed'),
       fx_fixed_at = IF(status IN ('Draft', 'Pending Approval'), NULL, NOW()),
       fx_note = 'Migration 0067: one currency, the plant currency - no conversion needed.'
 WHERE transaction_currency = @plant AND fx_note IS NULL;

-- in one other currency: no rate existed, so no plant amount is invented
UPDATE purchase_orders
   SET plant_currency = @plant,
       fx_state = IF(status IN ('Draft', 'Pending Approval'), 'rate_missing', 'legacy'),
       fx_note = CONCAT('Migration 0067: one currency (', transaction_currency, '), never converted to ', @plant, ' - no rate existed.')
 WHERE transaction_currency IS NOT NULL AND transaction_currency <> @plant AND fx_note IS NULL;

-- lines in several currencies: kept exactly as they were, marked
UPDATE purchase_orders p
  JOIN tmp_fx0067 t ON t.po_id = p.po_id
   SET p.fx_state = 'legacy_mixed',
       p.fx_note = 'Migration 0067: lines in several currencies - total_amount is their plain sum from before multi-currency, never converted.'
 WHERE t.n_cur > 1 AND p.transaction_currency IS NULL AND p.fx_note IS NULL;

-- one line currency that is not an ISO 4217 code: nothing can be converted
UPDATE purchase_orders
   SET fx_state = 'legacy',
       fx_note = 'Migration 0067: the line currency is not an ISO 4217 code - nothing was converted.'
 WHERE transaction_currency IS NULL AND fx_note IS NULL;

DROP TEMPORARY TABLE tmp_fx0067;

DROP TEMPORARY TABLE tmp_iso0067;
