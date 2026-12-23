#!/usr/bin/env bash
# Damga — Ubuntu Server 24.04 / 22.04 LTS kurulum betiği.
#
# Temiz bir Ubuntu üzerinde Nginx + PHP-FPM (24.04: 8.3, 22.04: 8.1) + MariaDB + rsyslog kurar,
# Damga'yı /opt/damga altına yerleştirir, syslog dinleyicisini ve
# mühürleme zamanlayıcısını açar.
# İdempotenttir: tekrar çalıştırmak mevcut kurulumu bozmaz, yalnızca
# kodu günceller ve bekleyen migration'ları uygular.
#
# Kullanım (depo klasöründen):
#   sudo ./deploy/install.sh --domain damga.kurum.local --admin-email ben@kurum.local
#
# Çok müşterili hizmet sunucusunda bir müşteri eklemek için (ayrıntı: docs/cok-musteri.md):
#   sudo ./deploy/damga-musteri ekle otelx --domain otelx.damga.ornek.com --admin-email it@otelx.com
#
# Seçenekler:
#   --domain ADI          Nginx server_name (varsayılan: sunucunun adı)
#   --admin-email E       İlk yönetici (yalnızca ilk kurulumda)
#   --admin-name "AD"     İlk yöneticinin adı (varsayılan: Yönetici)
#   --org "KURUM"         Yerel zaman damgası sertifikasındaki kurum adı
#   --syslog-port N       Syslog portu, UDP ve TCP (varsayılan: 514)
#   --syslog-from CIDR    Syslog'u yalnızca bu ağlardan kabul et (UFW ve rsyslog; virgülle
#                         birden çok: 10.0.0.0/8,192.168.1.5). Verilmezse yeni kurulumda
#                         yalnızca özel ağlar (10/8, 172.16/12, 192.168/16) kabul edilir.
#   --syslog-herkese-acik Syslog'u her adresten kabul et (önerilmez)
#   --demo                Yönetici yerine demo verisini yükle (sunum için)
#
# Zaman damgası sağlayıcısı (zorunlu; tanımlanmazsa panelde "Kurulum
# tamamlanmadı" uyarısı çıkar ve yalnızca deneme amaçlı yerel damga kullanılır):
#   --kamusm-id NO        Kamu SM müşteri numarası. Parola DAMGA_TSA_PASSWORD
#                         ortam değişkeninden ya da ekrandan sorularak alınır.
#   --tsa-url URL         Standart RFC 3161 sağlayıcısının adresi
#   --tsa-name "AD"       Sağlayıcının adı (raporlarda görünür)
#   --tsa-user AD         RFC 3161 sağlayıcısı kullanıcı adı (gerekiyorsa;
#                         parola DAMGA_TSA_PASSWORD'dan ya da ekrandan)
#   --tsa-ca DOSYA        Sağlayıcının kök (ve ara) sertifikaları, PEM.
#                         Damgaları doğrulamak için gerekir.
#   --no-tls              Kendinden imzalı sertifika üretme, yalnızca HTTP
#   --tls-cert DOSYA      Web için hazır sertifika (ör. *.damga.ornek.com), PEM
#   --tls-key DOSYA       Bu sertifikanın anahtarı
#   --no-firewall         UFW'ye dokunma
#
# Çok müşterili kip (damga-musteri bu seçeneklerle çağırır):
#   --musteri AD          Müşteri adı: küçük harf ve rakam, 2–16 karakter
#   --relp-port N         Toplayıcıların bağlanacağı port (varsayılan: boş ilk port, 2514'ten)
#   --merkez-adi AD       Sunucunun toplayıcılara görünen adı (sertifikada; ilk müşteride)
#   --merkez-adres ADRES  Toplayıcıların bağlanacağı adres (IP ya da DNS; ilk müşteride)

set -euo pipefail

APP_DIR=/opt/damga
PHP_VER=8.3   # Ubuntu 22.04 ise aşağıda 8.1 olur

DOMAIN=""
ADMIN_EMAIL=""
ADMIN_NAME="Yönetici"
ORG="Damga"
SYSLOG_PORT=514
SYSLOG_FROM=""
SYSLOG_ACIK=0
DEMO=0
TLS=1
TLS_CERT=""
TLS_KEY=""
FIREWALL=1
TSA_KIND=""
KAMUSM_ID=""
TSA_URL=""
TSA_NAME=""
TSA_USER=""
TSA_CA=""
MUSTERI=""
RELP_PORT=""
MERKEZ_ADI=""
MERKEZ_ADRES=""

while [[ $# -gt 0 ]]; do
  case "$1" in
    --domain)      DOMAIN="$2"; shift 2 ;;
    --admin-email) ADMIN_EMAIL="$2"; shift 2 ;;
    --admin-name)  ADMIN_NAME="$2"; shift 2 ;;
    --org)         ORG="$2"; shift 2 ;;
    --syslog-port) SYSLOG_PORT="$2"; shift 2 ;;
    --syslog-from) SYSLOG_FROM="$2"; shift 2 ;;
    --syslog-herkese-acik) SYSLOG_ACIK=1; shift ;;
    --demo)        DEMO=1; shift ;;
    --no-tls)      TLS=0; shift ;;
    --tls-cert)    TLS_CERT="$2"; shift 2 ;;
    --tls-key)     TLS_KEY="$2"; shift 2 ;;
    --no-firewall) FIREWALL=0; shift ;;
    --kamusm-id)   TSA_KIND=kamusm; KAMUSM_ID="$2"; shift 2 ;;
    --tsa-url)     TSA_KIND=rfc3161; TSA_URL="$2"; shift 2 ;;
    --tsa-name)    TSA_NAME="$2"; shift 2 ;;
    --tsa-user)    TSA_USER="$2"; shift 2 ;;
    --tsa-ca)      TSA_CA="$2"; shift 2 ;;
    --musteri)     MUSTERI="$2"; shift 2 ;;
    --relp-port)   RELP_PORT="$2"; shift 2 ;;
    --merkez-adi)  MERKEZ_ADI="$2"; shift 2 ;;
    --merkez-adres) MERKEZ_ADRES="$2"; shift 2 ;;
    -h|--help)     awk 'NR > 1 && !/^#/ { exit } NR > 1 { sub(/^# ?/, ""); print }' "$0"; exit 0 ;;
    *) echo "Bilinmeyen seçenek: $1" >&2; exit 2 ;;
  esac
