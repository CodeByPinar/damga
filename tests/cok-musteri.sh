#!/usr/bin/env bash
# Çok müşterili kurulumun uçtan uca denemesi (root, Ubuntu 24.04 ya da 22.04, depo klasöründen):
#
#   sudo ./tests/cok-musteri.sh
#
# İki müşteri kurar, her birine bir toplayıcı paketi üretir, toplayıcıları bu
# makinede ayrı rsyslogd süreçleri olarak (kur.sh'nin kullandığı şablonla)
# çalıştırır, kayıt gönderir ve ayrımı denetler. GERÇEK bir sunucuda
# çalıştırmayın: müşteri, kullanıcı ve veritabanı oluşturur.
set -uo pipefail
cd "$(dirname "$0")/.."
A=${A:-deneme1}; B=${B:-deneme2}
FAIL=0
ok()   { printf '  \033[32m✓\033[0m %s\n' "$*"; }
bad()  { printf '  \033[31m✗\033[0m %s\n' "$*"; FAIL=$((FAIL + 1)); }
chk()  { if eval "$2" >/dev/null 2>&1; then ok "$1"; else bad "$1"; fi; }
chkn() { if eval "$2" >/dev/null 2>&1; then bad "$1"; else ok "$1"; fi; }

echo "Kurulum"
for m in $A $B; do
  ./deploy/damga-musteri ekle $m --domain $m.damga.test --admin-email yonetici@$m.test --org "$m Kurum" --no-firewall \
    --merkez-adi merkez.damga.test --merkez-adres 127.0.0.1 > /tmp/kur-$m.log 2>&1 || { tail -20 /tmp/kur-$m.log; exit 1; }
  ok "$m kuruldu"
done
damga-musteri toplayici-ekle $A ofis >/dev/null && damga-musteri toplayici-ekle $B ofis >/dev/null
damga-musteri liste
PA=$(. /etc/damga-musteri/$A/musteri.env; echo $RELP_PORT); PB=$(. /etc/damga-musteri/$B/musteri.env; echo $RELP_PORT)
chk "müşterilerin portları farklı" "[ $PA != $PB ]"
chk "toplayıcı paketi yalnızca root okur" "[ \$(stat -c %a /root/damga-toplayici-$A-ofis.tar.gz) = 600 ]"

echo "Toplayıcılar"
start_col() { # ad paket dinleme-portu [merkez-portu]
  local n=$1 pk=$2 p=$3 mp=${4:-} W=/etc/rsyslog.d/test-$1
  rm -rf $W /var/spool/rsyslog/test-$n; mkdir -p $W /var/spool/rsyslog/test-$n
  tar -xzf $pk -C $W
  ( . $W/damga-toplayici/ayar.env; [ -n "$mp" ] && MERKEZ_PORT=$mp
    { echo "global(workDirectory=\"/var/spool/rsyslog/test-$n\")"
      sed -e "s/__MUSTERI__/$MUSTERI/g" -e "s/__TOPLAYICI__/$TOPLAYICI/g" -e "s/__MERKEZ_ADRES__/$MERKEZ_ADRES/g" \
          -e "s/__MERKEZ_PORT__/$MERKEZ_PORT/g" -e "s/__MERKEZ_ADI__/$MERKEZ_ADI/g" -e "s/__PORT__/$p/g" -e "s/__KUYRUK__/1g/g" \
          -e "s#/etc/rsyslog.d/damga-toplayici/#$W/damga-toplayici/#g" $W/damga-toplayici/toplayici.conf; } > $W/rs.conf )
  chgrp -R syslog $W; chmod 0640 $W/damga-toplayici/toplayici.key
  rsyslogd -f $W/rs.conf -i /var/spool/rsyslog/test-$n/pid
}
start_col a /root/damga-toplayici-$A-ofis.tar.gz 5514
start_col b /root/damga-toplayici-$B-ofis.tar.gz 5515
start_col x /root/damga-toplayici-$B-ofis.tar.gz 5516 $PA   # B'nin sertifikasıyla A'nın portu
sleep 3
logger -n 127.0.0.1 -P 5514 -d -t dhcpd "DHCPACK on 10.10.5.23 to aa:bb:cc:dd:ee:01 ($A)"
logger -n 127.0.0.1 -P 5514 -T -t filterlog "$A tcp satiri"
logger -n 127.0.0.1 -P 5515 -d -t dhcpd "DHCPACK on 10.20.0.9 to aa:bb:cc:dd:ee:02 ($B)"
logger -n 127.0.0.1 -P 5516 -d -t sahte "capraz sizma denemesi"
D=$(date +%F); FA=/var/lib/damga-musteri/$A/spool/127.0.0.1/$D.log; FB=/var/lib/damga-musteri/$B/spool/127.0.0.1/$D.log
for i in $(seq 1 20); do [ -s $FA ] && [ -s $FB ] && grep -q tcp $FA && break; sleep 1; done
chk "$A kaydı $A'ya ulaştı (UDP ve TCP)" "grep -q '($A)' $FA && grep -q '$A tcp satiri' $FA"
chk "$B kaydı $B'ye ulaştı" "grep -q '($B)' $FB"
chkn "$B kaydı $A'da yok" "grep -q '$B' $FA"
chkn "çapraz sertifikayla gönderilen kayıt yazılmadı" "grep -rq 'capraz sizma' /var/lib/damga-musteri/"
chk "satır biçimi: zaman · cihaz IP · ad · ileti" "grep -qE '^[0-9]{4}-[0-9]{2}-[0-9]{2}T[^ ]+ 127\.0\.0\.1 [^ ]+ dhcpd' $FA"

