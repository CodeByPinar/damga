<div class="page-head"><div><h1>Kullanıcılar</h1>
<p class="muted">Bir metni onaya sunan kişi onu onaylayamaz; bu yüzden en az iki kişi gerekir (biri düzenleyici, biri onaylayıcı).</p></div></div>

<section class="card">
  <table class="list">
    <thead><tr><th>Ad</th><th>E-posta</th><th>2FA</th><th>Rol</th><th>Durum</th><th>Son giriş</th><th>Parola sıfırla</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): $fid = 'u' . (int) $u['id']; ?>
      <tr>
        <td><?= e($u['name']) ?></td>
        <td><?= e($u['email']) ?></td>
        <td><?= (int) $u['totp_enabled'] ? '<span class="badge t-ok">Etkin</span>' : '<span class="badge t-muted">Yok</span>' ?></td>
        <td><select name="role" form="<?= $fid ?>"><?php foreach (ROLES as $k => $l): ?><option value="<?= $k ?>"<?= $u['role'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></td>
        <td><select name="is_active" form="<?= $fid ?>"><option value="1"<?= (int) $u['is_active'] ? ' selected' : '' ?>>Etkin</option><option value="0"<?= (int) $u['is_active'] ? '' : ' selected' ?>>Pasif</option></select></td>
        <td class="nowrap muted"><?= e(fmt_date($u['last_login_at'], true)) ?></td>
        <td><input type="password" name="password" form="<?= $fid ?>" placeholder="boş = değişmez" minlength="12" autocomplete="new-password"></td>
        <td><form id="<?= $fid ?>" method="post" action="/users/<?= (int) $u['id'] ?>"><?= csrf_field() ?><button class="btn">Kaydet</button></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>

<section class="card">
  <h2>Yeni kullanıcı</h2>
  <form method="post" action="/users" class="row">
    <?= csrf_field() ?>
    <label>Ad <input name="name" required maxlength="120"></label>
    <label>E-posta <input type="email" name="email" required></label>
    <label>Rol <select name="role"><?php foreach (ROLES as $k => $l): ?><option value="<?= $k ?>"<?= $k === 'viewer' ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></label>
    <label>Parola <input type="password" name="password" required minlength="12" autocomplete="new-password"></label>
    <div class="row-end"><button class="btn btn-primary">Ekle</button></div>
  </form>
</section>
