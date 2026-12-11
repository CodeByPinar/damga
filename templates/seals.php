<p class="crumbs"><a href="/">Panel</a></p>
<div class="page-head">
  <div>
    <h1>Mühürlü günler</h1>
    <p class="muted">Her kaynağın her günü, gün kapandıktan sonra sıkıştırılır, SHA-256 özeti alınır ve bir önceki güne zincirlenir. Ardından zaman damgası alınır. Bu kayıtlar değiştirilemez ve silinemez; dosyalar yalnızca saklama süresi dolunca silinir.</p>
  </div>
</div>

<form class="filters" method="get" action="/seals" data-autosubmit>
  <label>Kaynak <select name="source"><?= options($sources, query('source'), 'Tümü') ?></select></label>
  <label>Ay <select name="month"><?= options(array_combine($months, $months) ?: [], query('month'), 'Tümü') ?></select></label>
  <label>Damga <select name="stamp"><?= options(['missing' => 'Damga bekleyenler'], query('stamp'), 'Tümü') ?></select></label>
  <button class="btn">Süz</button>
</form>

<?php if (!$rows): ?>
  <section class="card empty"><p class="muted">Bu süzgeçte kayıt yok.</p></section>
<?php else: ?>
<div class="table-wrap">
  <table class="list">
    <thead><tr><th>Gün</th><th>Kaynak</th><th class="num">Satır</th><th class="num">Boyut</th><th>SHA-256</th><th>Zincir</th><th>Zaman damgası</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="nowrap"><a href="/seals/<?= (int) $r['id'] ?>"><?= e(fmt_date($r['day'])) ?></a><?= $r['part'] > 1 ? ' <span class="muted small">' . (int) $r['part'] . '. parça</span>' : '' ?></td>
        <td><?= e($r['source_name']) ?> <span class="muted small code"><?= e($r['host']) ?></span></td>
        <td class="num"><?= fmt_int($r['line_count']) ?></td>
        <td class="num small"><?= e(fmt_bytes($r['gz_bytes'])) ?></td>
        <td class="hash small"><?= e(short_hash($r['sha256'])) ?></td>
        <td class="hash small"><?= e(short_hash($r['chain'])) ?></td>
        <td class="small nowrap"><?= $r['purged'] ? badge('muted', 'Silindi') : ($r['gen_time'] ? e(fmt_date($r['gen_time'], true)) : badge('part', 'Bekliyor')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php if (count($rows) === 500): ?><p class="muted small">İlk 500 kayıt gösteriliyor; kaynak ya da ay seçerek daraltın.</p><?php endif; ?>
<?php endif; ?>
