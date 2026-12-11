<?php
use Damga\Verifier;
?>
<p class="crumbs"><a href="/verify">Doğrulama</a></p>
<div class="page-head">
  <div>
    <h1>Doğrulama #<?= (int) $r['id'] ?></h1>
    <p class="muted"><?= $r['trigger_kind'] === 'schedule' ? 'Zamanlayıcı' : e($r['user_name'] ?? '—') ?> · <?= e(fmt_date($r['started_at'], true)) ?> – <?= e(fmt_date($r['finished_at'], true)) ?></p>
  </div>
  <div class="head-badges"><?= $r['status'] !== 'done' ? badge('part', 'Sürüyor') : ($r['failed'] ? badge('crit', $r['failed'] . ' gün sorunlu') : badge('ok', 'Sağlam')) ?></div>
</div>

<section class="kpis">
  <div class="kpi"><span class="kpi-label">Denetlenen gün</span><span class="kpi-value"><?= fmt_int($r['checked']) ?></span></div>
  <div class="kpi <?= $r['failed'] ? 'kpi-crit' : '' ?>"><span class="kpi-label">Sorunlu gün</span><span class="kpi-value"><?= fmt_int($r['failed']) ?></span></div>
</section>

<?php if (!$fails): ?>
  <section class="card card-ok"><p><?= $r['status'] === 'done' ? 'Tüm dosyalar yerinde, özetler ve zincir tutuyor, zaman damgaları doğrulandı.' : 'Doğrulama henüz bitmedi.' ?></p></section>
<?php else: ?>
<section class="card card-crit"><p>Aşağıdaki günlerde sorun var. Dosya değiştiyse ya da silindiyse, yedekten geri yükleyip doğrulamayı yeniden çalıştırın. Geri yüklenen dosyanın özeti kayıtlı özetle aynı olmalı; aynı değilse dosya bu kayıt değildir. Sorunun ne zaman ve nasıl oluştuğunu kayıt altına alın.</p></section>
<div class="table-wrap">
  <table class="list">
    <thead><tr><th>Gün</th><th>Kaynak</th><th>Sorun</th><th>Ayrıntı</th></tr></thead>
    <tbody>
    <?php foreach ($fails as $f): ?>
      <tr class="row-crit">
        <?php if ($f['seal_id']): ?>
        <td class="nowrap"><a href="/seals/<?= (int) $f['seal_id'] ?>"><?= e(fmt_date($f['day'])) ?></a></td>
        <td><?= e($f['source_name']) ?> <span class="muted small code"><?= e($f['host']) ?></span></td>
        <?php else: ?>
        <td class="nowrap"><?= e(fmt_date((string) $f['cp_taken'], true)) ?></td>
        <td class="muted">Ara mühür #<?= (int) $f['checkpoint_id'] ?></td>
        <?php endif; ?>
        <td><b><?= e(Verifier::PROBLEMS[$f['problem']]) ?></b></td>
        <td class="small"><?= e($f['detail']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
