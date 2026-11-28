-- 2026-11-28: admins can get their second-step code by SMS instead of an authenticator app,
-- and may let one browser skip the code for 30 days. Run once on an existing database.
ALTER TABLE admins
  ADD COLUMN mfa_phone VARCHAR(20) NULL;          -- 8801XXXXXXXXX: codes are sent here (set by a main admin or the server tool)
CREATE TABLE IF NOT EXISTS admin_codes (          -- one live SMS code per admin and purpose
  user_id     CHAR(36)     NOT NULL,
  purpose     VARCHAR(10)  NOT NULL,              -- 'login' | 'stepup'
  code_hash   CHAR(64)     NOT NULL,              -- HMAC of the code, never the code
  attempts    INT          NOT NULL DEFAULT 0,
  sent_at     DATETIME(6)  NOT NULL,
  expires_at  DATETIME(6)  NOT NULL,
  PRIMARY KEY (user_id, purpose),
  CONSTRAINT admin_codes_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS trusted_devices (      -- "remember this computer for 30 days"
  token_hash  CHAR(64)     NOT NULL,              -- sha256 of the browser's token
  user_id     CHAR(36)     NOT NULL,
  created_at  DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  expires_at  DATETIME(6)  NOT NULL,
  user_agent  VARCHAR(255) NULL,
  PRIMARY KEY (token_hash),
  KEY trusted_devices_user (user_id),
  CONSTRAINT trusted_devices_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
