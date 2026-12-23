#!/usr/bin/env bash
# Damga Toplayıcı kurulumu. Müşterinin ağındaki Ubuntu/Debian makinede, paket klasöründen:
#
#   sudo ./damga-toplayici/kur.sh [--port 514] [--izin 192.168.1.0/24] [--kuyruk 20g]
#
#   --port N        Cihazların log göndereceği port, UDP ve TCP (varsayılan: 514)
#   --izin CIDR     Yalnızca bu ağdan kayıt kabul et (UFW açıksa). Verilmezse özel ağlar:
#                   10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16
#   --kuyruk BOYUT  Merkeze ulaşılamadığında diskte bekletilecek en fazla kayıt (varsayılan: 20g)
#
# Tekrar çalıştırmak güvenlidir: sertifikaları ve ayarı yeniler.
set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PORT=514; IZIN=""; KUYRUK=20g
while [[ $# -gt 0 ]]; do
  case "$1" in
    --port)   PORT="$2"; shift 2 ;;
    --izin)   IZIN="$2"; shift 2 ;;
    --kuyruk) KUYRUK="$2"; shift 2 ;;
    -h|--help) sed -n '2,12p' "$0"; exit 0 ;;
    *) echo "Bilinmeyen seçenek: $1" >&2; exit 2 ;;
  esac
