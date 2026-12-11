-- Damga — 5651 erişim kayıtlarını mühürleme. Çekirdek şema.
-- MariaDB 10.11+ (Ubuntu 24.04 deposundaki sürüm).
--
-- İş kuralları uygulama kodunda değil, tetikleyicilerde yaşar (002, 004).
-- Uygulamanın veritabanı hesabının TRIGGER/DROP/ALTER yetkisi yoktur
-- (deploy/mariadb/users.sql); uygulama ele geçirilse bile kurallar kaldırılamaz.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS schema_migrations (
    name        VARCHAR(100) NOT NULL PRIMARY KEY,
    applied_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE users (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email           VARCHAR(190) NOT NULL UNIQUE,
    name            VARCHAR(120) NOT NULL,
    password_hash   VARCHAR(255) NOT NULL,
    role            ENUM('admin','operator','viewer') NOT NULL DEFAULT 'viewer',
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    auth_source     ENUM('local') NOT NULL DEFAULT 'local',
    totp_secret     VARCHAR(64)  NULL,
    totp_enabled    TINYINT(1)   NOT NULL DEFAULT 0,
    totp_last_step  BIGINT       NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login_at   DATETIME     NULL
) ENGINE=InnoDB;

CREATE TABLE login_attempts (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    email       VARCHAR(190) NOT NULL,
    ip          VARCHAR(45)  NOT NULL,
    success     TINYINT(1)   NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_login_recent (email, created_at),
    KEY idx_login_ip (ip, created_at)
) ENGINE=InnoDB;

CREATE TABLE settings (
    k  VARCHAR(64)   NOT NULL PRIMARY KEY,
    v  VARCHAR(2000) NOT NULL
) ENGINE=InnoDB;

-- Yıl bazlı kod sayaçları (TLP-2026-0001 gibi).
CREATE TABLE sequences (
    name  VARCHAR(8)        NOT NULL,
    year  SMALLINT UNSIGNED NOT NULL,
    last  INT UNSIGNED      NOT NULL,
    PRIMARY KEY (name, year)
) ENGINE=InnoDB;

-- Yalnızca eklenebilir denetim izi (002_core_triggers.sql UPDATE/DELETE'i engeller).
CREATE TABLE audit_log (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id      INT UNSIGNED NULL,
    action       VARCHAR(64)  NOT NULL,
    entity       VARCHAR(32)  NOT NULL,
    entity_id    VARCHAR(32)  NULL,
    detail       TEXT NULL,
    ip           VARCHAR(45)  NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_audit_entity (entity, entity_id),
    KEY idx_audit_time (created_at)
) ENGINE=InnoDB;

-- Gönderilen (ya da gönderilemeyen) e-postalar; aynı uyarının tekrarını önler.
CREATE TABLE mail_log (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kind       VARCHAR(32)  NOT NULL,
    ref        VARCHAR(64)  NULL,
    recipient  VARCHAR(190) NOT NULL,
    user_id    INT UNSIGNED NULL,
    subject    VARCHAR(255) NOT NULL,
    status     ENUM('sent','failed','skipped') NOT NULL,
    error      VARCHAR(500) NULL,
    sent_on    DATE         NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_mail_ref (kind, ref, sent_on)
) ENGINE=InnoDB;

INSERT INTO settings (k, v) VALUES
  ('org_name', 'Kurum adı'),
  ('org_address', ''),
  ('org_contact', ''),
  ('org_phone', ''),
  ('require_2fa', '0'),
  ('retention_days', '730'),
  ('silent_hours', '6'),
  ('verify_days', '7');
