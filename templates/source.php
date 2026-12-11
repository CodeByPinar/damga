<?php
use Damga\Auth;
use Damga\Sources;
?>
<p class="crumbs"><a href="/sources">Kaynaklar</a></p>
<div class="page-head">
  <div>
    <h1><?= e($s['name']) ?> <span class="code muted"><?= e($s['host']) ?></span></h1>
    <p class="muted"><?= e(Sources::KINDS[$s['kind']]) ?><?= $s['site'] ? ' · ' . e($s['site']) : '' ?> · son log <?= e(ago($s['last_seen_at'])) ?></p>
  </div>
  <div class="head-badges">
    <?php if ($s['auto_registered']): ?><?= badge('part', 'Tanımsız kaynak') ?><?php endif; ?>
    <?= $s['is_active'] ? badge('ok', 'Etkin') : badge('muted', 'Pasif') ?>
    <a class="btn" href="/seals?source=<?= (int) $s['id'] ?>">Tüm günler</a>
    <?php if (Auth::can('operate')): ?><a class="btn" href="/sources/<?= (int) $s['id'] ?>/edit">Düzenle</a><?php endif; ?>
  </div>
</div>

<?php if ($s['auto_registered']): ?>
<section class="card card-warn"><p>Bu adresten log geldiği için kaynak kendiliğinden eklendi; loglar saklanıyor ve mühürleniyor. Cihazı tanıyorsanız ad ve tür verin. Tanımıyorsanız ağınızda bu adresten neden syslog gönderildiğini araştırın.</p></section>
<?php endif; ?>

<section class="card">
  <div class="section-head"><h2>Son 60 gün</h2></div>
  <div class="cal cal-big" role="img" aria-label="Son 60 gün">
    <?php foreach ($cal as $d => $st): ?><span class="day d-<?= $st ?>" title="<?= e(fmt_date($d) . ': ' . Sources::DAY_LABELS[$st]) ?>"></span><?php endforeach; ?>
  </div>
  <div class="cal-legend small muted">
    <?php foreach (Sources::DAY_LABELS as $k => $l): ?><span><span class="day d-<?= $k ?>"></span><?= e($l) ?></span><?php endforeach; ?>
  </div>
</section>

<section class="card">
  <div class="section-head"><h2>Mühürlü günler</h2><span class="muted small">son 60</span></div>
  <?php if (!$seals): ?>
    <p class="muted">Henüz mühürlenmiş gün yok. Gün kapandıktan sonra zamanlayıcının ilk çalışmasında mühürlenir.</p>
  <?php else: ?>
  <div class="table-wrap">
    <table class="list">
      <thead><tr><th>Gün</th><th class="num">Satır</th><th class="num">Boyut</th><th>SHA-256</th><th>Zaman damgası</th></tr></thead>
      <tbody>
      <?php foreach ($seals as $r): ?>
        <tr>
          <td class="nowrap"><a href="/seals/<?= (int) $r['id'] ?>"><?= e(fmt_date($r['day'])) ?></a><?= $r['part'] > 1 ? ' <span class="muted small">' . (int) $r['part'] . '. parça</span>' : '' ?></td>
          <td class="num"><?= fmt_int($r['line_count']) ?></td>
          <td class="num small"><?= e(fmt_bytes($r['gz_bytes'])) ?></td>
          <td class="hash small"><?= e(short_hash($r['sha256'])) ?></td>
          <td class="small"><?= $r['purged'] ? badge('muted', 'Silindi') : ($r['gen_time'] ? e(fmt_date($r['gen_time'], true)) : badge('part', 'Bekliyor')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<?php if ($s['note']): ?><section class="card"><h2>Not</h2><p class="pre"><?= e($s['note']) ?></p></section><?php endif; ?>
