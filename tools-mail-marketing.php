<?php
declare(strict_types=1);

/**
 * freedns.my - the one-off product note.
 *
 *   php tools-mail-marketing.php --dry-run
 *   php tools-mail-marketing.php --send [--limit=20]
 *
 * Audience: every address that appears in the suspended list or in the e-mail blocklist, de-duplicated.
 * The message says nothing about account state - it is a product note, not a notice - and carries an easy
 * way to be left alone: replying "unsubscribe" gets the address added to the blocklist by hand.
 *
 * Rotation: send_mail() walks the four mailboxes; the loop keeps 1.4s between messages.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$send  = in_array('--send', $argv ?? [], true);
$skip  = 0;
$dry   = !$send;
$limit = 0;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--skip=')) {
        $skip = max(0, (int)substr($arg, 7));
    }
    if (str_starts_with($arg, '--limit=')) {
        $limit = (int)substr($arg, 8);
    }
}

/* ---------------------------------------------------------------- audience */

$targets = [];

foreach (db_all("SELECT id, username, email, status FROM users WHERE status = 'suspended'") as $u) {
    $mail = strtolower(trim((string)$u['email']));
    if ($mail !== '' && valid_email_addr($mail)) {
        $targets[$mail] = ['mail' => $mail, 'name' => (string)$u['username'], 'source' => 'suspended'];
    }
}

foreach (db_all("SELECT value FROM blocklist WHERE kind = 'email' AND active = 1") as $b) {
    $mail = strtolower(trim((string)$b['value']));
    if ($mail !== '' && valid_email_addr($mail) && !isset($targets[$mail])) {
        $targets[$mail] = ['mail' => $mail, 'name' => '', 'source' => 'blocklist'];
    }
}

if ($skip > 0) {
    $targets = array_slice($targets, $skip, null, true);
}
if ($limit > 0) {
    $targets = array_slice($targets, 0, $limit, true);
}

printf("%d address(es)%s\n", count($targets), $dry ? ' (dry run)' : '');

/* ---------------------------------------------------------------- the mail */

$site  = rtrim((string)setting('site_url', 'https://freedns.my'), '/');
$title = (string)setting('site_title', 'freedns.my');

$subject = 'FreeDns 新功能速览 · A quick look at what FreeDns can do now';

$body = <<<TXT
FreeDns 更新速览

你好，

如果你在找免费、能长期使用、而且不塞广告的二级域名，FreeDns 现在提供了这些：

  · 注册即生效 —— 提交后立刻生效，不需要排队等审核，也就没有"等两周再来看"这回事
  · 一个账号管所有域名 —— 记录增删改、多后缀、到期提醒都在同一个控制台里
  · 支持常见记录 —— A / AAAA / CNAME / TXT / MX / NS，A 与 CNAME 可在控制台直接改
  · 可以自带域名服务器 —— 想用自己的 NS 也支持，填进去就委派过去
  · 免费、无广告、无付费墙

想试试的话：
  {$site}/request.php          申请一个域名
  {$site}/account/login.php    登录控制台

如果你暂时不需要，回复本邮件写 "unsubscribe" 即可，不会再来打扰。

—— FreeDns

----------------------------------------------------------------------

A quick look at what FreeDns can do now

Hello,

If you are after a free second-level name that keeps working - without ads, without an upsell - here is what
FreeDNS offers today:

  * Live in seconds - a name is published the moment it is registered, with no review queue to wait in
  * One console for every name - records, extra suffixes and reminders in one place
  * The usual record types - A, AAAA, CNAME, TXT, MX and NS, with A and CNAME editable in the console
  * Bring your own servers - point the name at your own name servers if you prefer
  * Free, no advertising, no paywall

Have a look:
  {$site}/request.php          request a name
  {$site}/account/login.php    sign in to the console

If this is not useful to you, reply with "unsubscribe" and you will not hear from us again.

-- FreeDns
TXT;

/* ---------------------------------------------------------------- send */

$sent = 0;
$failed = 0;

foreach ($targets as $mail => $info) {
    if ($dry) {
        echo "  would mail " . $mail . "  (" . $info['source'] . ")\n";
        continue;
    }
    $ok  = send_mail($mail, $subject, $body, 'management');
    $err = (string)($GLOBALS['FD_MAIL_ERROR'] ?? '');
    if ($ok) {
        $sent++;
        echo "  sent  " . $mail . "  (" . $info['source'] . ", slot "
            . ((int)(mail_settings()['slot'] ?? 0) + 1) . ")\n";
    } else {
        $failed++;
        echo "  FAIL  " . $mail . ': ' . mb_substr($err, 0, 110) . "\n";
    }
    usleep(1400000);
}

echo "done: sent=" . $sent . " failed=" . $failed . "\n";
if ($sent > 0) {
    log_action('marketing_mail', 'mail', null, $sent . ' sent, ' . $failed . ' failed');
}
