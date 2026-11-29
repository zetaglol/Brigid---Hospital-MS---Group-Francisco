-- After import ng brigid_db.sql, run niyo tong code
-- Lahat ng dummy data password magiging:  Brigid@2026

USE brigid_db;

UPDATE users
SET password_hash = '$2y$10$YnAmqA9yvf304eKFand4QekY2B9tfgN7X3vkCK4Lm0DSbfbUqZhF.'
WHERE password_hash = 'REPLACE_WITH_PASSWORD_HASH';
