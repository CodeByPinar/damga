<div class="login-card">
  <div class="login-head">
    <span class="brand-mark big">D</span>
    <div>
      <h1>Doğrulama kodu</h1>
      <p class="muted">Kimlik doğrulayıcı uygulamanızdaki 6 haneli kodu girin.</p>
    </div>
  </div>
  <form method="post" action="/login/2fa" class="stack">
    <?= csrf_field() ?>
    <label>Kod <input name="code" inputmode="numeric" pattern="\d{6}" maxlength="6" autocomplete="one-time-code" required autofocus></label>
    <button class="btn btn-primary">Doğrula</button>
  </form>
  <p class="muted small">Kod 5 dakika içinde girilmezse yeniden parola istenir.</p>
</div>
