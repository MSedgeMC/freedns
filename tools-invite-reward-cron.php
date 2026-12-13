<?php
declare(strict_types=1);

/**
 * freedns.my - cron entry point for invite rewards.
 * CLI only: php tools-invite-reward-cron.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/inc/bootstrap.php';

$result = invite_reward_sweep(100);
echo '[' . date('Y-m-d H:i:s') . '] '
    . 'checked=' . $result['checked']
    . ' rewarded=' . $result['rewarded']
    . ' skipped=' . $result['skipped']
    . "\n";
