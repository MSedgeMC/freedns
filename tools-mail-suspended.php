<?php
declare(strict_types=1);

/**
 * freedns.my - a bilingual service-update note to the accounts that are currently suspended.
 *
 *   php tools-mail-suspended.php --dry-run
 *   php tools-mail-suspended.php --send
 *   php tools-mail-suspended.php --send --limit=10
 *
 * One message per account, sent through the noreply rotation (mail.php walks the mailboxes), with a small
 * pause between messages so a provider throttles one mailbox instead of all of them at once.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$send  = in_array('--send', $argv ?? [], true);
$dry   = in_array('--dry-run', $argv ?? [], true) || !$send;
$limit = 0;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = (int)substr($arg, 8);
    }
}

$sql = "SELECT id, username, email, status FROM users WHERE status = 'suspended' AND email <> '' ORDER BY id ASC";
if ($limit > 0) {
    $sql .= ' LIMIT ' . $limit;
}
$rows = db_all($sql);

echo count($rows) . " suspended account(s)" . ($dry ? ' (dry run)' : '') . "\n";

$home = url('home.php');
if (!str_ends_with($home, '.php') || str_contains($home, 'home.php')) {
    $home = rtrim((string)setting('site_url', 'https://freedns.my'), '/') . '/';
}
$site = rtrim((string)setting('site_url', ''), '/');
if ($site === '') {
    $site = 'https://freedns.my';
}

$subject = 'FreeDns 服务更新 / A FreeDns service update';

$body = <<<TXT
FreeDns 服务更新

你好，

FreeDns 最近做了一些更新：域名注册现在提交后立即生效（不再需要等待审核），
控制台也增加了记录编辑、动态解析、API 密钥等功能。

如果你愿意回来继续使用，欢迎访问主站：
  {$site}

你的账号目前处于暂停状态。需要恢复的话，直接回复这封邮件即可，我们会为你处理。

—— FreeDns

----------------------------------------------------------------------

A FreeDns service update

Hello,

FreeDns has changed a few things: a name now goes live the moment it is registered (there is no
review queue any more), and the console has gained record editing, dynamic DNS and API tokens.

If you would like to come back, the site is here:
  {$site}

Your account is currently suspended. Reply to this message and we will restore it for you.

-- FreeDns
TXT;

$sent = 0;
$failed = 0;
$skipped = 0;

foreach ($rows as $u) {
    $to = trim((string)$u['email']);
    if (!valid_email_addr($to)) {
        echo "  skip " . $u['username'] . " (bad address)\n";
        $skipped++;
        continue;
    }
    if ($dry) {
        echo "  would mail " . $u['username'] . " <" . $to . ">\n";
        continue;
    }
    $ok  = send_mail($to, $subject, $body, 'management');
    $err = (string)($GLOBALS['FD_MAIL_ERROR'] ?? '');
    $slot = (int)(mail_settings()['slot'] ?? 0) + 1;
    if ($ok) {
        $sent++;
        echo "  sent  " . $u['username'] . " <" . $to . ">  (slot " . $slot . ")\n";
    } else {
        $failed++;
        echo "  FAIL  " . $u['username'] . " <" . $to . ">: " . mb_substr($err, 0, 120) . "\n";
    }
    usleep(1200000);   // one message per 1.2s keeps the mailboxes comfortably inside their limits
}

echo "done: sent=" . $sent . " failed=" . $failed . " skipped=" . $skipped . "\n";
if ($sent > 0) {
    log_action('service_update_mail', 'mail', null, $sent . ' sent, ' . $failed . ' failed');
}
