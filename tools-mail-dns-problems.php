<?php
declare(strict_types=1);

/**
 * freedns.my - tell the holders whose names do not resolve yet that we are on it.
 *
 *   php tools-mail-dns-problems.php --dry-run
 *   php tools-mail-dns-problems.php --send [--limit=50]
 *
 * A name is listed when it is active but does not resolve from the public resolver, or when the provider
 * never gave it a sub-domain. One English message per address, listing every affected name, sent through the
 * noreply rotation. The audit log records the run, so a second run can be recognised.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$send  = in_array('--send', $argv ?? [], true);
$dry   = !$send;
$limit = 0;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--limit=')) {
        $limit = (int)substr($arg, 8);
    }
}

/* Which names do not resolve right now? The list is produced by check-dns.php, which writes one verdict per
 * line: "OK name", "NX name", "SERV name", "NONE name". */
$report = '/tmp/dnscheck-latest.txt';
$bad    = [];
if (is_readable($report)) {
    foreach (file($report, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $parts = preg_split('/\s+/', trim($line));
        if (count($parts) < 2) {
            continue;
        }
        if (in_array($parts[0], ['NX', 'SERV', 'NONE'], true)) {
            $bad[$parts[1]] = $parts[0];
        }
    }
}
if ($bad === []) {
    echo "no DNS report found (" . $report . ") - run check-dns.php first\n";
    exit(1);
}

$names = array_keys($bad);
$in    = implode(',', array_fill(0, count($names), '?'));
$rows  = db_all(
    "SELECT d.id, d.name, d.zone, d.registrant_email, d.provider_ref
       FROM domains d
      WHERE d.status = 'active' AND d.name IN (" . $in . ")
      ORDER BY d.registrant_email ASC, d.name ASC",
    $names
);

$byEmail = [];
foreach ($rows as $r) {
    $mail = strtolower(trim((string)$r['registrant_email']));
    if ($mail === '' || !valid_email_addr($mail)) {
        continue;
    }
    $byEmail[$mail][] = $r;
}
if ($limit > 0) {
    $byEmail = array_slice($byEmail, 0, $limit, true);
}

$site = rtrim((string)setting('site_url', 'https://freedns.my'), '/');
printf("%d name(s) not resolving, %d address(es)%s\n", count($rows), count($byEmail), $dry ? ' (dry run)' : '');

$sent = 0;
$failed = 0;

foreach ($byEmail as $mail => $items) {
    $list = implode("\n", array_map(static fn(array $r): string => '    ' . $r['name'], $items));

    $subject = 'freedns.my: we are fixing the DNS for your name';
    $body = "Hello,\n\n"
        . "You are receiving this because " . (count($items) > 1 ? "these names" : "this name") . " registered at\n"
        . "freedns.my " . (count($items) > 1 ? "are" : "is") . " not resolving right now:\n\n"
        . $list . "\n\n"
        . "This is our problem, not yours: when the name was registered the registry did not finish\n"
        . "publishing it at the domain provider, so there is no answer for it yet. Nothing about your\n"
        . "account is wrong and nothing has been charged.\n\n"
        . "We are working through the affected names now and they will start resolving without any action\n"
        . "from you. A second message will follow once " . (count($items) > 1 ? "they are" : "it is") . " live.\n\n"
        . "You can watch the name's page in the console:\n"
        . "    " . $site . "/account/index.php\n\n"
        . "If you would rather use a different name, you are welcome to register another one here (the\n"
        . "affected name does not count against your allowance while it is broken):\n"
        . "    " . $site . "/request.php\n\n"
        . "Sorry for the wait, and thank you for the report that made us look.\n\n"
        . "-- \n" . (string)setting('site_title', 'freedns.my') . "\n";

    if ($dry) {
        echo "  would mail " . $mail . " about " . count($items) . " name(s)\n";
        continue;
    }

    $ok  = send_mail($mail, $subject, $body, 'management');
    $err = (string)($GLOBALS['FD_MAIL_ERROR'] ?? '');
    if ($ok) {
        $sent++;
        echo "  sent  " . $mail . " (" . count($items) . " name(s), slot " . ((int)(mail_settings()['slot'] ?? 0) + 1) . ")\n";
    } else {
        $failed++;
        echo "  FAIL  " . $mail . ": " . mb_substr($err, 0, 120) . "\n";
    }
    usleep(1400000);
}

echo "done: sent=" . $sent . " failed=" . $failed . "\n";
if ($sent > 0) {
    log_action('dns_problem_mail', 'mail', null, $sent . ' sent, ' . $failed . ' failed');
}
