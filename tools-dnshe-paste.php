<?php
declare(strict_types=1);

/**
 * freedns.my - what still has to be typed into the DNSHE dashboard by hand.
 *
 * DNSHE's API accepts relative sub-labels (name="www" -> www.<name>) but answers 403 for an
 * apex record (name="@" or empty), while its web dashboard does offer NS/A/... for the name
 * itself. Until that is fixed on their side, the records that belong to the name itself are
 * printed here in the exact shape the dashboard asks for.
 *
 * Usage:
 *   php tools-dnshe-paste.php --zone=us.ci
 *   php tools-dnshe-paste.php --zone=us.ci --csv=/tmp/dnshe-us.ci.csv
 *   php tools-dnshe-paste.php --zone=us.ci --limit=50
 *
 * Columns match the dashboard: 域名 | 记录类型 | 记录名 | 值 | TTL
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$zone  = '';
$csv   = '';
$limit = 0;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--zone=')) {
        $zone = substr($arg, 7);
    } elseif (str_starts_with($arg, '--csv=')) {
        $csv = substr($arg, 6);
    } elseif (str_starts_with($arg, '--limit=')) {
        $limit = (int)substr($arg, 8);
    }
}
if ($zone === '') {
    fwrite(STDERR, "usage: php tools-dnshe-paste.php --zone=us.ci [--csv=file] [--limit=N]\n");
    exit(1);
}

$rows = db_all(
    "SELECT d.id, d.name, d.zone, d.status FROM domains d
      WHERE d.zone = ? AND d.status = 'active'
      ORDER BY d.name ASC" . ($limit > 0 ? ' LIMIT ' . $limit : ''),
    [$zone]
);

$lines = [];
foreach ($rows as $d) {
    foreach (db_all('SELECT sub, type, value, ttl FROM records WHERE domain_id = ? ORDER BY sub, type', [(int)$d['id']]) as $r) {
        if (trim((string)$r['sub']) !== '') {
            continue;   // sub-labels go through the API just fine
        }
        $lines[] = [
            (string)$d['name'],
            strtoupper((string)$r['type']),
            '@',
            (string)$r['value'],
            (string)((int)($r['ttl'] ?? 600)),
        ];
    }
}

if ($lines === []) {
    echo "Nothing needs a manual apex record for " . $zone . ".\n";
    exit(0);
}

/* ---- table on screen ---- */
$widths = [0, 0, 0, 0, 0];
foreach (array_merge([['域名', '类型', '记录名', '值', 'TTL']], $lines) as $row) {
    foreach ($row as $i => $cell) {
        $len = function_exists('mb_strlen') ? mb_strlen($cell) : strlen($cell);
        if ($len > $widths[$i]) {
            $widths[$i] = $len;
        }
    }
}
$header = ['域名', '类型', '记录名', '值', 'TTL'];
$print = function (array $row) use ($widths): void {
    foreach ($row as $i => $cell) {
        $len = function_exists('mb_strlen') ? mb_strlen($cell) : strlen($cell);
        echo $cell . str_repeat(' ', max(1, $widths[$i] - $len + 2));
    }
    echo "\n";
};
$print($header);
echo str_repeat('-', array_sum($widths) + 10) . "\n";
foreach ($lines as $row) {
    $print($row);
}
echo "\n" . count($lines) . " record(s) for " . $zone . ". Type them in the dashboard: 免费域名管理 -> 域名 -> DNS解析 -> 添加DNS解析记录\n";
echo "记录名一栏留空（面板里它显示为 \".<域名>\"，空就是域名本身）。\n";

/* ---- optional csv ---- */
if ($csv !== '') {
    $fh = fopen($csv, 'wb');
    if ($fh === false) {
        fwrite(STDERR, "cannot write " . $csv . "\n");
        exit(1);
    }
    fwrite($fh, "\xEF\xBB\xBF");
    fputcsv($fh, $header);
    foreach ($lines as $row) {
        fputcsv($fh, $row);
    }
    fclose($fh);
    echo "csv written: " . $csv . "\n";
}