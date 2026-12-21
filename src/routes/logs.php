<?php
declare(strict_types=1);

use Damga\Audit;
use Damga\Auth;
use Damga\Db;
use Damga\Exporter;
use Damga\HttpError;
use Damga\Sealer;
use Damga\Sources;
use Damga\Store;
use Damga\Verifier;
use Damga\View;

$I = '(?<id>\d+)';
$C = '(?<code>TLP-\d{4}-\d{4})';

/** Arşivden ya da paketten dosya gönderir. */
$sendFile = static function (string $path, string $name, string $type): never {
    if (!is_file($path) || !is_readable($path)) {
        throw new HttpError(404, 'Dosya bulunamadı ya da saklama süresi dolduğu için silindi.');
    }
    header('Content-Type: ' . $type);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"');
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
};

$sealRow = static function (string $id): array {
    return Db::one(
        'SELECT s.*, src.name AS source_name, src.host, t.gen_time, t.serial, t.token_path, t.token_sha256, t.tsa_name, t.mode AS tsa_mode,
                p.created_at AS purged_at
           FROM seals s JOIN sources src ON src.id = s.source_id
           LEFT JOIN stamps t ON t.seal_id = s.id LEFT JOIN purges p ON p.seal_id = s.id WHERE s.id = ?',
        [(int) $id]
    ) ?? throw new HttpError(404);
};

