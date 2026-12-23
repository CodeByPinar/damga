<?php
declare(strict_types=1);

namespace Damga;

final class Auth
{
    /** 15 dakikadaki en fazla hatalı deneme: aynı hesap + aynı adres (2FA ve parola onayında hesap). */
    private const MAX_FAILS = 5;
    /** Aynı adresten, hangi hesap olursa olsun. */
    private const MAX_FAILS_IP = 20;
    /** Aynı hesaba, daha önce giriş yapılmamış adreslerin toplamı. */
    private const MAX_FAILS_ACCOUNT = 50;
    private const INVALID = '(geçersiz)';
    /** Kimsenin parolası olmayan rastgele değerlerin özeti (bcrypt maliyetine göre). */
    private const DUMMY = [
        10 => '$2y$10$AH7GadLCCwM/P.ZrhL96Cevu07Obpvy/11CI5P78ge5J.DKERhUAO',
        12 => '$2y$12$HDTLVb.wU0T5RCz/919Zp.dLoRpx0vpaDUVCJyfiIsqsD8oZcVY3e',
    ];
    private const WINDOW_MINUTES = 15;

    /** Rol → yetenekler. Yönetici her şeyi yapar. */
    private const ABILITIES = [
        'view'    => ['admin', 'operator', 'viewer'],
        'operate' => ['admin', 'operator'],
        'admin'   => ['admin'],
    ];

    private static ?array $user = null;

