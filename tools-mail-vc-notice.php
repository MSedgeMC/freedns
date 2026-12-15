<?php
declare(strict_types=1);

/**
 * freedns.my - the one-off note about vc.ci DNS, to every account holder.
 *
 *   php tools-mail-vc-notice.php --dry-run
 *   php tools-mail-vc-notice.php --send [--limit=20] [--skip=N]
 *
 * Audience: every address in the users table, minus anything on the mail blacklist. A suspended account
 * still owns its address and still deserves to know why a suffix stopped resolving.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$send  = in_array('--send', $argv ?? [], true);
$dry   = !$send;
$skip  = 0;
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
foreach (db_all('SELECT username, email FROM users ORDER BY id') as $u) {
    $mail = strtolower(trim((string)$u['email']));
    if ($mail === '' || !valid_email_addr($mail)) {
        continue;
    }
    if (function_exists('mail_blacklisted') && mail_blacklisted($mail)) {
        continue;
    }
    $targets[$mail] = (string)$u['username'];
}

if ($skip > 0) {
    $targets = array_slice($targets, $skip, null, true);
}
if ($limit > 0) {
    $targets = array_slice($targets, 0, $limit, true);
}

printf("%d recipient(s)%s\n", count($targets), $dry ? ' (dry run)' : '');

/* ---------------------------------------------------------------- the mail */

$subject = 'vc.ci DNS has been moved back to DNSHE · vc.ci 解析已迁回 DNSHE';

$body = <<<TXT
Hello,

vc.ci resolves through DNSHE again, so names under that suffix work. If one of yours stopped recently,
that move is the reason; nothing else about your name changed.

We had asked AnyNS for a higher record allowance (a reseller plan) more than once, by ticket and by direct
message. We got no reply and the request appears to have been set aside, while other providers answered the
same kind of request and switched the service on. This is only to explain the outage - it is not an
accusation against AnyNS.

Sorry for the time your names under vc.ci did not resolve. Reply if anything still looks wrong.

-- FreeDNS
https://freedns.my

----------------------------------------------------------------------

你好，

vc.ci 的解析已迁回 DNSHE，该后缀下的域名恢复正常。若你名下的域名此前一度无法访问，原因即此，
域名本身没有其它改动。

我们曾通过工单与私信多次向 AnyNS 申请提高解析数量（reseller 方案），均未获回复，申请似被搁置；
同类申请在其它平台则得到回复并开通。此段只为说明故障原因，无意抹黑 AnyNS。

为此前的无法使用深表抱歉，如仍有异常请直接回复本邮件。

-- FreeDNS
https://freedns.my
TXT;

/* ---------------------------------------------------------------- send */

$sent = 0;
$failed = 0;

foreach ($targets as $mail => $name) {
    if ($dry) {
        echo "  would mail " . $mail . "\n";
        continue;
    }
    $ok  = send_mail($mail, $subject, $body, 'management');
    $err = (string)($GLOBALS['FD_MAIL_ERROR'] ?? '');
    if ($ok) {
        $sent++;
        echo "  sent  " . $mail . "\n";
    } else {
        $failed++;
        echo "  FAIL  " . $mail . ': ' . mb_substr($err, 0, 100) . "\n";
    }
    usleep(1400000);
}

echo "done: sent=" . $sent . " failed=" . $failed . "\n";
if ($sent > 0) {
    log_action('vc_notice_mail', 'mail', null, $sent . ' sent, ' . $failed . ' failed');
}
