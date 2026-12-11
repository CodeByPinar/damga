<?php
declare(strict_types=1);

use Damga\Audit;
use Damga\Auth;
use Damga\Db;
use Damga\HttpError;
use Damga\Mailer;
use Damga\Notify;
use Damga\Sources;
use Damga\Status;
use Damga\Totp;
use Damga\Tsa;
use Damga\View;

$I = '(?<id>\d+)';

/** Ayarlar sayfasındaki alanlar: anahtar → [etiket, azami uzunluk]. */
const ORG_FIELDS = [
    'org_name'    => ['Kurumun unvanı', 200],
    'org_address' => ['Adres', 400],
    'org_contact' => ['Sorumlu kişi', 200],
    'org_phone'   => ['Telefon', 40],
];

/** Ayarlar formundan kurum bilgileri ile süreleri okur ve doğrular. */
$orgFromPost = static function (): array {
    $vals = [];
    foreach (ORG_FIELDS as $k => [$label, $max]) {
        $vals[$k] = trim(mb_substr(post($k), 0, $max));
    }
    if ($vals['org_name'] === '') {
        throw new \DomainException('Kurumun unvanını yazın.');
    }
    $nums = ['retention_days' => [730, 3650, 'Saklama süresi 730–3650 gün olmalı (en az 2 yıl).'],
             'silent_hours'   => [1, 168, 'Sessizlik uyarısı 1–168 saat olmalı.'],
             'verify_days'    => [1, 31, 'Doğrulama aralığı 1–31 gün olmalı.']];
    foreach ($nums as $k => [$min, $max, $msg]) {
        $v = post($k);
        if (!ctype_digit($v) || (int) $v < $min || (int) $v > $max) {
            throw new \DomainException($msg);
        }
        $vals[$k] = $v;
    }
    $cp = post('checkpoint_minutes');
    if (!ctype_digit($cp) || ((int) $cp !== 0 && ((int) $cp < 10 || (int) $cp > 1440))) {
        throw new \DomainException('Ara mühür aralığı 0 (kapalı) ya da 10–1440 dakika olmalı.');
    }
    $vals['checkpoint_minutes'] = (string) (int) $cp;
    $vals['require_2fa'] = post('require_2fa') === '1' ? '1' : '0';
    return $vals;
};