echo "Kesinti"
systemctl stop rsyslog syslog.socket 2>/dev/null; systemctl stop rsyslog
for i in $(seq 1 10); do logger -n 127.0.0.1 -P 5514 -d -t fw "kesinti kaydi $i"; done
sleep 2; systemctl start rsyslog
for i in $(seq 1 40); do [ "$(grep -c 'kesinti kaydi' $FA)" -ge 10 ] && break; sleep 1; done
chk "merkez kapalıyken gönderilen 10 kaydın 10'u ulaştı" "[ \$(grep -c 'kesinti kaydi' $FA) -eq 10 ]"

echo "Mühür ve durum özeti"
systemctl start damga-run@$A.service damga-run@$B.service
chk "zamanlayıcı çalıştı" "systemctl show -p Result --value damga-run@$A.service | grep -qx success"
chk "durum özeti yazıldı" "[ -s /var/lib/damga-musteri/$A/durum/durum.json ] && [ -s /var/lib/damga-musteri/$B/durum/durum.json ]"
chkn "özette cihaz adresi yok" "grep -qE '10\.(10|20)\.|127\.0\.0\.1' /var/lib/damga-musteri/$A/durum/durum.json"

echo "Ayrım"
chkn "$B web kullanıcısı $A kayıtlarını okuyamaz" "sudo -u damga-$B cat $FA"
chkn "$B web kullanıcısı $A arşivini listeleyemez" "sudo -u damga-$B ls /var/lib/damga-musteri/$A/archive"
chkn "$B mühür kullanıcısı $A ayarlarını okuyamaz" "sudo -u damga-$B-s cat /etc/damga-musteri/$A/config.php"
chkn "$B mühür kullanıcısı $A zaman damgası anahtarını okuyamaz" "sudo -u damga-$B-s cat /etc/damga-musteri/$A/tsa/tsa.key"
for m in $A $B; do
  chkn "$m: rsyslog mühürleme grubunda değil" "id -nG syslog | tr ' ' '\n' | grep -qx damga-$m-s"
  chkn "$m: rsyslog kullanıcısı zaman damgası anahtarını okuyamaz" "runuser -u syslog -- cat /etc/damga-musteri/$m/tsa/tsa.key"
  chkn "$m: web kullanıcısı şema hesabını okuyamaz" "sudo -u damga-$m cat /etc/damga-musteri/$m/migrate.php"
  chkn "$m: config.php'de şema hesabı yok" "grep -q db_migrate /etc/damga-musteri/$m/config.php"
done
chk  "merkez kullanıcısı durum özetini okur" "sudo -u damga-merkez cat /var/lib/damga-musteri/$A/durum/durum.json"
chkn "merkez kullanıcısı kayıtları okuyamaz" "sudo -u damga-merkez cat $FA"
pw() { php -r '$c = require $argv[1]; echo $c["db"]["pass"];' /etc/damga-musteri/$1/config.php; }
myq() { local f r; f=$(mktemp); printf '[client]\nuser=%s\npassword=%s\n' "dm_$1_app" "$(pw $1)" > $f; mariadb --defaults-extra-file=$f -N -e "$2"; r=$?; rm -f $f; return $r; }
chk  "$B veritabanı hesabı kendi veritabanını okur" "myq $B 'SELECT COUNT(*) FROM damga_$B.users'"
chkn "$B veritabanı hesabı $A veritabanını okuyamaz" "myq $B 'SELECT COUNT(*) FROM damga_$A.users'"

