-- Oturum sürümü: parola ya da 2FA değişince kullanıcının diğer oturumları düşer.
-- totp_secret: şifreli değer (v1:…) düz anahtardan uzundur.

ALTER TABLE users
    MODIFY totp_secret VARCHAR(190) NULL,
    ADD COLUMN IF NOT EXISTS session_version INT UNSIGNED NOT NULL DEFAULT 1;

ALTER TABLE login_attempts
    ADD KEY IF NOT EXISTS idx_login_pair (email, ip, created_at);
