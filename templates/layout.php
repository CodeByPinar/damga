<?php
use Damga\Auth;
use Damga\Db;
$me = Auth::user();
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
// Gruplu kenar çubuğu: [başlık => [href => [etiket, yetki, rozet-anahtarı, ikon]]]
$groups = [
    'Genel' => [
        '/' => ['Panel', 'view', null, 'home'],
    ],
    'Kayıtlar' => [
        '/sources' => ['Kaynaklar', 'view', 'sources', 'server'],
        '/seals'   => ['Mühürlü günler', 'view', 'unstamped', 'lock'],
        '/verify'  => ['Doğrulama', 'view', 'verify', 'shield'],
    ],
    'Talepler' => [
        '/exports' => ['Dışa aktarım', 'operate', null, 'inbox'],
    ],
    'Yardım' => [
        '/howto' => ['Cihazları bağlama', 'view', null, 'doc'],
    ],
    'Yönetim' => [
        '/users'    => ['Kullanıcılar', 'admin', null, 'users'],
        '/settings' => ['Ayarlar', 'admin', null, 'sliders'],
        '/audit'    => ['Denetim izi', 'admin', null, 'history'],
    ],
];
$badges = [];
if ($me) {
    // Kenar çubuğu sayaçları: tek sorgu.
    $b = Db::one(
        "SELECT (SELECT COUNT(*) FROM sources WHERE is_active = 1 AND (auto_registered = 1
                    OR COALESCE(last_seen_at, created_at) < NOW() - INTERVAL ? HOUR)) AS sources,
                (SELECT COUNT(*) FROM seals s LEFT JOIN stamps t ON t.seal_id = s.id LEFT JOIN purges p ON p.seal_id = s.id
                  WHERE t.id IS NULL AND p.id IS NULL) AS unstamped,
                (SELECT failed FROM verify_runs WHERE status = 'done' ORDER BY id DESC LIMIT 1) AS verify",
        [max(1, (int) setting('silent_hours', '6'))]
    );
    $badges = array_map('intval', $b ?? []);
}
// En uzun eşleşen bağlantı etkin sayılır.
$best = '';
foreach ($groups as $items) {
    foreach (array_keys($items) as $href) {
        $hit = $href === '/' ? $path === '/' : ($path === $href || str_starts_with($path, $href . '/') || str_starts_with($path, $href . '.'));
        if ($hit && strlen($href) > strlen($best)) {
            $best = $href;
        }
    }
}
?><!doctype html>
<html lang="tr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title><?= e($title ?? 'Damga') ?> · Damga</title>
<script src="/assets/theme.js"></script>
<link rel="stylesheet" href="/assets/app.css">
<link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
<script src="/assets/app.js" defer></script>
</head>
<body>
<a class="skip" href="#icerik">İçeriğe geç</a>
<div class="shell<?= $me ? '' : ' no-side' ?>">
<?php if ($me): ?>
  <aside class="side" id="yan-menu">
    <a class="brand" href="/">
      <span class="brand-mark">D</span>
      <span class="brand-text"><b>Damga</b><small><?= e(setting('org_name')) ?></small></span>
    </a>
    <nav class="side-nav" aria-label="Ana menü">
      <?php foreach ($groups as $g => $items):
        $visible = array_filter($items, static fn ($i) => Auth::can($i[1]));
        if (!$visible) continue; ?>
        <div class="side-group">
          <p class="side-title"><?= e($g) ?></p>
          <?php foreach ($visible as $href => [$label, $_, $badge, $ic]): $n = $badge ? ($badges[$badge] ?? 0) : 0; ?>
            <a href="<?= e($href) ?>"<?= $best === $href ? ' class="on" aria-current="page"' : '' ?>>
              <?= icon($ic) ?>
              <span class="lbl"><?= e($label) ?></span>
              <?php if ($n): ?><span class="side-badge<?= $badge === 'unstamped' ? ' soft' : '' ?>"><?= $n ?></span><?php endif; ?>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    </nav>
    <p class="side-foot">5651 · v<?= e(DAMGA_VERSION) ?></p>
  </aside>
  <button class="scrim" type="button" data-menu aria-label="Menüyü kapat" tabindex="-1"></button>
<?php endif; ?>
  <div class="main">
    <?php if ($me): ?>
    <header class="top">
      <button class="icon-btn menu-btn" type="button" data-menu aria-controls="yan-menu" aria-label="Menü"><?= icon('menu') ?></button>
      <?php if (Auth::can('operate')): ?>
      <form class="top-search" method="get" action="/exports/new" role="search">
        <?= icon('search') ?>
        <input type="search" name="filter_text" placeholder="IP ya da MAC adresi ara…" aria-label="Kayıtlarda IP ya da MAC adresi ara" minlength="3" maxlength="100">
      </form>
      <?php else: ?><div class="top-search"></div><?php endif; ?>
      <div class="top-right">
        <button class="icon-btn theme-btn" type="button" data-theme-toggle aria-label="Açık / koyu tema" title="Açık / koyu tema"><?= icon('moon', 'only-light') ?><?= icon('sun', 'only-dark') ?></button>
        <a class="who" href="/me/security" title="Hesap ve güvenlik">
          <span class="avatar"><?= e(initials($me['name'])) ?></span>
          <span class="who-text"><b><?= e($me['name']) ?></b><small><?= e(ROLES[$me['role']]) ?><?= (int) ($me['totp_enabled'] ?? 0) ? ' · 2FA' : '' ?></small></span>
        </a>
        <form method="post" action="/logout"><?= csrf_field() ?><button class="icon-btn" aria-label="Çıkış" title="Çıkış"><?= icon('logout') ?></button></form>
      </div>
    </header>
    <?php endif; ?>
    <main class="wrap" id="icerik">
      <?php foreach (take_flashes() as $f): ?>
        <div class="flash flash-<?= e($f['type']) ?>" role="status"><?= icon($f['type'] === 'ok' ? 'check' : 'alert') ?><span><?= e($f['message']) ?></span></div>
      <?php endforeach; ?>
      <?= $content ?>
    </main>
    <footer class="foot muted">Damga <?= e(DAMGA_VERSION) ?> · 5651 erişim kayıtlarını saklama ve mühürleme · <?= e(setting('org_name')) ?></footer>
  </div>
</div>
</body>
</html>
