<p class="crumbs"><a href="/exports">Talepler ve dışa aktarım</a></p>
<div class="page-head">
  <div>
    <h1><span class="code"><?= e($x['code']) ?></span> <?= e($x['authority']) ?></h1>
    <p class="muted">Yazı <?= e($x['letter_no']) ?> (<?= e(fmt_date($x['letter_date'])) ?>) · hazırlayan <?= e($x['user_name']) ?>, <?= e(fmt_date($x['created_at'], true)) ?></p>
  </div>
  <div class="head-badges"><a class="btn btn-primary" href="/exports/<?= e($x['code']) ?>/download">Paketi indir (<?= e(fmt_bytes($x['file_bytes'])) ?>)</a></div>
</div>

<div class="grid-2 wide-left">
  <section class="card">
    <h2>Paket</h2>
    <dl class="kv">
      <dt>Aralık</dt><dd><?= e(fmt_date($x['date_from'])) ?> – <?= e(fmt_date($x['date_to'])) ?></dd>
      <dt>Kaynaklar</dt><dd><?php foreach ($sources as $s): ?><div><?= e($s['name']) ?> <span class="muted small code"><?= e($s['host']) ?></span></div><?php endforeach; ?></dd>
      <dt>Süzgeç</dt><dd class="code"><?= e($x['filter_text'] ?? 'yok (tüm kayıtlar)') ?></dd>
      <dt>Gün dosyası</dt><dd><?= fmt_int($x['files_count']) ?></dd>
      <dt><?= $x['filter_text'] ? 'Eşleşen satır' : 'Satır' ?></dt><dd><?= fmt_int($x['lines_matched']) ?></dd>
      <dt>Paket özeti</dt><dd class="hash"><?= e($x['file_sha256']) ?></dd>
      <?php if ($x['note']): ?><dt>Not</dt><dd class="pre"><?= e($x['note']) ?></dd><?php endif; ?>
    </dl>
    <p class="muted small">Paket; OKU-BENI.txt (talep ve doğrulama adımları), eşleşen satırlar, mühürlü gün dosyaları, zaman damgaları, kök sertifika ve SHA256SUMS içerir. Paket özetini teslim tutanağına yazın.</p>
  </section>
  <section class="card">
    <h2>İndirmeler</h2>
    <?php if (!$downloads): ?><p class="muted">Henüz indirilmedi.</p>
    <?php else: ?><ul class="plain small"><?php foreach ($downloads as $d): ?><li><?= e(fmt_date($d['created_at'], true)) ?> · <?= e($d['name'] ?? '—') ?></li><?php endforeach; ?></ul><?php endif; ?>
  </section>
</div>

<?php if ($x['filter_text']): ?>
<section class="card">
  <div class="section-head"><h2>Eşleşen satırlar</h2><span class="muted small"><?= count($preview) < (int) $x['lines_matched'] ? 'ilk ' . count($preview) . ' / ' . fmt_int($x['lines_matched']) : fmt_int($x['lines_matched']) . ' satır' ?></span></div>
  <?php if (!$preview): ?><p class="muted">Süzgece uyan satır yok.</p>
  <?php else: ?><pre class="logview"><?= e(implode("\n", $preview)) ?></pre><?php endif; ?>
</section>
<?php endif; ?>
