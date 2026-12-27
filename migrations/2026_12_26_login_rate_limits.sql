-- Store rolling login failures as keyed hashes, never raw login identifiers or IPs.
-- Login attempts older than the active window are removed during sign-in requests.

CREATE TABLE login_rate_limit_locks (
    scope ENUM('login_ip', 'ip') NOT NULL,
    subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    last_used_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (scope, subject_hash),
    KEY idx_login_rate_limit_locks_last_used (last_used_at)
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_rate_limit_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    scope ENUM('login_ip', 'ip') NOT NULL,
    subject_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    attempted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    KEY idx_login_rate_limit_attempts_bucket (scope, subject_hash, attempted_at),
    KEY idx_login_rate_limit_attempts_expiry (attempted_at)
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
