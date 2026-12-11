-- delimiter //
-- Ara mühür kayıtları yalnızca eklenebilir; zincir veritabanında denetlenir.

CREATE TRIGGER trg_cp_bi BEFORE INSERT ON checkpoints FOR EACH ROW
BEGIN
    DECLARE last_chain CHAR(64);
    SELECT chain INTO last_chain FROM checkpoints ORDER BY id DESC LIMIT 1;
    IF last_chain IS NULL THEN
        SET last_chain = REPEAT('0', 64);
    END IF;
    IF NEW.prev_chain <> last_chain THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ara mühür zinciri kopuk.';
    END IF;
    IF NEW.chain <> SHA2(CONCAT(NEW.prev_chain, '|', NEW.sha256), 256) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ara mühür zincir değeri hesapla uyuşmuyor.';
    END IF;
END
//

CREATE TRIGGER trg_cp_bu BEFORE UPDATE ON checkpoints FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ara mühür kayıtları değiştirilemez.';
END
//

CREATE TRIGGER trg_cp_bd BEFORE DELETE ON checkpoints FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ara mühür kayıtları silinemez.';
END
//

CREATE TRIGGER trg_cpi_bu BEFORE UPDATE ON checkpoint_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ara mühür kayıtları değiştirilemez.';
END
//

CREATE TRIGGER trg_cpi_bd BEFORE DELETE ON checkpoint_items FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Ara mühür kayıtları silinemez.';
END
//

CREATE TRIGGER trg_cps_bu BEFORE UPDATE ON checkpoint_stamps FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Zaman damgası kayıtları değiştirilemez.';
END
//

CREATE TRIGGER trg_cps_bd BEFORE DELETE ON checkpoint_stamps FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Zaman damgası kayıtları silinemez.';
END
//
