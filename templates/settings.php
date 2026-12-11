<?php
use Damga\Sealer;
use Damga\Tsa;
$mode = Tsa::mode();
?>
<div class="page-head"><div><h1>Ayarlar</h1>
  <p class="muted">Kurum bilgileri dışa aktarım paketlerine girer. Zaman damgası ve e-posta ayarları sunucudaki <code>/etc/damga/config.php</code> dosyasındadır.</p></div></div>

<form method="post" action="/settings" class="stack">
  <?= csrf_field() ?>
  <section class="card stack">
    <h2>Kurum</h2>
    <?php foreach (array_chunk($fields, 2, true) as $chunk): ?>
      <div class="row">
        <?php foreach ($chunk as $k => [$label, $max]): ?>
          <label><?= e($label) ?> <input name="<?= e($k) ?>" value="<?= e(setting($k)) ?>" maxlength="<?= (int) $max ?>"<?= $k === 'org_name' ? ' required' : '' ?>></label>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  </section>

  <section class="card stack">
    <h2>Süreler</h2>
    <div class="row">
      <label>Saklama süresi (gün, en az 730) <input type="number" name="retention_days" min="730" max="3650" value="<?= e(setting('retention_days', '730')) ?>" required></label>
      <label>Sessizlik uyarısı (saat) <input type="number" name="silent_hours" min="1" max="168" value="<?= e(setting('silent_hours', '6')) ?>" required></label>
      <label>Doğrulama aralığı (gün) <input type="number" name="verify_days" min="1" max="31" value="<?= e(setting('verify_days', '7')) ?>" required></label>
    </div>
    <p class="muted small">Saklama süresi dolan günlerin dosyaları kendiliğinden silinir; mühür kaydı kalır. Varsayılan 2 yıl, İnternet Toplu Kullanım Sağlayıcıları Hakkında Yönetmelik'te öngörülen süredir; kurumunuz için geçerli süreyi hukuk biriminizle teyit edin. Veritabanı 730 günden kısa süreyi kabul etmez. Etkin bir kaynaktan sessizlik süresi boyunca log gelmezse ekibe e-posta gider.</p>
  </section>

  <section class="card stack">
    <h2>Güvenlik</h2>
    <label class="check"><input type="checkbox" name="require_2fa" value="1"<?= setting('require_2fa', '0') === '1' ? ' checked' : '' ?>>
      Yönetici ve operatörler için iki aşamalı doğrulama zorunlu</label>
  </section>

  <div><button class="btn btn-primary">Kaydet</button></div>
</form>

<section class="card stack" id="tsa">
  <div class="section-head"><h2>Zaman damgası</h2>
    <?= badge($mode === 'rfc3161' ? 'ok' : ($mode === 'local' ? 'part' : 'crit'), Tsa::label()) ?></div>
  <?php if ($mode === 'local'): ?>
    <p>Damgalar bu sunucuda, kurulumda üretilen kurum içi bir sertifikayla atılıyor. Kaydın o anda var olduğunu ve sonradan değişmediğini gösterir; ancak 5070 sayılı Kanun anlamında nitelikli zaman damgası değildir.</p>
  <?php elseif ($mode === 'off'): ?>
    <p class="penalty">Zaman damgası kapalı. Günlük dosyalar mühürleniyor ama damga alınmıyor.</p>
  <?php else: ?>
    <p>Damgalar dış zaman damgası sunucusundan alınıyor.</p>
  <?php endif; ?>
  <p class="muted small">Bir zaman damgası sağlayıcısıyla anlaştıysanız <code>/etc/damga/config.php</code> dosyasında şunu tanımlayın; mevcut günler eski damgalarıyla kalır, yeni günler yeni sağlayıcıyla damgalanır:</p>
  <pre class="logview">'tsa' => [
    'mode'     => 'rfc3161',
    'url'      => 'https://zd.saglayici.com.tr/tsa',
    'name'     => 'Sağlayıcının adı',
    'username' => '',   // gerekiyorsa
    'password' => '',
    'ca_file'  => '/etc/damga/saglayici-kok.crt',
],</pre>
  <p class="muted small">Sağlayıcı standart RFC 3161 HTTP isteği kabul etmeli. Kendi istemci kütüphanesini ya da özel kimlik doğrulamasını zorunlu tutan sağlayıcılar (ör. Kamu SM) için ek geliştirme gerekir.</p>
