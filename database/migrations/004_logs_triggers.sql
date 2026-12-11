-- delimiter //
-- Bu dosyadaki ifadeler "//" satırlarıyla ayrılır (bin/migrate.php).
-- Mühür, damga, silme ve dışa aktarım kayıtları yalnızca eklenebilir.

CREATE TRIGGER trg_seal_bi BEFORE INSERT ON seals FOR EACH ROW
BEGIN
    DECLARE last_chain CHAR(64);
    SELECT chain INTO last_chain FROM seals
     WHERE source_id = NEW.source_id ORDER BY id DESC LIMIT 1;
    IF last_chain IS NULL THEN
        SET last_chain = REPEAT('0', 64);
    END IF;
    IF NEW.day >= CURDATE() + INTERVAL 1 DAY THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Gelecek bir gün mühürlenemez.';
    END IF;
    IF NEW.prev_chain <> last_chain THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Zincir kopuk: önceki zincir değeri son mühürle eşleşmiyor.';
    END IF;
    IF NEW.sha256 NOT REGEXP '^[0-9a-f]{64}$' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Dosya özeti 64 haneli küçük harf onaltılık olmalı.';
    END IF;
    IF NEW.chain <> SHA2(CONCAT(NEW.prev_chain, '|', NEW.source_id, '|', NEW.day, '|', NEW.part, '|', NEW.sha256), 256) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Zincir değeri hesapla uyuşmuyor.';
    END IF;
END
//

CREATE TRIGGER trg_seal_bu BEFORE UPDATE ON seals FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Mühür kayıtları değiştirilemez.';
END
//

CREATE TRIGGER trg_seal_bd BEFORE DELETE ON seals FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Mühür kayıtları silinemez.';
END
//

CREATE TRIGGER trg_stamp_bu BEFORE UPDATE ON stamps FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Zaman damgası kayıtları değiştirilemez.';
END
//

CREATE TRIGGER trg_stamp_bd BEFORE DELETE ON stamps FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Zaman damgası kayıtları silinemez.';
END
//

-- Saklama süresi dolmadan silme yok. Süre ayarlardan okunur ve 730 günden
-- kısa olamaz; ayar düşürülmüş olsa bile tetikleyici 730'u uygular.
CREATE TRIGGER trg_purge_bi BEFORE INSERT ON purges FOR EACH ROW
BEGIN
    DECLARE d DATE;
    DECLARE keep_days INT;
    SELECT day INTO d FROM seals WHERE id = NEW.seal_id;
    SELECT GREATEST(730, CAST(v AS UNSIGNED)) INTO keep_days FROM settings WHERE k = 'retention_days';
    IF keep_days IS NULL THEN
        SET keep_days = 730;
    END IF;
    IF d >= CURDATE() - INTERVAL keep_days DAY THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Saklama süresi dolmamış bir gün silinemez.';
    END IF;
    SET NEW.retention_days = keep_days;
END
//

CREATE TRIGGER trg_purge_bu BEFORE UPDATE ON purges FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Silme kayıtları değiştirilemez.';
END
//

CREATE TRIGGER trg_purge_bd BEFORE DELETE ON purges FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Silme kayıtları silinemez.';
END
//

CREATE TRIGGER trg_settings_retention_bi BEFORE INSERT ON settings FOR EACH ROW
BEGIN
    IF NEW.k = 'retention_days' AND (NEW.v NOT REGEXP '^[0-9]+$' OR CAST(NEW.v AS UNSIGNED) < 730) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Saklama süresi en az 730 gün (2 yıl) olmalı.';
    END IF;
END
//

CREATE TRIGGER trg_settings_retention_bu BEFORE UPDATE ON settings FOR EACH ROW
BEGIN
    IF NEW.k = 'retention_days' AND (NEW.v NOT REGEXP '^[0-9]+$' OR CAST(NEW.v AS UNSIGNED) < 730) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Saklama süresi en az 730 gün (2 yıl) olmalı.';
    END IF;
END
//

CREATE TRIGGER trg_vr_bu BEFORE UPDATE ON verify_runs FOR EACH ROW
BEGIN
    IF OLD.status = 'done' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Tamamlanmış doğrulama kaydı değiştirilemez.';
    END IF;
END
//

CREATE TRIGGER trg_vr_bd BEFORE DELETE ON verify_runs FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Doğrulama kayıtları silinemez.';
END
//

CREATE TRIGGER trg_vf_bu BEFORE UPDATE ON verify_failures FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Doğrulama bulguları değiştirilemez.';
END
//

CREATE TRIGGER trg_vf_bd BEFORE DELETE ON verify_failures FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Doğrulama bulguları silinemez.';
END
//

CREATE TRIGGER trg_export_bi BEFORE INSERT ON exports FOR EACH ROW
BEGIN
    IF NEW.date_to < NEW.date_from THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Bitiş tarihi başlangıçtan önce olamaz.';
    END IF;
    IF TRIM(NEW.authority) = '' OR TRIM(NEW.letter_no) = '' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Dışa aktarım için talep eden makam ve yazı sayısı zorunlu.';
    END IF;
END
//

CREATE TRIGGER trg_export_bu BEFORE UPDATE ON exports FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Dışa aktarım kayıtları değiştirilemez.';
END
//

CREATE TRIGGER trg_export_bd BEFORE DELETE ON exports FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Dışa aktarım kayıtları silinemez.';
END
//

CREATE TRIGGER trg_source_bd BEFORE DELETE ON sources FOR EACH ROW
BEGIN
    IF EXISTS (SELECT 1 FROM seals WHERE source_id = OLD.id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Mühürlenmiş günü olan kaynak silinemez; pasife alın.';
    END IF;
END
//

CREATE TRIGGER trg_source_bu BEFORE UPDATE ON sources FOR EACH ROW
BEGIN
    IF NEW.host <> OLD.host AND EXISTS (SELECT 1 FROM seals WHERE source_id = OLD.id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Mühürlenmiş günü olan kaynağın IP adresi değiştirilemez; yeni kaynak açın.';
    END IF;
END
//
