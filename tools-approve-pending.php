<?php
declare(strict_types=1);

/**
 * freedns.my - settle the old pending names.
 *
 * Every name that is still "pending" is either publishable (then it becomes active and its records are
 * pushed) or already taken upstream (then it is rejected with a plain reason). Anything else stays pending
 * and is reported, so nothing is decided blindly.
 *
 *   php tools-approve-pending.php --limit=100
 *   php tools-approve-pending.php --dry-run
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$limit  = 0;
$dryRun = in_array('--dry-run', $argv ?? [], true);
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = (int)substr($arg, 8);
    }
}

$sql = "SELECT * FROM domains WHERE status = 'pending' ORDER BY id ASC";
if ($limit > 0) {
    $sql .= ' LIMIT ' . $limit;
}
$rows = db_all($sql);
echo count($rows) . " pending name(s)" . ($dryRun ? ' (dry run)' : '') . "\n";

$active = 0;
$rejected = 0;
$left = 0;

foreach ($rows as $d) {
    $id   = (int)$d['id'];
    $name = (string)$d['name'];

    if ($dryRun) {
        echo "  would check " . $name . "\n";
        continue;
    }

    $before = publish_provider((string)$d['zone']) !== '' ? 1 : 0;

    try {
        $result = publish_domain($id, $d);
    } catch (Throwable $e) {
        $result = ['ok' => false, 'error' => $e->getMessage()];
    }

    if (!empty($result['ok'])) {
        db_query("UPDATE domains SET status = 'active', decided_at = NOW(), decided_by = ?, updated_at = NOW() WHERE id = ?",
            ['batch-approve', $id]);
        log_action('pending_approved', 'domain', $id, $name);
        $active++;
        echo "active   " . $name . "\n";
        usleep(900000);
        continue;
    }

    $error = (string)($result['error'] ?? '');

    /* The upstream already holds this name: that is the one case we reject by itself. */
    if (preg_match('/already (registered|exists|taken|in use)|exists already|duplicate/i', $error)
        || stripos($error, '该域名已') !== false || stripos($error, '已被注册') !== false
        || stripos($error, '已存在') !== false || stripos($error, '已占用') !== false) {
        db_query("UPDATE domains SET status = 'rejected', admin_note = ?, decided_at = NOW(), decided_by = ?, updated_at = NOW() WHERE id = ?",
            ['该域名已注册', 'batch-approve', $id]);
        log_action('pending_rejected', 'domain', $id, $name . ': ' . mb_substr($error, 0, 120));
        domain_reject_delete($id, 'batch-approve');
        $rejected++;
        echo "rejected " . $name . '  (' . mb_substr($error, 0, 70) . ")\n";
        usleep(900000);
        continue;
    }

    if (stripos($error, 'rate limit') !== false) {
        echo "STOP at id " . $id . " (rate limit) - resume with --limit=0 later\n";
        break;
    }

    $left++;
    echo "pending  " . $name . '  (' . mb_substr($error, 0, 80) . ")\n";
    usleep(600000);
}

echo "done: active=" . $active . " rejected=" . $rejected . " still_pending=" . $left . "\n";
