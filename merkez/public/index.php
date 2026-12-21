<?php
declare(strict_types=1);

// Damga Merkez paneli. Erişim nginx'te parola ile korunur (damga-musteri merkez-parola).
// Yalnızca müşterilerin durum özetlerini gösterir; loglara ve veritabanlarına erişmez.

require __DIR__ . '/../../src/bootstrap.php';

use Damga\Config;
use Damga\Merkez;

header('Content-Security-Policy: default-src \'self\'; style-src \'self\'; img-src \'self\' data:; frame-ancestors \'none\'');
header('Cache-Control: no-store');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$rows = Merkez::read((string) Config::get('merkez.kok', '/var/lib/damga-musteri'));
if ($path === '/durum.json') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($path !== '/') {
    http_response_code(404);
    exit('Bulunamadı');
}
$label = ['ok' => 'Normal', 'warn' => 'Uyarı', 'crit' => 'Sorun'];
$count = ['ok' => 0, 'warn' => 0, 'crit' => 0];
foreach ($rows as $r) {
    $count[$r['degerlendirme']['durum']]++;
}
?><!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta http-equiv="refresh" content="120">
  <title>Damga Merkez</title>
  <link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="/assets/app.css">
</head>
<body class="merkez">
<main class="merkez-page">
  <div class="page-head">
    <div>
      <h1>Damga Merkez</h1>
      <p class="muted"><?= count($rows) ?> müşteri · <?= $count['crit'] ?> sorunlu · <?= $count['warn'] ?> uyarılı · <?= e(date('d.m.Y H:i')) ?></p>
    </div>
  </div>
  <p class="muted small">Bu panel her müşterinin zamanlayıcısının yazdığı durum özetini gösterir. Müşterilerin loglarına, kaynak adreslerine ve veritabanına erişimi yoktur. Ayrıntı için müşterinin kendi paneline girin.</p>

  <?php if (!$rows): ?>
  <section class="card">
    <p class="muted">Henüz müşteri yok. Eklemek için: <code>sudo damga-musteri ekle AD --domain ALAN</code></p>
  </section>
  <?php else: ?>
  <div class="table-wrap">
    <table class="list">
      <thead><tr><th>Müşteri</th><th>Durum</th><th>Son kayıt</th><th>Son çalışma</th><th>Kaynak</th><th>Bugün</th><th>Saklanan</th><th>Zaman damgası</th><th>Disk boş</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r):
          $o = $r['ozet'] ?? [];
          $d = $r['degerlendirme'];
          $tone = ['ok' => 't-ok', 'warn' => 't-part', 'crit' => 't-crit'][$d['durum']];
          $free = $o['disk']['bos'] ?? null;
          $tot = $o['disk']['toplam'] ?? null;
      ?>
        <tr>
          <td><b><?= e($r['ad']) ?></b><br><span class="muted small"><?= e($o['kurum'] ?? '—') ?></span></td>
          <td><span class="badge <?= $tone ?>"><?= e($label[$d['durum']]) ?></span>
            <?php if ($d['sorunlar']): ?><ul class="plain small issues"><?php foreach ($d['sorunlar'] as $s): ?><li><?= e($s) ?></li><?php endforeach; ?></ul><?php endif; ?></td>
          <td><?= e(ago($o['son_kayit'] ?? null)) ?></td>
          <td><?= e(ago($o['son_calisma'] ?? null)) ?></td>
          <td><?= fmt_int($o['sayilar']['kaynak'] ?? 0) ?></td>
          <td><?= e(fmt_bytes($o['sayilar']['bugun_bayt'] ?? 0)) ?></td>
          <td><?= fmt_int($o['sayilar']['saklanan_gun'] ?? 0) ?> gün<br><span class="muted small"><?= e(fmt_bytes($o['sayilar']['saklanan_bayt'] ?? 0)) ?></span></td>
          <td><span class="small"><?= e($o['tsa'] ?? '—') ?></span><?php if (isset($o['bakiye'])): ?><br><span class="muted small">bakiye <?= fmt_int($o['bakiye']) ?></span><?php endif; ?></td>
          <td><?= $free === null ? '—' : e(fmt_bytes($free)) ?><?php if ($free !== null && $tot): ?><br><span class="muted small">%<?= (int) round($free * 100 / $tot) ?></span><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</main>
</body>
</html>
