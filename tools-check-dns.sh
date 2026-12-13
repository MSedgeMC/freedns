#!/bin/bash
# freedns.my - write one DNS verdict per active name to /tmp/dnscheck-latest.txt
#
#   OK name        a public resolver answers with an A/AAAA/CNAME
#   NONE name      the name exists but has no address record
#   NX name        the name does not exist at all
#   SERV name      the authoritative servers failed
#
# Used by tools-mail-dns-problems.php, and safe to run from cron: it only reads DNS.

cd /www/wwwroot/freedns.my || exit 1

DBU=$(grep -m1 "'user'" inc/config.php | sed "s/.*=> *'\([^']*\)'.*/\1/")
DBP=$(grep -m1 "'pass'" inc/config.php | sed "s/.*=> *'\([^']*\)'.*/\1/")
DBN=$(grep -m1 "'name'" inc/config.php | sed "s/.*=> *'\([^']*\)'.*/\1/")

OUT=/tmp/dnscheck-latest.txt
TMP=$(mktemp)
mysql -u"$DBU" -p"$DBP" -D "$DBN" -N -B -e "SELECT name FROM domains WHERE status='active' ORDER BY name;" 2>/dev/null > "$TMP"

: > "$OUT"
ok=0; nx=0; serv=0; none=0

while IFS= read -r name; do
    [ -z "$name" ] && continue
    a=$(dig +short +time=3 +tries=1 A "$name" @1.1.1.1 2>/dev/null | head -1)
    c=$(dig +short +time=3 +tries=1 CNAME "$name" @1.1.1.1 2>/dev/null | head -1)
    if [ -n "$a" ] || [ -n "$c" ]; then
        echo "OK $name" >> "$OUT"; ok=$((ok+1)); continue
    fi
    st=$(dig +time=3 +tries=1 "$name" @1.1.1.1 2>/dev/null | grep -o 'status: [A-Z]*' | head -1 | cut -d' ' -f2)
    case "$st" in
        NXDOMAIN) echo "NX $name" >> "$OUT"; nx=$((nx+1)) ;;
        SERVFAIL) echo "SERV $name" >> "$OUT"; serv=$((serv+1)) ;;
        *)        echo "NONE $name" >> "$OUT"; none=$((none+1)) ;;
    esac
done < "$TMP"

rm -f "$TMP"
echo "$(date '+%F %T') ok=$ok nx=$nx serv=$serv none=$none total=$((ok+nx+serv+none))" >> /tmp/dnscheck-history.log
tail -1 /tmp/dnscheck-history.log