return [
    // ---------------------------------------------------------------- Oturum
    ['GET', '/login', static function () {
        if (Auth::user()) {
            redirect('/');
        }
        return View::render('login', ['title' => 'Giriş'], 'layout_bare');
    }],

    ['POST', '/login', static function () {
        $r = Auth::attempt(post('email'), (string) ($_POST['password'] ?? ''));
        if ($r === 'ok') {
            redirect('/');
        }
        if ($r === 'totp') {
            redirect('/login/2fa');
        }
        flash('error', $r === 'locked' ? 'Çok fazla hatalı deneme. Bir süre sonra yeniden deneyin.' : 'E-posta ya da parola hatalı.');
        redirect('/login');
    }],

    ['GET', '/login/2fa', static function () {
        if (!Auth::pendingTotp()) {
            redirect('/login');
        }
        return View::render('login_2fa', ['title' => 'İki aşamalı doğrulama'], 'layout_bare');
    }],

    ['POST', '/login/2fa', static function () {
        if (Auth::attemptTotp(post('code'))) {
            redirect('/');
        }
        flash('error', Auth::pendingTotp() ? 'Kod hatalı. Uygulamadaki güncel kodu girin.' : 'Süre doldu, yeniden giriş yapın.');
        redirect(Auth::pendingTotp() ? '/login/2fa' : '/login');
    }],

    ['POST', '/logout', static function () {
        Audit::log('logout', 'user', (string) Auth::id());
        Auth::logout();
        redirect('/login');
    }],

    // ---------------------------------------------------------------- Panel
    ['GET', '/', static function () {
        Auth::require('view');
        return View::render('dashboard', [
            'title'   => 'Panel',
            'checks'  => Status::checks(),
            'counts'  => Status::counts(),
            'sources' => Sources::all(true),
        ]);
    }],

    // ---------------------------------------------------------------- Yönetim
    ['GET', '/audit', static function () {
        Auth::require('admin');
        $page = max(1, (int) query('page', '1'));
        $per = 100;
        $rows = Db::all(
            'SELECT a.*, u.name AS user_name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
           ORDER BY a.id DESC LIMIT ' . $per . ' OFFSET ' . (($page - 1) * $per)
        );
        return View::render('audit', ['title' => 'Denetim izi', 'rows' => $rows, 'page' => $page, 'more' => count($rows) === $per]);
    }],

    ['GET', '/users', static function () {
        Auth::require('admin');
        return View::render('users', [
            'title' => 'Kullanıcılar',
            'users' => Db::all('SELECT id, email, name, role, is_active, last_login_at, totp_enabled FROM users ORDER BY name'),
        ]);
    }],

    ['POST', '/users', static function () {
        Auth::require('admin');
        guard(static function () {
            $email = mb_strtolower(post('email'));
            $name = post('name');
            $role = post('role');
            $pass = (string) ($_POST['password'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $name === '' || !isset(ROLES[$role])) {
                throw new \DomainException('Geçerli e-posta, ad ve rol girin.');
            }
            if (mb_strlen($pass) < 12) {
                throw new \DomainException('Parola en az 12 karakter olmalı.');
            }
            if (Db::value('SELECT 1 FROM users WHERE email = ?', [$email])) {
                throw new \DomainException('Bu e-posta zaten kayıtlı.');
            }
            $id = Db::insert('INSERT INTO users (email, name, role, password_hash) VALUES (?, ?, ?, ?)',
                [$email, mb_substr($name, 0, 120), $role, password_hash($pass, PASSWORD_DEFAULT)]);
            Audit::log('user.create', 'user', (string) $id, ['email' => $email, 'role' => $role]);
            flash('ok', "$name eklendi.");
        }, '/users');
    }],

    ['POST', "/users/$I", static function (string $id) {
        $me = Auth::require('admin');
        guard(static function () use ($id, $me) {
            $target = Db::one('SELECT * FROM users WHERE id = ?', [(int) $id]) ?? throw new HttpError(404);
            $role = post('role');
            $active = post('is_active') === '1' ? 1 : 0;
            if (!isset(ROLES[$role])) {
                throw new \DomainException('Geçersiz rol.');
            }
            if ((int) $target['id'] === (int) $me['id'] && ($role !== 'admin' || !$active)) {
                throw new \DomainException('Kendi yönetici yetkinizi kaldıramazsınız.');
            }
            $pass = (string) ($_POST['password'] ?? '');
            if ($pass !== '' && mb_strlen($pass) < 12) {
                throw new \DomainException('Parola en az 12 karakter olmalı.');
            }
            Db::exec('UPDATE users SET role = ?, is_active = ? WHERE id = ?', [$role, $active, $target['id']]);
            if ($pass !== '') {
                Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $target['id']]);
            }
            Audit::log('user.update', 'user', (string) $target['id'], ['role' => $role, 'active' => $active, 'password_reset' => $pass !== '']);
            flash('ok', "{$target['name']} güncellendi.");
        }, '/users');
    }],

    ['GET', '/settings', static function () {
        Auth::require('admin');
        return View::render('settings', ['title' => 'Ayarlar', 'fields' => ORG_FIELDS, 'transport' => Mailer::transport(),
            'mails' => Db::all('SELECT * FROM mail_log ORDER BY id DESC LIMIT 10'),
            'jobs'  => Db::all('SELECT * FROM job_runs ORDER BY id DESC LIMIT 10')]);
    }],

    ['POST', '/settings', static function () use ($orgFromPost) {
        Auth::require('admin');
        guard(static function () use ($orgFromPost) {
            $vals = $orgFromPost();
            Db::tx(static function () use ($vals) {
                foreach ($vals as $k => $v) {
                    Db::exec('REPLACE INTO settings (k, v) VALUES (?, ?)', [$k, $v]);
                }
            });
            settings_reset();
            Audit::log('settings.update', 'settings', null, $vals);
            flash('ok', 'Ayarlar kaydedildi.');
        }, '/settings');
    }],

    ['POST', '/settings/mail-test', static function () {
        $u = Auth::require('admin');
        guard(static function () use ($u) {
            if (Mailer::transport() === 'off') {
                throw new \DomainException('E-posta kapalı. Sunucudaki /etc/damga/config.php dosyasında mail.transport ayarını smtp yapın.');
            }
            $st = Notify::send('test', $u, 'Damga deneme e-postası', "Bu ileti Damga'nın e-posta ayarını denemek için gönderildi.\n");
            Audit::log('mail.test', 'settings', null, ['to' => $u['email'], 'status' => $st]);
            if ($st !== 'sent') {
                throw new \DomainException('Gönderilemedi. Ayrıntı aşağıdaki son e-postalar listesinde.');
            }
            flash('ok', "Deneme e-postası {$u['email']} adresine gönderildi.");
        }, '/settings#eposta');
    }],

    // ---------------------------------------------------------------- Hesap
    ['GET', '/me/security', static function () {
        $u = Auth::requireLogin();
        $row = Db::one('SELECT totp_enabled FROM users WHERE id = ?', [$u['id']]);
        if (!(int) $row['totp_enabled'] && empty($_SESSION['totp_setup'])) {
            $_SESSION['totp_setup'] = Totp::newSecret();
        }
        return View::render('me_security', [
            'title'   => 'Güvenlik',
            'enabled' => (int) $row['totp_enabled'] === 1,
            'secret'  => $_SESSION['totp_setup'] ?? null,
            'uri'     => isset($_SESSION['totp_setup']) ? Totp::uri($_SESSION['totp_setup'], $u['email']) : null,
        ]);
    }],

    ['POST', '/me/password', static function () {
        $u = Auth::requireLogin();
        guard(static function () use ($u) {
            $row = Db::one('SELECT password_hash FROM users WHERE id = ?', [$u['id']]);
            if (!password_verify((string) ($_POST['current'] ?? ''), $row['password_hash'])) {
                throw new \DomainException('Mevcut parola hatalı.');
            }
            $new = (string) ($_POST['new'] ?? '');
            if (mb_strlen($new) < 12) {
                throw new \DomainException('Yeni parola en az 12 karakter olmalı.');
            }
            if ($new !== (string) ($_POST['confirm'] ?? '')) {
                throw new \DomainException('Yeni parolalar eşleşmiyor.');
            }
            Db::exec('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
            session_regenerate_id(true);
            Audit::log('user.password_change', 'user', (string) $u['id']);
            flash('ok', 'Parola değiştirildi.');
        }, '/me/security');
    }],

    ['POST', '/me/2fa/enable', static function () {
        $u = Auth::requireLogin();
        guard(static function () use ($u) {
            $secret = $_SESSION['totp_setup'] ?? throw new \DomainException('Kurulum süresi doldu, sayfayı yenileyin.');
            $step = Totp::verify($secret, post('code'));
            if ($step === null) {
                throw new \DomainException('Kod doğrulanamadı. Uygulamadaki güncel 6 haneli kodu girin.');
            }
            Db::exec('UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_last_step = ? WHERE id = ?', [$secret, $step, $u['id']]);
            unset($_SESSION['totp_setup']);
            Audit::log('user.2fa_enable', 'user', (string) $u['id']);
            flash('ok', 'İki aşamalı doğrulama etkin.');
        }, '/me/security');
    }],

    ['POST', '/me/2fa/disable', static function () {
        $u = Auth::requireLogin();
        guard(static function () use ($u) {
            if (setting('require_2fa', '0') === '1' && in_array($u['role'], ['admin', 'operator'], true)) {
                throw new \DomainException('Kurum politikası gereği rolünüz için 2FA kapatılamaz.');
            }
            $row = Db::one('SELECT password_hash FROM users WHERE id = ?', [$u['id']]);
            if (!password_verify((string) ($_POST['current'] ?? ''), $row['password_hash'])) {
                throw new \DomainException('Parola hatalı.');
            }
            Db::exec('UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_last_step = NULL WHERE id = ?', [$u['id']]);
            Audit::log('user.2fa_disable', 'user', (string) $u['id']);
            flash('ok', 'İki aşamalı doğrulama kapatıldı.');
        }, '/me/security');
    }],
];
