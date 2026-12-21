<?php
$uzak = !empty($uzak);
$ip = $_SERVER['SERVER_ADDR'] ?? 'SUNUCU-IP';
if ($ip === '127.0.0.1' || $ip === '::1' || $ip === '') { $ip = 'SUNUCU-IP'; }
if ($uzak) {
    // Hizmet kurulumu: cihazlar logu kurum ağındaki Damga Toplayıcı'ya gönderir.
    $ip = 'TOPLAYICI-IP';
    $port = 514;
}
?>
<div class="page-head">
  <div>
    <h1>Cihazları bağlama</h1>
    <?php if ($uzak): ?>
    <p class="muted">Bu Damga bir hizmet sunucusunda çalışıyor. Cihazlarınız syslog kayıtlarını kurum ağınızdaki <b>Damga Toplayıcı</b>'ya (UDP ve TCP <b>514</b>) gönderir; toplayıcı kayıtları şifreli ve kayıpsız olarak buraya iletir. Aşağıdaki örneklerde <code>TOPLAYICI-IP</code> yerine toplayıcının iç ağdaki adresini yazın. İlk log geldiğinde kaynak <a href="/sources">Kaynaklar</a> sayfasında, cihazın iç IP adresiyle görünür.</p>
    <?php else: ?>
    <p class="muted">Damga, cihazların gönderdiği syslog kayıtlarını <b><?= e($ip) ?></b> adresinde, <b><?= (int) $port ?></b> numaralı UDP ve TCP portunda dinler. Güvenlik duvarı ve DHCP sunucunuzu bu adrese log gönderecek şekilde ayarlayın. İlk log geldiğinde kaynak <a href="/sources">Kaynaklar</a> sayfasında görünür.</p>
    <?php endif; ?>
  </div>
</div>

<section class="card">
  <h2>Hangi kayıtlar gerekli</h2>
  <ul class="plain">
    <li><b>İç IP dağıtım kayıtları (DHCP):</b> hangi cihaza (MAC adresi) hangi iç IP adresinin, hangi saatler arasında verildiği. Talep geldiğinde "bu IP o saatte kimdeydi" sorusu bununla cevaplanır.</li>
    <li><b>Dış bağlantı kayıtları (NAT, güvenlik duvarı):</b> iç IP adresinin hangi dış IP ve port üzerinden internete çıktığı.</li>
    <li><b>Misafir ağı (hotspot):</b> kimlik doğrulama yapılıyorsa kullanıcı (telefon numarası) ile cihazın eşleşmesi.</li>
  </ul>
  <p class="muted small">Cihazlarda saatin doğru olması (NTP) kayıtların kullanılabilir olması için şarttır.</p>
</section>

<div class="grid-2">
  <section class="card">
    <h2>pfSense / OPNsense</h2>
    <p class="small">Status → System Logs → Settings → Remote Logging Options</p>
    <ul class="plain small">
      <li>Enable Remote Logging: işaretli</li>
      <li>Remote log servers: <code><?= e($ip) ?>:<?= (int) $port ?></code></li>
      <li>Remote Syslog Contents: <b>Firewall Events</b> ve <b>DHCP service events</b></li>
    </ul>
    <p class="muted small">Güvenlik duvarı kurallarında "Log packets that are handled by this rule" seçeneğini internet çıkış kuralında açın.</p>
  </section>

  <section class="card">
    <h2>MikroTik RouterOS</h2>
    <pre class="logview">/system logging action add name=damga target=remote remote=<?= e($ip) ?> remote-port=<?= (int) $port ?> bsd-syslog=yes
/system logging add topics=dhcp action=damga
/system logging add topics=firewall action=damga</pre>
    <p class="muted small">NAT kuralında <code>log=yes</code> ile bağlantıları kaydedin.</p>
  </section>

  <section class="card">
    <h2>FortiGate</h2>
    <pre class="logview">config log syslogd setting
    set status enable
    set server "<?= e($ip) ?>"
    set port <?= (int) $port ?>
end</pre>
    <p class="muted small">İnternet çıkış politikalarında "Log Allowed Traffic: All Sessions" seçin.</p>
  </section>

  <section class="card">
    <h2>Linux (isc-dhcp-server, Kea, iptables)</h2>
    <pre class="logview"># /etc/rsyslog.d/90-damga.conf
*.* @<?= e($ip) ?>:<?= (int) $port ?>    # UDP
# *.* @@<?= e($ip) ?>:<?= (int) $port ?>  # TCP</pre>
    <p class="muted small">Ardından <code>systemctl restart rsyslog</code>.</p>
  </section>

  <section class="card">
    <h2>Windows DHCP sunucusu</h2>
    <p class="small">Windows syslog göndermez. DHCP denetim günlüklerini (<code>C:\Windows\System32\dhcp\DhcpSrvLog-*.log</code>) NXLog Community Edition ile gönderin:</p>
    <pre class="logview">&lt;Input dhcp&gt;
  Module im_file
  File 'C:\Windows\System32\dhcp\DhcpSrvLog-*.log'
&lt;/Input&gt;
&lt;Output damga&gt;
  Module om_udp
  Host <?= e($ip) ?>

  Port <?= (int) $port ?>

&lt;/Output&gt;
&lt;Route r&gt;
  Path dhcp =&gt; damga
&lt;/Route&gt;</pre>
  </section>

  <section class="card">
    <h2>Denemek için</h2>
    <p class="small">Herhangi bir Linux makineden:</p>
    <pre class="logview">logger -n <?= e($ip) ?> -P <?= (int) $port ?> -d "Damga deneme kaydı"</pre>
    <p class="muted small">Birkaç dakika içinde <a href="/sources">Kaynaklar</a> sayfasında gönderen makinenin adresi görünür.</p>
  </section>
</div>

<section class="card">
  <h2>Güvenlik</h2>
  <ul class="plain small">
    <li>Syslog şifresiz ve kimlik doğrulamasızdır. Sunucunun güvenlik duvarında <?= (int) $port ?> numaralı portu yalnızca cihazlarınızın adreslerine açın.</li>
    <li>Cihaz IP adresiyle tanınır. Kayıt gönderen her adres saklanır; tanımadığınız kaynakları inceleyin.</li>
    <li>Kayıtlar ağ üzerinden kaybolabilir (UDP). Mümkünse TCP kullanın.</li>
  </ul>
</section>
