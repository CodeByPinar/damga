#!/usr/bin/env bash
# Damga gece yedeği: veritabanı dökümü. 14 gün saklanır.
# Arşiv (/var/lib/damga/archive) büyük olabilir; ayrı bir ortama (NAS, yedek sunucu)
# rsync ile kopyalayın. Dosyalar salt okunur; özetleri veritabanındadır.
# Geri yükleme: README > Yedekten geri dönüş.
#
#   backup.sh            tek kurumlu kurulum (veritabanı: damga)
#   backup.sh MUSTERI    çok müşterili kurulumda bir müşteri (veritabanı: damga_MUSTERI)
#   backup.sh --sifrele [MUSTERI]
#                        bundan sonraki yedekleri şifreler. Anahtarı üretir ve yerini yazar;
#                        anahtarı sunucunun dışında saklayın, kaybolursa yedekler açılamaz.
set -euo pipefail

SIFRELE=0
if [[ "${1:-}" == --sifrele ]]; then SIFRELE=1; shift; fi

MUSTERI="${1:-}"
if [[ -n "$MUSTERI" ]]; then
  [[ "$MUSTERI" =~ ^[a-z][a-z0-9]{1,15}$ ]] || { echo "Geçersiz müşteri adı: $MUSTERI" >&2; exit 2; }
  BACKUP_DIR="/var/backups/damga-musteri/$MUSTERI"
  DB_NAME="damga_$MUSTERI"
  CONF_DIR="/etc/damga-musteri/$MUSTERI"
else
  BACKUP_DIR=/var/backups/damga
  DB_NAME=damga
  CONF_DIR=/etc/damga
fi
KEY="$CONF_DIR/backup.key"
if [[ $SIFRELE -eq 1 ]]; then
  [[ $EUID -eq 0 ]] || { echo "Root olarak çalıştırın: sudo $0 --sifrele" >&2; exit 1; }
  [[ -d "$CONF_DIR" ]] || { echo "Kurulum bulunamadı: $CONF_DIR" >&2; exit 1; }
  [[ -s "$KEY" ]] || ( umask 077; openssl rand -hex 32 > "$KEY" )
  echo "Yedekler artık şifreli. Anahtar: $KEY (yalnızca root okur)."
  echo "Anahtarı ŞİMDİ sunucunun dışında güvenli bir yere kopyalayın; kaybolursa yedekler açılamaz."
  echo "Önceki yedekler şifresiz kalır, $BACKUP_DIR altından 14 gün içinde silinir."
  exit 0
fi
KEEP_DAYS=14
STAMP="$(date +%Y%m%d-%H%M%S)"
TARGET="$BACKUP_DIR/$STAMP"

umask 077
mkdir -p "$TARGET"

# --single-transaction: InnoDB için kilitsiz tutarlı döküm. --triggers: koruma kuralları da yedeklensin.
mariadb-dump --single-transaction --routines --triggers --default-character-set=utf8mb4 "$DB_NAME" \
  | gzip -9 > "$TARGET/$DB_NAME.sql.gz"

FILE="$DB_NAME.sql.gz"
if [[ -s "$KEY" ]]; then
  openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt -pass "file:$KEY" -in "$TARGET/$FILE" -out "$TARGET/$FILE.enc"
  rm -f "$TARGET/$FILE"
  FILE="$FILE.enc"
fi
( cd "$TARGET" && sha256sum "$FILE" > SHA256SUMS )

find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -mtime +"$KEEP_DAYS" -exec rm -rf {} +
echo "Yedek alındı: $TARGET ($(du -sh "$TARGET" | cut -f1))"