done
[[ "$SYSLOG_PORT" =~ ^[0-9]+$ ]] || { echo "Geçersiz port: $SYSLOG_PORT" >&2; exit 2; }
SCHEME=https; [[ $TLS -eq 0 ]] && SCHEME=http
[[ -n "$KAMUSM_ID" ]] && TSA_KIND=kamusm   # --tsa-url ile birlikte verilirse Kamu SM adresi olur
[[ -z "$KAMUSM_ID" || "$KAMUSM_ID" =~ ^[0-9]+$ ]] || { echo "Kamu SM müşteri numarası yalnızca rakam olmalı: $KAMUSM_ID" >&2; exit 2; }
[[ -z "$TSA_URL" || "$TSA_URL" =~ ^https?:// ]] || { echo "Geçersiz --tsa-url: $TSA_URL" >&2; exit 2; }
if [[ -n "$TSA_USER" && ! "$TSA_URL" =~ ^https:// && ! "$TSA_URL" =~ ^http://(localhost|127\.0\.0\.1)[:/] ]]; then
  echo "--tsa-user ile parola gönderilir; --tsa-url https:// ile başlamalı." >&2; exit 2
fi
for c in ${SYSLOG_FROM//,/ }; do
  [[ "$c" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}(/([0-9]|[12][0-9]|3[0-2]))?$ || ( "$c" == *:* && "$c" =~ ^[0-9A-Fa-f:]+(/[0-9]{1,3})?$ ) ]] \
    || { echo "Geçersiz --syslog-from: $c (ör. 10.0.0.0/8 ya da 192.168.1.5)" >&2; exit 2; }
done
[[ -z "$TSA_CA" || -f "$TSA_CA" ]] || { echo "Kök sertifika dosyası yok: $TSA_CA" >&2; exit 2; }
[[ -z "$TLS_CERT$TLS_KEY" || ( -f "$TLS_CERT" && -f "$TLS_KEY" ) ]] || { echo "--tls-cert ve --tls-key birlikte, var olan dosyalar olarak verilmeli." >&2; exit 2; }
[[ -z "$RELP_PORT" || "$RELP_PORT" =~ ^[0-9]+$ ]] || { echo "Geçersiz --relp-port: $RELP_PORT" >&2; exit 2; }

# --------------------------------------------------------------------- Kip: tek kurum ya da müşteri
if [[ -n "$MUSTERI" ]]; then
  [[ "$MUSTERI" =~ ^[a-z][a-z0-9]{1,15}$ && "$MUSTERI" != merkez ]] \
    || { echo "Geçersiz müşteri adı: $MUSTERI (küçük harf ve rakam, harfle başlar, 2–16 karakter)" >&2; exit 2; }
  [[ -n "$DOMAIN" ]] || { echo "Müşteri kurulumunda --domain zorunlu (ör. $MUSTERI.damga.ornek.com)." >&2; exit 2; }
  CONF_DIR=/etc/damga-musteri/$MUSTERI
  DATA_DIR=/var/lib/damga-musteri/$MUSTERI
  BACKUP_DIR=/var/backups/damga-musteri/$MUSTERI
  APP_USER=damga-$MUSTERI
  SEAL_USER=damga-$MUSTERI-s
  SPOOL_GRUP=damga-$MUSTERI-g
  DB_NAME=damga_$MUSTERI
  DB_APP_USER=dm_${MUSTERI}_app
  DB_MIG_USER=dm_${MUSTERI}_mig
  POOL=damga-$MUSTERI
  SITE=damga-$MUSTERI
  CERT_BASE=/etc/ssl/damga/$MUSTERI
else
  [[ -n "$DOMAIN" ]] || DOMAIN="$(hostname -f 2>/dev/null || hostname)"
  CONF_DIR=/etc/damga
  DATA_DIR=/var/lib/damga
  BACKUP_DIR=/var/backups/damga
  APP_USER=damga
  SEAL_USER=damga-seal
  SPOOL_GRUP=damga-spool
  DB_NAME=damga
  DB_APP_USER=damga_app
  DB_MIG_USER=damga_migrate
  POOL=damga
  SITE=damga
  CERT_BASE=/etc/ssl/damga/damga
fi
MERKEZ_DIR=/etc/damga-merkez
TLS_DIR=/etc/rsyslog.d/damga-tls

SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
say()  { printf '\n\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m[!]\033[0m %s\n' "$*" >&2; }
die()  { printf '\033[1;31m[x]\033[0m %s\n' "$*" >&2; exit 1; }
as_app()  { runuser -u "$APP_USER"  -- env DAMGA_CONFIG="$CONF_DIR/config.php" "$@"; }
as_seal() { runuser -u "$SEAL_USER" -- env DAMGA_CONFIG="$CONF_DIR/config.php" "$@"; }

. "$SRC_DIR/deploy/ortak.sh"

[[ $EUID -eq 0 ]] || die "root olarak çalıştırın: sudo $0"
. /etc/os-release
case "${ID}-${VERSION_ID:-}" in
  ubuntu-24.04) PHP_VER=8.3 ;;
  ubuntu-22.04) PHP_VER=8.1 ;;
  *) warn "Ubuntu 24.04 ya da 22.04 bekleniyordu, bulunan: ${PRETTY_NAME}. Devam ediliyor." ;;
esac
[[ -f "$SRC_DIR/public/index.php" ]] || die "Damga kaynak kodu bulunamadı: $SRC_DIR"
HAS_SYSTEMD=0; [[ -d /run/systemd/system ]] && HAS_SYSTEMD=1

# --------------------------------------------------------------------- Paketler
say "Paketler kuruluyor"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
EXTRA=""; [[ -n "$MUSTERI" ]] && EXTRA="rsyslog-relp rsyslog-openssl"
apt-get install -y -qq --no-install-recommends \
  nginx mariadb-server openssl rsync ca-certificates rsyslog $EXTRA \
  php${PHP_VER}-fpm php${PHP_VER}-cli php${PHP_VER}-mysql php${PHP_VER}-mbstring \
  php${PHP_VER}-intl php${PHP_VER}-xml php${PHP_VER}-zip >/dev/null

svc() { # svc start|restart|reload|enable NAME
  if [[ $HAS_SYSTEMD -eq 1 ]]; then systemctl "$1" "$2"; else service "$2" "${1/enable/start}" >/dev/null || true; fi
}
svc enable mariadb; svc start mariadb

TZ_NOW="$(cat /etc/timezone 2>/dev/null || timedatectl show -p Timezone --value 2>/dev/null || echo '?')"
[[ "$TZ_NOW" == "Europe/Istanbul" ]] || warn "Sunucu saat dilimi $TZ_NOW. Günlük dosyalar sunucu saatine göre açılır; Türkiye saatiyle gün sınırı için: sudo timedatectl set-timezone Europe/Istanbul"

# --------------------------------------------------------------------- Kullanıcılar ve dizinler
# APP_USER  : web uygulaması (PHP-FPM). Arşivi okur, yazamaz.
# SEAL_USER : zamanlayıcı. Arşive yazar, zaman damgası anahtarını okur.
# syslog    : rsyslog. Yalnızca spool'a yazar (ortak grup: SPOOL_GRUP).
# Müşteri kipinde her müşterinin kendi kullanıcıları, dizinleri ve veritabanı
# hesapları vardır; bir müşterinin kullanıcısı diğerinin dosyalarını okuyamaz.
say "Sistem kullanıcıları ve dizinler"
id -u "$APP_USER"  >/dev/null 2>&1 || useradd --system --home-dir "$APP_DIR" --shell /usr/sbin/nologin "$APP_USER"
id -u "$SEAL_USER" >/dev/null 2>&1 || useradd --system --home-dir "$DATA_DIR" --shell /usr/sbin/nologin "$SEAL_USER"
usermod -aG "$APP_USER" "$SEAL_USER"
if [[ -n "$MUSTERI" ]]; then
  id -u damga-merkez >/dev/null 2>&1 || useradd --system --home-dir /var/lib/damga-merkez --shell /usr/sbin/nologin damga-merkez
  install -d -o root -g root -m 0755 /etc/damga-musteri /var/lib/damga-musteri
  install -d -o root -g root -m 0700 /var/backups/damga-musteri
  install -d -o damga-merkez -g damga-merkez -m 0750 /var/lib/damga-merkez
fi
install -d -o root -g root -m 0755 "$APP_DIR"
install -d -o root -g "$APP_USER" -m 0750 "$CONF_DIR"
install -d -o root -g root -m 0751 "$DATA_DIR"
install -d -o "$APP_USER" -g "$APP_USER" -m 0700 "$DATA_DIR/sessions"
spool_grubu "$DATA_DIR" "$SPOOL_GRUP" "$SEAL_USER"
install -d -o "$SEAL_USER" -g "$APP_USER" -m 2750 "$DATA_DIR/archive"
# v0.2 ve öncesinde damga dosyaları (.tsr) damga-seal grubunda kalıyordu; web
# uygulaması okuyamıyordu. Arşivdeki her şey damga grubunda olmalı.
find "$DATA_DIR/archive" \! -group "$APP_USER" -exec chgrp "$APP_USER" {} + 2>/dev/null || true
install -d -o "$APP_USER" -g "$APP_USER" -m 2770 "$DATA_DIR/exports"
install -d -o "$SEAL_USER" -g "$SEAL_USER" -m 0750 "$DATA_DIR/state"
install -d -o root -g root -m 0700 "$BACKUP_DIR"
if [[ -n "$MUSTERI" ]]; then
  install -d -o "$APP_USER" -g "$APP_USER" -m 0700 "$DATA_DIR/tmp"
  # Damga Merkez yalnızca bu dizindeki durum özetini okuyabilir.
  install -d -o "$SEAL_USER" -g damga-merkez -m 2750 "$DATA_DIR/durum"
fi

# Kod root'a ait ve uygulama kullanıcıları tarafından YAZILAMAZ.
if [[ "$SRC_DIR" != "$APP_DIR" ]]; then
  rsync -a --delete --exclude '.git' --exclude 'config/config.php' --exclude 'tests' "$SRC_DIR/" "$APP_DIR/"
fi
chown -R root:root "$APP_DIR"
find "$APP_DIR" -type d -exec chmod 0755 {} +
find "$APP_DIR" -type f -exec chmod 0644 {} +
chmod 0755 "$APP_DIR"/deploy/*.sh "$APP_DIR"/deploy/damga-musteri "$APP_DIR"/deploy/toplayici/*.sh
install -m 0755 "$APP_DIR/deploy/damga-musteri" /usr/local/sbin/damga-musteri

# --------------------------------------------------------------------- Zaman damgası
say "Yerel zaman damgası sertifikası"
"$SRC_DIR/deploy/tsa-local.sh" "$CONF_DIR/tsa" "$ORG"
chown -R root:"$SEAL_USER" "$CONF_DIR/tsa"
chmod 0750 "$CONF_DIR/tsa"
chmod 0640 "$CONF_DIR/tsa/"*.key
install -m 0644 "$CONF_DIR/tsa/ca.crt" "$CONF_DIR/tsa-ca.crt"

# --------------------------------------------------------------------- Dış zaman damgası sağlayıcısı
# tsa-provider.php: kip, adres, ad (web uygulaması da okur).
# tsa-secret.php  : parola (yalnızca mühürleme kullanıcısı okur).
php_str() { printf "'%s'" "$(printf '%s' "$1" | sed -e "s/\\\\/\\\\\\\\/g" -e "s/'/\\\\'/g")"; }
if [[ -n "$TSA_KIND" ]]; then
  say "Zaman damgası sağlayıcısı"
  TSA_PASS="${DAMGA_TSA_PASSWORD:-}"
  if [[ -z "$TSA_PASS" && ( "$TSA_KIND" == kamusm || -n "$TSA_USER" ) && -t 0 ]]; then
    read -r -s -p "    Zaman damgası parolası: " TSA_PASS; echo
  fi
  [[ "$TSA_KIND" == kamusm && -z "$TSA_PASS" ]] && die "Kamu SM parolası gerekli: DAMGA_TSA_PASSWORD ortam değişkeniyle verin."
  [[ "$TSA_KIND" == kamusm && ${#TSA_PASS} -lt 16 && ! "$TSA_URL" =~ ^https:// ]] \
    && warn "Kamu SM parolası 16 karakterden kısa. İstekler şifresiz (http) gider; ağı dinleyen biri kısa parolayı bulabilir. Kamu SM'den uzun ve rastgele bir parola belirleyin."
  if [[ -n "$TSA_CA" ]]; then
    openssl x509 -in "$TSA_CA" -noout 2>/dev/null || die "Kök sertifika PEM biçiminde değil: $TSA_CA"
    # Önceki sağlayıcının kökü silinmez: eski damgalar da doğrulanmaya devam eder.
    CA_FILE="$CONF_DIR/tsa-provider-ca.crt"
    touch "$CA_FILE"
    if ! grep -qF "$(sed -n 2p "$TSA_CA")" "$CA_FILE"; then cat "$TSA_CA" >> "$CA_FILE"; fi
    chmod 0644 "$CA_FILE"
  fi
  CA_LINE=""
  [[ -f "$CONF_DIR/tsa-provider-ca.crt" ]] && CA_LINE="    'ca_file' => '$CONF_DIR/tsa-provider-ca.crt',"
  {
    echo "<?php"
    echo "// install.sh tarafından üretildi: $(date -Iseconds). Parola tsa-secret.php'de."
    echo "return ["
    if [[ "$TSA_KIND" == kamusm ]]; then
      echo "    'mode' => 'kamusm',"
      echo "    'customer_id' => '$KAMUSM_ID',"
      [[ -n "$TSA_URL" ]] && echo "    'url' => $(php_str "$TSA_URL"),"
    else
      echo "    'mode' => 'rfc3161',"
      echo "    'url' => $(php_str "$TSA_URL"),"
      [[ -n "$TSA_USER" ]] && echo "    'username' => $(php_str "$TSA_USER"),"
    fi
    [[ -n "$TSA_NAME" ]] && echo "    'name' => $(php_str "$TSA_NAME"),"
    [[ -n "$CA_LINE" ]] && echo "$CA_LINE"
    echo "];"
  } > "$CONF_DIR/tsa-provider.php.new"
  php -l "$CONF_DIR/tsa-provider.php.new" >/dev/null || die "tsa-provider.php üretilemedi."
  install -o root -g "$APP_USER" -m 0640 "$CONF_DIR/tsa-provider.php.new" "$CONF_DIR/tsa-provider.php"
  rm -f "$CONF_DIR/tsa-provider.php.new"
  if [[ -n "$TSA_PASS" ]]; then
    umask 077
    printf "<?php\nreturn ['password' => %s];\n" "$(php_str "$TSA_PASS")" > "$CONF_DIR/tsa-secret.php"
    umask 022
    chown root:"$SEAL_USER" "$CONF_DIR/tsa-secret.php"; chmod 0640 "$CONF_DIR/tsa-secret.php"
  fi
  [[ -f "$CONF_DIR/tsa-provider-ca.crt" ]] || warn "Sağlayıcının kök sertifikası verilmedi (--tsa-ca). Damgalar doğrulanamayacağı için alınamaz."
fi

# --------------------------------------------------------------------- Veritabanı
say "Veritabanı"
if [[ ! -f "$CONF_DIR/config.php" ]]; then
  APP_PASS="$(gen_pass)"; MIG_PASS="$(gen_pass)"
  sed -e "s/__DB_NAME__/$DB_NAME/g" -e "s/__APP_PASS__/$APP_PASS/" -e "s/__MIGRATE_PASS__/$MIG_PASS/" \
      -e "s/__APP_USER__/$DB_APP_USER/g" -e "s/__MIGRATE_USER__/$DB_MIG_USER/g" \
      "$SRC_DIR/deploy/mariadb/users.sql" | mariadb
  EXTRA_CONF=""
  if [[ -n "$MUSTERI" ]]; then
    EXTRA_CONF="    // Çok müşterili kurulum: bu müşterinin dizinleri ve Damga Merkez durum özeti.
    'musteri' => '$MUSTERI',
    'uzak' => true,
    'paths' => ['spool' => '$DATA_DIR/spool', 'archive' => '$DATA_DIR/archive', 'exports' => '$DATA_DIR/exports', 'state' => '$DATA_DIR/state'],
    'merkez_durum' => '$DATA_DIR/durum',"
  fi
  cat > "$CONF_DIR/config.php" <<PHP
<?php
// install.sh tarafından üretildi: $(date -Iseconds)
return [
    'db' => ['dsn' => 'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=$DB_NAME;charset=utf8mb4', 'user' => '$DB_APP_USER', 'pass' => '$APP_PASS'],
    'secure_cookies' => $([[ $TLS -eq 1 ]] && echo true || echo false),
    'debug' => false,
    'app_url' => '$SCHEME://$DOMAIN',
    // Zaman damgası: local (kurum içi) | rfc3161 (dış sağlayıcı) | off. Ayrıntı: config/config.example.php
    'tsa' => ['mode' => 'local', 'dir' => '$CONF_DIR/tsa', 'ca_public' => '$CONF_DIR/tsa-ca.crt', 'secret_file' => '$CONF_DIR/tsa-secret.php'],
    'syslog_port' => $SYSLOG_PORT,
    // E-posta: transport smtp | log | off. Ayrıntı: config/config.example.php
    'mail' => ['transport' => 'off'],
$EXTRA_CONF
];
PHP
  chown root:"$APP_USER" "$CONF_DIR/config.php"
  chmod 0640 "$CONF_DIR/config.php"
  ( umask 077; cat > "$CONF_DIR/migrate.php" <<PHP
<?php
// Şema hesabı: yalnızca bin/migrate.php kullanır. Yalnızca root okur; web uygulaması göremez.
return ['dsn' => 'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=$DB_NAME;charset=utf8mb4', 'user' => '$DB_MIG_USER', 'pass' => '$MIG_PASS'];
PHP
  )
else
  echo "    $CONF_DIR/config.php mevcut."
  migrate_ayir "$CONF_DIR" "$DB_MIG_USER"
fi
uygulama_anahtari "$CONF_DIR" "$APP_USER"

say "Migration'lar"
DAMGA_CONFIG="$CONF_DIR/config.php" php "$APP_DIR/bin/migrate.php"
# --org verildiyse ve kurum adı henüz girilmemişse panele de yaz.
if [[ "$ORG" != "Damga" ]]; then
  DAMGA_CONFIG="$CONF_DIR/config.php" php -r 'require $argv[1] . "/src/bootstrap.php";
    Damga\Db::exec("UPDATE settings SET v = ? WHERE k = ? AND v IN (?, ?)", [$argv[2], "org_name", "", "Kurum adı"]);' "$APP_DIR" "$ORG"
fi

# --------------------------------------------------------------------- rsyslog
if [[ -z "$MUSTERI" ]]; then
  say "Syslog dinleyicisi (UDP/TCP $SYSLOG_PORT)"
  # İzinli ağlar kaydedilir; betik seçeneksiz yeniden çalışınca aynı kalır.
  IZIN_FILE="$CONF_DIR/syslog-izin"
  OZEL_AGLAR="10.0.0.0/8,172.16.0.0/12,192.168.0.0/16"
  if [[ $SYSLOG_ACIK -eq 1 ]]; then
    IZIN=acik
  elif [[ -n "$SYSLOG_FROM" ]]; then
    IZIN="$SYSLOG_FROM"
  elif [[ -s "$IZIN_FILE" ]]; then
    IZIN="$(head -1 "$IZIN_FILE")"
  elif [[ -f /etc/rsyslog.d/30-damga.conf ]]; then
    IZIN=acik   # eski kurulum: çalışan cihazların kaydı kesilmesin, aşağıda uyarılır
  else
    IZIN="$OZEL_AGLAR"
  fi
  ESKI_IZIN="$(head -1 "$IZIN_FILE" 2>/dev/null || true)"
  echo "$IZIN" > "$IZIN_FILE"; chmod 0644 "$IZIN_FILE"
  IZIN_LINES="# (her adres kabul edilir)"
  if [[ "$IZIN" != acik ]]; then
    L="127.0.0.1, [::1]"
    for c in ${IZIN//,/ }; do
      if [[ "$c" == *:* ]]; then
        a="${c%/*}"; p="${c#*/}"; [[ "$p" == "$c" ]] && p=128; L="$L, [$a]/$p"
      else L="$L, $c"; fi
    done
    IZIN_LINES="\$AllowedSender UDP, $L\n\$AllowedSender TCP, $L"
    echo "    Kabul edilen adresler: ${IZIN//,/, }"
  fi
  sed -e "s/__PORT__/$SYSLOG_PORT/g" -e "s|^__IZIN__|$IZIN_LINES|" "$SRC_DIR/deploy/rsyslog/damga.conf" > /etc/rsyslog.d/30-damga.conf
  AA_PATH=/var/lib/damga/spool
