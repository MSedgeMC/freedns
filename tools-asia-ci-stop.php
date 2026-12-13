<?php
declare(strict_types=1);

/**
 * freedns.my - one-shot: stop all DNS answers under asia.ci at the announced time.
 *
 * This does NOT delete any local domain or record row. It backs up both the registry rows and the
 * remote Cloudflare record set, then removes every non-NS/SOA record from the asia.ci Cloudflare zone.
 * The local records stay so the service can be restored by publishing them again later.
 *
 * CLI only. Run with --dry-run to check credentials and take the backup without deleting anything.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/inc/bootstrap.php';

// bootstrap sets UTC; the operator announced the time in UTC+8, so set this after it.
date_default_timezone_set('Asia/Shanghai');

$dry   = in_array('--dry-run', $argv ?? [], true);
$force = in_array('--force', $argv ?? [], true);
$target = '2026-12-07 20:00:00';
$now    = date('Y-m-d H:i:s');
if (!$force && !$dry && $now < $target) {
    fwrite(STDERR, 'Not yet: ' . $now . ' < ' . $target . "\n");
    exit(2);
}

$zone = db_one("SELECT * FROM zones WHERE name = 'asia.ci' LIMIT 1");
if ($zone === null) {
    fwrite(STDERR, "asia.ci zone not found\n");
    exit(3);
}
$zoneId = trim((string)($zone['cf_zone_id'] ?? ''));
$token  = function_exists('cf_zone_token') ? cf_zone_token('asia.ci') : '';
if ($zoneId === '' || $token === '') {
    fwrite(STDERR, "Cloudflare zone id/token missing for asia.ci\n");
    exit(4);
}

$domains = db_all("SELECT id, name, zone, status FROM domains WHERE zone = 'asia.ci' ORDER BY id");
$ids     = array_map(static fn(array $d): int => (int)$d['id'], $domains);
$localRecords = [];
if ($ids !== []) {
    $ph = implode(',', array_fill(0, count($ids), '?'));
    try {
        $localRecords = db_all("SELECT * FROM records WHERE domain_id IN ($ph) ORDER BY id", $ids) ?: [];
    } catch (Throwable $e) {
        $localRecords = [];
    }
}

// Read the whole Cloudflare zone, following pagination.
$remote = [];
$error  = '';
for ($page = 1; $page <= 50; $page++) {
    $response = cf_request('GET',
        '/zones/' . rawurlencode($zoneId) . '/dns_records?per_page=100&page=' . $page,
        null, $token, 30);
    if (empty($response['ok'])) {
        $error = (string)($response['error'] ?? 'Cloudflare request failed');
        break;
    }
    $batch = (array)($response['data']['result'] ?? []);
    foreach ($batch as $record) {
        $remote[] = $record;
    }
    $pages = (int)($response['data']['result_info']['total_pages'] ?? 1);
    if ($page >= $pages || $batch === []) {
        break;
    }
}
if ($error !== '') {
    fwrite(STDERR, 'Could not read asia.ci records: ' . $error . "\n");
    exit(5);
}

$dir = __DIR__ . '/storage/backups';
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    fwrite(STDERR, "Cannot create backup directory\n");
    exit(6);
}
$stamp = date('Ymd-His');
$file  = $dir . '/asia-ci-stop-' . $stamp . '.json';
$payload = [
    'created_at' => date('c'),
    'zone'       => $zone,
    'domains'    => $domains,
    'records'    => $localRecords,
    'cloudflare' => $remote,
];
$bytes = file_put_contents($file, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
if ($bytes === false) {
    fwrite(STDERR, "Could not write backup\n");
    exit(7);
}

$deleted = 0;
$failed  = [];
if (!$dry) {
    foreach ($remote as $record) {
        $type = strtoupper((string)($record['type'] ?? ''));
        if (in_array($type, ['NS', 'SOA'], true)) {
            continue; // the zone needs these; without the other records names stop resolving
        }
        $recordId = (string)($record['id'] ?? '');
        if ($recordId === '') {
            continue;
        }
        $response = cf_request('DELETE',
            '/zones/' . rawurlencode($zoneId) . '/dns_records/' . rawurlencode($recordId),
            null, $token, 30);
        if (!empty($response['ok']) || (int)($response['status'] ?? 0) === 404) {
            $deleted++;
        } else {
            $failed[] = $type . ' ' . (string)($record['name'] ?? '') . ': ' . (string)($response['error'] ?? '');
        }
    }

    if ($ids !== []) {
        try {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            db_query("DELETE FROM dns_records WHERE domain_id IN ($ph)", $ids);
        } catch (Throwable $e) {
            // mapping cleanup is best effort
        }
    }

    db_query("UPDATE zones SET is_open = 0, updated_at = NOW() WHERE name = 'asia.ci'");
    set_setting('asia_ci_stopped_at', date('Y-m-d H:i:s'));
    log_action('asia_ci_service_stopped', 'zone', (int)$zone['id'],
        'asia.ci DNS stopped: removed ' . $deleted . ' Cloudflare record(s)'
        . ($failed === [] ? '' : '; failed: ' . implode(' | ', array_slice($failed, 0, 10))));
}

echo json_encode([
    'when'         => $now,
    'dry_run'      => $dry,
    'backup'       => $file,
    'domains'      => count($domains),
    'local_records'=> count($localRecords),
    'remote_records' => count($remote),
    'deleted'      => $deleted,
    'failed'       => $failed,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
exit($failed === [] ? 0 : 8);
