-- install.sh tarafından şablon olarak kullanılır (__..__ alanları doldurulur).
--
-- İKİ AYRI HESAP:
--   damga_migrate : şema ve tetikleyici kurar. Yalnızca bin/migrate.php kullanır.
--   damga_app     : uygulamanın kendisi. Yalnızca veri okur/yazar.
--
-- Onaylı aydınlatma metinlerini, kapatılmış başvuruları ve imha kayıtlarını
-- koruyan tetikleyicileri uygulama hesabı silemez ya da değiştiremez;
-- uygulama ele geçirilse bile bu kayıtlar sessizce değiştirilemez.

CREATE DATABASE IF NOT EXISTS __DB_NAME__ CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci;

CREATE USER IF NOT EXISTS '__MIGRATE_USER__'@'localhost' IDENTIFIED BY '__MIGRATE_PASS__';
GRANT CREATE, ALTER, DROP, INDEX, REFERENCES, TRIGGER, SELECT, INSERT, UPDATE, DELETE
   ON __DB_NAME__.* TO '__MIGRATE_USER__'@'localhost';

CREATE USER IF NOT EXISTS '__APP_USER__'@'localhost' IDENTIFIED BY '__APP_PASS__';
GRANT SELECT, INSERT, UPDATE, DELETE ON __DB_NAME__.* TO '__APP_USER__'@'localhost';

FLUSH PRIVILEGES;