    /**
     * $create false ise yalnızca var olan oturum açılır: çerezsiz istekler
     * (tarayıcı botları, izleme) sunucuda oturum dosyası oluşturmaz.
     */
    public static function startSession(bool $create = true): void
    {
        if (!$create && !isset($_COOKIE['damga_sid'])) {
            $_SESSION = [];
            return;
        }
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
        $email = mb_strtolower(trim(mb_scrub($email)));
        $valid = strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
        // "totp:5" gibi iç anahtarlar ve uzun metinler sayaçlara yazılmasın.
        $key = $valid ? $email : self::INVALID;
        $ip = self::ipKey();

        $try = self::begin($key, $ip, [
            // Hesabın tamamını değil, bu adresten gelen denemeleri kilitle: başkası
            // yalnızca e-postayı bilerek kullanıcıyı dışarıda bırakamasın.
            ['email = ? AND ip = ?', [$key, $ip], self::MAX_FAILS],
            ['ip = ?', [$ip], self::MAX_FAILS_IP],
            // Çok sayıda adresten tek hesaba deneme. Daha önce giriş yapılmış adres etkilenmez.
            ...($valid && !self::knownIp($email, $ip) ? [['email = ?', [$email], self::MAX_FAILS_ACCOUNT]] : []),
        ]);

        $user = $valid ? Db::one('SELECT * FROM users WHERE email = ? AND is_active = 1', [$email]) : null;
        // Kullanıcı yoksa da aynı maliyette bir doğrulama yapılır: yanıt süresi
        // e-postanın kayıtlı olup olmadığını ele vermesin.
        $ok = password_verify($password, $user['password_hash'] ?? self::dummyHash()) && $user !== null;
        if (!$ok) {
            Audit::log('login.fail', 'user', $user ? (string) $user['id'] : null, ['email' => $key]);
            return 'fail';
        }
        self::succeed($try);

        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            Db::exec('UPDATE users SET password_hash = ? WHERE id = ?',
                [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
        }

        self::regenerate();
        if ((int) $user['totp_enabled'] === 1) {
            // Parola doğru ama oturum henüz açılmadı: ikinci adım 5 dakika içinde.
            $_SESSION['pending_uid'] = (int) $user['id'];
            $_SESSION['pending_at'] = time();
            $_SESSION['pending_sv'] = (int) $user['session_version'];
            return 'totp';
        }
        self::finishLogin((int) $user['id'], (int) $user['session_version']);
        return 'ok';
    }

    public static function attemptTotp(string $code): bool
    {
        $uid = $_SESSION['pending_uid'] ?? null;
        if (!$uid || time() - (int) ($_SESSION['pending_at'] ?? 0) > 300) {
            self::clearPending();
            return false;
        }
        try {
            $try = self::begin('totp:' . $uid, self::ipKey(), [['email = ?', ['totp:' . $uid], self::MAX_FAILS]]);
        } catch (HttpError $e) {
            self::clearPending();
            throw $e;
        }
        $u = Db::one('SELECT id, totp_secret, totp_last_step, session_version FROM users WHERE id = ? AND is_active = 1 AND totp_enabled = 1', [$uid]);
        // Parola adımından sonra parola değiştiyse bekleyen giriş geçersizdir.
        if (!$u || (int) $u['session_version'] !== (int) ($_SESSION['pending_sv'] ?? 0)) {
            self::clearPending();
            return false;
        }
        $step = Totp::verify(Crypt::decrypt((string) $u['totp_secret'], "totp:$uid"), $code,
            $u['totp_last_step'] === null ? null : (int) $u['totp_last_step']);
        // Aynı kod, aynı anda gelen iki istekte bile ikinci kez kullanılamasın.
        $fresh = $step !== null && Db::exec('UPDATE users SET totp_last_step = ? WHERE id = ? AND (totp_last_step IS NULL OR totp_last_step < ?)',
            [$step, $uid, $step]) === 1;
        if (!$fresh) {
            Audit::log('login.2fa_fail', 'user', (string) $uid);
            return false;
        }
        self::succeed($try);
        self::clearPending();
        self::regenerate();
        self::finishLogin((int) $uid, (int) $u['session_version']);
        return true;
    }

    public static function pendingTotp(): bool
    {
        return isset($_SESSION['pending_uid']);
    }

    private static function clearPending(): void
    {
        unset($_SESSION['pending_uid'], $_SESSION['pending_at'], $_SESSION['pending_sv']);
    }

    private static function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    private static function finishLogin(int $uid, int $version): void
    {
        $_SESSION['uid'] = $uid;
        $_SESSION['sv'] = $version;
        Db::exec('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$uid]);
        self::$user = null;
        Audit::log('login', 'user', (string) $uid);
    }

    /** Oturum içindeki parola onayı (parola değiştirme, 2FA kapatma); girişle aynı deneme sınırı. */
    public static function confirmPassword(int $uid, string $password): bool
    {
        $key = 'me:' . $uid;
        $try = self::begin($key, self::ipKey(), [['email = ?', [$key], self::MAX_FAILS]]);
        $hash = (string) Db::value('SELECT password_hash FROM users WHERE id = ?', [$uid]);
        if ($hash === '' || !password_verify($password, $hash)) {
            Audit::log('user.confirm_fail', 'user', (string) $uid);
            return false;
        }
        self::succeed($try);
        return true;
    }

    /** Yeni parola kuralı; uygun değilse DomainException. */
    public static function checkNewPassword(string $password, string $label = 'Parola'): void
    {
        if (mb_strlen($password) < 12) {
            throw new \DomainException("$label en az 12 karakter olmalı.");
        }
        if (str_contains($password, "\0")) {
            throw new \DomainException("$label geçersiz karakter içeriyor.");
        }
    }

    /**
     * Kullanıcının açık oturumlarını düşürür. $keepCurrent: işlemi yapan kişinin
     * kendi hesabıysa bu tarayıcıdaki oturum açık kalır.
     */
    public static function revokeSessions(int $uid, bool $keepCurrent = false): void
    {
        Db::exec('UPDATE users SET session_version = session_version + 1 WHERE id = ?', [$uid]);
        if ($keepCurrent && (int) ($_SESSION['uid'] ?? 0) === $uid) {
            self::regenerate();
            $_SESSION['sv'] = (int) Db::value('SELECT session_version FROM users WHERE id = ?', [$uid]);
        }
        if ((int) (self::$user['id'] ?? 0) === $uid) {
            self::$user = null;
        }
    }

    // ------------------------------------------------------------------ Deneme sayacı

    /**
     * Denemeyi ÖNCE başarısız olarak yazar, SONRA sayar: aynı anda gelen
     * istekler sınırı birlikte aşamaz. Sınır aşıldıysa kendi satırını geri
     * alır (kilit süresi uzamasın) ve 429 verir. @return int deneme no
     * @param list<array{0:string,1:list<string>,2:int}> $limits
     */
    private static function begin(string $key, string $ip, array $limits): int
    {
        $id = Db::insert('INSERT INTO login_attempts (email, ip, success) VALUES (?, ?, 0)', [$key, $ip]);
        foreach ($limits as [$where, $params, $max]) {
            $n = (int) Db::value("SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND $where
                                     AND created_at > NOW() - INTERVAL " . self::WINDOW_MINUTES . ' MINUTE', $params);
            if ($n > $max) {
                Db::exec('DELETE FROM login_attempts WHERE id = ?', [$id]);
                throw new HttpError(429);
            }
        }
        return $id;
    }

    private static function succeed(int $id): void
    {
        Db::exec('UPDATE login_attempts SET success = 1 WHERE id = ?', [$id]);
    }

    private static function knownIp(string $email, string $ip): bool
    {
        return (bool) Db::value('SELECT 1 FROM login_attempts WHERE email = ? AND ip = ? AND success = 1
                                    AND created_at > NOW() - INTERVAL 30 DAY LIMIT 1', [$email, $ip]);
    }

    /** Sayaç adresi. IPv6'da bir abone /64'ün tamamını kullanabildiği için ilk 64 bit alınır. */
    public static function ipKey(?string $ip = null): string
    {
        $ip ??= client_ip();
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $ip;
        }
        $bin = (string) inet_pton($ip);
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($bin, 12)); // IPv4 eşlemeli adres
        }
        return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    private static function dummyHash(): string
    {
        return self::DUMMY[PASSWORD_BCRYPT_DEFAULT_COST] ?? self::DUMMY[12];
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
            self::$user = Db::one('SELECT id, email, name, role, totp_enabled, auth_source FROM users WHERE id = ? AND is_active = 1 AND session_version = ?',
                [$_SESSION['uid'], (int) ($_SESSION['sv'] ?? 0)]);
            if (self::$user === null) {
                unset($_SESSION['uid'], $_SESSION['sv']);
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
            self::logDenied((int) $u['id']);
            throw new HttpError(403);
        }
        return $u;
    }

    /** Yetkisiz sayfa denemesini denetim izine yazar; kullanıcı başına 10 dakikada en çok 20 kayıt. */
    private static function logDenied(int $uid): void
    {
        $n = (int) Db::value("SELECT COUNT(*) FROM audit_log WHERE user_id = ? AND action = 'access.denied'
                                 AND created_at > NOW() - INTERVAL 10 MINUTE", [$uid]);
        if ($n < 20) {
            $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
            Audit::log('access.denied', 'page', null, ['path' => mb_substr(mb_scrub($path), 0, 200), 'method' => $_SERVER['REQUEST_METHOD'] ?? '']);
        }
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
