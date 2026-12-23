# Çok müşterili hizmet: Damga Merkez

Bu belge, Damga'yı tek bir sunucuda birden fazla kuruma hizmet olarak sunmak için yazıldı. Bir işletmeye kendi sunucusunda kurulum yapacaksanız README'deki normal kurulum yeterli.

## Nasıl çalışır

```
Müşterinin ağı                         Hizmet sunucusu
─────────────────                      ──────────────────────────────────────────
güvenlik duvarı ┐                      port 2515 (yalnızca otela.* sertifikası)
DHCP sunucusu   ├─ UDP/TCP 514 ─▶ Toplayıcı ══ RELP + TLS ══▶ otela'nın Damga'sı
hotspot         ┘                      otela.damga.ornek.com   ← müşterinin paneli
                                       merkez.damga.ornek.com  ← sizin paneliniz
```

- **Her müşteri ayrı bir Damga'dır.** Aynı kod (`/opt/damga`) kullanılır ama her müşterinin kendi veritabanı ve veritabanı hesapları, kendi Linux kullanıcıları, kendi dizinleri, kendi web adresi, kendi zaman damgası hesabı ve toplayıcıları için kendi portu vardır.
- **Müşteriler birbirinin kaydını göremez.** Ayrım uygulama kodunda değil, işletim sistemi ve veritabanı seviyesindedir. Bir müşterinin web uygulamasında hata olsa bile diğer müşterinin dosyalarını okuyamaz, veritabanına bağlanamaz.
- **Toplayıcı:** Müşterinin ağındaki küçük bir Linux makinedir. Cihazlar logu ona gönderir. O da her kaydı, cihazın iç IP adresi ve kaydın ulaştığı anla birlikte merkeze şifreli (TLS) ve onaylı (RELP) iletir. Merkeze ulaşamazsa kayıtları diskte bekletir.
- **Sertifika:** Her toplayıcının merkezin imzaladığı kendi sertifikası vardır (`müşteri.toplayıcı.ek`; ek her pakette farklıdır). Bir müşterinin portu yalnızca o müşterinin toplayıcılarını kabul eder. Başka müşterinin geçerli sertifikasıyla bağlanma denemesi reddedilir.
- **Damga Merkez paneli:** Tüm müşterilerin durumunu tek ekranda gösterir: kayıt geliyor mu, zamanlayıcı çalışıyor mu, doğrulama, zaman damgası bakiyesi, disk. Panel her müşterinin yazdığı **durum özetini** okur. Loglara, cihaz adreslerine ve veritabanlarına erişimi yoktur.

## Kurulum

