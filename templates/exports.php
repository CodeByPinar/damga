<div class="page-head">
  <div>
    <h1>Talepler ve dışa aktarım</h1>
    <p class="muted">Savcılık, mahkeme ya da kolluk gibi yetkili bir makam kayıt istediğinde paket burada hazırlanır. Her paket; talep yazısı, aralık, süzgeç ve hazırlayan kişiyle birlikte kaydedilir. Bu kayıtlar değiştirilemez ve silinemez.</p>
  </div>
  <div class="actions"><a class="btn btn-primary" href="/exports/new">Yeni dışa aktarım</a></div>
</div>

<?php if (!$rows): ?>
  <section class="card empty"><p class="muted">Henüz dışa aktarım yok.</p></section>
<?php else: ?>
<div class="table-wrap">
  <table class="list">
    <thead><tr><th>Kod</th><th>Talep eden</th><th>Yazı</th><th>Aralık</th><th>Süzgeç</th><th class="num">Satır</th><th>Hazırlayan</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $x): ?>
      <tr>
        <td class="code"><a href="/exports/<?= e($x['code']) ?>"><?= e($x['code']) ?></a></td>
        <td><?= e($x['authority']) ?></td>
        <td class="small"><?= e($x['letter_no']) ?><div class="muted"><?= e(fmt_date($x['letter_date'])) ?></div></td>
        <td class="small nowrap"><?= e(fmt_date($x['date_from'])) ?> – <?= e(fmt_date($x['date_to'])) ?></td>
        <td class="code small"><?= e($x['filter_text'] ?? '—') ?></td>
        <td class="num"><?= fmt_int($x['lines_matched']) ?></td>
        <td class="small"><?= e($x['user_name']) ?><div class="muted"><?= e(fmt_date($x['created_at'], true)) ?></div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
