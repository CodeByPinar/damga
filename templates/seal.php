<?php
use Damga\Auth;
use Damga\Verifier;
$label = static fn (?array $x): string => $x ? fmt_date($x['day']) . ($x['part'] > 1 ? " ({$x['part']}. parça)" : '') : '';
?>
<p class="crumbs"><a href="/seals">Mühürlü günler</a> / <a href="/sources/<?= (int) $s['source_id'] ?>"><?= e($s['source_name']) ?></a></p>
<div class="page-head">
  <div>
    <h1><?= e(fmt_date($s['day'])) ?><?= $s['part'] > 1 ? ' · ' . (int) $s['part'] . '. parça' : '' ?> <span class="muted"><?= e($s['source_name']) ?></span></h1>
    <p class="muted"><?= e($s['host']) ?> · <?= fmt_int($s['line_count']) ?> satır · mühürlendi <?= e(fmt_date($s['created_at'], true)) ?></p>
  </div>
  <div class="head-badges">
    <?php if ($s['purged_at']): ?><?= badge('muted', 'Saklama süresi doldu') ?>
    <?php else: ?>
      <?= $s['gen_time'] ? badge('ok', 'Zaman damgalı') : badge('part', 'Damga bekliyor') ?>
      <?php if (Auth::can('operate')): ?><a class="btn" href="/seals/<?= (int) $s['id'] ?>/file">Kayıt dosyası</a><?php endif; ?>
      <?php if ($s['token_path']): ?><a class="btn" href="/seals/<?= (int) $s['id'] ?>/token">Zaman damgası (.tsr)</a><?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<?php if ($s['purged_at']): ?>
<section class="card"><p>Bu günün dosyası saklama süresi dolduğu için <?= e(fmt_date($s['purged_at'], true)) ?> tarihinde silindi. Mühür kaydı ve özetler zincirin devamı için saklanıyor.</p></section>
<?php endif; ?>

<?php if ($findings): ?>
<section class="card card-crit">
  <h2>Doğrulama bulguları</h2>
  <ul class="issue-list">
    <?php foreach ($findings as $f): ?><li><b><?= e(Verifier::PROBLEMS[$f['problem']]) ?></b> · <?= e($f['detail']) ?> <span class="muted small"><a href="/verify/<?= (int) $f['run_id'] ?>">doğrulama #<?= (int) $f['run_id'] ?></a>, <?= e(fmt_date($f['finished_at'], true)) ?></span></li><?php endforeach; ?>
  </ul>
</section>
<?php endif; ?>

<div class="grid-2">
  <section class="card">
    <h2>Mühür</h2>
    <dl class="kv">
      <dt>Dosya</dt><dd class="code small"><?= e($s['file_path']) ?></dd>
      <dt>Boyut</dt><dd><?= e(fmt_bytes($s['raw_bytes'])) ?> → <?= e(fmt_bytes($s['gz_bytes'])) ?> sıkıştırılmış</dd>
      <dt>SHA-256</dt><dd class="hash"><?= e($s['sha256']) ?></dd>
      <dt>Önceki zincir</dt><dd class="hash"><?= e($s['prev_chain']) ?><?= $prev ? '<div class="small"><a href="/seals/' . (int) $prev['id'] . '">' . e($label($prev)) . '</a></div>' : '<div class="muted small">bu kaynağın ilk günü</div>' ?></dd>
      <dt>Zincir</dt><dd class="hash"><?= e($s['chain']) ?><?= $next ? '<div class="small">sonraki: <a href="/seals/' . (int) $next['id'] . '">' . e($label($next)) . '</a></div>' : '' ?></dd>
    </dl>
    <p class="muted small">Zincir = SHA-256(önceki zincir | kaynak no | gün | parça | dosya özeti). Aradan bir gün silinir ya da bir dosya değiştirilirse sonraki günlerin zinciri tutmaz.</p>
  </section>

  <section class="card">
    <h2>Zaman damgası</h2>
    <?php if ($s['gen_time']): ?>
    <dl class="kv">
      <dt>Zaman</dt><dd><?= e(fmt_date($s['gen_time'], true)) ?></dd>
      <dt>Sağlayıcı</dt><dd><?= e($s['tsa_name']) ?><?= $s['tsa_mode'] === 'local' ? ' <span class="muted small">(kurum içi)</span>' : '' ?></dd>
      <dt>Seri no</dt><dd class="code"><?= e($s['serial']) ?></dd>
      <dt>Damga dosyası</dt><dd class="code small"><?= e($s['token_path']) ?></dd>
      <dt>Damga özeti</dt><dd class="hash"><?= e($s['token_sha256']) ?></dd>
    </dl>
    <p class="muted small">Bağımsız doğrulama: <code>openssl ts -verify -data dosya.log.gz -in dosya.tsr -CAfile kok.crt</code></p>
    <?php else: ?>
      <p class="muted">Henüz zaman damgası alınmadı. Zamanlayıcı her çalışmada yeniden dener.</p>
      <?php foreach ($stampErr as $x): ?><p class="small penalty"><?= e(fmt_date($x['created_at'], true)) ?>: <?= e($x['error']) ?></p><?php endforeach; ?>
    <?php endif; ?>
  </section>
</div>

<section class="card">
  <h2>Ara mühürler</h2>
  <?php if ($cp['n']): ?>
    <p>Bu dosya gün içinde <strong><?= (int) $cp['n'] ?></strong> kez ara mühürlendi: ilki <?= e(fmt_date((string) $cp['first'], true)) ?>, sonuncusu <?= e(fmt_date((string) $cp['last'], true)) ?> (ilk <?= e(fmt_bytes($cp['bytes'])) ?>).
    <?= $findings && in_array('checkpoint', array_column($findings, 'problem'), true) ? '' : 'Mühürlü dosya bu ara mühürlerdeki özetlerle başlıyor.' ?></p>
    <p class="muted small">Ara mühür, açık gün dosyasının o ana kadarki içeriğinin özetidir ve zaman damgası alır. Kaydın fark edilmeden değiştirilebileceği süreyi ara mühür aralığıyla sınırlar.</p>
  <?php else: ?>
    <p class="muted">Bu gün için ara mühür yok<?= Damga\Checkpoint::minutes() ? '' : ' (ara mühür kapalı)' ?>. Gün yalnızca kapanınca mühürlendi.</p>
  <?php endif; ?>
</section>
