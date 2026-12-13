<?php
declare(strict_types=1);

/**
 * freedns.my - bring every DNSHE-published name back in line, one at a time.
 *
 * The apex rule changed (name "@" now goes out as "@", sub-labels stay bare), and for a while records
 * were written under a doubled label (blog.blog.xyz.ci). This walks the active names of the DNSHE zones,
 * removes those doubled leftovers, and republishes the record set properly.
 *
 *   php tools-republish-dnshe.php --zone=xyz.ci
 *   php tools-republish-dnshe.php --limit=20 --after=12058
 *
 * It stops by itself when DNSHE answers rate_limit_exceeded, and prints the id to resume from.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$zone  = '';
$limit = 0;
$after = 0;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--zone='))  { $zone  = substr($arg, 7); }
    if (str_starts_with($arg, '--limit=')) { $limit = (int)substr($arg, 8); }
    if (str_starts_with($arg, '--after=')) { $after = (int)substr($arg, 8); }
}

/* which zones are on DNSHE */
$zones = [];
foreach (db_all('SELECT name FROM zones WHERE provider = ? ORDER BY name ASC', ['dnshe']) as $z) {
    $zones[] = (string)$z['name'];
}
if ($zone !== '') {
    $zones = array_values(array_intersect($zones, [$zone]));
}
if ($zones === []) {
    echo "no DNSHE zone selected\n";
    exit(1);
}
echo "zones: " . implode(', ', $zones) . "\n";

$sql    = "SELECT * FROM domains WHERE status = 'active' AND zone IN (" . implode(',', array_fill(0, count($zones), '?')) . ')';
$params = $zones;
if ($after > 0) {
    $sql .= ' AND id > ?';
    $params[] = $after;
}
$sql .= ' ORDER BY id ASC';
if ($limit > 0) {
    $sql .= ' LIMIT ' . $limit;
}

$rows = db_all($sql, $params);
echo count($rows) . " name(s) to check\n";

$ok = 0; $bad = 0; $cleaned = 0; $lastId = 0;
foreach ($rows as $d) {
    $lastId = (int)$d['id'];
    $ref    = (int)($d['provider_ref'] ?? 0);
    $zoneN  = (string)$d['zone'];
    $label  = dnshe_label((string)$d['name'], $zoneN);

    /* 1) remove the doubled leftovers (label.label.*) */
    if ($ref > 0) {
        $list = dnshe_request('dns_records', 'list', ['subdomain_id' => $ref], 'GET', $zoneN);
        if (!($list['ok'] ?? false)) {
            $err = (string)($list['error'] ?? '');
            if (stripos($err, 'rate limit') !== false) {
                echo "STOP at id " . $lastId . " (rate limit)\nresume: --after=" . $lastId . "\n";
                exit(2);
            }
        } else {
            foreach ((array)($list['data']['records'] ?? []) as $rec) {
                $nm = strtolower((string)$rec['name']);
                if ($label !== '' && str_starts_with($nm, strtolower($label . '.' . $label . '.'))) {
                    $del = dnshe_request('dns_records', 'delete', ['id' => (int)$rec['id']], 'POST', $zoneN);
                    if ($del['ok'] ?? false) {
                        $cleaned++;
                        echo "  cleaned doubled " . $nm . "\n";
                    }
                    usleep(900000);
                }
            }
        }
    }

    /* 2) republish */
    $r = publish_domain((int)$d['id'], $d);
    if (!empty($r['ok'])) {
        $ok++;
        echo "ok   " . $d['name'] . "\n";
    } else {
        $err = (string)($r['error'] ?? '');
        if (stripos($err, 'rate limit') !== false) {
            echo "STOP at id " . $lastId . " (rate limit)\nresume: --after=" . $lastId . "\n";
            exit(2);
        }
        $bad++;
        echo "FAIL " . $d['name'] . ': ' . substr($err, 0, 100) . "\n";
    }
    usleep(1100000);
}

echo "done: ok=$ok fail=$bad cleaned=$cleaned last_id=$lastId\n";