<div align="center">

# Damga

**5651 erişim kayıtlarını toplama, mühürleme ve saklama aracı**

Syslog ile toplama · Günlük SHA-256 mühür ve zincir · Saatlik ara mühür · RFC 3161 / Kamu SM zaman damgası · Düzenli doğrulama · Talep üzerine paket

[![CI](https://github.com/CodeByPinar/damga/actions/workflows/ci.yml/badge.svg)](https://github.com/CodeByPinar/damga/actions/workflows/ci.yml) ![Sürüm](https://img.shields.io/badge/s%C3%BCr%C3%BCm-0.4.2-4338ca) ![PHP](https://img.shields.io/badge/PHP-8.1%20%7C%208.3-777bb4?logo=php&logoColor=white) ![MariaDB](https://img.shields.io/badge/MariaDB-10.6%20%7C%2010.11-003545?logo=mariadb&logoColor=white) ![Ubuntu](https://img.shields.io/badge/Ubuntu-22.04%20%7C%2024.04_LTS-e95420?logo=ubuntu&logoColor=white) [![Lisans](https://img.shields.io/badge/lisans-MIT-4338ca)](LICENSE)

<br>

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/panel-dark.png">
  <img src="docs/screenshots/panel-light.png" alt="Damga paneli: kaynakların son 30 günü ve durum listesi">
</picture>

<sub>Panel: her kaynağın son 30 günü ve durum listesi. Görüntüler GitHub temanıza göre açık ya da koyu gelir.</sub>

</div>

<br>

İnternet erişimi sağlayan işletmeler (otel, kafe, okul, hastane, ofis misafir ağı) 5651 sayılı Kanun ve İnternet Toplu Kullanım Sağlayıcıları Hakkında Yönetmelik gereği iç IP dağıtım kayıtlarını saklamak ve bu kayıtların değiştirilmediğini gösterebilmek zorundadır. Bu ihtiyaç çoğunlukla ücretli kutu ürünlerle karşılanıyor.

Damga, güvenlik duvarı, DHCP sunucusu ve hotspot cihazlarının syslog kayıtlarını bir Ubuntu sunucusunda toplar. Her günün kaydını gün kapanınca sıkıştırır, SHA-256 ile özetler, bir önceki güne zincirler ve zaman damgası alır. Arşivi düzenli olarak doğrular, saklama süresi dolanları siler ve yetkili makam talep ettiğinde IP ya da MAC adresiyle süzülmüş, bağımsız doğrulanabilir bir paket hazırlar.

PHP + MariaDB + rsyslog ile yazıldı. Framework, Composer bağımlılığı ve CDN yok. Ubuntu Server 24.04 ve 22.04 üzerinde tek komutla kurulur.

> **Kullanım kılavuzu:** [Damga-Kullanim-Kilavuzu.pdf](docs/kilavuz/Damga-Kullanim-Kilavuzu.pdf) (32 sayfa, A4). Kavramlar, roller, cihazları bağlama, kaynaklar, mühürlü günler, zaman damgası, doğrulama, kayıt talebini karşılama, paketin bağımsız doğrulanması, saklama, uyarılar, yönetim, önerilen çalışma düzeni ve sık sorulan sorular.
>
> **Yenilikler (0.2 ve 0.3):** [Damga-0.3-Yenilikler.pdf](docs/kilavuz/Damga-0.3-Yenilikler.pdf) (12 sayfa). Damga'yı zaten kullananlar için yalnızca değişenler: zorunlu zaman damgası sağlayıcısı, Kamu SM, saatlik ara mühür, paketteki ara mühürlerin doğrulanması ve güncelleme adımları.

> Damga hukuki görüş yerine geçmez. Saklama süresi, zaman damgasının türü ve kayıtların içeriği için kurumunuzun hukuk birimiyle ve cihaz üreticinizle teyit edin.

## İçindekiler

- [Nasıl çalışır](#nasıl-çalışır)
- [Ne yapar](#ne-yapar)
- [Ekranlar](#ekranlar)
- [Kurulum](#kurulum)
- [Cihazları bağlama](#cihazları-bağlama)
- [Zaman damgası](#zaman-damgası)
- [Talep karşılama](#talep-karşılama)
- [Demo](#demo)
- [Çok müşterili hizmet](#çok-müşterili-hizmet)
- [Yedek ve geri dönüş](#yedek-ve-geri-dönüş)
- [Sorun giderme](#sorun-giderme)
- [Testler](#testler)
- [Güvenlik](#güvenlik)
- [Sınırlar](#sınırlar)

## Nasıl çalışır

```text
 Güvenlik duvarı ─┐
 DHCP sunucusu  ──┼── syslog (UDP/TCP 514) ──► rsyslog ──► /var/lib/damga/spool/<ip>/<gün>.log
 Hotspot        ──┘                                              │
                                                                 │  damga-run.timer (10 dakikada bir)
                                                                 ├──► her saat: açık dosyaların o ana kadarki özeti
                                                                 │      ──► ara mühür ──► zincir ──► zaman damgası
                                                                 ▼
                   gün kapandı mı? ──► gzip ──► SHA-256 ──► zincir ──► RFC 3161 zaman damgası
                                                                 │
                                                                 ▼
                         /var/lib/damga/archive/<ip>/<yıl>/<gün>-1.log.gz  (salt okunur)
                         /var/lib/damga/archive/<ip>/<yıl>/<gün>-1.tsr     (zaman damgası)
                         /var/lib/damga/archive/checkpoints/<yıl>/<ay>/<gün>/…txt,.tsr  (ara mühürler)
```

1. **Toplama.** rsyslog, cihazlardan gelen kayıtları gönderen IP adresine göre günlük dosyalara yazar. Her satıra alınma zamanı ve gönderen adres eklenir. Tanımlanmamış bir adresten kayıt gelirse kaybolmasın diye kaynak kendiliğinden açılır ve panelde işaretlenir.
2. **Mühür.** Gün bitip dosyaya 10 dakika yazılmayınca dosya sıkıştırılır ve SHA-256 özeti alınır. Zincir değeri hesaplanır: `SHA-256(önceki zincir | kaynak no | gün | parça | dosya özeti)`. Aradan bir gün silinir ya da bir dosya değiştirilirse sonraki günlerin zinciri tutmaz. Zincir veritabanında tetikleyiciyle yeniden hesaplanır; tutmayan kayıt eklenemez.
3. **Ara mühür.** Gün kapanana kadar beklemeden, her saat (ayarlanabilir) açık gün dosyalarının o ana kadarki içeriğinin SHA-256 özeti alınır, tek bir metin dosyasına yazılır, ara mühür zincirine eklenir ve zaman damgası alınır. Gün mühürlenirken ve her doğrulamada, mühürlü dosyanın bu özetlerle başladığı denetlenir. Böylece bir kaydın fark edilmeden değiştirilebileceği süre bir günden en fazla bir saate iner. Sonraki ara mühür, açık dosyanın önceki ara mühürden sonra değiştirilip değiştirilmediğine de bakar.
4. **Zaman damgası.** Dosya özeti için RFC 3161 zaman damgası alınır ve dosyanın yanına `.tsr` olarak konur. Sağlayıcıya ulaşılamazsa mühür yine atılır, damga bir sonraki çalışmada alınır.
5. **Doğrulama.** Varsayılan olarak 7 günde bir her dosya yeniden özetlenir, ara mühürlerle karşılaştırılır, zincirler baştan hesaplanır ve zaman damgaları `openssl ts -verify` ile doğrulanır. Sorun bulunursa ekibe e-posta gider.
6. **Saklama.** Saklama süresi (varsayılan 730 gün) dolan günlerin dosyaları silinir; mühür kaydı ve özetler zincirin devamı için kalır. Veritabanı süresi dolmamış bir günün silinmesine ve 730 günden kısa saklama süresine izin vermez.

## Ne yapar

| Modül | Kapsam |
|---|---|
| **Kaynaklar** | Syslog gönderen cihazlar: ad, IP, tür (güvenlik duvarı, DHCP, hotspot), yer. Son kayıt zamanı, bugünkü boyut, son 60 günün takvimi. Belirlenen süre (varsayılan 6 saat) kayıt gelmezse e-posta. |
| **Mühürlü günler** | Her kaynağın her günü: satır sayısı, boyut, SHA-256, önceki zincir, zincir, zaman damgası zamanı ve seri numarası. Kayıt dosyasını ve `.tsr` dosyasını indirme. |
| **Doğrulama** | Periyodik ve elle başlatılan doğrulama; dosya yok, dosya değişmiş, zincir kopuk, ara mühürle tutmuyor, ara mühür kaydı bozuk, damga dosyası değişmiş, damga doğrulanamadı bulguları. Değiştirilemez sonuç geçmişi. |
| **Dışa aktarım** | Talep eden makam, yazı sayısı ve tarihiyle kayıt paketi. IP adresi tam sınırla, MAC adresi ayraçtan bağımsız aranır. Paket: eşleşen satırlar, mühürlü gün dosyaları, zaman damgaları, gün içindeki ara mühürler, kök sertifika, `SHA256SUMS`, doğrulama adımları. |
| **Rehber** | pfSense / OPNsense, MikroTik, FortiGate, Linux ve Windows DHCP (NXLog) için syslog ayarları, sunucunun kendi adresi ve portuyla. |
| **Yönetim** | Roller (yönetici, operatör, izleyici), TOTP ile iki adımlı doğrulama, değiştirilemez denetim izi, zamanlayıcı geçmişi, e-posta ayarı. |

Kurallar veritabanı tetikleyicilerinde uygulanır. Uygulama katmanı atlatılsa da şunlar yapılamaz:

- Zinciri tutmayan ya da bir önceki günü atlayan mühür eklemek
- Zinciri tutmayan ara mühür eklemek
- Mühür, ara mühür, zaman damgası, doğrulama sonucu, saklama silme ve dışa aktarım kayıtlarını değiştirmek veya silmek
- Saklama süresi dolmamış bir günü silmek, saklama süresini 730 günün altına indirmek
- Talep eden makam ve yazı sayısı olmadan dışa aktarım kaydı açmak
- Mühürlü günü olan kaynağı silmek ya da IP adresini değiştirmek

## Ekranlar

### Kaynaklar

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/kaynaklar-dark.png">
  <img src="docs/screenshots/kaynaklar-light.png" alt="Kaynaklar listesi">
</picture>

Sessiz kaynak kırmızı satırla, tanımlanmamış kaynak "Tanımsız" etiketiyle görünür.

<details>
<summary>Kaynak ayrıntısı</summary>
<br>
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/kaynak-dark.png">
  <img src="docs/screenshots/kaynak-light.png" alt="Kaynak ayrıntısı: son 60 günün takvimi ve mühürlü günler">
</picture>
</details>

<details>
<summary>Tanımlanmamış kaynak</summary>
<br>
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/kaynak-tanimsiz-dark.png">
  <img src="docs/screenshots/kaynak-tanimsiz-light.png" alt="Kendiliğinden eklenen, tanımlanmamış kaynak">
</picture>
</details>

### Mühürlü günler

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/muhurler-dark.png">
  <img src="docs/screenshots/muhurler-light.png" alt="Mühürlü günler listesi">
</picture>

<details>
<summary>Bir günün mührü ve zaman damgası</summary>
<br>
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/muhur-dark.png">
  <img src="docs/screenshots/muhur-light.png" alt="Mühür ayrıntısı: SHA-256, önceki zincir, zincir, zaman damgası">
</picture>
</details>

### Doğrulama

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/dogrulama-dark.png">
  <img src="docs/screenshots/dogrulama-light.png" alt="Doğrulama geçmişi">
</picture>

<details>
<summary>Doğrulama sonucu</summary>
<br>
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/dogrulama-sonuc-dark.png">
  <img src="docs/screenshots/dogrulama-sonuc-light.png" alt="Doğrulama sonucu">
</picture>
</details>

### Dışa aktarım

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/paket-dark.png">
  <img src="docs/screenshots/paket-light.png" alt="Dışa aktarım paketi: talep bilgisi, süzgeç ve eşleşen satırlar">
</picture>

<details>
<summary>Talep listesi ve yeni dışa aktarım</summary>
<br>
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/disa-aktarim-dark.png">
  <img src="docs/screenshots/disa-aktarim-light.png" alt="Dışa aktarım listesi">
</picture>
<br><br>
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/disa-aktarim-ekle-dark.png">
  <img src="docs/screenshots/disa-aktarim-ekle-light.png" alt="Yeni dışa aktarım formu">
</picture>
</details>

### Rehber ve ayarlar

<details>
<summary>Cihazları bağlama rehberi</summary>
<br>
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/rehber-dark.png">
  <img src="docs/screenshots/rehber-light.png" alt="Cihazları bağlama rehberi">
</picture>
</details>

<details>
<summary>Ayarlar: süreler, zaman damgası, zamanlayıcı, e-posta</summary>
<br>
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/ayarlar-dark.png">
  <img src="docs/screenshots/ayarlar-light.png" alt="Ayarlar">
</picture>
</details>

<details>
<summary>Zaman damgası sağlayıcısı tanımlanmamışken: "Kurulum tamamlanmadı"</summary>
<br>
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/ayarlar-zaman-damgasi-dark.png">
  <img src="docs/screenshots/ayarlar-zaman-damgasi-light.png" alt="Ayarlar: zaman damgası sağlayıcısı tanımlı değil, Kamu SM ve RFC 3161 kurulum komutları">
</picture>
</details>

<details>
<summary>Giriş</summary>
<br>
<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/screenshots/giris-dark.png">
  <img src="docs/screenshots/giris-light.png" alt="Giriş ekranı">
</picture>
</details>

## Kurulum

### Gereksinimler

| | En az | Önerilen |
|---|---|---|
| İşletim sistemi | Ubuntu Server 24.04 ya da 22.04 LTS (64 bit) | Aynı, güncel yamalarla |
| İşlemci | 1 vCPU | 2 vCPU |
| Bellek | 1 GB | 2 GB |
| Disk | 20 GB | Günlük sıkıştırılmış kayıt boyutu × 730 + %30 |
| Ağ | Cihazlardan UDP/TCP 514'e erişim | Sabit IP |
| Saat | NTP ile eşitlenmiş | Saat dilimi Europe/Istanbul |

Disk hesabı için: sıkıştırılmış kayıtlar genellikle ham boyutun %10–15'i kadardır. Günde 1 GB ham kayıt üreten bir ağ için iki yılda yaklaşık 75–110 GB gerekir.

### 1. Sunucuyu hazırlama

Ubuntu Server 24.04 (ya da 22.04) kurun, SSH'yi açın ve sistemi güncelleyin:

```bash
sudo apt-get update && sudo apt-get -y upgrade
sudo timedatectl set-timezone Europe/Istanbul
timedatectl    # "System clock synchronized: yes" görünmeli
```

Günlük dosyalar sunucu saatine göre açılır. Saat dilimi Türkiye değilse gün sınırı UTC'ye göre olur; betik bunu uyarır.

VirtualBox'ta NAT kullanıyorsanız HTTPS, SSH ve syslog için port yönlendirmesi ekleyin:

```powershell
VBoxManage modifyvm "Damga-Server" --natpf1 "https,tcp,127.0.0.1,8443,,443"
VBoxManage modifyvm "Damga-Server" --natpf1 "ssh,tcp,127.0.0.1,2222,,22"
VBoxManage modifyvm "Damga-Server" --natpf1 "syslog,udp,,514,,514"
```

Gerçek kullanımda köprü (bridged) bağdaştırıcı ve sabit IP önerilir: cihazlar sunucuya doğrudan ulaşmalı ve sunucu cihazların gerçek adreslerini görmelidir.

### 2. Damga'yı kurma

```bash
sudo apt-get install -y git
git clone https://github.com/CodeByPinar/damga.git
cd damga
sudo DAMGA_TSA_PASSWORD='kamusm-parolasi' ./deploy/install.sh \
     --domain damga.kurum.local --admin-email ben@kurum.local \
     --org "Kurum A.Ş." --syslog-from 10.0.0.0/8 \
     --kamusm-id 12345 --tsa-ca kamusm-kok.pem
```

Zaman damgası sağlayıcısı olmadan da kurulur, ama panelde **"Kurulum tamamlanmadı"** uyarısı çıkar ve yalnızca deneme amaçlı yerel damga kullanılır. Sağlayıcıyı sonradan aynı komutu sağlayıcı seçenekleriyle yeniden çalıştırarak ekleyebilirsiniz; ayrıntı [Zaman damgası](#zaman-damgası) bölümünde.

**Betik seçenekleri**

| Seçenek | Açıklama |
|---|---|
| `--domain AD` | Nginx'in yanıt vereceği ad ve sertifikadaki ad. Varsayılan: sunucunun adı |
| `--admin-email E` | İlk yöneticinin e-postası (yalnızca ilk kurulumda) |
| `--admin-name "AD"` | İlk yöneticinin adı. Varsayılan: `Yönetici` |
| `--org "KURUM"` | Yerel (deneme) zaman damgası sertifikasındaki kurum adı |
| `--syslog-port N` | Syslog portu, UDP ve TCP. Varsayılan: 514 |
| `--syslog-from CIDR` | Syslog'u yalnızca bu ağlardan kabul eder (UFW ve rsyslog; virgülle birden çok). Verilmezse yeni kurulumda yalnızca özel ağlar (10/8, 172.16/12, 192.168/16) kabul edilir |
| `--syslog-herkese-acik` | Syslog'u her adresten kabul eder (önerilmez) |
| `--demo` | Yönetici yerine hayali "Örnek Otelcilik A.Ş." verisini yükler |
| `--no-tls` | Sertifika üretmez, yalnızca HTTP |
| `--no-firewall` | UFW'ye dokunmaz |
| `--kamusm-id NO` | Kamu SM müşteri numarası. Parola `DAMGA_TSA_PASSWORD` ortam değişkeninden ya da ekrandan alınır |
| `--tsa-url URL` | RFC 3161 destekleyen başka bir sağlayıcının adresi |
| `--tsa-name "AD"` | Sağlayıcının raporlarda görünecek adı |
| `--tsa-user AD` | Sağlayıcı kullanıcı adı istiyorsa (parola `DAMGA_TSA_PASSWORD`) |
| `--tsa-ca DOSYA` | Sağlayıcının kök ve ara sertifikaları (PEM). Damgalar bununla doğrulanır |

**Betiğin yaptıkları**

1. Nginx, PHP-FPM (24.04'te 8.3, 22.04'te 8.1; `mysql`, `mbstring`, `intl`, `xml`, `zip`), MariaDB ve rsyslog'u Ubuntu depolarından kurar.
2. İki sistem kullanıcısı açar:
   - `damga`: web uygulaması. Arşivi okur, **yazamaz**; zaman damgası anahtarını okuyamaz.
   - `damga-seal`: zamanlayıcı. Arşive yazar ve zaman damgası anahtarını okur.
3. Kodu `root` sahipliğinde `/opt/damga`'ya kopyalar.
4. Kurum içi zaman damgası sertifikasını üretir (`/etc/damga/tsa`, yalnızca `damga-seal` okuyabilir). Kök sertifikanın açık kopyası `/etc/damga/tsa-ca.crt`.
5. Biri migration, biri uygulama için iki veritabanı hesabı açar; uygulama hesabını `/etc/damga/config.php`, migration hesabını yalnızca root'un okuduğu `/etc/damga/migrate.php` dosyasına yazar. Uygulama hesabının `TRIGGER`, `DROP`, `ALTER` yetkisi yoktur.
6. rsyslog'a `/etc/rsyslog.d/30-damga.conf` ekler: UDP ve TCP 514'ü dinler, gelen kaydı `/var/lib/damga/spool/<ip>/<gün>.log` dosyasına yazar. Ubuntu'nun rsyslog AppArmor profiline bu dizin için izin ekler.
7. `damga` kullanıcısıyla çalışan PHP-FPM havuzunu ve Nginx sitesini kurar; kendinden imzalı TLS sertifikası üretir.
8. `damga-run.timer` (10 dakikada bir: mühür, damga, saklama, doğrulama, uyarılar) ve `damga-backup.timer` (gece veritabanı yedeği) zamanlayıcılarını açar.
9. UFW'de SSH, HTTP, HTTPS ve syslog portuna izin verir.
10. İlk yöneticiyi açar ve geçici parolasını ekrana bir kez yazar.

### 3. İlk giriş ve ayarlar

`https://damga.kurum.local` adresine gidin, geçici parolayla girin ve **Ayarlar**'da:

- Kurumun unvanını, adresini ve sorumlu kişiyi girin (dışa aktarım paketine girer).
- Saklama süresini kontrol edin (varsayılan 730 gün, en az 730).
- Sessizlik uyarısı süresini cihazlarınızın trafiğine göre ayarlayın.
- **Kullanıcılar**'dan ekibi ekleyin: operatörler kaynak ekler ve dışa aktarım yapar, izleyiciler yalnızca görür.

E-posta için `/etc/damga/config.php` dosyasındaki `mail` bölümünü doldurun (örnek: `config/config.example.php`).

### 4. Kurulumu doğrulama

```bash
sudo ss -lunpt | grep ':514 '                       # rsyslog dinliyor mu
logger -n 127.0.0.1 -P 514 -d "damga deneme"        # deneme kaydı
sudo ls /var/lib/damga/spool/127.0.0.1/             # bugünün dosyası
sudo systemctl start damga-run.service              # zamanlayıcıyı hemen çalıştır
sudo journalctl -u damga-run.service -n 5           # "yeni kaynak 1 · mühür 0 · …"
systemctl list-timers 'damga-*'
```

Panelde `127.0.0.1` adlı tanımsız bir kaynak görünür. Deneme bittiyse pasife alın.

### Güncelleme

```bash
cd damga && git pull
sudo ./deploy/install.sh --domain damga.kurum.local
```

Betik kodu günceller ve bekleyen migration'ları uygular. Arşive ve veritabanındaki kayıtlara dokunmaz.

**0.4.1 ve öncesinden geçiş:** Betik migration hesabını `config.php`'den `migrate.php`'ye taşır ve parolasını yeniler, 2FA anahtarlarını şifreler. Açık oturumlar kapanır, herkes yeniden giriş yapar. Syslog portu her adrese açıksa öyle kalır ve betik uyarır; kapatmak için bir kez `--syslog-from` ile çalıştırın.

Çok müşterili sunucuda bunun yerine `sudo ./deploy/damga-musteri guncelle` çalıştırın: her müşteride önce veritabanı yedeği alır, sonra migration uygular.

### Dizinler

| Yol | Sahip | İçerik |
|---|---|---|
| `/opt/damga` | root | Kod (salt okunur) |
| `/etc/damga/config.php` | root:damga 640 | Uygulamanın veritabanı hesabı, zaman damgası, e-posta |
| `/etc/damga/migrate.php` | root 600 | Migration hesabı (web uygulaması okuyamaz) |
| `/etc/damga/app-key.php` | root:damga 640 | Veritabanındaki 2FA anahtarlarını şifreleyen anahtar |
| `/etc/damga/syslog-izin` | root 644 | Syslog'un kabul edildiği ağlar |
| `/etc/damga/tsa/` | root:damga-seal 750 | Yerel zaman damgası anahtarı ve sertifikaları |
| `/etc/damga/tsa-provider.php` | root:damga 640 | Zaman damgası sağlayıcısı: kip, müşteri numarası ya da adres |
| `/etc/damga/tsa-secret.php` | root:damga-seal 640 | Sağlayıcı parolası (web uygulaması okuyamaz) |
| `/etc/damga/tsa-provider-ca.crt` | root 644 | Sağlayıcının kök sertifikaları; yenisi eklenince eskisi silinmez |
| `/var/lib/damga/spool/` | syslog:damga-spool 2770 | Bugünün (henüz mühürlenmemiş) kayıtları |
| `/var/lib/damga/archive/` | damga-seal:damga 2750 | Mühürlü günler (`.log.gz`, 0440) ve damgalar (`.tsr`) |
| `/var/lib/damga/exports/` | damga 2770 | Dışa aktarım paketleri |
| `/var/backups/damga/` | root 700 | Gece veritabanı yedekleri (14 gün) |

## Cihazları bağlama

Uygulamadaki **Cihazları bağlama** sayfası sunucunun adresi ve portuyla hazır komutları gösterir. Özet:

| Cihaz | Ayar |
|---|---|
| pfSense / OPNsense | Status → System Logs → Settings → Remote Logging: sunucu `IP:514`, içerik **Firewall Events** ve **DHCP service events**. İnternet çıkış kuralında loglamayı açın. |
| MikroTik | `/system logging action add name=damga target=remote remote=IP remote-port=514 bsd-syslog=yes`, ardından `dhcp` ve `firewall` konularını bu eyleme yönlendirin. NAT kuralında `log=yes`. |
| FortiGate | `config log syslogd setting` → `set status enable`, `set server IP`. Politikalarda "Log Allowed Traffic: All Sessions". |
| Linux | `/etc/rsyslog.d/90-damga.conf`: `*.* @IP:514` (UDP) ya da `@@IP:514` (TCP). |
| Windows DHCP | Windows syslog göndermez. DHCP denetim günlüklerini NXLog Community Edition ile `om_udp` üzerinden gönderin. |

Ne kaydedilmeli:

- **İç IP dağıtımı (DHCP):** hangi cihaza (MAC) hangi iç IP'nin, hangi saatler arasında verildiği.
- **Dış bağlantılar (NAT):** iç IP'nin hangi dış IP ve port üzerinden internete çıktığı.
- **Hotspot:** kimlik doğrulama yapılıyorsa kullanıcı ile cihazın eşleşmesi.

Cihazlarda NTP açık olmalı. Syslog şifresiz ve kimlik doğrulamasızdır; portu yalnızca cihazlarınıza açın (`--syslog-from`).

## Zaman damgası

Dış bir zaman damgası sağlayıcısı tanımlanana kadar kurulum **tamamlanmamış** sayılır: panelde kritik uyarı çıkar, Ayarlar sayfasındaki zaman damgası bölümü kırmızı görünür ve kurulum betiği sonunda uyarır.

| Kip | Ne yapar |
|---|---|
| `kamusm` | TÜBİTAK Kamu SM zaman damgası. Standart RFC 3161 isteği, Kamu SM'nin istediği `identity` başlığıyla gönderilir: müşteri numarası, PBKDF2-SHA256 ile paroladan türetilen anahtar ve AES-256-CBC ile şifrelenmiş özet. Kalan bakiye günde bir sorgulanır; 60 günlük kullanımın altına düşünce panel uyarır. Günlük kullanım: kaynak başına 1 damga, ara mühür açıksa (60 dakika) ayrıca 24 damga. |
| `rfc3161` | RFC 3161 destekleyen başka bir sağlayıcı. Standart HTTP isteği (`application/timestamp-query`), gerekirse HTTP Basic ile kimlik doğrulama. |
| `local` | Kurulumda üretilen kurum içi sertifika. Yalnızca deneme ve kurum içi kanıt içindir; 5070 sayılı Kanun anlamında **nitelikli zaman damgası değildir**. Panelde "Kurulum tamamlanmadı". |
| `off` | Damga alınmaz; mühür ve zincir sürer. Panelde "Kurulum tamamlanmadı". |

**Kamu SM**

Müşteri numarası ve parola Kamu SM'den alınır. Kök ve ara sertifikaları Kamu SM'nin sertifika deposundan indirip tek bir PEM dosyasında birleştirin. Ardından Damga'nın kaynak klasöründe:

```bash
sudo DAMGA_TSA_PASSWORD='parola' ./deploy/install.sh --kamusm-id 12345 --tsa-ca kamusm-kok.pem
```

Betik ayarları `/etc/damga/tsa-provider.php`'ye, parolayı yalnızca mühürleme kullanıcısının okuyabildiği `/etc/damga/tsa-secret.php`'ye yazar, sonra bir deneme damgası alıp doğrular ve kalan bakiyeyi gösterir. Denemeyi sonradan tekrar etmek için (bir damga harcar):

```bash
sudo -u damga-seal php /opt/damga/bin/tsa-test.php
```

Kamu SM istemcisi, Kamu SM'nin yayımladığı istemciyle uyumlu olduğu belirtilen açık kaynak istemcilerdeki protokole göre yazıldı ve bu protokolü taklit eden bir test sunucusuyla sınandı. **Gerçek bir Kamu SM hesabıyla henüz denenmedi.** Sorun yaşarsanız `tsa-test.php` çıktısıyla bir issue açın.

**Başka bir sağlayıcı**

```bash
sudo ./deploy/install.sh --tsa-url https://zd.saglayici.com.tr/tsa --tsa-name "Sağlayıcının adı" --tsa-ca saglayici-kok.pem
# kullanıcı adı gerekiyorsa: --tsa-user AD, parola DAMGA_TSA_PASSWORD ile
```

**Sağlayıcı değişince** mevcut günler eski damgalarıyla kalır, yeni günler yeni sağlayıcıyla damgalanır. Her damga, alındığı kipin kök sertifikasıyla doğrulanır; betik yeni kök sertifikayı mevcut dosyaya ekler, eskisini silmez. Dışa aktarım paketindeki `tsa-kok.crt`, paketteki damgalar için gereken tüm kökleri içerir.

## Talep karşılama

Savcılık, mahkeme ya da kolluktan kayıt talebi geldiğinde:

1. **Dışa aktarım → Yeni dışa aktarım**. Talep eden makamı, yazının sayısını ve tarihini girin.
2. Tarih aralığını ve kaynakları seçin. Talep belirli bir IP ya da MAC adresi içinse süzgece yazın. Üst çubuktaki arama kutusu da bu forma süzgeçle gelir.
3. **Paketi hazırla**. Paket sayfasında eşleşen satırları görür, ZIP'i indirirsiniz. Paket özetini (SHA-256) teslim tutanağına yazın.

Paketin içeriği:

```text
OKU-BENI.txt            talep, aralık, süzgeç, her günün özeti ve zinciri, doğrulama adımları
eslesen-kayitlar.txt    süzgece uyan satırlar (kaynak | satır)
kayitlar/<ip>/<yıl>/…   mühürlü gün dosyaları (.log.gz) ve zaman damgaları (.tsr), olduğu gibi
ara-muhurler/…          bu günlerin gün içindeki ara mühürleri (.txt) ve damgaları (.tsr)
tsa-kok.crt             zaman damgası kök sertifikası
SHA256SUMS              paketteki her dosyanın özeti
```

Alıcı paketi Damga olmadan doğrulayabilir:

```bash
sha256sum -c SHA256SUMS
openssl ts -verify -data kayitlar/10.10.0.1/2026/2026-12-02-1.log.gz \
               -in   kayitlar/10.10.0.1/2026/2026-12-02-1.tsr -CAfile tsa-kok.crt
# ara mühür: damgası ve o saate kadarki içeriğin özeti
openssl ts -verify -data ara-muhurler/20261202-140003-a1b2.txt \
               -in   ara-muhurler/20261202-140003-a1b2.tsr -CAfile tsa-kok.crt
zcat kayitlar/10.10.0.1/2026/2026-12-02-1.log.gz | head -c 482113 | sha256sum
```

Son komutun çıktısı, ara mühür dosyasında o günün satırındaki özetle (`10.10.0.1|2026-12-02|1|482113|<özet>`) aynı olmalıdır. Ara mühür dosyası aynı saatteki diğer cihazların dosya özetlerini de içerir (kayıt içeriği değil, yalnızca özet).

Her dışa aktarım ve her indirme kaydedilir. Dışa aktarım kayıtları değiştirilemez ve silinemez. Paketler kişisel veri içerir; yalnızca yazılı talep üzerine hazırlayın.

## Demo

```bash
sudo ./deploy/install.sh --domain damga.local --demo
```

Hayali "Örnek Otelcilik A.Ş." için 45 günlük güvenlik duvarı, DHCP ve misafir ağı kaydı üretir; hepsini mühürler, damgalar, doğrular ve bir dışa aktarım hazırlar. Bazı durumlar kasıtlıdır: misafir ağından iki gündür kayıt gelmiyor, DHCP'de bir gün kayıt yok, tanımlanmamış bir cihaz kayıt gönderiyor. MAC adresleri yerel yönetimli (`02:…`), telefon numaraları hayalidir.

| E-posta | Rol |
|---|---|
| `admin@ornek-otel.test` | Yönetici |
| `bt@ornek-otel.test` | Operatör |
| `denetci@ornek-otel.test` | İzleyici |

Parola kurulum çıktısında yazar. Her kurulumda rastgele üretilir ve bir daha gösterilmez.

## Çok müşterili hizmet

Damga tek bir sunucuda birden fazla kuruma hizmet olarak da çalışabilir. Her müşteri ayrı bir Damga'dır: ayrı veritabanı ve hesapları, ayrı Linux kullanıcıları, ayrı dizinler, ayrı web adresi ve ayrı zaman damgası hesabı. Müşteriler birbirinin kaydını göremez; ayrım işletim sistemi ve veritabanı seviyesindedir.

Cihazlar logu müşterinin ağındaki **Damga Toplayıcı**'ya gönderir. Toplayıcı, kayıtları cihazın iç IP adresiyle birlikte merkeze şifreli (TLS) ve onaylı (RELP) iletir, bağlantı yokken diskte bekletir. Her toplayıcının kendi sertifikası vardır ve yalnızca kendi müşterisinin portuna bağlanabilir. **Damga Merkez** paneli tüm müşterilerin durumunu tek ekranda gösterir; loglara erişimi yoktur.

```bash
sudo ./deploy/damga-musteri ekle otela --domain otela.damga.ornek.com --admin-email it@otela.com.tr \
  --merkez-adi merkez.damga.ornek.com --merkez-adres 203.0.113.10
sudo damga-musteri toplayici-ekle otela merkezofis      # müşteriye gidecek kurulum paketi
sudo damga-musteri merkez-kur --domain merkez.damga.ornek.com
sudo damga-musteri durum
```

Kurulum, komutlar, dizinler, denenenler ve bilinen sınırlar: [docs/cok-musteri.md](docs/cok-musteri.md).

## Yedek ve geri dönüş

- **Veritabanı:** `damga-backup.timer` her gece `/var/backups/damga/<tarih>/damga.sql.gz` alır, 14 gün saklar.
- **Arşiv:** `/var/lib/damga/archive` büyük olabileceği için gece yedeğine girmez. Ayrı bir ortama kopyalayın:

  ```bash
  sudo rsync -a /var/lib/damga/archive/ yedek-sunucu:/yedek/damga-archive/
  ```

  Dosyalar salt okunurdur ve özetleri veritabanında durur; geri yüklenen dosyanın doğru olup olmadığı doğrulamayla anlaşılır.

Geri dönüş:

```bash
gunzip -c /var/backups/damga/<tarih>/damga.sql.gz | sudo mariadb damga
sudo rsync -a yedek-sunucu:/yedek/damga-archive/ /var/lib/damga/archive/
sudo chown -R damga-seal:damga /var/lib/damga/archive
```

**Yedekleri şifrelemek:** Yedek varsayılan olarak yalnızca root'un okuduğu, şifresiz bir dosyadır. Yedekleri başka bir yere kopyalıyorsanız şifrelemeyi açın:

```bash
sudo /opt/damga/deploy/backup.sh --sifrele          # çok müşterili: --sifrele MUSTERI
```

Komut `/etc/damga/backup.key` anahtarını üretir. Anahtarı sunucunun dışında saklayın; kaybolursa yedekler açılamaz. Şifreli yedeği açmak için:

```bash
openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass file:/etc/damga/backup.key \
  -in /var/backups/damga/<tarih>/damga.sql.gz.enc | gunzip | sudo mariadb damga
```

`/etc/damga/app-key.php` dosyasını da veritabanı yedeğinden ayrı bir yere kopyalayın. Kaybolursa 2FA kullananlar giremez; 2FA'yı sıfırlayıp yeniden kurmak gerekir:

```bash
sudo mariadb damga -e "UPDATE users SET totp_secret = NULL, totp_enabled = 0, session_version = session_version + 1"
```

Ardından **Doğrulama → Şimdi doğrula**. Bulgu çıkmazsa arşiv ve kayıtlar tutarlıdır.

## Sorun giderme

| Belirti | Neden ve çözüm |
|---|---|
| Kaynak görünmüyor | Cihaz kayıt göndermiyor ya da sunucuya ulaşamıyor. Sunucuda `sudo tcpdump -ni any port 514`. UFW: `sudo ufw status`. |
| `spool` dizini boş ama paketler geliyor | rsyslog yapılandırması: `sudo rsyslogd -N1`. AppArmor: `sudo journalctl -k | grep -i apparmor`. |
| "Zamanlayıcı … önce çalıştı" uyarısı | `systemctl status damga-run.timer`, `journalctl -u damga-run.service -n 50`. |
| Günler "damga bekliyor" | Dış sağlayıcıya ulaşılamıyor ya da sertifika okunamıyor. Mühür sayfasında son hata görünür. |
| Doğrulamada "Dosya değişmiş" | Dosya arşivde değiştirilmiş. Yedekten geri yükleyip yeniden doğrulayın; değişikliğin nasıl olduğunu kayıt altına alın. |
| Kayıt saatleri 3 saat kayık | Sunucu saat dilimi UTC. `sudo timedatectl set-timezone Europe/Istanbul`, ardından `sudo systemctl restart rsyslog`. Satırlardaki zaman damgası her durumda saat dilimi bilgisi taşır. |

## Testler

```bash
# Test veritabanı ve hesapları (bir kez)
sudo mariadb <<'SQL'
CREATE DATABASE damga_test CHARACTER SET utf8mb4 COLLATE utf8mb4_turkish_ci;
CREATE USER 'damga_test_migrate'@'localhost' IDENTIFIED BY 'migrate-test-pass';
GRANT CREATE, ALTER, DROP, INDEX, REFERENCES, TRIGGER, SELECT, INSERT, UPDATE, DELETE ON damga_test.* TO 'damga_test_migrate'@'localhost';
CREATE USER 'damga_test_app'@'localhost' IDENTIFIED BY 'app-test-pass';
GRANT SELECT, INSERT, UPDATE, DELETE ON damga_test.* TO 'damga_test_app'@'localhost';
SQL

DAMGA_TEST_DB_HOST=localhost DAMGA_CONFIG=tests/config.test.php php tests/run.php
```

120 entegrasyon testi gerçek bir MariaDB'ye ve `openssl` komutuna karşı çalışır: mühür ve zincir, tetikleyiciler, yerel zaman damgası, ara mühür (açık dosyada ve mühürlü günde değişikliğin bulunması, paketteki ara mühürün bağımsız doğrulanması), Kamu SM kimlik başlığının `openssl` ile çapraz doğrulanması ve sahte bir Kamu SM sunucusuyla uçtan uca damga, değiştirilen / silinen dosyanın doğrulamada bulunması, saklama, dışa aktarım paketinin bağımsız doğrulanması, IP ve MAC süzgeçleri, uyarılar, sayfalar ve yetkiler. CI ayrıca temiz bir Ubuntu 24.04 üzerinde `install.sh`'yi demo verisiyle çalıştırır, syslog ile kayıt gönderip spool'a düştüğünü ve arşiv izinlerini denetler.

## Güvenlik

- Web uygulaması arşivi okur ama yazamaz; zaman damgası anahtarını okuyamaz. Mühürleme ayrı bir kullanıcıyla (`damga-seal`) ve systemd sınırlamalarıyla (`ProtectSystem=strict`) çalışır.
- Mühür, damga, doğrulama, silme, dışa aktarım ve denetim izi kayıtları yalnızca eklenebilir; uygulama hesabı tetikleyicileri kaldıramaz.
- Dışa aktarım ve kayıt dosyası indirme yalnızca yönetici ve operatöre açıktır; her indirme denetim izine yazılır.
- Sıkı CSP, CSRF koruması, oturum çerezi `HttpOnly` + `SameSite`, TOTP (anahtarı veritabanında şifreli).
- Giriş denemesi hesap ve adres çiftine göre sınırlanır; başkasının hatalı denemeleri sizi kilitlemez. Parola ya da 2FA değişince diğer oturumlar kapanır. Hatalı girişler ve yetkisiz sayfa istekleri denetim izine yazılır.
- Tetikleyicileri kaldırabilen veritabanı hesabını web uygulaması okuyamaz.
- Syslog şifresiz ve kimlik doğrulamasızdır: izinli ağdaki biri kayıt gönderebilir ve UDP'de gönderen adresini taklit edebilir. Portu yalnızca cihazlarınıza açın (`--syslog-from`). Tanımlanmamış kaynak sayısı 100 ile sınırlıdır; fazlası siz tanımlayana kadar bekler. Disk azalınca panel ve e-posta uyarır.
- Kamu SM istekleri sağlayıcının kuralı gereği şifresiz `http` ile gider; parolanız en az 16 karakter ve rastgele olsun. Diğer sağlayıcılarda parola yalnızca `https` ile gönderilir.
- Güvenlik açığı bulursanız ayrıntı yazmadan bir issue açın; size özelden ulaşılır.
- Çok müşterili kipte toplayıcı ile merkez arası TLS ile şifreli ve sertifikayla doğrulanır; her müşterinin portu yalnızca o müşterinin toplayıcı sertifikalarını kabul eder. Müşterilerin web ve mühürleme kullanıcıları, veritabanı hesapları ve dizinleri ayrıdır.

## Sınırlar

- Ara mühür aralığı içinde (varsayılan 60 dakika) sunucuya erişimi olan biri açık dosyadaki son kayıtları değiştirebilir; daha kısa aralık daha çok zaman damgası harcar. En sıkı yöntem kaydı cihazda (gateway) imzalamaktır.
- Damga kaydın alındıktan sonra değişmediğini gösterir; cihazın gönderdiği kaydın doğru ve eksiksiz olduğunu gösteremez. UDP'de ağda kaybolan kayıt fark edilmez; mümkünse TCP kullanın.
- Yerel zaman damgası nitelikli değildir; nitelikli damga için Kamu SM ya da RFC 3161 destekleyen başka bir sağlayıcı tanımlanmalıdır.
- Kamu SM desteği gerçek bir hesapla henüz denenmedi (bkz. [Zaman damgası](#zaman-damgası)).
- Kayıt içeriği ayrıştırılmaz; süzgeç metin araması yapar. "Bu IP o saatte hangi MAC'teydi" sorusunun cevabı DHCP satırlarından okunur.
- Tek sunucu, yüksek erişilebilirlik yok. Çok müşterili kipte toplayıcılar müşterinin ağında durur; merkez yine tek sunucudur (bkz. [docs/cok-musteri.md](docs/cok-musteri.md#bilinen-sınırlar)).
- Arşiv yedeği kurulumla gelmez; ayrı bir ortama kopyalamanız gerekir.

## Lisans

[MIT](LICENSE)