return [
    // ---------------------------------------------------------------- Kaynaklar
    ['GET', '/sources', static function () {
        Auth::require('view');
        return View::render('sources', ['title' => 'Kaynaklar', 'sources' => Sources::all()]);
    }],

    ['GET', '/sources/new', static function () {
        Auth::require('operate');
        return View::render('source_form', ['title' => 'Yeni kaynak', 's' => ['host' => query('host'), 'is_active' => 1]]);
    }],

    ['POST', '/sources', static function () {
        Auth::require('operate');
        guard(static function () {
            $id = Sources::save($_POST);
            flash('ok', 'Kaynak eklendi. Cihazın syslog ayarını bu sunucuya yönlendirin.');
            return "/sources/$id";
        }, '/sources/new');
    }],

    ['GET', "/sources/$I", static function (string $id) {
        Auth::require('view');
        $s = Sources::find((int) $id) ?? throw new HttpError(404);
        return View::render('source', [
            'title' => $s['name'],
            's'     => $s,
            'cal'   => Sources::calendar((int) $s['id'], 60),
            'seals' => Db::all('SELECT s.*, t.gen_time, p.id AS purged FROM seals s LEFT JOIN stamps t ON t.seal_id = s.id
                                LEFT JOIN purges p ON p.seal_id = s.id WHERE s.source_id = ? ORDER BY s.id DESC LIMIT 60', [$s['id']]),
        ]);
    }],

    ['GET', "/sources/$I/edit", static function (string $id) {
        Auth::require('operate');
        $s = Sources::find((int) $id) ?? throw new HttpError(404);
        return View::render('source_form', ['title' => 'Kaynağı düzenle', 's' => $s,
            'locked' => (bool) Db::value('SELECT 1 FROM seals WHERE source_id = ? LIMIT 1', [$s['id']])]);
    }],

    ['POST', "/sources/$I", static function (string $id) {
        Auth::require('operate');
        guard(static function () use ($id) {
            Sources::find((int) $id) ?? throw new HttpError(404);
            Sources::save($_POST, (int) $id);
            flash('ok', 'Kaynak güncellendi.');
            return "/sources/$id";
        }, "/sources/$id/edit");
    }],

    // ---------------------------------------------------------------- Mühürler
    ['GET', '/seals', static function () {
        Auth::require('view');
        $where = ['1=1'];
        $args = [];
        if ($src = id_or_null(query('source'))) {
            $where[] = 's.source_id = ?';
            $args[] = $src;
        }
        $month = query('month');
        if (preg_match('/^\d{4}-\d{2}$/', $month)) {
            $where[] = "DATE_FORMAT(s.day, '%Y-%m') = ?";
            $args[] = $month;
        }
        if (query('stamp') === 'missing') {
            $where[] = 't.id IS NULL AND p.id IS NULL';
        }
        $rows = Db::all(
            'SELECT s.*, src.name AS source_name, src.host, t.gen_time, p.id AS purged
               FROM seals s JOIN sources src ON src.id = s.source_id
               LEFT JOIN stamps t ON t.seal_id = s.id LEFT JOIN purges p ON p.seal_id = s.id
              WHERE ' . implode(' AND ', $where) . ' ORDER BY s.day DESC, src.name, s.part LIMIT 500',
            $args
        );
        return View::render('seals', [
            'title'   => 'Mühürlü günler',
            'rows'    => $rows,
            'sources' => id_map(Db::all('SELECT id, name FROM sources ORDER BY name')),
            'months'  => array_column(Db::all("SELECT DISTINCT DATE_FORMAT(day, '%Y-%m') AS m FROM seals ORDER BY m DESC LIMIT 36"), 'm'),
        ]);
    }],

    ['GET', "/seals/$I", static function (string $id) use ($sealRow) {
        Auth::require('view');
        $s = $sealRow($id);
        return View::render('seal', [
            'title'    => $s['source_name'] . ' · ' . fmt_date($s['day']),
            's'        => $s,
            'prev'     => Db::one('SELECT id, day, part FROM seals WHERE source_id = ? AND id < ? ORDER BY id DESC LIMIT 1', [$s['source_id'], $s['id']]),
            'next'     => Db::one('SELECT id, day, part FROM seals WHERE source_id = ? AND id > ? ORDER BY id LIMIT 1', [$s['source_id'], $s['id']]),
            'findings' => Db::all('SELECT f.*, r.finished_at FROM verify_failures f JOIN verify_runs r ON r.id = f.run_id WHERE f.seal_id = ? ORDER BY f.id DESC LIMIT 20', [$s['id']]),
            'stampErr' => Db::all('SELECT * FROM stamp_failures WHERE seal_id = ? ORDER BY id DESC LIMIT 5', [$s['id']]),
            'cp'       => \Damga\Checkpoint::forSeal($s),
        ]);
    }],

    ['GET', "/seals/$I/file", static function (string $id) use ($sealRow, $sendFile) {
        Auth::require('operate');
        $s = $sealRow($id);
        Audit::log('seal.download', 'seal', (string) $s['id'], ['file' => $s['file_path']]);
        $sendFile(Store::archivePath($s['file_path']), $s['host'] . '_' . basename($s['file_path']), 'application/gzip');
    }],

    ['GET', "/seals/$I/token", static function (string $id) use ($sealRow, $sendFile) {
        Auth::require('view');
        $s = $sealRow($id);
        if (!$s['token_path']) {
            throw new HttpError(404, 'Bu gün için zaman damgası yok.');
        }
        $sendFile(Store::archivePath($s['token_path']), $s['host'] . '_' . basename($s['token_path']), 'application/timestamp-reply');
    }],

    // ---------------------------------------------------------------- Doğrulama
    ['GET', '/verify', static function () {
        Auth::require('view');
        return View::render('verify', [
            'title'  => 'Doğrulama',
            'runs'   => Db::all('SELECT r.*, u.name AS user_name FROM verify_runs r LEFT JOIN users u ON u.id = r.requested_by ORDER BY r.id DESC LIMIT 50'),
            'queued' => Db::one("SELECT * FROM verify_runs WHERE status IN ('queued','running') ORDER BY id LIMIT 1"),
        ]);
    }],

    ['POST', '/verify', static function () {
        $u = Auth::require('operate');
        guard(static function () use ($u) {
            $id = Verifier::queue((int) $u['id']);
            Audit::log('verify.queue', 'verify', (string) $id);
            flash('ok', 'Doğrulama sıraya alındı. Zamanlayıcının bir sonraki çalışmasında (en geç 10 dakika) yapılır.');
        }, '/verify');
    }],

    ['GET', "/verify/$I", static function (string $id) {
        Auth::require('view');
        $r = Db::one('SELECT r.*, u.name AS user_name FROM verify_runs r LEFT JOIN users u ON u.id = r.requested_by WHERE r.id = ?', [(int) $id])
            ?? throw new HttpError(404);
        return View::render('verify_run', [
            'title' => 'Doğrulama #' . $r['id'],
            'r'     => $r,
            'fails' => Db::all('SELECT f.*, s.day, s.part, s.file_path, src.name AS source_name, src.host, c.taken_at AS cp_taken
                                  FROM verify_failures f LEFT JOIN seals s ON s.id = f.seal_id LEFT JOIN sources src ON src.id = s.source_id
                                  LEFT JOIN checkpoints c ON c.id = f.checkpoint_id WHERE f.run_id = ? ORDER BY f.id', [$r['id']]),
        ]);
    }],

    // ---------------------------------------------------------------- Dışa aktarım
    ['GET', '/exports', static function () {
        Auth::require('operate');
        return View::render('exports', ['title' => 'Talepler ve dışa aktarım',
            'rows' => Db::all('SELECT e.*, u.name AS user_name FROM exports e JOIN users u ON u.id = e.created_by ORDER BY e.id DESC')]);
    }],

    ['GET', '/exports/new', static function () {
        Auth::require('operate');
        return View::render('export_form', [
            'title'   => 'Yeni dışa aktarım',
            'sources' => Db::all('SELECT id, name, host, kind FROM sources ORDER BY is_active DESC, name'),
            'range'   => Db::one('SELECT MIN(s.day) AS first, MAX(s.day) AS last FROM seals s LEFT JOIN purges p ON p.seal_id = s.id WHERE p.id IS NULL'),
            'old'     => $_SESSION['export_old'] ?? [],
        ]);
    }],

    ['POST', '/exports', static function () {
        $u = Auth::require('operate');
        $_SESSION['export_old'] = $_POST;
        guard(static function () use ($u) {
            $code = Exporter::create($_POST, (int) $u['id']);
            unset($_SESSION['export_old']);
            flash('ok', "$code paketi hazırlandı.");
            return "/exports/$code";
        }, '/exports/new');
    }],

    ['GET', "/exports/$C", static function (string $code) {
        Auth::require('operate');
        $x = Db::one('SELECT e.*, u.name AS user_name FROM exports e JOIN users u ON u.id = e.created_by WHERE e.code = ?', [$code])
            ?? throw new HttpError(404);
        return View::render('export', [
            'title'   => $x['code'],
            'x'       => $x,
            'preview' => Exporter::preview($x),
            'sources' => Db::all('SELECT id, name, host FROM sources WHERE FIND_IN_SET(id, ?)', [$x['source_ids']]),
            'downloads' => Db::all("SELECT a.created_at, u.name FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
                                     WHERE a.entity = 'export' AND a.entity_id = ? AND a.action = 'export.download' ORDER BY a.id DESC", [$code]),
        ]);
    }],

    ['GET', "/exports/$C/download", static function (string $code) use ($sendFile) {
        Auth::require('operate');
        $x = Db::one('SELECT * FROM exports WHERE code = ?', [$code]) ?? throw new HttpError(404);
        $path = Store::exportPath($x['file_path']);
        if (is_file($path) && !hash_equals($x['file_sha256'], (string) hash_file('sha256', $path))) {
            throw new HttpError(409, 'Paket dosyası kayıtlı özetle uyuşmuyor; değiştirilmiş olabilir. Yeniden hazırlayın.');
        }
        Audit::log('export.download', 'export', $code);
        $sendFile($path, "$code.zip", 'application/zip');
    }],

    // ---------------------------------------------------------------- Rehber
    ['GET', '/howto', static function () {
        Auth::require('view');
        return View::render('howto', ['title' => 'Cihazları bağlama', 'port' => (int) Damga\Config::get('syslog_port', 514),
            'uzak' => (bool) Damga\Config::get('uzak', false)]);
    }],
];
