<?php
declare(strict_types=1);

/**
 * freedns.my - the morning digest.
 *
 *   php tools-daily-digest.php --dry-run
 *   php tools-daily-digest.php --send [--to=you@example.com]
 *
 * One message with the numbers that matter: names by state, what the abuse scanner found, whether the DNS
 * health check still passes, and anything that failed in the last day. Reads the report files that the cron
 * jobs already write (they are read-only here).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$send = in_array('--send', $argv ?? [], true);
$to   = '';
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--to=')) {
        $to = trim(substr($arg, 5));
    }
}
if ($to === '') {
    $to = trim((string)setting('digest_email', ''));
}
if ($to === '') {
    $to = trim((string)setting('contact_email', ''));
}

/* ---------------------------------------------------------------- numbers */

$states = [];
foreach (db_all('SELECT status, COUNT(*) AS n FROM domains GROUP BY status') as $r) {
    $states[(string)$r['status']] = (int)$r['n'];
}
$users = (int)db_value('SELECT COUNT(*) FROM users', [], 0);
$usersActive = (int)db_value("SELECT COUNT(*) FROM users WHERE status = 'active'", [], 0);

$newDomains = (int)db_value("SELECT COUNT(*) FROM domains WHERE created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)", [], 0);
$newUsers   = (int)db_value("SELECT COUNT(*) FROM users WHERE created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)", [], 0);

/** One line from a log file, the last one that matches. */
$lastLine = static function (string $path, string $needle = ''): string {
    if (!is_readable($path)) {
        return '';
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        if ($needle === '' || str_contains($lines[$i], $needle)) {
            return trim($lines[$i]);
        }
    }

    return '';
};

$abuse  = $lastLine('/tmp/abusscan-cron.log', 'TOTAL');
$dns    = $lastLine('/tmp/dnscheck-history.log');
$safety = $lastLine('/tmp/safety-apply.log');

$publishFails = (int)db_value(
    "SELECT COUNT(*) FROM audit_log WHERE action = 'request_publish_failed' AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)",
    [], 0
);
$mailFails = (int)db_value(
    "SELECT COUNT(*) FROM audit_log WHERE action = 'mail_failed' AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)",
    [], 0
);
$races = (int)db_value(
    "SELECT COUNT(*) FROM audit_log WHERE action = 'name_race_lost' AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)",
    [], 0
);
$suspectsOpen = (int)db_value(
    "SELECT COUNT(*) FROM abuse_scan WHERE verdict = 'suspect' AND handled = 'no'",
    [], 0
);

/* DNS verdict counts, straight from the file the checker writes. */
$dnsCounts = ['OK' => 0, 'NX' => 0, 'SERV' => 0, 'NONE' => 0];
if (is_readable('/tmp/dnscheck-latest.txt')) {
    foreach (file('/tmp/dnscheck-latest.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $tag = strtoupper((string)strtok(trim($line), ' '));
        if (isset($dnsCounts[$tag])) {
            $dnsCounts[$tag]++;
        }
    }
}

/* ---------------------------------------------------------------- the mail */

$date    = date('Y-m-d');
$site    = rtrim((string)setting('site_url', 'https://freedns.my'), '/');
$subject = 'freedns.my daily digest ' . $date;

$fmt = static function (array $pairs): string {
    $out = '';
    foreach ($pairs as $k => $v) {
        $out .= '  ' . str_pad((string)$k, 22) . ' ' . $v . "\n";
    }

    return $out;
};

$body = "Daily digest for " . $site . "\n"
    . "Generated " . date('Y-m-d H:i') . " (" . date_default_timezone_get() . ")\n\n"
    . "NAMES\n"
    . $fmt([
        'active'     => (string)($states['active'] ?? 0),
        'rejected'   => (string)($states['rejected'] ?? 0),
        'suspended'  => (string)($states['suspended'] ?? 0),
        'pending'    => (string)($states['pending'] ?? 0),
        'new (24h)'  => (string)$newDomains,
    ])
    . "\nACCOUNTS\n"
    . $fmt([
        'users'      => (string)$users,
        'active'     => (string)$usersActive,
        'new (24h)'  => (string)$newUsers,
    ])
    . "\nDNS HEALTH (last check)\n"
    . ($dns !== '' ? '  ' . $dns . "\n" : "  no report yet\n")
    . $fmt([
        'resolve ok' => (string)$dnsCounts['OK'],
        'NXDOMAIN'   => (string)$dnsCounts['NX'],
        'SERVFAIL'   => (string)$dnsCounts['SERV'],
        'no records' => (string)$dnsCounts['NONE'],
    ])
    . "\nABUSE SCAN (last run)\n"
    . ($abuse !== '' ? '  ' . $abuse . "\n" : "  no report yet\n")
    . $fmt(['open suspects' => (string)$suspectsOpen])
    . "\nLAST 24 HOURS - PROBLEMS\n"
    . $fmt([
        'publish failed' => (string)$publishFails,
        'mail failed'    => (string)$mailFails,
        'lost a race'    => (string)$races,
        'safety applier' => ($safety !== '' ? $safety : 'no output (nothing queued)'),
    ])
    . "\nConsole: " . $site . "/account/index.php\n"
    . "Registration alerts: " . $site . "/admin/request-alerts.php\n"
    . "\n-- \n" . (string)setting('site_title', 'freedns.my') . "\n";

if (!$send) {
    echo "to: " . $to . "\n";
    echo "subject: " . $subject . "\n\n";
    echo $body;
    exit(0);
}

if (!valid_email_addr($to)) {
    echo "not a valid recipient: " . $to . "\n";
    exit(1);
}

$ok = send_mail($to, $subject, $body, 'management');
echo $ok ? "digest sent to " . $to . "\n" : "digest FAILED: " . (string)($GLOBALS['FD_MAIL_ERROR'] ?? '') . "\n";
log_action('daily_digest', 'mail', null, $to . ' ' . ($ok ? 'sent' : 'failed'));
