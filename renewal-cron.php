<?php
declare(strict_types=1);

/**
 * freedns.my - the renewal cycle, meant for cron.
 *
 * Add it next to the other scheduled tasks (back office -> Cron key):
 *   curl -s "https://freedns.my/renewal-cron.php?key=<the cron key>&limit=200"
 *
 * One run:
 *   - mails the 30/7/1-day warnings that are due (each stage once per name);
 *   - suspends names whose expiry has passed and removes their records from the DNS provider;
 *   - deletes names that also left the grace period, so the label returns to the pool.
 *
 * Nothing is printed for names that are fine; the answer is plain text with one line per action plus a
 * summary, exactly like alert-cron.php.
 */

require __DIR__ . '/inc/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

$key      = trim((string)($_GET['key'] ?? $_REQUEST['key'] ?? ''));
$expected = trim((string)setting('cf_cron_key', ''));

if ($expected === '') {
    http_response_code(503);
    echo "no cron key is set; add one in the back office first\n";
    exit;
}
if ($key === '' || !hash_equals($expected, $key)) {
    http_response_code(403);
    echo "forbidden\n";
    exit;
}

$limit = max(1, min(1000, (int)($_GET['limit'] ?? 200)));

if (!renewal_enabled()) {
    http_response_code(503);
    echo "renewals are switched off or the domains table lacks the expiry columns\n";
    exit;
}

$started = microtime(true);
$stats   = renewal_process($limit);
$took    = (int)round((microtime(true) - $started) * 1000);

echo 'renewal run: checked=' . $stats['checked']
    . ' notices=' . $stats['notices']
    . ' suspended=' . $stats['suspended']
    . ' deleted=' . $stats['deleted']
    . ' ms=' . $took . "\n";

foreach ($stats['errors'] as $error) {
    echo 'error: ' . $error . "\n";
}

echo "done\n";
