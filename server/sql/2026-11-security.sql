-- 2026-11-28: after the pentest (admin takeover by a reused password). Run once on an existing database.
-- Two-step login for admins, admin-only sessions, and a security event log.
ALTER TABLE sessions
  ADD COLUMN aal TINYINT NOT NULL DEFAULT 1 AFTER user_id;          -- 2 = password + authenticator code (admin powers)
ALTER TABLE admins
  ADD COLUMN totp_secret        VARCHAR(255) NULL,                   -- encrypted authenticator secret
  ADD COLUMN totp_pending       VARCHAR(255) NULL,                   -- during first-time setup only
  ADD COLUMN totp_last_step     BIGINT       NULL,                   -- each code works once
  ADD COLUMN setup_code_hash    CHAR(64)     NULL,                   -- sha256 of the one-time setup code
  ADD COLUMN setup_code_expires DATETIME(6)  NULL;
CREATE TABLE IF NOT EXISTS security_events (
  id          BIGINT       NOT NULL AUTO_INCREMENT,
  created_at  DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  event       VARCHAR(40)  NOT NULL,
  user_id     CHAR(36)     NULL,
  email       VARCHAR(255) NULL,
  ip          VARCHAR(64)  NULL,
  user_agent  VARCHAR(255) NULL,
  detail      TEXT         NULL,
  PRIMARY KEY (id),
  KEY security_events_created (created_at),
  KEY security_events_event (event)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
