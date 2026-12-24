-- EasyJar update (2026-12-24): Payment places — where plan money went (Cash in office, PhonePe, HDFC Bank ...).
-- Run in phpMyAdmin (select the EasyJar database → SQL tab → paste → Go), BEFORE uploading the new code.
-- Run it on PRE-PROD first, test, then on LIVE. Only ADDS a table and one column (nothing existing is changed).
-- Safe to run twice: every step checks first. Old offline payments keep an empty place (shown as "place not set").

CREATE TABLE IF NOT EXISTS `payment_places` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(60) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE billing_payments
  ADD COLUMN IF NOT EXISTS place_id BIGINT UNSIGNED NULL AFTER method;

SET @fk2 := (SELECT COUNT(*) FROM information_schema.table_constraints
             WHERE constraint_schema = DATABASE() AND table_name = 'billing_payments' AND constraint_name = 'billing_payments_place_id_foreign');
SET @sql2 := IF(@fk2 = 0,
  'ALTER TABLE billing_payments ADD CONSTRAINT billing_payments_place_id_foreign FOREIGN KEY (place_id) REFERENCES payment_places (id) ON DELETE SET NULL',
  'SELECT 1');
PREPARE stmt2 FROM @sql2;
EXECUTE stmt2;
DEALLOCATE PREPARE stmt2;

INSERT INTO migrations (migration, batch)
SELECT '2026_12_24_000001_create_payment_places', (SELECT COALESCE(MAX(batch), 0) + 1 FROM migrations) FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM migrations WHERE migration = '2026_12_24_000001_create_payment_places');

-- Check afterwards:  SHOW TABLES LIKE 'payment_places';   SHOW COLUMNS FROM billing_payments LIKE 'place_id';
