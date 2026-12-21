#!/usr/bin/env bash
# Damga gece yedeği: veritabanı dökümü. 14 gün saklanır.
# Arşiv (/var/lib/damga/archive) büyük olabilir; ayrı bir ortama (NAS, yedek sunucu)
# rsync ile kopyalayın. Dosyalar salt okunur; özetleri veritabanındadır.
# Geri yükleme: README > Yedekten geri dönüş.
#
#   backup.sh            tek kurumlu kurulum (veritabanı: damga)
#   backup.sh MUSTERI    çok müşterili kurulumda bir müşteri (veritabanı: damga_MUSTERI)
set -euo pipefail

MUSTERI="${1:-}"
if [[ -n "$MUSTERI" ]]; then
  [[ "$MUSTERI" =~ ^[a-z][a-z0-9]{1,15}$ ]] || { echo "Geçersiz müşteri adı: $MUSTERI" >&2; exit 2; }
  BACKUP_DIR="/var/backups/damga-musteri/$MUSTERI"
  DB_NAME="damga_$MUSTERI"
else
  BACKUP_DIR=/var/backups/damga
  DB_NAME=damga
fi
KEEP_DAYS=14
STAMP="$(date +%Y%m%d-%H%M%S)"
TARGET="$BACKUP_DIR/$STAMP"

umask 077
mkdir -p "$TARGET"

# --single-transaction: InnoDB için kilitsiz tutarlı döküm. --triggers: koruma kuralları da yedeklensin.
mariadb-dump --single-transaction --routines --triggers --default-character-set=utf8mb4 "$DB_NAME" \
  | gzip -9 > "$TARGET/$DB_NAME.sql.gz"

( cd "$TARGET" && sha256sum "$DB_NAME.sql.gz" > SHA256SUMS )

find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -mtime +"$KEEP_DAYS" -exec rm -rf {} +
echo "Yedek alındı: $TARGET ($(du -sh "$TARGET" | cut -f1))"
