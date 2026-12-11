#!/usr/bin/env bash
# Damga — Ubuntu Server 24.04 LTS kurulum betiği.
#
# Temiz bir Ubuntu 24.04 üzerinde Nginx + PHP-FPM 8.3 + MariaDB + rsyslog kurar,
# Damga'yı /opt/damga altına yerleştirir, syslog dinleyicisini ve
# mühürleme zamanlayıcısını açar.
# İdempotenttir: tekrar çalıştırmak mevcut kurulumu bozmaz, yalnızca
# kodu günceller ve bekleyen migration'ları uygular.
#
# Kullanım (depo klasöründen):
#   sudo ./deploy/install.sh --domain damga.kurum.local --admin-email ben@kurum.local
#
# Seçenekler:
#   --domain ADI          Nginx server_name (varsayılan: sunucunun adı)
#   --admin-email E       İlk yönetici (yalnızca ilk kurulumda)
#   --admin-name "AD"     İlk yöneticinin adı (varsayılan: Yönetici)
#   --org "KURUM"         Yerel zaman damgası sertifikasındaki kurum adı
#   --syslog-port N       Syslog portu, UDP ve TCP (varsayılan: 514)
#   --syslog-from CIDR    Syslog'u yalnızca bu ağdan kabul et (UFW; ör. 10.0.0.0/8)
#   --demo                Yönetici yerine demo verisini yükle (sunum için)
#   --no-tls              Kendinden imzalı sertifika üretme, yalnızca HTTP
#   --no-firewall         UFW'ye dokunma

set -euo pipefail

APP_DIR=/opt/damga
CONF_DIR=/etc/damga
DATA_DIR=/var/lib/damga
BACKUP_DIR=/var/backups/damga
APP_USER=damga
SEAL_USER=damga-seal
DB_NAME=damga
PHP_VER=8.3

DOMAIN="$(hostname -f 2>/dev/null || hostname)"
ADMIN_EMAIL=""
ADMIN_NAME="Yönetici"
ORG="Damga"
SYSLOG_PORT=514
SYSLOG_FROM=""
DEMO=0
TLS=1
FIREWALL=1

while [[ $# -gt 0 ]]; do
  case "$1" in
    --domain)      DOMAIN="$2"; shift 2 ;;
    --admin-email) ADMIN_EMAIL="$2"; shift 2 ;;
    --admin-name)  ADMIN_NAME="$2"; shift 2 ;;
    --org)         ORG="$2"; shift 2 ;;
    --syslog-port) SYSLOG_PORT="$2"; shift 2 ;;
    --syslog-from) SYSLOG_FROM="$2"; shift 2 ;;
    --demo)        DEMO=1; shift ;;
    --no-tls)      TLS=0; shift ;;
    --no-firewall) FIREWALL=0; shift ;;
    -h|--help)     sed -n '2,24p' "$0"; exit 0 ;;
    *) echo "Bilinmeyen seçenek: $1" >&2; exit 2 ;;
  esac
done
[[ "$SYSLOG_PORT" =~ ^[0-9]+$ ]] || { echo "Geçersiz port: $SYSLOG_PORT" >&2; exit 2; }
SCHEME=https; [[ $TLS -eq 0 ]] && SCHEME=http

SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
say()  { printf '\n\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[!]\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31m[x]\033[0m %s\n' "$*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "root olarak çalıştırın: sudo $0"
. /etc/os-release
[[ "${ID}" == "ubuntu" && "${VERSION_ID}" == "24.04" ]] || warn "Ubuntu 24.04 bekleniyordu, bulunan: ${PRETTY_NAME}. Devam ediliyor."
[[ -f "$SRC_DIR/public/index.php" ]] || die "Damga kaynak kodu bulunamadı: $SRC_DIR"
HAS_SYSTEMD=0; [[ -d /run/systemd/system ]] && HAS_SYSTEMD=1

# --------------------------------------------------------------------- Paketler
say "Paketler kuruluyor"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq --no-install-recommends \
  nginx mariadb-server openssl rsync ca-certificates rsyslog \
  php${PHP_VER}-fpm php${PHP_VER}-cli php${PHP_VER}-mysql php${PHP_VER}-mbstring \
  php${PHP_VER}-intl php${PHP_VER}-xml php${PHP_VER}-zip >/dev/null

svc() { # svc start|restart|reload|enable NAME
  if [[ $HAS_SYSTEMD -eq 1 ]]; then systemctl "$1" "$2"; else service "$2" "${1/enable/start}" >/dev/null || true; fi
}
svc enable mariadb; svc start mariadb

TZ_NOW="$(cat /etc/timezone 2>/dev/null || timedatectl show -p Timezone --value 2>/dev/null || echo '?')"
[[ "$TZ_NOW" == "Europe/Istanbul" ]] || warn "Sunucu saat dilimi $TZ_NOW. Günlük dosyalar sunucu saatine göre açılır; Türkiye saatiyle gün sınırı için: sudo timedatectl set-timezone Europe/Istanbul"

# --------------------------------------------------------------------- Kullanıcılar ve dizinler
# damga      : web uygulaması (PHP-FPM). Arşivi okur, yazamaz.
# damga-seal : zamanlayıcı. Arşive yazar, zaman damgası anahtarını okur.
# syslog     : rsyslog. Yalnızca spool'a yazar.
say "Sistem kullanıcıları ve dizinler"
id -u "$APP_USER"  >/dev/null 2>&1 || useradd --system --home-dir "$APP_DIR" --shell /usr/sbin/nologin "$APP_USER"
id -u "$SEAL_USER" >/dev/null 2>&1 || useradd --system --home-dir "$DATA_DIR" --shell /usr/sbin/nologin "$SEAL_USER"
usermod -aG "$APP_USER" "$SEAL_USER"
id -u syslog >/dev/null 2>&1 && usermod -aG "$SEAL_USER" syslog
install -d -o root -g root -m 0755 "$APP_DIR"
install -d -o root -g "$APP_USER" -m 0750 "$CONF_DIR"
install -d -o root -g root -m 0751 "$DATA_DIR"
install -d -o "$APP_USER" -g "$APP_USER" -m 0700 "$DATA_DIR/sessions"
install -d -o syslog -g "$SEAL_USER" -m 2770 "$DATA_DIR/spool"
install -d -o "$SEAL_USER" -g "$APP_USER" -m 2750 "$DATA_DIR/archive"
install -d -o "$APP_USER" -g "$APP_USER" -m 2770 "$DATA_DIR/exports"
install -d -o "$SEAL_USER" -g "$SEAL_USER" -m 0750 "$DATA_DIR/state"
install -d -o root -g root -m 0700 "$BACKUP_DIR"

# Kod root'a ait ve uygulama kullanıcıları tarafından YAZILAMAZ.
rsync -a --delete --exclude '.git' --exclude 'config/config.php' --exclude 'tests' "$SRC_DIR/" "$APP_DIR/"
chown -R root:root "$APP_DIR"
find "$APP_DIR" -type d -exec chmod 0755 {} +
find "$APP_DIR" -type f -exec chmod 0644 {} +
chmod 0755 "$APP_DIR"/deploy/*.sh

# --------------------------------------------------------------------- Zaman damgası
say "Yerel zaman damgası sertifikası"
"$SRC_DIR/deploy/tsa-local.sh" "$CONF_DIR/tsa" "$ORG"
chown -R root:"$SEAL_USER" "$CONF_DIR/tsa"
chmod 0750 "$CONF_DIR/tsa"
chmod 0640 "$CONF_DIR/tsa/"*.key
install -m 0644 "$CONF_DIR/tsa/ca.crt" "$CONF_DIR/tsa-ca.crt"

# --------------------------------------------------------------------- Veritabanı
say "Veritabanı"
gen_pass() { openssl rand -base64 36 | tr -dc 'A-Za-z0-9' | head -c 32; }
if [[ ! -f "$CONF_DIR/config.php" ]]; then
  APP_PASS="$(gen_pass)"; MIG_PASS="$(gen_pass)"
  sed -e "s/__DB_NAME__/$DB_NAME/g" -e "s/__APP_PASS__/$APP_PASS/" -e "s/__MIGRATE_PASS__/$MIG_PASS/" \
      "$SRC_DIR/deploy/mariadb/users.sql" | mariadb
  cat > "$CONF_DIR/config.php" <<PHP
<?php
// install.sh tarafından üretildi: $(date -Iseconds)
return [
    'db' => ['dsn' => 'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=$DB_NAME;charset=utf8mb4', 'user' => 'damga_app', 'pass' => '$APP_PASS'],
    'db_migrate' => ['dsn' => 'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=$DB_NAME;charset=utf8mb4', 'user' => 'damga_migrate', 'pass' => '$MIG_PASS'],
    'secure_cookies' => $([[ $TLS -eq 1 ]] && echo true || echo false),
    'debug' => false,
    'app_url' => '$SCHEME://$DOMAIN',
    // Zaman damgası: local (kurum içi) | rfc3161 (dış sağlayıcı) | off. Ayrıntı: config/config.example.php
    'tsa' => ['mode' => 'local', 'dir' => '$CONF_DIR/tsa', 'ca_public' => '$CONF_DIR/tsa-ca.crt'],
    'syslog_port' => $SYSLOG_PORT,
    // E-posta: transport smtp | log | off. Ayrıntı: config/config.example.php
    'mail' => ['transport' => 'off'],
];
PHP
  chown root:"$APP_USER" "$CONF_DIR/config.php"
  chmod 0640 "$CONF_DIR/config.php"
else
  echo "    $CONF_DIR/config.php mevcut; veritabanı hesaplarına dokunulmadı."
fi

say "Migration'lar"
php "$APP_DIR/bin/migrate.php"

# --------------------------------------------------------------------- rsyslog
say "Syslog dinleyicisi (UDP/TCP $SYSLOG_PORT)"
sed "s/__PORT__/$SYSLOG_PORT/g" "$SRC_DIR/deploy/rsyslog/damga.conf" > /etc/rsyslog.d/30-damga.conf
# Ubuntu'da rsyslog AppArmor ile sınırlıdır; spool dizinine yazma izni ekle.
if [[ -d /etc/apparmor.d/local ]]; then
  AA=/etc/apparmor.d/local/usr.sbin.rsyslogd
  touch "$AA"
  grep -q '/var/lib/damga/spool' "$AA" || printf '# Damga\n/var/lib/damga/spool/ rw,\n/var/lib/damga/spool/** rwk,\n' >> "$AA"
  if [[ -f /etc/apparmor.d/usr.sbin.rsyslogd ]] && command -v apparmor_parser >/dev/null; then
    apparmor_parser -r /etc/apparmor.d/usr.sbin.rsyslogd 2>/dev/null || warn "AppArmor profili yeniden yüklenemedi."
  fi
fi
rsyslogd -N1 -f /etc/rsyslog.conf >/dev/null 2>&1 || die "rsyslog yapılandırması geçersiz. Ayrıntı: sudo rsyslogd -N1"
svc enable rsyslog; svc restart rsyslog

# --------------------------------------------------------------------- PHP-FPM
say "PHP-FPM havuzu"
install -m 0644 "$SRC_DIR/deploy/php-fpm/damga.conf" "/etc/php/$PHP_VER/fpm/pool.d/damga.conf"
svc enable php${PHP_VER}-fpm; svc restart php${PHP_VER}-fpm

# --------------------------------------------------------------------- Nginx + TLS
say "Nginx"
if [[ $TLS -eq 1 && ! -f /etc/ssl/damga/damga.crt ]]; then
  install -d -m 0755 /etc/ssl/damga
  openssl req -x509 -newkey rsa:3072 -sha256 -days 825 -nodes \
    -keyout /etc/ssl/damga/damga.key -out /etc/ssl/damga/damga.crt \
    -subj "/CN=$DOMAIN" -addext "subjectAltName=DNS:$DOMAIN,DNS:localhost,IP:127.0.0.1" 2>/dev/null
  chmod 0600 /etc/ssl/damga/damga.key
  echo "    Kendinden imzalı sertifika üretildi. Alan adınız varsa: certbot --nginx -d $DOMAIN"
fi
NGINX_TEMPLATE="$SRC_DIR/deploy/nginx/damga.conf"
[[ $TLS -eq 0 ]] && NGINX_TEMPLATE="$SRC_DIR/deploy/nginx/damga-http.conf"
install -m 0644 "$SRC_DIR/deploy/nginx/damga-common.conf" /etc/nginx/snippets/damga-common.conf
sed "s/__DOMAIN__/$DOMAIN/g" "$NGINX_TEMPLATE" > /etc/nginx/sites-available/damga.conf
ln -sf /etc/nginx/sites-available/damga.conf /etc/nginx/sites-enabled/damga.conf
rm -f /etc/nginx/sites-enabled/default
nginx -t -q
svc enable nginx; svc restart nginx

# --------------------------------------------------------------------- systemd zamanlayıcıları
if [[ $HAS_SYSTEMD -eq 1 ]]; then
  say "systemd zamanlayıcıları"
  rm -f /etc/systemd/system/damga-notify.service /etc/systemd/system/damga-notify.timer
  install -m 0644 "$SRC_DIR"/deploy/systemd/*.service "$SRC_DIR"/deploy/systemd/*.timer /etc/systemd/system/
  systemctl daemon-reload
  systemctl enable --now damga-backup.timer damga-run.timer
else
  warn "systemd yok (konteyner?); zamanlayıcılar atlandı. Elle: sudo -u $SEAL_USER php $APP_DIR/bin/run.php"
fi

# --------------------------------------------------------------------- Güvenlik duvarı
if [[ $FIREWALL -eq 1 ]] && command -v ufw >/dev/null; then
  say "Güvenlik duvarı (UFW)"
  ufw allow OpenSSH >/dev/null
  ufw allow 'Nginx Full' >/dev/null
  if [[ -n "$SYSLOG_FROM" ]]; then
    ufw allow from "$SYSLOG_FROM" to any port "$SYSLOG_PORT" comment 'Damga syslog' >/dev/null
  else
    ufw allow "$SYSLOG_PORT" comment 'Damga syslog' >/dev/null
    warn "Syslog portu herkese açıldı. Yalnızca cihazlarınıza açmak için: --syslog-from 10.0.0.0/8"
  fi
  ufw --force enable >/dev/null || warn "UFW etkinleştirilemedi."
fi

# --------------------------------------------------------------------- İlk kullanıcı
USER_COUNT="$(mariadb -N -B -e "SELECT COUNT(*) FROM \`$DB_NAME\`.users")"
if [[ "$USER_COUNT" == "0" ]]; then
  if [[ $DEMO -eq 1 ]]; then
    say "Demo verisi yükleniyor"
    runuser -u "$SEAL_USER" -- php "$APP_DIR/bin/seed-demo.php"
  elif [[ -n "$ADMIN_EMAIL" ]]; then
    say "İlk yönetici"
    runuser -u "$APP_USER" -- php "$APP_DIR/bin/create-user.php" "$ADMIN_EMAIL" "$ADMIN_NAME" admin
  else
    warn "Yönetici açılmadı. Şunu çalıştırın: sudo -u $APP_USER php $APP_DIR/bin/create-user.php e-posta \"Ad\" admin"
  fi
fi

IP="$(hostname -I 2>/dev/null | awk '{print $1}')"
say "Kurulum tamam"
echo "    Adres:   $SCHEME://$DOMAIN/   (ya da $SCHEME://${IP:-sunucu-ip}/)"
echo "    Syslog:  ${IP:-sunucu-ip} UDP/TCP $SYSLOG_PORT · gelen kayıtlar $DATA_DIR/spool"
echo "    Arşiv:   $DATA_DIR/archive (bu dizini ayrıca yedekleyin)"
echo "    Ayarlar: $CONF_DIR/config.php · Veritabanı yedekleri: $BACKUP_DIR"
