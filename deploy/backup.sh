#!/usr/bin/env bash
# Damga gece yedeği: veritabanı dökümü. 14 gün saklanır.
# Arşiv (/var/lib/damga/archive) büyük olabilir; ayrı bir ortama (NAS, yedek sunucu)
# rsync ile kopyalayın. Dosyalar salt okunur; özetleri veritabanındadır.
# Geri yükleme: README > Yedekten geri dönüş.
set -euo pipefail

BACKUP_DIR=/var/backups/damga
KEEP_DAYS=14
STAMP="$(date +%Y%m%d-%H%M%S)"
TARGET="$BACKUP_DIR/$STAMP"

umask 077
mkdir -p "$TARGET"

# --single-transaction: InnoDB için kilitsiz tutarlı döküm. --triggers: koruma kuralları da yedeklensin.
mariadb-dump --single-transaction --routines --triggers --default-character-set=utf8mb4 damga \
  | gzip -9 > "$TARGET/damga.sql.gz"

( cd "$TARGET" && sha256sum damga.sql.gz > SHA256SUMS )

find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -mtime +"$KEEP_DAYS" -exec rm -rf {} +
echo "Yedek alındı: $TARGET ($(du -sh "$TARGET" | cut -f1))"
