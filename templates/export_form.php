<?php
use Damga\Exporter;
use Damga\Sources;
$old += array_filter(['filter_text' => query('filter_text')]);
$o = static fn (string $k, string $d = '') => e(is_string($old[$k] ?? null) ? $old[$k] : $d);
$chosen = array_map('intval', is_array($old['sources'] ?? null) ? $old['sources'] : array_column($sources, 'id'));
?>
<p class="crumbs"><a href="/exports">Talepler ve dışa aktarım</a></p>
<div class="page-head"><div><h1>Yeni dışa aktarım</h1>
  <p class="muted">Yalnızca yetkili makamın yazılı talebi üzerine hazırlayın. Paket kişisel veri içerir; teslim yöntemini (KEP, şifreli ortam, elden tutanakla) talep yazısına göre seçin.</p></div></div>

<form method="post" action="/exports" class="stack" data-stepper>
  <?= csrf_field() ?>
  <fieldset class="card step" data-title="Talep yazısı">
    <legend>Talep</legend>
    <div class="row">
      <label>Talep eden makam <input name="authority" value="<?= $o('authority') ?>" maxlength="200" required placeholder="İstanbul Cumhuriyet Başsavcılığı"></label>
    </div>
    <div class="row">
      <label>Yazının sayısı <input name="letter_no" value="<?= $o('letter_no') ?>" maxlength="100" required placeholder="2026/1234 Soruşturma"></label>
      <label>Yazının tarihi <input type="date" name="letter_date" value="<?= $o('letter_date', date('Y-m-d')) ?>" required></label>
    </div>
    <label>Not <small class="muted">(isteğe bağlı: teslim şekli, ilgili kişi)</small><textarea name="note" rows="2" maxlength="1000"><?= $o('note') ?></textarea></label>
  </fieldset>

  <fieldset class="card step" data-title="Aralık ve süzgeç">
    <legend>Kayıtlar</legend>
    <div class="row">
      <label>Başlangıç <input type="date" name="date_from" value="<?= $o('date_from', $range['last'] ?? '') ?>" required min="<?= e($range['first'] ?? '') ?>" max="<?= e($range['last'] ?? '') ?>"></label>
      <label>Bitiş <input type="date" name="date_to" value="<?= $o('date_to', $range['last'] ?? '') ?>" required min="<?= e($range['first'] ?? '') ?>" max="<?= e($range['last'] ?? '') ?>"></label>
    </div>
    <p class="muted small">Saklanan kayıtlar: <?= $range['first'] ? e(fmt_date($range['first'])) . ' – ' . e(fmt_date($range['last'])) : 'henüz yok' ?>. Bugünün kaydı gün kapanınca mühürlenir. Tek pakette en fazla <?= Exporter::MAX_DAYS ?> gün.</p>
    <div class="label">Kaynaklar</div>
    <div class="checks">
      <?php foreach ($sources as $s): ?>
        <label class="check"><input type="checkbox" name="sources[]" value="<?= (int) $s['id'] ?>"<?= in_array((int) $s['id'], $chosen, true) ? ' checked' : '' ?>>
          <?= e($s['name']) ?> <span class="muted small"><?= e($s['host']) ?> · <?= e(Sources::KINDS[$s['kind']]) ?></span></label>
      <?php endforeach; ?>
    </div>
    <label>Süzgeç <small class="muted">(isteğe bağlı: IP adresi, MAC adresi ya da kullanıcı adı; boşsa aralıktaki tüm kayıtlar)</small>
      <input name="filter_text" value="<?= $o('filter_text') ?>" maxlength="100" placeholder="10.10.5.23 ya da 3c:22:fb:1a:9e:01"></label>
    <p class="muted small">IP adresi tam eşleşir (10.0.0.1 araması 10.0.0.15'i bulmaz). MAC adresi ayraçtan bağımsız aranır: 3c:22:fb…, 3C-22-FB…, 3c22.fb… aynıdır. Eşleşen satırlar ayrı bir dosyada verilir; mühürlü günlük dosyalar da pakette olduğu gibi yer alır.</p>
  </fieldset>

  <div class="btn-row"><button class="btn btn-primary" data-step-submit>Paketi hazırla</button><a class="btn btn-ghost" href="/exports">Vazgeç</a></div>
</form>
