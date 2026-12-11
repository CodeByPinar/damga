<?php
use Damga\Sources;
$id = $s['id'] ?? null;
$locked = $locked ?? false;
?>
<p class="crumbs"><a href="/sources">Kaynaklar</a><?= $id ? ' / <a href="/sources/' . (int) $id . '">' . e($s['name']) . '</a>' : '' ?></p>
<div class="page-head"><div><h1><?= e($title) ?></h1>
  <p class="muted">Syslog gönderen cihaz. IP adresi, cihazın bu sunucuya log gönderdiği adres olmalı (NAT arkasındaysa sunucunun gördüğü adres).</p></div></div>

<form method="post" action="<?= $id ? '/sources/' . (int) $id : '/sources' ?>" class="card stack">
  <?= csrf_field() ?>
  <div class="row">
    <label>Ad <input name="name" value="<?= e($s['name'] ?? '') ?>" maxlength="120" required placeholder="Ana güvenlik duvarı"></label>
    <label>IP adresi
      <input name="host" value="<?= e($s['host'] ?? '') ?>" maxlength="45" required placeholder="10.0.0.1"<?= $locked ? ' readonly' : '' ?>>
      <?php if ($locked): ?><small class="muted">Mühürlenmiş günü olduğu için değiştirilemez. Cihazın adresi değiştiyse yeni kaynak açın.</small><?php endif; ?>
    </label>
  </div>
  <div class="row">
    <label>Tür <select name="kind"><?= options(Sources::KINDS, $s['kind'] ?? 'firewall') ?></select></label>
    <label>Yer <input name="site" value="<?= e($s['site'] ?? '') ?>" maxlength="120" placeholder="Merkez, Şube, Kampüs…"></label>
  </div>
  <label>Not <textarea name="note" rows="3" maxlength="500"><?= e($s['note'] ?? '') ?></textarea></label>
  <input type="hidden" name="is_active" value="0">
  <label class="check"><input type="checkbox" name="is_active" value="1"<?= ($s['is_active'] ?? 1) ? ' checked' : '' ?>> Etkin
    <small class="muted">Pasif kaynaktan log gelmezse uyarı verilmez. Gelen log yine saklanır.</small></label>
  <div class="btn-row"><button class="btn btn-primary">Kaydet</button><a class="btn btn-ghost" href="<?= $id ? '/sources/' . (int) $id : '/sources' ?>">Vazgeç</a></div>
</form>
