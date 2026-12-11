<?php
use Damga\Auth;
use Damga\Sources;
use Damga\Tsa;
$tone = ['ok' => 'card-ok', 'warn' => 'card-warn', 'crit' => 'card-crit'];
$bad = array_filter($checks, static fn ($c) => $c[0] !== 'ok');
?>
<div class="page-head">
  <div>
    <h1>Panel</h1>
    <p class="muted"><?= e(setting('org_name')) ?> · 5651 erişim kayıtları · <?= e(Tsa::label()) ?></p>
  </div>
  <?php if (Auth::can('operate')): ?>
  <div class="actions">
    <a class="btn" href="/sources/new">Kaynak ekle</a>
    <a class="btn btn-primary" href="/exports/new">Kayıt talebi karşıla</a>
  </div>
  <?php endif; ?>
</div>

<section class="kpis five">
  <a class="kpi" href="/sources"><span class="kpi-label">Etkin kaynak</span><span class="kpi-value"><?= (int) $counts['sources'] ?></span>
    <span class="kpi-note">bugün <?= e(fmt_bytes($counts['today_bytes'])) ?> log</span></a>
  <a class="kpi" href="/seals"><span class="kpi-label">Saklanan gün</span><span class="kpi-value"><?= fmt_int($counts['kept']) ?></span>
    <span class="kpi-note"><?= e(fmt_bytes($counts['kept_bytes'])) ?> sıkıştırılmış</span></a>
  <div class="kpi"><span class="kpi-label">Son 30 günde satır</span><span class="kpi-value"><?= fmt_int($counts['lines30']) ?></span></div>
  <a class="kpi <?= $checks['verify'][0] === 'crit' ? 'kpi-crit' : ($checks['verify'][0] === 'warn' ? 'kpi-warn' : '') ?>" href="/verify"><span class="kpi-label">Son doğrulama</span>
    <span class="kpi-value"><?= $checks['verify'][0] === 'ok' ? 'Sağlam' : ($checks['verify'][0] === 'crit' ? 'Sorunlu' : '—') ?></span>
    <span class="kpi-note"><?= e($checks['verify'][1]) ?></span></a>
  <?php if (Auth::can('operate')): ?>
  <a class="kpi" href="/exports"><span class="kpi-label">Karşılanan talep</span><span class="kpi-value"><?= (int) $counts['exports'] ?></span></a>
  <?php else: ?>
  <div class="kpi"><span class="kpi-label">Karşılanan talep</span><span class="kpi-value"><?= (int) $counts['exports'] ?></span></div>
  <?php endif; ?>
</section>

<div class="grid-2 wide-left">
  <section class="card">
    <div class="section-head"><h2>Kaynaklar · son 30 gün</h2><a class="btn-link small" href="/sources">Tümü</a></div>
    <?php if (!$sources): ?>
      <div class="empty"><p class="muted">Henüz kaynak yok. Güvenlik duvarınızı ve DHCP sunucunuzu bu sunucuya syslog gönderecek şekilde ayarlayın; ilk log geldiğinde kaynak kendiliğinden görünür.</p>
        <p><a class="btn" href="/howto">Cihazları bağlama rehberi</a></p></div>
    <?php else: ?>
    <div class="cal-list">
      <?php foreach ($sources as $s): $cal = Sources::calendar((int) $s['id'], 30); ?>
      <div class="cal-row">
        <a class="cal-name" href="/sources/<?= (int) $s['id'] ?>"><b><?= e($s['name']) ?></b>
          <span class="muted small"><?= e($s['host']) ?> · son log <?= e(ago($s['last_seen_at'])) ?></span></a>
        <div class="cal" role="img" aria-label="<?= e($s['name']) ?> son 30 gün">
          <?php foreach ($cal as $d => $st): ?><span class="day d-<?= $st ?>" title="<?= e(fmt_date($d) . ': ' . Sources::DAY_LABELS[$st]) ?>"></span><?php endforeach; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="cal-legend small muted">
      <?php foreach (['sealed', 'unstamped', 'failed', 'none', 'today'] as $k): ?><span><span class="day d-<?= $k ?>"></span><?= e(Sources::DAY_LABELS[$k]) ?></span><?php endforeach; ?>
    </div>
    <?php endif; ?>
  </section>

  <section class="card">
    <div class="section-head"><h2>Durum</h2><?= $bad ? badge(array_filter($bad, static fn ($c) => $c[0] === 'crit') ? 'crit' : 'part', count($bad) . ' konu') : badge('ok', 'Her şey yolunda') ?></div>
    <ul class="status-list">
      <?php foreach ($checks as $k => [$st, $head, $text, $href]): ?>
      <li class="chk chk-<?= $st ?>">
        <?= icon($st === 'ok' ? 'check' : 'alert') ?>
        <div><a href="<?= e($href) ?>"><b><?= e($head) ?></b></a><div class="muted small"><?= e($text) ?></div></div>
      </li>
      <?php endforeach; ?>
    </ul>
  </section>
</div>
