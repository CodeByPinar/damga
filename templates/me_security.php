<?php
use Damga\Auth;
$me = Auth::user();
$forced = Auth::needs2faSetup();
?>
<div class="page-head">
  <div>
    <h1>Güvenlik</h1>
    <p class="muted"><?= e($me['name']) ?> · <?= e($me['email']) ?></p>
  </div>
  <span class="badge <?= $enabled ? 't-ok' : 't-part' ?>"><?= $enabled ? '2FA etkin' : '2FA kapalı' ?></span>
</div>

<?php if ($forced): ?>
  <div class="flash flash-error">Kurum politikası gereği rolünüz için iki aşamalı doğrulama zorunlu. Devam etmek için aşağıdan etkinleştirin.</div>
<?php endif; ?>

<div class="grid-2">
  <section class="card">
    <h2>İki aşamalı doğrulama (TOTP)</h2>
    <?php if ($enabled): ?>
      <p>Girişte parolanın yanında kimlik doğrulayıcı uygulamanızdaki kod isteniyor.</p>
      <details>
        <summary>2FA'yı kapat</summary>
        <form method="post" action="/me/2fa/disable" class="inline-form">
          <?= csrf_field() ?>
          <input type="password" name="current" placeholder="Parolanız" required autocomplete="current-password">
          <button class="btn-link danger">Kapat</button>
        </form>
      </details>
    <?php else: ?>
      <ol class="small">
        <li>Bir kimlik doğrulayıcı uygulama açın (Microsoft Authenticator, Google Authenticator, Aegis, 1Password…).</li>
        <li>“Anahtarı elle gir” seçeneğiyle aşağıdaki anahtarı ekleyin (zaman tabanlı, 6 hane, 30 saniye).</li>
        <li>Uygulamanın ürettiği kodu girip etkinleştirin.</li>
      </ol>
      <p class="secret" aria-label="Gizli anahtar"><?= e(trim(chunk_split((string) $secret, 4, ' '))) ?></p>
      <p class="small muted">Hesap: <?= e($me['email']) ?> · Yayıncı: Damga<br>
        URI: <code class="small"><?= e($uri) ?></code></p>
      <form method="post" action="/me/2fa/enable" class="inline-form">
        <?= csrf_field() ?>
        <input name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" placeholder="6 haneli kod" required autocomplete="one-time-code">
        <button class="btn btn-primary">Etkinleştir</button>
      </form>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2>Parola değiştir</h2>
    <form method="post" action="/me/password" class="stack">
      <?= csrf_field() ?>
      <label>Mevcut parola <input type="password" name="current" required autocomplete="current-password"></label>
      <label>Yeni parola <small class="muted">(en az 12 karakter)</small> <input type="password" name="new" minlength="12" required autocomplete="new-password"></label>
      <label>Yeni parola (tekrar) <input type="password" name="confirm" minlength="12" required autocomplete="new-password"></label>
      <div><button class="btn">Değiştir</button></div>
    </form>
  </section>
</div>
