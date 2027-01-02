-- 2027-01-02: "send again" no longer invalidates the code that is still on its way.
-- Run once; the new auth.php needs this column. Safe to run before the code is deployed.
ALTER TABLE otp_codes ADD COLUMN IF NOT EXISTS prev_code_hash CHAR(64) NULL AFTER code_hash;
