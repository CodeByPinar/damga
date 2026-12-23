#!/usr/bin/env bash
# Kurulu (tek kurumlu, demo verili) bir sunucuda güvenlik denetimi. Root, depo klasöründen:
#
#   sudo ./tests/guvenlik.sh
#
# Deneme sunucusu içindir: demo hesabına hatalı giriş dener, syslog'a birkaç satır yazar.
set -uo pipefail
FAIL=0
ok()   { printf '  \033[32m✓\033[0m %s\n' "$*"; }
bad()  { printf '  \033[31m✗\033[0m %s\n' "$*"; FAIL=$((FAIL + 1)); }
chk()  { if eval "$2" >/dev/null 2>&1; then ok "$1"; else bad "$1"; fi; }
chkn() { if eval "$2" >/dev/null 2>&1; then bad "$1"; else ok "$1"; fi; }
D="$(sed -n 's/^ *server_name \([^;]*\);.*/\1/p' /etc/nginx/sites-available/damga.conf | head -1)"
C="curl -sk --resolve $D:443:127.0.0.1 --resolve $D:80:127.0.0.1"
CONF=/etc/damga; DATA=/var/lib/damga; ISARET="dmg$RANDOM$RANDOM"

echo "Dosya ve hesap yetkileri"
chkn "config.php'de şema hesabı yok" "grep -q db_migrate $CONF/config.php"
chk  "migrate.php yalnızca root'a açık" "[ \"\$(stat -c '%U %a' $CONF/migrate.php)\" = 'root 600' ]"
chkn "web kullanıcısı şema hesabını okuyamaz" "runuser -u damga -- cat $CONF/migrate.php"
chk  "şema hesabı çalışıyor" "DAMGA_CONFIG=$CONF/config.php php /opt/damga/bin/migrate.php"
chkn "rsyslog mühürleme grubunda değil" "id -nG syslog | tr ' ' '\n' | grep -qx damga-seal"
chkn "rsyslog kullanıcısı zaman damgası anahtarını okuyamaz" "runuser -u syslog -- cat $CONF/tsa/tsa.key"
chkn "web kullanıcısı zaman damgası anahtarını okuyamaz" "runuser -u damga -- cat $CONF/tsa/tsa.key"
chkn "zamanlayıcıda root chmod yok" "systemctl cat damga-run.service | grep -E '^ExecStartPre=\\+?/usr/bin/chmod'"

echo "Syslog"
F=$DATA/spool/127.0.0.1/$(date +%F).log
logger -n 127.0.0.1 -P 514 -d "$ISARET-udp"; logger -n 127.0.0.1 -P 514 -T "$ISARET-tcp"; sleep 2
chk "UDP ve TCP kaydı yazıldı" "grep -q $ISARET-udp $F && grep -q $ISARET-tcp $F"
chk "izin listesi rsyslog'da" "grep -q '^\$AllowedSender UDP, 127.0.0.1' /etc/rsyslog.d/30-damga.conf"
# İzinsiz adres: aynı makinede ayrı ağ alanından (198.51.100.0/24, belge için ayrılmış) gönderilir.
ip netns add dmgtest && ip link add dmg0 type veth peer name dmg1 netns dmgtest \
  && ip addr add 198.51.100.1/24 dev dmg0 && ip link set dmg0 up \
  && ip -n dmgtest addr add 198.51.100.2/24 dev dmg1 && ip -n dmgtest link set dmg1 up
sleep 1
UFW=0; ufw status 2>/dev/null | grep -q 'Status: active' && { UFW=1; ufw insert 1 allow from 198.51.100.0/24 >/dev/null; }
ip netns exec dmgtest logger -n 198.51.100.1 -P 514 -d "$ISARET-izinsiz"
ip netns exec dmgtest timeout 5 logger -n 198.51.100.1 -P 514 -T "$ISARET-izinsiz" 2>/dev/null
sleep 2
chkn "izinli olmayan adresten gelen kayıt yazılmadı" "grep -rq '$ISARET-izinsiz' $DATA/spool"
[ $UFW = 1 ] && ufw delete allow from 198.51.100.0/24 >/dev/null
ip netns del dmgtest 2>/dev/null; ip link del dmg0 2>/dev/null
systemctl start damga-run.service
chk "zamanlayıcı çalışıyor" "systemctl show -p Result --value damga-run.service | grep -qx success"
# Dünün dosyası mühürlenip silinebiliyor mu (rsyslog'un açtığı dizinde)?
Y=$(date -d yesterday +%F)
runuser -u syslog -- sh -c "umask 022; printf 'x\n' > $DATA/spool/127.0.0.1/$Y.log; touch -d '2 hours ago' $DATA/spool/127.0.0.1/$Y.log"
systemctl start damga-run.service
chkn "kapanan günün dosyası mühürlenip kaldırıldı" "[ -e $DATA/spool/127.0.0.1/$Y.log ]"

echo "Web"
chkn "http yönlendirmesi istekteki adı kullanmıyor" "grep -F 'https://\$host' /etc/nginx/sites-available/damga.conf"
J=$(mktemp)
chk  "oturum çerezi: Secure, HttpOnly, SameSite" "$C -D - -o /dev/null https://$D/login | grep -i '^set-cookie: damga_sid' | grep -i secure | grep -i httponly | grep -iq 'samesite=lax'"
N1=$(ls $DATA/sessions | wc -l); for i in 1 2 3 4 5; do $C -o /dev/null https://$D/; $C -o /dev/null https://$D/audit; done
chk  "çerezsiz istek oturum dosyası açmıyor" "[ \$(ls $DATA/sessions | wc -l) = $N1 ]"
tok() { $C -c $J -b $J https://$D/login | sed -n 's/.*name="_csrf" value="\([0-9a-f]*\)".*/\1/p' | head -1; }
login() { local t; t=$(tok); $C -c $J -b $J -o /dev/null -w '%{http_code} %{redirect_url}' --data-urlencode "_csrf=$t" --data-urlencode "email=$1" --data-urlencode "password=$2" https://$D/login; }
mariadb -e "DELETE FROM damga.login_attempts WHERE ip = '127.0.0.1'"   # önceki deneme sayılmasın
R=""; for i in 1 2 3 4 5 6; do R="$R $(login bt@ornek-otel.test yanlis | cut -d' ' -f1)"; done
chk  "5 hatalı denemeden sonra 429 ($R )" "[ '$R' = ' 303 303 303 303 303 429' ]"
chk  "hatalı girişler denetim izinde" "[ \$(mariadb -N -e \"SELECT COUNT(*) FROM damga.audit_log WHERE action = 'login.fail'\") -ge 5 ]"
K=0; for i in $(seq 1 40); do [ "$($C -o /dev/null -w '%{http_code}' https://$D/login)" = 429 ] && K=1; done
chk  "giriş sayfasında istek sınırı" "[ $K = 1 ]"
rm -f $J

echo; [ $FAIL -eq 0 ] && echo "Tümü başarılı." || echo "$FAIL başarısız."
exit $FAIL
