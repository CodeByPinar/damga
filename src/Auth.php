<?php
declare(strict_types=1);

namespace Damga;

final class Auth
{
    private const MAX_FAILS = 5;
    private const WINDOW_MINUTES = 15;

    /** Rol → yetenekler. Yönetici her şeyi yapar. */
    private const ABILITIES = [
        'view'    => ['admin', 'operator', 'viewer'],
        'operate' => ['admin', 'operator'],
        'admin'   => ['admin'],
    ];

    private static ?array $user = null;

    public static function startSession(): void
    {
        session_name('damga_sid');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => (bool) Config::get('secure_cookies', true),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        session_start();

        // 8 saat hareketsizlikten sonra oturum düşer.
        if (isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > 8 * 3600) {
            self::logout();
            session_start();
        }
        $_SESSION['last_seen'] = time();
    }

    /**
     * Parola adımı. Dönüş: 'ok' (oturum açıldı), 'totp' (ikinci adım bekleniyor), 'fail'.
     */
    public static function attempt(string $email, string $password): string
    {
        $email = mb_strtolower(trim($email));
        $ip = client_ip();

        $fails = (int) Db::value(
            'SELECT COUNT(*) FROM login_attempts
              WHERE success = 0 AND (email = ? OR ip = ?)
                AND created_at > NOW() - INTERVAL ' . self::WINDOW_MINUTES . ' MINUTE',
            [$email, $ip]
        );
        if ($fails >= self::MAX_FAILS) {
            throw new HttpError(429);
        }

        $user = Db::one('SELECT * FROM users WHERE email = ? AND is_active = 1', [$email]);
        if ($user !== null) {
            $ok = password_verify($password, $user['password_hash']);
        } else {
            // Kullanıcı yoksa da hash doğrulaması yap: yanıt süresi e-postanın
            // var olup olmadığını ele vermesin.
            password_verify($password, password_hash(random_bytes(16), PASSWORD_DEFAULT));
            $ok = false;
        }

        Db::exec('INSERT INTO login_attempts (email, ip, success) VALUES (?, ?, ?)', [$email, $ip, (int) $ok]);
        if (!$ok) {
            return 'fail';
        }

        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            Db::exec('UPDATE users SET password_hash = ? WHERE id = ?',
                [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }

        session_regenerate_id(true);
        if ((int) $user['totp_enabled'] === 1) {
            // Parola doğru ama oturum henüz açılmadı: ikinci adım 5 dakika içinde.
            $_SESSION['pending_uid'] = (int) $user['id'];
            $_SESSION['pending_at'] = time();
            return 'totp';
        }
        self::finishLogin((int) $user['id']);
        return 'ok';
    }

    public static function attemptTotp(string $code): bool
    {
        $uid = $_SESSION['pending_uid'] ?? null;
        if (!$uid || time() - (int) ($_SESSION['pending_at'] ?? 0) > 300) {
            unset($_SESSION['pending_uid'], $_SESSION['pending_at']);
            return false;
        }
        $fails = (int) Db::value(
            "SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND email = ? AND created_at > NOW() - INTERVAL 15 MINUTE",
            ['totp:' . $uid]
        );
        if ($fails >= self::MAX_FAILS) {
            unset($_SESSION['pending_uid'], $_SESSION['pending_at']);
            throw new HttpError(429);
        }
        $u = Db::one('SELECT id, totp_secret, totp_last_step FROM users WHERE id = ? AND is_active = 1 AND totp_enabled = 1', [$uid]);
        $step = $u ? Totp::verify($u['totp_secret'], $code, $u['totp_last_step'] === null ? null : (int) $u['totp_last_step']) : null;
        Db::exec('INSERT INTO login_attempts (email, ip, success) VALUES (?, ?, ?)', ['totp:' . $uid, client_ip(), (int) ($step !== null)]);
        if ($step === null) {
            return false;
        }
        // Aynı kod ikinci kez kullanılamasın.
        Db::exec('UPDATE users SET totp_last_step = ? WHERE id = ?', [$step, $uid]);
        unset($_SESSION['pending_uid'], $_SESSION['pending_at']);
        session_regenerate_id(true);
        self::finishLogin((int) $uid);
        return true;
    }

    public static function pendingTotp(): bool
    {
        return isset($_SESSION['pending_uid']);
    }

    private static function finishLogin(int $uid): void
    {
        $_SESSION['uid'] = $uid;
        Db::exec('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$uid]);
        self::$user = null;
        Audit::log('login', 'user', (string) $uid);
    }

    /** Yönetici ayarı açıksa, yönetici ve operatörler 2FA kurmadan çalışamaz. */
    public static function needs2faSetup(): bool
    {
        $u = self::user();
        return $u !== null && (int) ($u['totp_enabled'] ?? 0) === 0
            && in_array($u['role'], ['admin', 'operator'], true) && setting('require_2fa', '0') === '1';
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        self::$user = null;
    }

    public static function user(): ?array
    {
        if (self::$user === null && isset($_SESSION['uid'])) {
            self::$user = Db::one('SELECT id, email, name, role, totp_enabled, auth_source FROM users WHERE id = ? AND is_active = 1',
                [$_SESSION['uid']]);
            if (self::$user === null) {
                unset($_SESSION['uid']);
            }
        }
        return self::$user;
    }

    public static function id(): ?int
    {
        return isset(self::user()['id']) ? (int) self::user()['id'] : null;
    }

    public static function can(string $ability): bool
    {
        $u = self::user();
        return $u !== null && in_array($u['role'], self::ABILITIES[$ability] ?? [], true);
    }

    public static function require(string $ability): array
    {
        $u = self::user();
        if ($u === null) {
            redirect('/login');
        }
        if (self::needs2faSetup()) {
            flash('error', 'Kurum politikası gereği devam etmeden önce iki aşamalı doğrulamayı etkinleştirin.');
            redirect('/me/security');
        }
        if (!self::can($ability)) {
            throw new HttpError(403);
        }
        return $u;
    }

    /** Yalnızca oturum gerektirir; 2FA kurulum zorunluluğunu atlar (profil sayfası için). */
    public static function requireLogin(): array
    {
        return self::user() ?? redirect('/login');
    }

    /** CLI ve testler için: oturum açmadan belirli bir kullanıcıyı etkin yap. */
    public static function actAs(?array $user): void
    {
        self::$user = $user;
    }
}
