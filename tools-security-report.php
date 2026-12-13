<?php
declare(strict_types=1);

/**
 * freedns.my - quick security summary from the live attack tables.
 *
 * CLI only; prints Markdown. It does not scan nginx/auth logs (those are covered by the static report
 * and can be very large), but it gives a current view of flood, holds, login failures, abuse flags and
 * the blocklist.
 *
 *   php tools-security-report.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

function sec_label(string $value): string
{
    return str_replace('|', '\\|', $value);
}

$now = date('Y-m-d H:i:s');
$rate = db_one("SELECT COUNT(*) rows_n, COUNT(DISTINCT ip) ips_n, SUM(strikes) strikes, MAX(hits) max_hits FROM rate_limits");
$hold = db_one("SELECT COUNT(*) n, COUNT(DISTINCT ip) ips_n FROM hold_events WHERE status = 'open'");
$holdFlood = db_one("SELECT COUNT(*) n, COUNT(DISTINCT ip) ips_n FROM hold_events WHERE status = 'open' AND reason = 'flood'");
$block = db_all("SELECT kind, COUNT(*) n FROM blocklist WHERE active = 1 GROUP BY kind ORDER BY n DESC");
$login = db_one("SELECT COUNT(*) n, COUNT(DISTINCT ip) ips_n FROM login_attempts WHERE success = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)");
$floodAudit = db_one("SELECT COUNT(*) n, COUNT(DISTINCT ip) ips_n FROM audit_log WHERE action = 'flood_block' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)");
$abuse = db_all("SELECT kind, COUNT(*) n FROM abuse_robot_flags WHERE status = 'open' GROUP BY kind ORDER BY n DESC");
$suspended = db_value("SELECT COUNT(*) FROM domains WHERE status = 'suspended'", [], 0);
$topRate = db_all("SELECT ip, hits, strikes, last_seen FROM rate_limits ORDER BY hits DESC LIMIT 10");
$topHold = db_all("SELECT ip, COUNT(*) n FROM hold_events WHERE status = 'open' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY) GROUP BY ip ORDER BY n DESC LIMIT 10");

echo "# FreeDns security summary\n\n";
echo "Generated: **{$now}**\n\n";
echo "## Current counters\n\n";
echo "| Item | Count |\n|---|---:|\n";
echo '| Rate-limit rows | ' . (int)($rate['rows_n'] ?? 0) . " |\n";
echo '| Rate-limit unique addresses | ' . (int)($rate['ips_n'] ?? 0) . " |\n";
echo '| Total strikes | ' . (int)($rate['strikes'] ?? 0) . " |\n";
echo '| Open hold events | ' . (int)($hold['n'] ?? 0) . " |\n";
echo '| Open flood holds | ' . (int)($holdFlood['n'] ?? 0) . " |\n";
echo '| Failed logins (24h) | ' . (int)($login['n'] ?? 0) . " |\n";
echo '| Flood blocks (30d) | ' . (int)($floodAudit['n'] ?? 0) . " |\n";
echo '| Suspended domains | ' . (int)$suspended . " |\n\n";

echo "## Active blocklist\n\n";
if ($block === []) {
    echo "No active blocklist entries.\n\n";
} else {
    echo "| Kind | Count |\n|---|---:|\n";
    foreach ($block as $row) {
        echo '| ' . sec_label((string)$row['kind']) . ' | ' . (int)$row['n'] . " |\n";
    }
    echo "\n";
}

echo "## Abuse flags\n\n";
if ($abuse === []) {
    echo "No open abuse flags.\n\n";
} else {
    echo "| Kind | Open |\n|---|---:|\n";
    foreach ($abuse as $row) {
        echo '| ' . sec_label((string)$row['kind']) . ' | ' . (int)$row['n'] . " |\n";
    }
    echo "\n";
}

echo "## Top rate-limit addresses\n\n";
echo "| Address | Hits | Strikes | Last seen |\n|---|---:|---:|---|\n";
foreach ($topRate as $row) {
    echo '| `' . sec_label((string)$row['ip']) . '` | ' . (int)$row['hits'] . ' | ' . (int)$row['strikes'] . ' | ' . sec_label((string)$row['last_seen']) . " |\n";
}
echo "\n";

echo "## Top open-hold addresses (24h)\n\n";
echo "| Address | Open holds |\n|---|---:|\n";
foreach ($topHold as $row) {
    echo '| `' . sec_label((string)$row['ip']) . '` | ' . (int)$row['n'] . " |\n";
}
echo "\n";

echo "Run `php tools-security-autoban.php` for a dry-run candidate list; add `--apply` only after review.\n";
