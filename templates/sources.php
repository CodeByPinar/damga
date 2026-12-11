<?php
use Damga\Auth;
use Damga\Sources;
$hours = max(1, (int) setting('silent_hours', '6'));
?>
<div class="page-head">
  <div>
    <h1>Kaynaklar</h1>
    <p class="muted">Bu sunucuya syslog gönderen cihazlar. Cihaz, logun geldiği IP adresiyle tanınır. Tanımlanmamış bir adresten log gelirse kayıt kaybolmasın diye kaynak kendiliğinden eklenir.</p>
  </div>
  <div class="actions">
    <a class="btn" href="/howto">Cihazları bağlama</a>
    <?php if (Auth::can('operate')): ?><a class="btn btn-primary" href="/sources/new">Kaynak ekle</a><?php endif; ?>
  </div>
</div>

<?php if (!$sources): ?>
  <section class="card empty"><p class="muted">Henüz kaynak yok. İlk log geldiğinde kaynak burada görünür.</p></section>
<?php else: ?>
<div class="table-wrap">
  <table class="list">
    <thead><tr><th>Kaynak</th><th>IP adresi</th><th>Tür</th><th>Yer</th><th>Son log</th><th class="num">Bugün</th><th>Son mühürlü gün</th><th class="num">Gün</th></tr></thead>
    <tbody>
    <?php foreach ($sources as $s):
      $silent = $s['is_active'] && strtotime((string) ($s['last_seen_at'] ?? $s['created_at'])) < time() - $hours * 3600; ?>
      <tr class="<?= $silent ? 'row-crit' : '' ?><?= $s['is_active'] ? '' : ' row-muted' ?>">
        <td><a href="/sources/<?= (int) $s['id'] ?>"><b><?= e($s['name']) ?></b></a>
          <?php if ($s['auto_registered']): ?> <?= badge('part', 'Tanımsız') ?><?php endif; ?>
          <?php if (!$s['is_active']): ?> <?= badge('muted', 'Pasif') ?><?php endif; ?></td>
        <td class="code"><?= e($s['host']) ?></td>
        <td class="small"><?= e(Sources::KINDS[$s['kind']]) ?></td>
        <td class="small"><?= e($s['site'] ?? '—') ?></td>
        <td class="small nowrap<?= $silent ? ' penalty' : '' ?>"><?= e(ago($s['last_seen_at'])) ?></td>
        <td class="num small"><?= e(fmt_bytes($s['today_bytes'])) ?></td>
        <td class="small"><?= e(fmt_date($s['last_day'])) ?></td>
        <td class="num"><?= fmt_int($s['seal_n']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
