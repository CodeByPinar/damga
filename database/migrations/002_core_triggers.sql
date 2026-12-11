-- delimiter //
-- Bu dosyadaki ifadeler "//" satırlarıyla ayrılır (bin/migrate.php).
-- Denetim izi yalnızca eklenebilir.

CREATE TRIGGER trg_audit_bu BEFORE UPDATE ON audit_log FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Denetim izi kayıtları değiştirilemez.';
END
//

CREATE TRIGGER trg_audit_bd BEFORE DELETE ON audit_log FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Denetim izi kayıtları silinemez.';
END
//