done
say()  { printf '\n\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[!]\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31m[x]\033[0m %s\n' "$*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "root olarak çalıştırın: sudo $0"
[[ "$PORT" =~ ^[0-9]+$ ]] || die "Geçersiz port: $PORT"
[[ "$KUYRUK" =~ ^[0-9]+[kmgKMG]?$ ]] || die "Geçersiz kuyruk boyutu: $KUYRUK"
for f in ayar.env ca.crt toplayici.crt toplayici.key toplayici.conf; do
  [[ -f "$DIR/$f" ]] || die "Paket eksik: $f"
done
. "$DIR/ayar.env"
[[ "$MUSTERI" =~ ^[a-z][a-z0-9]{1,15}$ && "$TOPLAYICI" =~ ^[a-z0-9-]+$ && "$MERKEZ_PORT" =~ ^[0-9]+$ \
   && "$MERKEZ_ADRES" =~ ^[A-Za-z0-9.:-]+$ && "$MERKEZ_ADI" =~ ^[A-Za-z0-9.-]+$ ]] || die "ayar.env geçersiz."

say "Paketler"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq --no-install-recommends rsyslog rsyslog-relp rsyslog-openssl openssl ca-certificates >/dev/null

say "Sertifikalar"
openssl verify -CAfile "$DIR/ca.crt" "$DIR/toplayici.crt" >/dev/null || die "Toplayıcı sertifikası pakettaki kökle doğrulanamadı."
T=/etc/rsyslog.d/damga-toplayici
install -d -o root -g syslog -m 0750 "$T"
install -o root -g root   -m 0644 "$DIR/ca.crt" "$T/ca.crt"
install -o root -g root   -m 0644 "$DIR/toplayici.crt" "$T/toplayici.crt"
# rsyslog yetkisini syslog kullanıcısına düşürdükten sonra da okuyabilmeli.
install -o root -g syslog -m 0640 "$DIR/toplayici.key" "$T/toplayici.key"
echo "    $(openssl x509 -in "$T/toplayici.crt" -noout -subject -enddate | paste -sd' ' -)"

say "rsyslog (UDP/TCP $PORT → $MERKEZ_ADRES:$MERKEZ_PORT)"
if grep -RlsE '^[^#]*(imudp|imtcp)' /etc/rsyslog.conf /etc/rsyslog.d/*.conf | grep -v '20-damga-toplayici.conf' | grep -q .; then
  warn "Başka bir yapılandırma da imudp/imtcp yüklüyor; aynı modül iki kez yüklenemez:"
  grep -RlsE '^[^#]*(imudp|imtcp)' /etc/rsyslog.conf /etc/rsyslog.d/*.conf | grep -v '20-damga-toplayici.conf' >&2
  die "O satırları kapatıp yeniden çalıştırın."
fi
sed -e "s/__MUSTERI__/$MUSTERI/g" -e "s/__TOPLAYICI__/$TOPLAYICI/g" \
    -e "s/__MERKEZ_ADRES__/$MERKEZ_ADRES/g" -e "s/__MERKEZ_PORT__/$MERKEZ_PORT/g" -e "s/__MERKEZ_ADI__/$MERKEZ_ADI/g" \
    -e "s/__PORT__/$PORT/g" -e "s/__KUYRUK__/$KUYRUK/g" \
    "$DIR/toplayici.conf" > /etc/rsyslog.d/20-damga-toplayici.conf
chmod 0644 /etc/rsyslog.d/20-damga-toplayici.conf
rsyslogd -N1 >/dev/null 2>&1 || { rsyslogd -N1 2>&1 | tail -5 >&2; die "rsyslog yapılandırması geçersiz."; }
systemctl enable rsyslog >/dev/null 2>&1 || true
systemctl restart rsyslog

say "Güncelleme sırasında kesinti olmasın"
# BAŞLA: güncelleme ayarı
# rsyslog kapalıyken cihazların gönderdiği kayıt kaybolur. Ubuntu'da needrestart, otomatik
# güncellemedeki her paketten sonra rsyslog'u yeniden başlatabilir (bir sabahta 10'dan fazla).
# Bunu kapatıyoruz; gerekiyorsa gece bir kez yeniden başlatılır.
install -d -m 0755 /etc/needrestart/conf.d
cat > /etc/needrestart/conf.d/damga-toplayici.conf <<'NR'
# Damga Toplayıcı: rsyslog'u her paket güncellemesinde yeniden başlatma.
# Gerekirse damga-toplayici-yenile.timer gece bir kez başlatır.
$nrconf{override_rc}{qr(^rsyslog)} = 0;
NR
cat > /usr/local/sbin/damga-toplayici-yenile <<'YN'
#!/bin/sh
# rsyslog güncellenmiş (diskten silinmiş eski) dosyalarla çalışıyorsa yeniden başlatır.
PID=$(systemctl show -p MainPID --value rsyslog)
[ "${PID:-0}" -gt 0 ] || { echo "rsyslog çalışmıyor, başlatılıyor"; exec systemctl start rsyslog; }
if grep -qE ' /usr/.*\(deleted\)$' "/proc/$PID/maps"; then
  rsyslogd -N1 >/dev/null 2>&1 || { echo "rsyslog yapılandırması geçersiz; yeniden başlatılmadı" >&2; exit 1; }
  echo "Güncellenmiş kütüphane var, rsyslog yeniden başlatılıyor"
  exec systemctl restart rsyslog
fi
echo "Yeniden başlatma gerekmiyor"
YN
chmod 0755 /usr/local/sbin/damga-toplayici-yenile
cat > /etc/systemd/system/damga-toplayici-yenile.service <<'SV'
[Unit]
Description=Damga Toplayıcı: güncelleme sonrası gerekiyorsa rsyslog'u yeniden başlat

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/damga-toplayici-yenile
SV
cat > /etc/systemd/system/damga-toplayici-yenile.timer <<'TM'
[Unit]
Description=Damga Toplayıcı: gece rsyslog denetimi

[Timer]
OnCalendar=*-*-* 04:30:00
RandomizedDelaySec=15min

[Install]
WantedBy=timers.target
TM
systemctl daemon-reload
systemctl enable --now damga-toplayici-yenile.timer >/dev/null 2>&1
# BİTİR: güncelleme ayarı
echo "    rsyslog güncellemede hemen yeniden başlamaz; gerekirse gece 04:30'da bir kez başlar."

if command -v ufw >/dev/null && ufw status 2>/dev/null | grep -q "Status: active"; then
  say "Güvenlik duvarı"
  if [[ -z "$IZIN" ]] && ufw show added 2>/dev/null | grep -qE "^ufw allow $PORT( |$)"; then
    warn "Port $PORT herkese açık (önceki kurulumdan). Yalnızca cihazlarınıza açmak için: --izin 192.168.1.0/24"
  else
    for c in ${IZIN:-10.0.0.0/8 172.16.0.0/12 192.168.0.0/16}; do
      ufw allow from "$c" to any port "$PORT" comment 'Damga toplayici' >/dev/null
    done
    ufw delete allow "$PORT" >/dev/null 2>&1 || true
    if [[ -n "$IZIN" ]]; then
      for c in 10.0.0.0/8 172.16.0.0/12 192.168.0.0/16; do
        [[ "$c" == "$IZIN" ]] || ufw delete allow from "$c" to any port "$PORT" >/dev/null 2>&1 || true
      done
    fi
    [[ -n "$IZIN" ]] || warn "Port $PORT yalnızca özel ağlara açıldı. Cihazlarınızın ağına daraltmak için: --izin 192.168.1.0/24"
  fi
fi

say "Merkeze bağlantı deneniyor"
if timeout 10 openssl s_client -connect "$MERKEZ_ADRES:$MERKEZ_PORT" -CAfile "$T/ca.crt" \
     -cert "$T/toplayici.crt" -key "$T/toplayici.key" -verify_return_error -verify_hostname "$MERKEZ_ADI" -brief </dev/null >/dev/null 2>&1; then
  echo "    TLS bağlantısı kuruldu: $MERKEZ_ADRES:$MERKEZ_PORT ($MERKEZ_ADI)"
else
  warn "Merkeze bağlanılamadı ($MERKEZ_ADRES:$MERKEZ_PORT). Kayıtlar diskte bekletilir; ağ ve güvenlik duvarını kontrol edin."
fi
IP="$(hostname -I 2>/dev/null | awk '{print $1}')"
say "Kurulum tamam"
echo "    Cihazlarınızı syslog'u ${IP:-bu makine} adresine, $PORT portuna (UDP ya da TCP) gönderecek şekilde ayarlayın."
echo "    Kayıtlar merkezde, cihazın iç IP adresiyle görünür. Makinenin saatinin doğru olması (NTP) şarttır."
echo "    Bu paketteki toplayici.key özel anahtardır; kurulumdan sonra paketi silin."
