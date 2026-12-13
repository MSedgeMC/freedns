<?php
declare(strict_types=1);

/**
 * freedns.my - turn repeated flood/login offenders into reviewed blocklist entries.
 *
 * CLI only and DRY-RUN by default. It uses the real visitor address recorded by the flood table, not
 * the Cloudflare edge address from nginx logs, and never touches an address in the operator allowlist.
 *
 *   php tools-security-autoban.php
 *   php tools-security-autoban.php --apply --limit=20
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$apply = in_array('--apply', $argv ?? [], true);
$includeCdn = in_array('--include-cdn', $argv ?? [], true);
$limit = 25;
$cloudflareCidrs = [
    '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
    '104.16.0.0/12', '104.24.0.0/14', '108.162.192.0/18',
    '131.0.72.0/22', '141.101.64.0/18', '162.158.0.0/15',
    '172.64.0.0/13', '173.245.48.0/20', '188.114.96.0/20',
    '190.93.240.0/20', '197.234.240.0/22', '198.41.128.0/17',
    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32',
    '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
];
$ipInCidr = static function (string $ip, string $cidr): bool {
    [$network, $bits] = array_pad(explode('/', $cidr, 2), 2, '');
    $packedIp = @inet_pton($ip);
    $packedNet = @inet_pton($network);
    if ($packedIp === false || $packedNet === false || strlen($packedIp) !== strlen($packedNet)) {
        return false;
    }
    $bits = (int)$bits;
    $max = strlen($packedIp) * 8;
    if ($bits < 0 || $bits > $max) {
        return false;
    }
    $bytes = intdiv($bits, 8);
    $remainder = $bits % 8;
    if ($bytes > 0 && substr($packedIp, 0, $bytes) !== substr($packedNet, 0, $bytes)) {
        return false;
    }
    if ($remainder === 0) {
        return true;
    }
    $mask = 0xFF << (8 - $remainder) & 0xFF;
    return (ord($packedIp[$bytes]) & $mask) === (ord($packedNet[$bytes]) & $mask);
};
$isCloudflare = static function (string $ip) use ($cloudflareCidrs, $ipInCidr): bool {
    foreach ($cloudflareCidrs as $cidr) {
        if ($ipInCidr($ip, $cidr)) {
            return true;
        }
    }
    return false;
};
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = max(1, min(100, (int)substr($arg, 8)));
    }
}

if (!function_exists('blocklist_ready') || !blocklist_ready()) {
    fwrite(STDERR, "blocklist table is missing\n");
    exit(1);
}

$allow = [];
foreach ([setting('security_allow_ips', ''), setting('flood_whitelist', '')] as $raw) {
    foreach (preg_split('/[\r\n,;]+/', (string)$raw) ?: [] as $entry) {
        $entry = trim($entry);
        if ($entry !== '') {
            $allow[] = $entry;
        }
    }
}
$isAllowed = static function (string $ip) use ($allow): bool {
    foreach ($allow as $entry) {
        if (strcasecmp($ip, $entry) === 0) {
            return true;
        }
        if (str_contains($entry, '/') && function_exists('flood_ip_matches') && flood_ip_matches($ip, $entry)) {
            return true;
        }
    }
    return false;
};

$candidates = [];
$add = static function (string $ip, int $score, string $reason) use (&$candidates): void {
    if (!isset($candidates[$ip])) {
        $candidates[$ip] = ['ip' => $ip, 'score' => 0, 'reasons' => []];
    }
    $candidates[$ip]['score'] += $score;
    $candidates[$ip]['reasons'][$reason] = true;
};

try {
    $limitValue = function_exists('flood_limit') ? flood_limit() : 600;
    foreach (db_all("SELECT ip, MAX(strikes) strikes, MAX(hits) hits, MAX(last_seen) last_seen
                       FROM rate_limits
                      WHERE last_seen >= DATE_SUB(NOW(), INTERVAL 2 HOUR)
                      GROUP BY ip") as $row) {
        $strikes = (int)$row['strikes'];
        $hits = (int)$row['hits'];
        if ($strikes >= 3 || ($hits >= $limitValue && $strikes >= 1)) {
            $add((string)$row['ip'], 20 + $strikes * 5 + min(20, intdiv($hits, 100)),
                'rate:strikes=' . $strikes . ',hits=' . $hits);
        }
    }
    foreach (db_all("SELECT ip, COUNT(*) n
                       FROM hold_events
                      WHERE status = 'open' AND reason = 'flood'
                        AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
                      GROUP BY ip HAVING n >= 10") as $row) {
        $add((string)$row['ip'], 15 + min(30, (int)$row['n']), 'holds=' . (int)$row['n']);
    }
    foreach (db_all("SELECT ip, COUNT(*) n
                       FROM login_attempts
                      WHERE success = 0 AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
                      GROUP BY ip HAVING n >= 10") as $row) {
        $add((string)$row['ip'], 25 + min(30, (int)$row['n']), 'login_failed=' . (int)$row['n']);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Could not read attack tables: ' . $e->getMessage() . "\n");
    exit(1);
}

$rows = [];
foreach ($candidates as $ip => $row) {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        continue;
    }
    if ($isAllowed($ip) || (function_exists('flood_is_whitelisted') && flood_is_whitelisted($ip))) {
        continue;
    }
    if (!$includeCdn && $isCloudflare($ip)) {
        continue;
    }
    if (blocklist_lookup('ip', $ip) !== null) {
        continue;
    }
    $row['reasons'] = implode('; ', array_keys($row['reasons']));
    $rows[] = $row;
}
usort($rows, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
$rows = array_slice($rows, 0, $limit);

echo 'security-autoban ' . ($apply ? 'APPLY' : 'DRY-RUN') . ' candidates=' . count($rows) . "\n";
echo str_pad('IP', 42) . " score  reasons\n";
foreach ($rows as $row) {
    echo str_pad((string)$row['ip'], 42) . ' ' . str_pad((string)$row['score'], 5) . '  ' . $row['reasons'] . "\n";
}
if ($rows === []) {
    exit(0);
}
if (!$apply) {
    echo "\nDry run only. Review the list, then add --apply to write blocklist rows.\n";
    exit(0);
}

$added = 0;
foreach ($rows as $row) {
    try {
        $existing = db_one("SELECT * FROM blocklist WHERE kind = 'ip' AND value_norm = ? LIMIT 1", [$row['ip']]);
        if ($existing !== null) {
            db_query("UPDATE blocklist SET active = 1, note = ?, created_by = 'autoban'
                       WHERE id = ?", [mb_substr('autoban: ' . $row['reasons'], 0, 190), (int)$existing['id']]);
        } else {
            db_query("INSERT INTO blocklist (kind, value, value_norm, note, active, hits, created_by, created_at)
                      VALUES ('ip', ?, ?, ?, 1, 0, 'autoban', NOW())",
                [$row['ip'], strtolower($row['ip']), mb_substr('autoban: ' . $row['reasons'], 0, 190)]);
        }
        log_action('security_autoban', 'ip', null, $row['ip'] . ': ' . $row['reasons']);
        $added++;
    } catch (Throwable $e) {
        fwrite(STDERR, 'failed to block ' . $row['ip'] . ': ' . $e->getMessage() . "\n");
    }
}
echo "Blocked {$added} address(es).\n";
