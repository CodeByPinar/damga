#!/usr/bin/env bash
# Kurum içi zaman damgası sertifikası üretir (RFC 3161 imzacı).
#   deploy/tsa-local.sh <dizin> "<kurum adı>"
# Dizinde ca.key, ca.crt (kök), tsa.key, tsa.crt (imzacı) oluşur.
# Var olan dosyalara dokunmaz.
set -euo pipefail
DIR="${1:?dizin gerekli}"
ORG="${2:-Damga}"
mkdir -p "$DIR"
cd "$DIR"
[[ -f tsa.crt && -f tsa.key && -f ca.crt ]] && { echo "    Yerel zaman damgası sertifikası mevcut: $DIR"; exit 0; }
umask 077
openssl req -x509 -newkey rsa:3072 -sha256 -nodes -days 7300 \
  -subj "/O=$ORG/CN=Damga yerel kok" -keyout ca.key -out ca.crt \
  -addext "basicConstraints=critical,CA:TRUE" -addext "keyUsage=critical,keyCertSign,cRLSign" 2>/dev/null
openssl req -newkey rsa:3072 -sha256 -nodes -subj "/O=$ORG/CN=Damga zaman damgasi" -keyout tsa.key -out tsa.csr 2>/dev/null
printf 'basicConstraints=CA:FALSE\nkeyUsage=critical,digitalSignature,nonRepudiation\nextendedKeyUsage=critical,timeStamping\nsubjectKeyIdentifier=hash\nauthorityKeyIdentifier=keyid\n' > tsa.ext
openssl x509 -req -in tsa.csr -CA ca.crt -CAkey ca.key -CAcreateserial -days 7300 -sha256 -extfile tsa.ext -out tsa.crt 2>/dev/null
rm -f tsa.csr tsa.ext ca.srl
chmod 0644 ca.crt tsa.crt
echo "    Yerel zaman damgası sertifikası üretildi: $DIR"
