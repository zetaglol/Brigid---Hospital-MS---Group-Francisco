USE brigid_db;

CREATE TABLE IF NOT EXISTS record_sequences (
  prefix VARCHAR(3) NOT NULL,
  sequence_year SMALLINT UNSIGNED NOT NULL,
  last_number INT UNSIGNED NOT NULL,
  PRIMARY KEY (prefix, sequence_year)
) ENGINE=InnoDB;

-- Preserve existing yearly identifiers and advance past the highest number in use.
INSERT INTO record_sequences (prefix, sequence_year, last_number)
SELECT prefix, SUBSTRING(reference_no, LENGTH(prefix) + 2, 4),
       CAST(SUBSTRING_INDEX(reference_no, '-', -1) AS UNSIGNED)
FROM (
  SELECT 'P' AS prefix, patient_no AS reference_no FROM patients
  UNION ALL SELECT 'A', appointment_no FROM appointments
  UNION ALL SELECT 'INV', invoice_no FROM invoices
) AS records
WHERE reference_no REGEXP CONCAT('^', prefix, '-[0-9]{4}-[0-9]{5,}$')
ON DUPLICATE KEY UPDATE last_number = GREATEST(last_number, VALUES(last_number));

-- Older created orders might have been submitted for capture before a timeout.
SET @mark_legacy_orders = NOT EXISTS (
  SELECT 1 FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND COLUMN_NAME = 'capture_attempted_at'
);
ALTER TABLE payments ADD COLUMN IF NOT EXISTS capture_attempted_at DATETIME NULL DEFAULT NULL;
UPDATE payments SET capture_attempted_at = created_at
WHERE @mark_legacy_orders = 1 AND method = 'paypal' AND status = 'created';
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS completed_at DATETIME NULL DEFAULT NULL;