Gereksinimler normal kurulumla aynı: temiz bir Ubuntu Server 24.04 ya da 22.04, alan adları, saat dilimi `Europe/Istanbul`. Toplayıcıların bağlanacağı portların (2514'ten başlar) internete açık olması gerekir.

### 1. İlk müşteri

Depo klasöründen:

```bash
sudo ./deploy/damga-musteri ekle otela \
  --domain otela.damga.ornek.com \
  --admin-email it@otela.com.tr \
  --org "Otel A Turizm A.Ş." \
  --merkez-adi merkez.damga.ornek.com \
  --merkez-adres 203.0.113.10
```

- `otela`: müşteri adı. Küçük harf ve rakam, harfle başlar, 2–16 karakter.
- `--merkez-adi`: sunucunun toplayıcılara görünen adı; toplayıcılar sunucuyu bu adla doğrular. Yalnızca ilk müşteride verilir.
- `--merkez-adres`: toplayıcıların bağlanacağı adres (IP ya da DNS). Yalnızca ilk müşteride verilir.
- `--tls-cert` / `--tls-key`: web için hazır sertifika (ör. `*.damga.ornek.com`). Verilmezse kendinden imzalı sertifika üretilir.
- Zaman damgası seçenekleri normal kurulumla aynı (`--kamusm-id`, `--tsa-url`, `--tsa-ca`). **Her müşterinin kendi Kamu SM hesabı** tanımlanmalı.

Betik ilk yöneticinin geçici parolasını bir kez gösterir; müşteriye güvenli bir yolla iletin.

`damga-musteri` ilk kurulumda `/usr/local/sbin`'e de kopyalanır; sonraki komutlar her yerden çalışır.

### 2. Toplayıcı

Her müşteri ağı (şube) için bir toplayıcı:

```bash
sudo damga-musteri toplayici-ekle otela merkezofis
# → /root/damga-toplayici-otela-merkezofis.tar.gz
```

Paket özel anahtar içerir. Müşteriye güvenli bir yolla iletin; müşterinin ağındaki Ubuntu/Debian makinede:

```bash
tar -xzf damga-toplayici-otela-merkezofis.tar.gz
sudo ./damga-toplayici/kur.sh --izin 192.168.1.0/24
```

`kur.sh` rsyslog'u kurar, sertifikaları yerleştirir, merkeze TLS bağlantısını dener. Ardından müşterinin cihazları syslog'u toplayıcının adresine (UDP/TCP 514) gönderir. Müşterinin panelindeki **Cihazları bağlama** sayfası bu kipte toplayıcıya göre yazılmış örnekler gösterir.

Toplayıcının gereksinimi küçük: 1 çekirdek, 1 GB bellek, kesinti süresi kadar disk (varsayılan en fazla 20 GB bekletir, `--kuyruk` ile değişir). Saatinin doğru olması (NTP) şarttır: kayıttaki zaman, kaydın toplayıcıya ulaştığı andır.

### 3. Merkez paneli

```bash
sudo damga-musteri merkez-kur --domain merkez.damga.ornek.com
sudo damga-musteri merkez-parola yonetici
```

Panel parola ile korunur (nginx). Sorun çıktığında e-posta için `/etc/damga-merkez/merkez.php` dosyasında `mail` ve `merkez.alici` alanlarını doldurun. `damga-merkez.timer` 15 dakikada bir denetler; aynı sorunlar sürerken günde bir hatırlatır, sorunlar değişince ya da giderilince hemen yazar.

## Günlük işler

| Komut | Ne yapar |
|---|---|
| `damga-musteri liste` | Müşteriler, adresleri, portları, toplayıcıları |
| `damga-musteri durum` | Tüm müşterilerin durumu (merkez panelindeki tablo) |
| `damga-musteri durum --kontrol` | Sorunlu müşteri varsa çıkış kodu 1: Zabbix ya da başka izleme sistemine bağlanabilir |
| `damga-musteri ekle AD --domain ...` | Yeni müşteri; var olan müşteride ayarları günceller (ör. zaman damgası sağlayıcısı eklemek) |
| `damga-musteri toplayici-ekle AD TOPLAYICI` | Yeni toplayıcı paketi |
| `damga-musteri toplayici-sil AD TOPLAYICI` | Toplayıcının sertifikasını geçersiz kılar (çalınan ya da değişen makine). Aynı adla yenisi eklense de eski sertifika çalışmaz |
| `damga-musteri durdur AD` | Web sitesini, zamanlayıcıyı ve toplayıcı portunu kapatır. Veriler, veritabanı ve arşiv yerinde kalır |
| `damga-musteri baslat AD` | Durdurulan müşteriyi açar |
| `damga-musteri guncelle` | Depo klasöründen: kodu günceller, her müşteride önce veritabanı yedeği alır, sonra migration uygular |

Müşteriyi tamamen kaldırmak (verileri silmek) bilerek komuta konmadı. 5651 kayıtları saklama süresi dolmadan silinmemeli. Gerekirse önce `durdur`, sonra arşivi müşteriye teslim edin; silme işlemini elle yapın.

## Dizinler (müşteri `otela` için)

| Yol | Sahip | İçerik |
|---|---|---|
| `/etc/damga-musteri/otela/` | root:damga-otela 750 | `config.php`, `app-key.php`, `migrate.php` (yalnızca root), zaman damgası anahtarları, `musteri.env` (adres, port), `toplayicilar` |
| `/var/lib/damga-musteri/otela/spool/<cihaz-ip>/` | syslog:damga-otela-s 2770 | Bugünün kayıtları |
| `/var/lib/damga-musteri/otela/archive/` | damga-otela-s:damga-otela 2750 | Mühürlü günler ve damgalar |
| `/var/lib/damga-musteri/otela/durum/durum.json` | damga-otela-s:damga-merkez 2750 | Merkezin okuduğu durum özeti |
| `/var/backups/damga-musteri/otela/` | root 700 | Gece veritabanı yedekleri |
| `/etc/rsyslog.d/31-damga-otela.conf` | root 644 | Müşterinin portu ve kabul ettiği toplayıcılar (üretilir; elle değiştirmeyin) |
| `/etc/damga-merkez/ca/` | root 700 | Toplayıcı sertifikalarını imzalayan kök. **Ayrıca yedekleyin.** |

Kullanıcılar: `damga-otela` (web), `damga-otela-s` (mühürleme), `damga-merkez` (panel). Gelen kayıt dizininin grubu `damga-otela-g`. Veritabanı: `damga_otela`, hesaplar `dm_otela_app` ve `dm_otela_mig`. Zamanlayıcılar: `damga-run@otela.timer`, `damga-backup@otela.timer`.

## Neler denendi

Ubuntu 24.04 ve 22.04 üzerinde iki müşteri ve üç toplayıcıyla:

- Her müşterinin kaydı yalnızca kendi dizinine yazıldı. Başka müşterinin geçerli sertifikasıyla bağlanma reddedildi, kayıt hiçbir yere yazılmadı.
- Merkez kapalıyken gönderilen 10 kaydın 10'u merkez açılınca ulaştı.
- Bir müşterinin web ve mühürleme kullanıcısı diğer müşterinin arşivini, kayıtlarını, ayarlarını ve zaman damgası anahtarını okuyamadı. Merkez kullanıcısı yalnızca durum özetini okuyabildi.
- Bir müşterinin veritabanı hesabı diğer müşterinin veritabanına bağlanamadı.
- Tanımsız alan adıyla ya da IP ile gelen web isteği hiçbir müşterinin sayfasına düşmedi.
- Durdurma, başlatma, toplayıcı silme ve güncelleme beklendiği gibi çalıştı.

## Bilinen sınırlar

- **Merkez yeniden başladığında** (müşteri ya da toplayıcı eklerken, güncellerken) açık bağlantılar kopar. Toplayıcı bunu en geç 15 saniyede fark eder (nabız iletisi) ve onay bekleyen kayıtları yeniden gönderir. **Bu 15 saniye içinde toplayıcı makinesi de kapanırsa o arada gönderilmiş kayıtlar kaybolabilir.** Denemede bu durum bilerek oluşturuldu ve kayıp görüldü. Merkezi yeniden başlatan işleri yoğun olmayan saatlerde yapın.
- **Toplayıcının rsyslog'u yeniden başlarken** (genelde 1-2 saniye) cihazların gönderdiği kayıtlar kaybolur; kayıt daha kuyruğa girmemiştir. İki sunuculu uzun testte Ubuntu'nun otomatik güncellemesi (`needrestart`) toplayıcıda rsyslog'u bir sabahta 10'dan fazla kez yeniden başlattı ve yaklaşık 1,06 milyon kayıttan 188'i kayboldu. `kur.sh` artık bunu kapatır; güncelleme gerektiriyorsa rsyslog'u gece 04:30-04:45 arasında bir kez yeniden başlatır (`damga-toplayici-yenile.timer`). Kütüphane güncellemeleri rsyslog için o saate kadar devreye girmez. `rsyslog` paketinin kendisi güncellenirse yeniden başlatma yine hemen olur. Kısa kesintide bile kayıp istenmiyorsa cihazlar iki ayrı toplayıcıya birden göndermelidir; bu durumda kayıtlar iki kez yazılır.
- **Merkez yeniden başladığında bazı kayıtlar iki kez yazılabilir** (testte 6 yeniden başlatmanın 3'ünde, her birinde 125 kayıt). Onayı gelmeyen kayıt yeniden gönderilir; kayıp yerine tekrar tercih edilir.
- **Aynı müşterinin iki şubesinde aynı iç IP adresleri** varsa (ör. iki şubede de 192.168.1.1) cihazlar tek kaynakta birleşir. Böyle müşterileri şube başına ayrı müşteri olarak açın (`otelasube1`, `otelasube2`).
- Kayıttaki zaman, kaydın toplayıcıya ulaştığı andır; günlük dosya ise kaydın merkeze ulaştığı güne göre açılır. Gün dönümünde bağlantı kesik kaldıysa, gecikmeyle gelen kayıtlar ertesi günün dosyasında yer alır (satırdaki zaman doğru kalır).
- Toplayıcı paketi özel anahtarı içerir. Paket güvenli yolla taşınmalı ve kurulumdan sonra silinmelidir.
- Merkezin kendisi (veritabanı, arşiv) tek sunucudur. Yüksek erişilebilirlik yoktur; arşivin ayrı bir ortama yedeklenmesi gerekir.

## Hukuki notlar

Teknik bir öneri değil, hatırlatma: 5651 yükümlülüğü işletmede kalır. Hizmeti sunan taraf KVKK'da veri işleyen olur; her müşteriyle veri işleme sözleşmesi yapılmalıdır. Zaman damgası hesabının kimin adına olacağı ve yetkili makam talebinde dışa aktarımı kimin yapacağı sözleşmede yazmalıdır.