else
  say "Toplayıcı bağlantısı (RELP + TLS)"
  # Sunucunun sertifika makamı: toplayıcı sertifikalarını imzalar. Anahtar yalnızca root'ta.
  install -d -o root -g root -m 0755 "$MERKEZ_DIR"
  install -d -o root -g root -m 0700 "$MERKEZ_DIR/ca"
  [[ -f "$MERKEZ_DIR/merkez.env" ]] && . "$MERKEZ_DIR/merkez.env"
  if [[ ! -f "$MERKEZ_DIR/merkez.env" ]]; then
    MERKEZ_ADI="${MERKEZ_ADI:-$(hostname -f 2>/dev/null || hostname)}"
    MERKEZ_ADRES="${MERKEZ_ADRES:-$(hostname -I 2>/dev/null | awk '{print $1}')}"
    [[ "$MERKEZ_ADI" =~ ^[A-Za-z0-9.-]+$ ]] || die "Geçersiz --merkez-adi: $MERKEZ_ADI"
    printf 'MERKEZ_ADI=%q\nMERKEZ_ADRES=%q\n' "$MERKEZ_ADI" "$MERKEZ_ADRES" > "$MERKEZ_DIR/merkez.env"
    chmod 0644 "$MERKEZ_DIR/merkez.env"
  fi
  if [[ ! -f "$MERKEZ_DIR/ca/ca.crt" ]]; then
    ( umask 077; cd "$MERKEZ_DIR/ca"
      openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -sha256 -nodes -days 7300 \
        -subj "/O=Damga Merkez/CN=Damga toplayici koku" -keyout ca.key -out ca.crt \
        -addext "basicConstraints=critical,CA:TRUE" -addext "keyUsage=critical,keyCertSign,cRLSign" 2>/dev/null
      chmod 0644 ca.crt )
  fi
  install -d -o root -g syslog -m 0750 "$TLS_DIR"
  if [[ ! -f "$TLS_DIR/merkez.crt" ]]; then
    ( umask 077; T="$(mktemp -d)"; cd "$T"
      printf 'basicConstraints=CA:FALSE\nkeyUsage=critical,digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth,clientAuth\nsubjectAltName=DNS:%s\n' "$MERKEZ_ADI" > ext
      openssl req -newkey ec -pkeyopt ec_paramgen_curve:P-256 -sha256 -nodes -subj "/CN=$MERKEZ_ADI" -keyout merkez.key -out merkez.csr 2>/dev/null
      openssl x509 -req -in merkez.csr -CA "$MERKEZ_DIR/ca/ca.crt" -CAkey "$MERKEZ_DIR/ca/ca.key" -CAcreateserial \
        -days 3650 -sha256 -extfile ext -out merkez.crt 2>/dev/null
      install -o root -g syslog -m 0640 merkez.key "$TLS_DIR/merkez.key"
      install -o root -g root -m 0644 merkez.crt "$TLS_DIR/merkez.crt"
      cd /; rm -rf "$T"; rm -f "$MERKEZ_DIR/ca/ca.srl" )
  fi
  install -o root -g root -m 0644 "$MERKEZ_DIR/ca/ca.crt" "$TLS_DIR/ca.crt"
  install -m 0644 "$SRC_DIR/deploy/rsyslog/damga-uzak.conf" /etc/rsyslog.d/30-damga-uzak.conf

  # Port: kayıtlıysa aynı kalır; yoksa verilen ya da 2514'ten başlayarak boş olan ilk port.
  ENV_FILE="$CONF_DIR/musteri.env"
  if [[ -f "$ENV_FILE" ]]; then
    OLD_PORT="$(. "$ENV_FILE"; echo "$RELP_PORT")"
    [[ -n "$RELP_PORT" && "$RELP_PORT" != "$OLD_PORT" ]] && warn "Müşterinin portu $OLD_PORT; değiştirmek toplayıcıların yeniden kurulmasını gerektirir. Port değişmedi."
    RELP_PORT="$OLD_PORT"
  elif [[ -z "$RELP_PORT" ]]; then
    used="$(cat /etc/damga-musteri/*/musteri.env 2>/dev/null | sed -n 's/^RELP_PORT=//p' || true)"
    RELP_PORT=2514
    while grep -qx "$RELP_PORT" <<<"$used" || ss -ltnH "( sport = :$RELP_PORT )" | grep -q .; do RELP_PORT=$((RELP_PORT + 1)); done
  else
    grep -lx "RELP_PORT=$RELP_PORT" /etc/damga-musteri/*/musteri.env >/dev/null 2>&1 && die "Port $RELP_PORT başka bir müşteride kullanılıyor."
  fi
  printf 'DOMAIN=%q\nRELP_PORT=%q\n' "$DOMAIN" "$RELP_PORT" > "$ENV_FILE"
  chmod 0644 "$ENV_FILE"
  touch "$CONF_DIR/toplayicilar"; chmod 0644 "$CONF_DIR/toplayicilar"
  /usr/local/sbin/damga-musteri _rsyslog "$MUSTERI"
  AA_PATH=/var/lib/damga-musteri
fi
# Ubuntu'da rsyslog AppArmor ile sınırlıdır; spool dizinlerine yazma izni ekle.
if [[ -d /etc/apparmor.d/local ]]; then
  AA=/etc/apparmor.d/local/usr.sbin.rsyslogd
  touch "$AA"
  grep -q "^$AA_PATH/ " "$AA" || printf '# Damga\n%s/ rw,\n%s/** rwk,\n' "$AA_PATH" "$AA_PATH" >> "$AA"
  if [[ -f /etc/apparmor.d/usr.sbin.rsyslogd ]] && command -v apparmor_parser >/dev/null; then
    apparmor_parser -r /etc/apparmor.d/usr.sbin.rsyslogd 2>/dev/null || warn "AppArmor profili yeniden yüklenemedi."
  fi
fi
rsyslogd -N1 -f /etc/rsyslog.conf >/dev/null 2>&1 || die "rsyslog yapılandırması geçersiz. Ayrıntı: sudo rsyslogd -N1"
svc enable rsyslog; svc restart rsyslog

# --------------------------------------------------------------------- PHP-FPM
say "PHP-FPM havuzu"
if [[ -z "$MUSTERI" ]]; then
  install -m 0644 "$SRC_DIR/deploy/php-fpm/damga.conf" "/etc/php/$PHP_VER/fpm/pool.d/damga.conf"
else
  # Her müşterinin ayrı havuzu: kendi kullanıcısı, kendi dizinleri, kendi geçici dizini.
  havuz_yaz "$POOL" "$APP_USER" "$CONF_DIR" "$DATA_DIR" "/etc/php/$PHP_VER/fpm/pool.d/$POOL.conf"
fi
php-fpm${PHP_VER} -t >/dev/null 2>&1 || die "PHP-FPM yapılandırması geçersiz. Ayrıntı: sudo php-fpm${PHP_VER} -t"
svc enable php${PHP_VER}-fpm; svc restart php${PHP_VER}-fpm

# --------------------------------------------------------------------- Nginx + TLS
say "Nginx"
CRT="$CERT_BASE.crt"; KEY="$CERT_BASE.key"
if [[ $TLS -eq 1 ]]; then
  install -d -m 0755 /etc/ssl/damga
  if [[ -n "$TLS_CERT" ]]; then
    install -m 0644 "$TLS_CERT" "$CRT"; install -m 0600 "$TLS_KEY" "$KEY"
  elif [[ ! -f "$CRT" ]]; then
    openssl req -x509 -newkey rsa:3072 -sha256 -days 825 -nodes \
      -keyout "$KEY" -out "$CRT" \
      -subj "/CN=$DOMAIN" -addext "subjectAltName=DNS:$DOMAIN,DNS:localhost,IP:127.0.0.1" 2>/dev/null
    chmod 0600 "$KEY"
    echo "    Kendinden imzalı sertifika üretildi. Alan adınız varsa: certbot --nginx -d $DOMAIN"
  fi
fi
NGINX_TEMPLATE="$SRC_DIR/deploy/nginx/damga.conf"
[[ $TLS -eq 0 ]] && NGINX_TEMPLATE="$SRC_DIR/deploy/nginx/damga-http.conf"
nginx_ortak "$SITE" "$POOL"
sed -e "s/__DOMAIN__/$DOMAIN/g" -e "s/__ZONE__/$(zone_adi "$SITE")/g" -e "s#/etc/nginx/snippets/damga-common.conf#/etc/nginx/snippets/$SITE-common.conf#" \
    -e "s#/etc/ssl/damga/damga.crt#$CRT#" -e "s#/etc/ssl/damga/damga.key#$KEY#" \
    "$NGINX_TEMPLATE" > "/etc/nginx/sites-available/$SITE.conf"
ln -sf "/etc/nginx/sites-available/$SITE.conf" "/etc/nginx/sites-enabled/$SITE.conf"
rm -f /etc/nginx/sites-enabled/default
if [[ -n "$MUSTERI" ]]; then
  # Bilinmeyen alan adıyla gelen istek hiçbir müşterinin sayfasına düşmesin.
  install -m 0644 "$SRC_DIR/deploy/nginx/damga-varsayilan.conf" /etc/nginx/sites-available/damga-varsayilan.conf
  # ssl_reject_handshake Nginx 1.19.4 ile geldi; Ubuntu 22.04'te 1.18 var. Orada
  # boş bir sertifikayla el sıkışılır ve bağlantı yanıtsız kapatılır.
  NGINX_VER="$(nginx -v 2>&1 | sed -n 's#.*nginx/\([0-9.]*\).*#\1#p')"
  if [[ "$(printf '%s\n' 1.19.4 "$NGINX_VER" | sort -V | head -1)" != "1.19.4" ]]; then
    if [[ ! -f "$MERKEZ_DIR/bos.key" ]]; then
      ( umask 077; openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -sha256 -nodes -days 7300 \
          -subj "/CN=gecersiz.invalid" -keyout "$MERKEZ_DIR/bos.key" -out "$MERKEZ_DIR/bos.crt" 2>/dev/null )
    fi
    sed -i "s#^\( *\)ssl_reject_handshake on;#\1ssl_certificate $MERKEZ_DIR/bos.crt;\n\1ssl_certificate_key $MERKEZ_DIR/bos.key;\n\1return 444;#" \
      /etc/nginx/sites-available/damga-varsayilan.conf
  fi
  ln -sf /etc/nginx/sites-available/damga-varsayilan.conf /etc/nginx/sites-enabled/00-damga-varsayilan.conf
fi
nginx -t -q
svc enable nginx; svc restart nginx

# --------------------------------------------------------------------- systemd zamanlayıcıları
if [[ $HAS_SYSTEMD -eq 1 ]]; then
  say "systemd zamanlayıcıları"
  rm -f /etc/systemd/system/damga-notify.service /etc/systemd/system/damga-notify.timer
  install -m 0644 "$SRC_DIR"/deploy/systemd/*.service "$SRC_DIR"/deploy/systemd/*.timer /etc/systemd/system/
  systemctl daemon-reload
  if [[ -z "$MUSTERI" ]]; then
    systemctl enable --now damga-backup.timer damga-run.timer
    systemctl restart damga-run.timer
  else
    systemctl enable --now "damga-backup@$MUSTERI.timer" "damga-run@$MUSTERI.timer"
    systemctl restart "damga-run@$MUSTERI.timer"
  fi
else
  warn "systemd yok (konteyner?); zamanlayıcılar atlandı. Elle: sudo -u $SEAL_USER env DAMGA_CONFIG=$CONF_DIR/config.php php $APP_DIR/bin/run.php"
fi

# --------------------------------------------------------------------- Güvenlik duvarı
if [[ $FIREWALL -eq 1 ]] && command -v ufw >/dev/null; then
  say "Güvenlik duvarı (UFW)"
  ufw allow OpenSSH >/dev/null
  ufw allow 'Nginx Full' >/dev/null
  PORT_OPEN="$SYSLOG_PORT"; LABEL="Damga syslog"
  if [[ -n "$MUSTERI" ]]; then PORT_OPEN="$RELP_PORT/tcp"; LABEL="Damga $MUSTERI toplayici"; fi
  if [[ -n "$MUSTERI" && -z "$SYSLOG_FROM" ]]; then
    ufw allow "$PORT_OPEN" comment "$LABEL" >/dev/null   # toplayıcı sertifikası gerekir
  elif [[ -n "$MUSTERI" ]]; then
    for c in ${SYSLOG_FROM//,/ }; do ufw allow from "$c" to any port "$RELP_PORT" proto tcp comment "$LABEL" >/dev/null; done
  elif [[ "$IZIN" == acik ]]; then
    ufw allow "$PORT_OPEN" comment "$LABEL" >/dev/null
  else
    if [[ -n "$ESKI_IZIN" && "$ESKI_IZIN" != acik && "$ESKI_IZIN" != "$IZIN" ]]; then
      for c in ${ESKI_IZIN//,/ }; do ufw delete allow from "$c" to any port "$PORT_OPEN" >/dev/null 2>&1 || true; done
    fi
    for c in ${IZIN//,/ }; do ufw allow from "$c" to any port "$PORT_OPEN" comment "$LABEL" >/dev/null; done
    ufw delete allow "$PORT_OPEN" >/dev/null 2>&1 || true   # önceki "herkese açık" kural kalmasın
  fi
  ufw --force enable >/dev/null || warn "UFW etkinleştirilemedi."
fi
if [[ -z "$MUSTERI" && "$IZIN" == acik ]]; then
  warn "Syslog portu her adresten kayıt kabul ediyor: dışarıdan biri arşive kayıt ekleyebilir. Kapatmak için: sudo ./deploy/install.sh --domain $DOMAIN --syslog-from CIHAZLARIN_AGI"
elif [[ -z "$MUSTERI" && "$IZIN" == "$OZEL_AGLAR" ]]; then
  warn "Syslog yalnızca özel ağlardan (10/8, 172.16/12, 192.168/16) kabul ediliyor. Cihazlarınızın ağına daraltmak için: --syslog-from 192.168.1.0/24"
fi

# --------------------------------------------------------------------- İlk kullanıcı
USER_COUNT="$(mariadb -N -B -e "SELECT COUNT(*) FROM \`$DB_NAME\`.users")"
if [[ "$USER_COUNT" == "0" ]]; then
  if [[ $DEMO -eq 1 ]]; then
    say "Demo verisi yükleniyor"
    as_seal php "$APP_DIR/bin/seed-demo.php"
  elif [[ -n "$ADMIN_EMAIL" ]]; then
    say "İlk yönetici"
    as_app php "$APP_DIR/bin/create-user.php" "$ADMIN_EMAIL" "$ADMIN_NAME" admin
  else
    warn "Yönetici açılmadı. Şunu çalıştırın: sudo -u $APP_USER env DAMGA_CONFIG=$CONF_DIR/config.php php $APP_DIR/bin/create-user.php e-posta \"Ad\" admin"
  fi
fi

if [[ $HAS_SYSTEMD -eq 1 && -f "$CONF_DIR/tsa-provider.php" ]]; then
  say "Zaman damgası sağlayıcısı deneniyor"
  if as_seal php "$APP_DIR/bin/tsa-test.php"; then :; else
    warn "Sağlayıcıdan deneme damgası alınamadı. Ayrıntı yukarıda; düzelttikten sonra: sudo -u $SEAL_USER env DAMGA_CONFIG=$CONF_DIR/config.php php $APP_DIR/bin/tsa-test.php"
  fi
fi

IP="$(hostname -I 2>/dev/null | awk '{print $1}')"
if [[ ! -f "$CONF_DIR/tsa-provider.php" ]] && ! grep -Eq "'mode' *=> *'(kamusm|rfc3161)'" "$CONF_DIR/config.php"; then
  printf '\n\033[1;31m[!] KURULUM TAMAMLANMADI: zaman damgası sağlayıcısı tanımlı değil.\033[0m\n' >&2
  echo "    Şu an yalnızca deneme amaçlı yerel damga kullanılıyor; nitelikli zaman damgası değildir." >&2
  if [[ -n "$MUSTERI" ]]; then
    echo "    Kamu SM için:  sudo DAMGA_TSA_PASSWORD='...' damga-musteri ekle $MUSTERI --domain $DOMAIN --kamusm-id NO --tsa-ca kamusm-kok.pem" >&2
  else
    echo "    Kamu SM için:  sudo DAMGA_TSA_PASSWORD='...' ./deploy/install.sh --kamusm-id NO --tsa-ca kamusm-kok.pem" >&2
    echo "    Diğer sağlayıcı: sudo ./deploy/install.sh --tsa-url https://... --tsa-name \"Ad\" --tsa-ca kok.pem" >&2
  fi
fi
say "Kurulum tamam"
echo "    Adres:   $SCHEME://$DOMAIN/   (ya da $SCHEME://${IP:-sunucu-ip}/)"
if [[ -n "$MUSTERI" ]]; then
  echo "    Müşteri: $MUSTERI · toplayıcı portu $RELP_PORT (RELP + TLS) · gelen kayıtlar $DATA_DIR/spool"
  echo "    Sıradaki adım, müşterinin ağına toplayıcı kurmak:"
  echo "      sudo damga-musteri toplayici-ekle $MUSTERI merkezofis"
else
  echo "    Syslog:  ${IP:-sunucu-ip} UDP/TCP $SYSLOG_PORT · gelen kayıtlar $DATA_DIR/spool"
fi
echo "    Arşiv:   $DATA_DIR/archive (bu dizini ayrıca yedekleyin)"
echo "    Ayarlar: $CONF_DIR/config.php · Veritabanı yedekleri: $BACKUP_DIR"