echo "Web"
for m in $A $B; do
  chk "$m giriş sayfası" "[ \$(curl -sk -o /dev/null -w '%{http_code}' --resolve $m.damga.test:443:127.0.0.1 https://$m.damga.test/login) = 200 ]"
done
chkn "tanımsız alan adı hiçbir müşteriye düşmüyor" "curl -sk --resolve yok.damga.test:443:127.0.0.1 https://yok.damga.test/login"

echo "Merkez"
damga-musteri merkez-kur --domain merkez.damga.test >/dev/null 2>&1
printf 'ci-deneme-parolasi-123\n' | damga-musteri merkez-parola yonetici >/dev/null
M="--resolve merkez.damga.test:443:127.0.0.1"
chk "parolasız 401" "[ \$(curl -sk $M -o /dev/null -w '%{http_code}' https://merkez.damga.test/) = 401 ]"
chk "panel iki müşteriyi gösteriyor" "curl -sk $M -u yonetici:ci-deneme-parolasi-123 https://merkez.damga.test/ | grep -q $A && curl -sk $M -u yonetici:ci-deneme-parolasi-123 https://merkez.damga.test/ | grep -q $B"
echo '{"kontroller":[1],"kurum":[1],"disk":"x"}' > /var/lib/damga-musteri/$B/durum/durum.json
chk "bir müşterinin bozuk dosyası paneli düşürmüyor" "curl -sk $M -u yonetici:ci-deneme-parolasi-123 https://merkez.damga.test/ | grep -q 'Durum dosyası bozuk' && curl -sk $M -u yonetici:ci-deneme-parolasi-123 https://merkez.damga.test/ | grep -q $A"
systemctl start damga-run@$B.service
chk "damga-musteri durum çalışıyor" "damga-musteri durum | grep -q $A"

echo "Durdur, başlat, toplayıcı sil"
damga-musteri durdur $B >/dev/null 2>&1; sleep 2
chkn "durdurulan müşterinin portu kapandı" "ss -ltn | grep -q ':$PB '"
damga-musteri baslat $B >/dev/null 2>&1; sleep 2
chk "başlatılan müşterinin portu açık" "ss -ltn | grep -q ':$PB '"
chk "başlatılan müşterinin zamanlayıcısı planlandı" "systemctl show -p NextElapseUSecRealtime --value damga-run@$B.timer | grep -q :"
damga-musteri toplayici-sil $A ofis >/dev/null; sleep 20
logger -n 127.0.0.1 -P 5514 -d -t fw "silinen toplayicidan"; sleep 5
chkn "silinen toplayıcının kaydı kabul edilmedi" "grep -q 'silinen toplayicidan' $FA"

damga-musteri toplayici-ekle $A ofis >/dev/null; sleep 20
logger -n 127.0.0.1 -P 5514 -d -t fw "eski sertifikayla"; sleep 5
chkn "aynı adla yeni toplayıcı açılınca eski sertifika kabul edilmiyor" "grep -qE 'eski sertifikayla|silinen toplayicidan' $FA"
start_col y /root/damga-toplayici-$A-ofis.tar.gz 5517; sleep 3
logger -n 127.0.0.1 -P 5517 -d -t fw "yeni sertifikayla"
for i in $(seq 1 20); do grep -q 'yeni sertifikayla' $FA && break; sleep 1; done
chk "yeni toplayıcının kaydı ulaştı" "grep -q 'yeni sertifikayla' $FA"
K=0; for i in $(seq 1 40); do [ "$(curl -sk $M -o /dev/null -w '%{http_code}' -u yonetici:yanlis https://merkez.damga.test/)" = 429 ] && K=1; done
chk "merkez panelinde parola denemesi yavaşlatılıyor" "[ $K = 1 ]"

for n in a b x y; do kill "$(cat /var/spool/rsyslog/test-$n/pid 2>/dev/null)" 2>/dev/null; rm -rf /etc/rsyslog.d/test-$n /var/spool/rsyslog/test-$n; done
echo; [ $FAIL -eq 0 ] && echo "Tümü başarılı." || echo "$FAIL başarısız."
exit $FAIL
