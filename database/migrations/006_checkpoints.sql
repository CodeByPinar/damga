-- Saatlik ara mühür. Açık (henüz mühürlenmemiş) gün dosyalarının o ana
-- kadarki içeriğinin özeti alınır, tek bir metin dosyasına yazılır, zincire
-- eklenir ve zaman damgası alınır. Gün kapanıp mühürlenince dosyanın bu
-- özetlerle başladığı doğrulanır: kaydın değiştirilebileceği süre ara mühür
-- aralığıyla (varsayılan 60 dakika) sınırlı kalır.
CREATE TABLE checkpoints (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    taken_at    DATETIME     NOT NULL,
    file_path   VARCHAR(255) NOT NULL UNIQUE,
    sha256      CHAR(64)     NOT NULL,
    prev_chain  CHAR(64)     NOT NULL,
    chain       CHAR(64)     NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cp_taken (taken_at)
) ENGINE=InnoDB;

-- Ara mühürdeki her dosya: kaynak, gün, parça ve ilk "bytes" baytın özeti.
CREATE TABLE checkpoint_items (
    checkpoint_id BIGINT UNSIGNED NOT NULL,
    source_id     INT UNSIGNED    NOT NULL,
    day           DATE            NOT NULL,
    part          SMALLINT UNSIGNED NOT NULL,
    bytes         BIGINT UNSIGNED NOT NULL,
    sha256        CHAR(64)        NOT NULL,
    PRIMARY KEY (checkpoint_id, source_id, day, part),
    KEY idx_cpi_file (source_id, day, part),
    CONSTRAINT fk_cpi_cp FOREIGN KEY (checkpoint_id) REFERENCES checkpoints(id),
    CONSTRAINT fk_cpi_source FOREIGN KEY (source_id) REFERENCES sources(id)
) ENGINE=InnoDB;

CREATE TABLE checkpoint_stamps (
    id            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    checkpoint_id BIGINT UNSIGNED NOT NULL UNIQUE,
    mode          ENUM('local','rfc3161','kamusm') NOT NULL,
    tsa_name      VARCHAR(255) NOT NULL,
    gen_time      DATETIME     NOT NULL,
    serial        VARCHAR(80)  NOT NULL,
    token_path    VARCHAR(255) NOT NULL,
    token_sha256  CHAR(64)     NOT NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_cps_cp FOREIGN KEY (checkpoint_id) REFERENCES checkpoints(id)
) ENGINE=InnoDB;

-- Doğrulama bulguları: ara mühürle tutmayan gün (seal_id) ya da bozuk ara
-- mühür kaydının kendisi (checkpoint_id).
ALTER TABLE verify_failures
    MODIFY seal_id BIGINT UNSIGNED NULL,
    ADD COLUMN checkpoint_id BIGINT UNSIGNED NULL AFTER seal_id,
    MODIFY problem ENUM('missing','hash','chain','stamp','token','checkpoint','cp') NOT NULL,
    ADD CONSTRAINT fk_vf_cp FOREIGN KEY (checkpoint_id) REFERENCES checkpoints(id);

INSERT IGNORE INTO settings (k, v) VALUES ('checkpoint_minutes', '60');
