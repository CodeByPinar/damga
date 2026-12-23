#!/usr/bin/env bash
# Son şifreli yedeği README'deki komutla açar, geçici bir veritabanına yükler ve sayıları karşılaştırır.
set -euo pipefail
Y="$(ls -d /var/backups/damga/*/ | tail -1)"
( cd "$Y" && sha256sum -c SHA256SUMS )
if ls "$Y"/*.sql.gz >/dev/null 2>&1; then echo "Şifresiz kopya kaldı"; exit 1; fi
trap 'mariadb -e "DROP DATABASE IF EXISTS damga_yedek_deneme"' EXIT
mariadb -e "CREATE DATABASE damga_yedek_deneme"
openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass file:/etc/damga/backup.key -in "$Y/damga.sql.gz.enc" \
  | gunzip | sed 's/DEFINER=[^ ]*//g' | mariadb damga_yedek_deneme
for t in seals users audit_log; do
  a="$(mariadb -N -e "SELECT COUNT(*) FROM damga_yedek_deneme.$t")"; b="$(mariadb -N -e "SELECT COUNT(*) FROM damga.$t")"
  [ "$a" = "$b" ] || { echo "$t: yedekte $a, veritabanında $b"; exit 1; }
done
echo "Şifreli yedek açıldı ve yüklendi."
