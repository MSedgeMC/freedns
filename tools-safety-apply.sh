#!/bin/bash
# freedns.my - apply the queued safety vhosts (root cron, every minute).
#
# The admin page cannot write into /www/server/panel/vhost/nginx (owned by root), so it only sets
# safety_flags.applied = 0. This script writes one server block per pending host, tests nginx, reloads it,
# and records the outcome in apply_note.

set -u
cd /www/wwwroot/freedns.my || exit 1

PHP=/www/server/php/82/bin/php
VHOSTDIR=/www/server/panel/vhost/nginx

rows=$("$PHP" -r '
require "/www/wwwroot/freedns.my/inc/bootstrap.php";
foreach (db_all("SELECT id, host FROM safety_flags WHERE enabled = 1 AND applied = 0") as $r) {
    echo $r["id"] . "|" . $r["host"] . "\n";
}')
[ -z "$rows" ] && exit 0

while IFS="|" read -r id host; do
    [ -z "${id:-}" ] && continue
    file="$VHOSTDIR/$host.conf"
    cat > "$file" <<EOF
# freedns.my - safety interstitial for a flagged name (generated, do not edit by hand).
server {
    listen 80;
    server_name $host www.$host;
    root /www/wwwroot/freedns.my;
    index safety.php;

    include enable-php-82.conf;

    location / { rewrite ^ /safety.php last; }
    location ~ /\\. { deny all; }

    access_log /www/wwwlogs/$host.log;
    error_log  /www/wwwlogs/$host.error.log;
}
EOF
    if nginx -t >/dev/null 2>&1; then
        nginx -s reload >/dev/null 2>&1
        note="vhost written and nginx reloaded"
        ok=1
    else
        note="nginx -t failed; check $file"
        ok=0
    fi
    "$PHP" -r '
require "/www/wwwroot/freedns.my/inc/bootstrap.php";
db_query("UPDATE safety_flags SET applied = ?, apply_note = ? WHERE id = ?", [(int)$argv[1], $argv[2], (int)$argv[3]]);
log_action("safety_apply", "domain", 0, "id " . $argv[3] . " " . $argv[2]);
' "$ok" "$note" "$id"
    echo "$(date +%F\ %T) $host -> $note"
done <<< "$rows"
