<?php
declare(strict_types=1);

/**
 * freedns.my - cron entry point for the strict abuse robot.
 *
 * Hard ban: abuse scanner score "suspect", or an open abuse report.
 * Review only: bulk same-label registrations, vague application reason, NSFW wording in the reason.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/inc/bootstrap.php';

// The batch scan can take a while; never let two robots overlap.
$lockPath = sys_get_temp_dir() . '/freedns-abuse-robot.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo '[' . date('Y-m-d H:i:s') . "] previous run still active\n";
    exit;
}

$notify = !in_array('--no-mail', $argv ?? [], true);
$result = abuse_robot_run($notify);
echo '[' . date('Y-m-d H:i:s') . '] '
    . 'active_scanned=' . (int)($result['scan_batch']['checked'] ?? 0)
    . ' active_suspect=' . (int)($result['scan_batch']['suspect'] ?? 0)
    . ' scan_checked=' . (int)($result['scans']['checked'] ?? 0)
    . ' scan_banned=' . (int)($result['scans']['banned'] ?? 0)
    . ' report_checked=' . (int)($result['reports']['checked'] ?? 0)
    . ' report_banned=' . (int)($result['reports']['banned'] ?? 0)
    . ' orphan_domains_banned=' . ((int)($result['scans']['domains_banned'] ?? 0) + (int)($result['reports']['domains_banned'] ?? 0))
    . ' flags_bulk=' . (int)($result['flags']['bulk'] ?? 0)
    . ' flags_vague=' . (int)($result['flags']['vague'] ?? 0)
    . ' flags_nsfw=' . (int)($result['flags']['nsfw'] ?? 0)
    . "\n";
flock($lock, LOCK_UN);
fclose($lock);