</section>

<section class="card stack" id="zamanlayici">
  <div class="section-head"><h2>Zamanlayıcı</h2><span class="muted small">10 dakikada bir · <code>damga-run.timer</code></span></div>
  <p class="muted small">Her çalışmada: kaynakları tarar, kapanan günleri mühürler, zaman damgası alır, saklama süresi dolanları siler, sırası gelen doğrulamayı yapar ve uyarıları gönderir. Bir dosya, son yazmadan <?= Sealer::SETTLE_SECONDS / 60 ?> dakika geçince kapanmış sayılır.</p>
  <?php if (!$jobs): ?><p class="penalty">Zamanlayıcı hiç çalışmadı. Sunucuda: <code>sudo systemctl enable --now damga-run.timer</code></p>
  <?php else: ?>
  <div class="table-wrap">
    <table class="list">
      <thead><tr><th>Başladı</th><th>Süre</th><th class="num">Mühür</th><th class="num">Damga</th><th class="num">Silinen</th><th>Hata</th></tr></thead>
      <tbody>
      <?php foreach ($jobs as $j): ?>
        <tr class="<?= $j['errors'] ? 'row-crit' : '' ?>">
          <td class="small nowrap"><?= e(fmt_date($j['started_at'], true)) ?></td>
          <td class="small"><?= $j['finished_at'] ? max(0, strtotime($j['finished_at']) - strtotime($j['started_at'])) . ' sn' : 'sürüyor' ?></td>
          <td class="num"><?= (int) $j['sealed'] ?></td>
          <td class="num"><?= (int) $j['stamped'] ?></td>
          <td class="num"><?= (int) $j['purged'] ?></td>
          <td class="small"><?= $j['errors'] ? e(mb_substr($j['errors'], 0, 200)) : '—' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<section class="card stack" id="eposta">
  <div class="section-head"><h2>E-posta</h2>
    <span class="badge <?= $transport === 'off' ? 't-muted' : 't-ok' ?>"><?= e(['off' => 'Kapalı', 'log' => 'Yalnızca günlüğe yazıyor', 'smtp' => 'SMTP'][$transport]) ?></span></div>
  <p class="muted small">Uyarılar: kaynaktan log gelmemesi, zaman damgası alınamaması, doğrulamada sorun bulunması, zamanlayıcı hatası. Alıcılar etkin yöneticiler ve operatörlerdir. E-posta kapalıyken uyarılar yalnızca panelde görünür.</p>
  <?php if ($transport !== 'off'): ?>
    <form method="post" action="/settings/mail-test"><?= csrf_field() ?><button class="btn">Kendime deneme e-postası gönder</button></form>
  <?php endif; ?>
  <?php if ($mails): ?>
  <div class="table-wrap">
    <table class="list">
      <thead><tr><th>Zaman</th><th>Alıcı</th><th>Konu</th><th>Durum</th></tr></thead>
      <tbody>
      <?php foreach ($mails as $m): ?>
        <tr>
          <td class="small nowrap"><?= e(fmt_date($m['created_at'], true)) ?></td>
          <td class="small"><?= e($m['recipient']) ?></td>
          <td class="small"><?= e($m['subject']) ?><?= $m['error'] ? '<div class="penalty">' . e($m['error']) . '</div>' : '' ?></td>
          <td><?= badge(['sent' => 'ok', 'failed' => 'crit', 'skipped' => 'muted'][$m['status']], ['sent' => 'Gönderildi', 'failed' => 'Gönderilemedi', 'skipped' => 'Atlandı'][$m['status']]) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
