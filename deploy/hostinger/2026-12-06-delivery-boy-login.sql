-- EasyJar update (2026-12-06): Delivery boy logins.
-- Run in phpMyAdmin (select the EasyJar database → SQL tab → paste → Go), BEFORE uploading the new code.
-- Run it on PRE-PROD first, test, then on LIVE. Only ADDS two columns (nothing existing is changed).
-- Safe to run twice: every step checks first. Run LIVE-ALL-DATABASE-UPDATES.sql (or the 2026-11-17 file) before it.
--   companies.delivery_enabled  = 0 for every company: the super admin switches delivery logins on per company.
--   customers.delivery_user_id  = empty for every customer: "anyone may serve them" until the owner assigns a delivery boy.

ALTER TABLE companies
  ADD COLUMN IF NOT EXISTS delivery_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER temporary_enabled;

ALTER TABLE customers
  ADD COLUMN IF NOT EXISTS delivery_user_id BIGINT UNSIGNED NULL AFTER status;

-- The link to the user (added only if it is not there yet)
SET @fk := (SELECT COUNT(*) FROM information_schema.table_constraints
            WHERE constraint_schema = DATABASE() AND table_name = 'customers' AND constraint_name = 'customers_delivery_user_id_foreign');
SET @sql := IF(@fk = 0,
  'ALTER TABLE customers ADD CONSTRAINT customers_delivery_user_id_foreign FOREIGN KEY (delivery_user_id) REFERENCES users (id) ON DELETE SET NULL',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_06_000001_add_delivery_boy_support', (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations) FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_06_000001_add_delivery_boy_support');

-- Check afterwards:  SHOW COLUMNS FROM companies LIKE 'delivery_enabled';
--                    SHOW COLUMNS FROM customers LIKE 'delivery_user_id';
