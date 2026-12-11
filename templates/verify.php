<?php
use Damga\Auth;
?>
<div class="page-head">
  <div>
    <h1>Doğrulama</h1>
    <p class="muted">Arşivdeki her günün dosyası yeniden özetlenir ve kayıtlı özetle karşılaştırılır; zincir baştan hesaplanır, zaman damgaları openssl ile doğrulanır. <?= (int) setting('verify_days', '7') ?> günde bir kendiliğinden yapılır.</p>
  </div>
  <?php if (Auth::can('operate')): ?>
  <form method="post" action="/verify" class="actions"><?= csrf_field() ?>
    <button class="btn btn-primary"<?= $queued ? ' disabled' : '' ?>><?= $queued ? 'Sırada bekliyor' : 'Şimdi doğrula' ?></button></form>
  <?php endif; ?>
</div>

<?php if ($queued): ?><section class="card card-warn"><p>Doğrulama #<?= (int) $queued['id'] ?> <?= $queued['status'] === 'running' ? 'çalışıyor' : 'sırada' ?>. Zamanlayıcı 10 dakikada bir çalışır.</p></section><?php endif; ?>

<?php if (!$runs): ?>
  <section class="card empty"><p class="muted">Henüz doğrulama yapılmadı.</p></section>
<?php else: ?>
<div class="table-wrap">
  <table class="list">
    <thead><tr><th>No</th><th>Başlatan</th><th>Bitti</th><th class="num">Denetlenen gün</th><th>Sonuç</th></tr></thead>
    <tbody>
    <?php foreach ($runs as $r): ?>
      <tr class="<?= $r['status'] === 'done' && $r['failed'] ? 'row-crit' : '' ?>">
        <td><a href="/verify/<?= (int) $r['id'] ?>">#<?= (int) $r['id'] ?></a></td>
        <td class="small"><?= $r['trigger_kind'] === 'schedule' ? 'Zamanlayıcı' : e($r['user_name'] ?? '—') ?></td>
        <td class="small nowrap"><?= e(fmt_date($r['finished_at'], true)) ?></td>
        <td class="num"><?= fmt_int($r['checked']) ?></td>
        <td><?= $r['status'] !== 'done' ? badge('part', $r['status'] === 'running' ? 'Çalışıyor' : 'Sırada') : ($r['failed'] ? badge('crit', $r['failed'] . ' gün sorunlu') : badge('ok', 'Sağlam')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
