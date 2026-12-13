<?php
declare(strict_types=1);

/**
 * freedns.my - publish the active names that were never pushed to the provider.
 *
 *   php tools-republish-missing.php --dry-run
 *   php tools-republish-missing.php --limit=50
 *   php tools-republish-missing.php                 (all of them)
 *
 * A name is "missing" when it is active but has no provider_ref: the row exists, the visitor was told it is
 * live, and nothing was ever registered at DNSHE, so it cannot resolve. This walks those names, registers
 * the sub-domain, pushes the records and writes the outcome to the audit log. It stops by itself when the
 * provider answers rate_limit_exceeded and prints where to resume.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$dry   = in_array('--dry-run', $argv ?? [], true);
$limit = 0;
$after = 0;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = (int)substr($arg, 8);
    }
    if (str_starts_with($arg, '--after=')) {
        $after = (int)substr($arg, 8);
    }
}

$sql = "SELECT * FROM domains
         WHERE status = 'active'
           AND (provider_ref IS NULL OR provider_ref = '' OR provider_ref = 0)";
$params = [];
if ($after > 0) {
    $sql .= ' AND id > ?';
    $params[] = $after;
}
$sql .= ' ORDER BY id ASC';
if ($limit > 0) {
    $sql .= ' LIMIT ' . $limit;
}

$rows = db_all($sql, $params);
echo count($rows) . " active name(s) without a provider sub-domain" . ($dry ? ' (dry run)' : '') . "\n";

$ok = 0;
$bad = 0;
$lastId = 0;

foreach ($rows as $d) {
    $lastId = (int)$d['id'];
    if ($dry) {
        echo "  would publish " . $d['name'] . " (" . $d['zone'] . ")\n";
        continue;
    }

    try {
        $result = publish_domain((int)$d['id'], $d);
    } catch (Throwable $e) {
        $result = ['ok' => false, 'error' => $e->getMessage()];
    }

    $error = (string)($result['error'] ?? '');

    if (!empty($result['ok'])) {
        $ok++;
        echo "ok    " . $d['name'] . "\n";
        usleep(1000000);
        continue;
    }

    if (stripos($error, 'rate limit') !== false) {
        echo "STOP at id " . $lastId . " (rate limit)\nresume: --after=" . $lastId . "\n";
        break;
    }

    /* Names the provider will not hand out are refused rather than left "active but dead". */
    if (preg_match('/already registered|prefix forbidden|invalid|not allowed/i', $error)) {
        db_query(
            "UPDATE domains SET status = 'rejected', decided_at = NOW(), decided_by = 'auto',
                    admin_note = ?, updated_at = NOW() WHERE id = ?",
            ['publish failed: ' . mb_substr($error, 0, 150), (int)$d['id']]
        );
        log_action('request_publish_failed', 'domain', (int)$d['id'], $error);
        domain_reject_delete((int)$d['id'], 'auto-republish');
        $bad++;
        echo "reject " . $d['name'] . '  (' . mb_substr($error, 0, 70) . ")\n";
        usleep(1000000);
        continue;
    }

    log_action('republish_failed', 'domain', (int)$d['id'], $error);
    $bad++;
    echo "FAIL  " . $d['name'] . '  (' . mb_substr($error, 0, 80) . ")\n";
    usleep(800000);
}

echo "done: ok=" . $ok . " rejected/failed=" . $bad . " last_id=" . $lastId . "\n";
