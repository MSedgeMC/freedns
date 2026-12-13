<?php
declare(strict_types=1);

/**
 * freedns.my - walk every active name through the abuse scanner.
 *
 *   php tools-abuse-scan-all.php              scan everything not checked in the last 24h
 *   php tools-abuse-scan-all.php --limit=50   stop after N names
 *   php tools-abuse-scan-all.php --stale=0    re-check even names scanned today
 *
 * A hit is recorded, never acted on: the operator decides. This tool only fills the table.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$limit = 0;
$stale = 24;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) { $limit = (int)substr($arg, 8); }
    if (str_starts_with($arg, '--stale=')) { $stale = (int)substr($arg, 8); }
}

$total = ['checked' => 0, 'suspect' => 0, 'clean' => 0, 'error' => 0];
$rounds = 0;

while (true) {
    $rounds++;
    $r = abuse_scan_batch(25, $stale);
    foreach ($total as $k => $_) {
        $total[$k] += (int)($r[$k] ?? 0);
    }
    echo 'round ' . $rounds . ': ' . json_encode($r, JSON_UNESCAPED_UNICODE) . "\n";
    flush();

    if ((int)($r['checked'] ?? 0) === 0) {
        break;
    }
    if ($limit > 0 && $total['checked'] >= $limit) {
        echo "limit reached\n";
        break;
    }
    if ($rounds >= 200) {
        echo "round cap reached\n";
        break;
    }
    usleep(1500000);
}

echo 'TOTAL ' . json_encode($total) . "\n";

$rows = db_all("SELECT domain_name, verdict, score, IFNULL(reasons,'') AS r FROM abuse_scan
                 WHERE verdict <> 'clean' ORDER BY score DESC, id DESC LIMIT 40");
if ($rows === []) {
    echo "no suspects\n";
} else {
    echo "suspects:\n";
    foreach ($rows as $row) {
        printf("  %-32s %-8s score=%d  %s\n", $row['domain_name'], $row['verdict'], (int)$row['score'], $row['r']);
    }
}