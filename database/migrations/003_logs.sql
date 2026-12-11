-- Kaynaklar, günlük mühürler, zaman damgaları, doğrulama, saklama ve dışa aktarım.

SET NAMES utf8mb4;

-- Log gönderen cihazlar. Syslog'un geldiği IP adresiyle tanınır.
-- Tanımlanmamış bir adresten log gelirse kayıt kaybolmasın diye
-- otomatik eklenir (auto_registered = 1) ve panelde işaretlenir.
CREATE TABLE sources (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    host             VARCHAR(45)  NOT NULL UNIQUE,
    name             VARCHAR(120) NOT NULL,
    kind             ENUM('firewall','dhcp','hotspot','other') NOT NULL DEFAULT 'other',
    site             VARCHAR(120) NULL,
    note             VARCHAR(500) NULL,
    is_active        TINYINT(1)   NOT NULL DEFAULT 1,
    auto_registered  TINYINT(1)   NOT NULL DEFAULT 0,
    last_seen_at     DATETIME     NULL,
    today_bytes      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    silent_alert_at  DATETIME     NULL,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Bir kaynağın bir günlük kaydı = bir mühür. Sıkıştırılmış dosyanın
-- SHA-256 özeti ve kaynağa ait zincir değeri tutulur:
--   chain = SHA-256(önceki_zincir | kaynak_id | gün | parça | dosya_özeti)
-- Zincir tetikleyicide yeniden hesaplanır; aradan bir gün silinirse ya da
-- bir dosya değiştirilirse doğrulama bunu yakalar. Kayıtlar değiştirilemez.
CREATE TABLE seals (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    source_id   INT UNSIGNED NOT NULL,
    day         DATE         NOT NULL,
    part        SMALLINT UNSIGNED NOT NULL DEFAULT 1,
    file_path   VARCHAR(255) NOT NULL,
    raw_bytes   BIGINT UNSIGNED NOT NULL,
    gz_bytes    BIGINT UNSIGNED NOT NULL,
    line_count  INT UNSIGNED NOT NULL,
    sha256      CHAR(64)     NOT NULL,
    prev_chain  CHAR(64)     NOT NULL,
    chain       CHAR(64)     NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_seal (source_id, day, part),
    UNIQUE KEY uq_seal_file (file_path),
    KEY idx_seal_day (day),
    CONSTRAINT fk_seal_source FOREIGN KEY (source_id) REFERENCES sources(id)
) ENGINE=InnoDB;

-- RFC 3161 zaman damgası. Mühürden ayrı tutulur: zaman damgası sunucusuna
-- ulaşılamazsa mühür yine atılır, damga sonraki çalıştırmada alınır.
CREATE TABLE stamps (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    seal_id       BIGINT UNSIGNED NOT NULL UNIQUE,
    mode          ENUM('local','rfc3161') NOT NULL,
    tsa_name      VARCHAR(255) NOT NULL,
    gen_time      DATETIME     NOT NULL,
    serial        VARCHAR(80)  NOT NULL,
    token_path    VARCHAR(255) NOT NULL,
    token_sha256  CHAR(64)     NOT NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_stamp_seal FOREIGN KEY (seal_id) REFERENCES seals(id)
) ENGINE=InnoDB;

-- Zaman damgası alınamayan denemeler (panelde ve e-postada uyarı).
CREATE TABLE stamp_failures (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    seal_id    BIGINT UNSIGNED NOT NULL,
    error      VARCHAR(500) NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_sf_seal (seal_id),
    CONSTRAINT fk_sf_seal FOREIGN KEY (seal_id) REFERENCES seals(id)
) ENGINE=InnoDB;

-- Saklama süresi dolan dosyaların silinmesi. Mühür kaydı kalır; silindiği
-- bu tabloda görünür. Süresi dolmamış bir gün silinemez (tetikleyici).
CREATE TABLE purges (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    seal_id     BIGINT UNSIGNED NOT NULL UNIQUE,
    retention_days SMALLINT UNSIGNED NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_purge_seal FOREIGN KEY (seal_id) REFERENCES seals(id)
) ENGINE=InnoDB;

-- Doğrulama çalıştırmaları. Web'den istenir (queued), zamanlayıcı çalıştırır.
CREATE TABLE verify_runs (
    id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    trigger_kind  ENUM('schedule','manual') NOT NULL,
    requested_by  INT UNSIGNED NULL,
    status        ENUM('queued','running','done') NOT NULL DEFAULT 'queued',
    started_at    DATETIME NULL,
    finished_at   DATETIME NULL,
    checked       INT UNSIGNED NOT NULL DEFAULT 0,
    failed        INT UNSIGNED NOT NULL DEFAULT 0,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_vr_status (status)
) ENGINE=InnoDB;

CREATE TABLE verify_failures (
    id        BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    run_id    INT UNSIGNED NOT NULL,
    seal_id   BIGINT UNSIGNED NOT NULL,
    problem   ENUM('missing','hash','chain','stamp','token') NOT NULL,
    detail    VARCHAR(500) NOT NULL,
    KEY idx_vf_run (run_id),
    KEY idx_vf_seal (seal_id),
    CONSTRAINT fk_vf_run FOREIGN KEY (run_id) REFERENCES verify_runs(id),
    CONSTRAINT fk_vf_seal FOREIGN KEY (seal_id) REFERENCES seals(id)
) ENGINE=InnoDB;

-- Yetkili makam talebi üzerine yapılan dışa aktarımlar. Kim, hangi yazıyla,
-- hangi aralığı aldı; paketin özeti. Kayıtlar değiştirilemez ve silinemez.
CREATE TABLE exports (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code         VARCHAR(20)  NOT NULL UNIQUE,
    authority    VARCHAR(200) NOT NULL,
    letter_no    VARCHAR(100) NOT NULL,
    letter_date  DATE         NOT NULL,
    note         VARCHAR(1000) NULL,
    date_from    DATE         NOT NULL,
    date_to      DATE         NOT NULL,
    filter_text  VARCHAR(100) NULL,
    source_ids   VARCHAR(500) NOT NULL,
    files_count  INT UNSIGNED NOT NULL,
    lines_matched INT UNSIGNED NOT NULL,
    file_path    VARCHAR(255) NOT NULL,
    file_sha256  CHAR(64)     NOT NULL,
    file_bytes   BIGINT UNSIGNED NOT NULL,
    created_by   INT UNSIGNED NOT NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_export_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB;

-- Zamanlayıcının her çalışması: panelde "toplayıcı en son ne zaman çalıştı".
CREATE TABLE job_runs (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    started_at   DATETIME NOT NULL,
    finished_at  DATETIME NULL,
    sealed       INT UNSIGNED NOT NULL DEFAULT 0,
    stamped      INT UNSIGNED NOT NULL DEFAULT 0,
    purged       INT UNSIGNED NOT NULL DEFAULT 0,
    errors       TEXT NULL,
    KEY idx_job_time (started_at)
) ENGINE=InnoDB;
