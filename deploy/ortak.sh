# Damga — install.sh ve damga-musteri'nin ortak işlevleri (source edilir, tek başına çalıştırılmaz).
# Hepsi tekrar çalıştırılabilir: yeni kurulumda kurar, eski kurulumda günceller.
# Gerekenler: APP_DIR, PHP_VER, warn().

gen_pass() { openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | head -c 32; }

# spool_grubu DATA_DIR GRUP SEAL_USER
# Gelen kayıt dizini rsyslog ile mühürleme kullanıcısının ortak grubundadır.
# rsyslog, mühürleme kullanıcısının kendi grubunda olmaz: zaman damgası anahtarını okuyamaz.
spool_grubu() {
  local data="$1" grp="$2" seal="$3"
  getent group "$grp" >/dev/null || groupadd --system "$grp"
  usermod -aG "$grp" "$seal"
  if id -u syslog >/dev/null 2>&1; then
    usermod -aG "$grp" syslog
    # 0.4.1 ve öncesi: syslog, mühürleme grubundaydı.
    if id -nG syslog | tr ' ' '\n' | grep -qx "$seal"; then gpasswd -d syslog "$seal" >/dev/null; fi
  fi
  install -d -o syslog -g "$grp" -m 2770 "$data/spool"
  find "$data/spool" \! -group "$grp" -execdir chgrp -h "$grp" {} + 2>/dev/null || true
  # Alt dizinler de grupça yazılabilir ve setgid olsun (rsyslog'un kendi yetkisiyle).
  runuser -u syslog -- find "$data/spool" -mindepth 1 -type d \! -perm -2070 -exec chmod g+rwxs {} + 2>/dev/null || true
}

# uygulama_anahtari CONF_DIR APP_USER — veritabanındaki 2FA anahtarlarını şifreleyen anahtar.
uygulama_anahtari() {
  local f="$1/app-key.php"
  [[ -s "$f" ]] && return 0
  ( umask 077; printf "<?php\n// Veritabanındaki 2FA anahtarlarını şifreler. Yedekleyin; veritabanı yedeğiyle aynı yere koymayın.\nreturn '%s';\n" "$(openssl rand -hex 32)" > "$f.yeni" )
  chown root:"$2" "$f.yeni"; chmod 0640 "$f.yeni"; mv "$f.yeni" "$f"
}

# migrate_ayir CONF_DIR DB_MIG_USER
# Şema hesabının (tetikleyici silebilen tek hesap) parolasını web uygulamasının okuduğu
# config.php'den çıkarır, yalnızca root'un okuduğu migrate.php'ye taşır ve yeniler.
migrate_ayir() {
  local conf="$1" user="$2" pass
  DAMGA_CONFIG="$conf/config.php" php -r '$c = require $argv[1]; exit(isset($c["db_migrate"]) ? 0 : 1);' "$conf/config.php" || return 0
  pass="$(gen_pass)"
  # Eski parola web uygulamasınca okunabildiği için değiştirilir.
  if ! mariadb -e "ALTER USER '$user'@'localhost' IDENTIFIED BY '$pass'" 2>/dev/null; then
    warn "$user hesabının parolası yenilenemedi; mevcut parola taşınıyor."
    pass=""
  fi
  if ! DAMGA_YENI_PAROLA="$pass" php "$APP_DIR/deploy/config-ayir.php" "$conf"; then
    warn "$conf/config.php içindeki db_migrate bölümü kaldırılamadı. Bölümü elle silin; hesap bilgisi $conf/migrate.php dosyasına yazıldı."
  fi
}

# havuz_yaz HAVUZ APP_USER CONF_DIR DATA_DIR HEDEF — bir müşterinin PHP-FPM havuzu.
havuz_yaz() {
  local pool="$1" user="$2" conf="$3" data="$4" out="$5"
  sed -e "s/^\[damga\]/[$pool]/" -e "s/^user = damga$/user = $user/" -e "s/^group = damga$/group = $user/" \
      -e "s#/run/php/damga.sock#/run/php/$pool.sock#" \
      -e "s#^php_admin_value\[open_basedir\].*#php_admin_value[open_basedir] = $APP_DIR/:$conf/:$data/:/etc/timezone#" \
      -e "s#^php_admin_value\[session.save_path\].*#php_admin_value[session.save_path] = $data/sessions#" \
      "$APP_DIR/deploy/php-fpm/damga.conf" > "$out"
  printf 'php_admin_value[upload_tmp_dir] = %s/tmp\nphp_admin_value[sys_temp_dir] = %s/tmp\nenv[DAMGA_CONFIG] = %s/config.php\nenv[TMPDIR] = %s/tmp\n' \
    "$data" "$data" "$conf" "$data" >> "$out"
}

# nginx_ortak SITE HAVUZ — sitenin ortak ayar parçası (snippet).
nginx_ortak() {
  sed -e "s#/run/php/damga.sock#/run/php/$2.sock#" -e "s/__ZONE__/$(zone_adi "$1")/g" \
    "$APP_DIR/deploy/nginx/damga-common.conf" > "/etc/nginx/snippets/$1-common.conf"
}
# Ad, ssl_session_cache'teki "damga" ile çakışmamalı.
zone_adi() { echo "${1}_giris" | tr -c 'A-Za-z0-9\n' '_'; }

# nginx_yama SITE — var olan site dosyasına (certbot düzenlemiş olabilir) yalnızca eksik ayarları ekler.
nginx_yama() {
  local f="/etc/nginx/sites-available/$1.conf" z
  [[ -f "$f" ]] || return 0
  z="$(zone_adi "$1")"
  sed -i 's#return 301 https://$host$request_uri;#return 301 https://$server_name$request_uri;#' "$f"
  grep -q '^limit_req_zone' "$f" || sed -i "1i limit_req_zone \$binary_remote_addr zone=$z:1m rate=30r/m;" "$f"
  if [[ "$1" == damga-merkez ]] && ! grep -q 'limit_req zone=' "$f"; then
    sed -i "s#^\( *\)auth_basic \"Damga Merkez\";#\1limit_req zone=$z burst=20 nodelay;\n\1limit_req_status 429;\n&#" "$f"
  fi
}
