<div class="auth">
  <aside class="auth-hero">
    <div class="brand-line"><span class="brand-mark">D</span> Damga</div>
    <div>
      <h2>5651 erişim kayıtları</h2>
      <p>Güvenlik duvarı ve DHCP kayıtlarını toplar, her günü mühürler, zaman damgası alır ve saklama süresince değişmediğini doğrular.</p>
    </div>
    <ul class="auth-points">
      <li><?= icon('server') ?><span><b>Syslog ile toplama</b>Güvenlik duvarı, DHCP ve hotspot cihazları kayıtlarını bu sunucuya gönderir.</span></li>
      <li><?= icon('lock') ?><span><b>Günlük mühür ve zaman damgası</b>Her gün SHA-256 ile özetlenir, bir önceki güne zincirlenir, RFC 3161 damgası alınır.</span></li>
      <li><?= icon('inbox') ?><span><b>Talep üzerine paket</b>IP ya da MAC adresiyle süzülmüş kayıtlar, doğrulama adımlarıyla birlikte.</span></li>
    </ul>
    <p class="auth-foot"><?= e(setting('org_name')) ?> · Damga <?= e(DAMGA_VERSION) ?></p>
  </aside>
  <div class="login-card">
    <div class="login-head">
      <div>
        <h1>Giriş yap</h1>
        <p class="muted">Kurum hesabınızla devam edin.</p>
      </div>
    </div>
    <form method="post" action="/login" class="stack">
      <?= csrf_field() ?>
      <label>E-posta <input type="email" name="email" required autocomplete="username" autofocus placeholder="ad.soyad@kurum.com.tr"></label>
      <label>Parola <input type="password" name="password" required autocomplete="current-password"></label>
      <button class="btn btn-primary">Giriş yap</button>
    </form>
  </div>
</div>
