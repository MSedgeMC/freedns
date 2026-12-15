<?php
declare(strict_types=1);

/**
 * freedns.my - tell the holders whose names could not be published what happened.
 *
 *   php tools-mail-publish-failures.php --dry-run
 *   php tools-mail-publish-failures.php --send
 *
 * One message per e-mail address (a holder may have several affected names), English, sent through the
 * four-mailbox rotation. Only names the provider refused are included, and each holder is marked as
 * notified afterwards, so running the tool again only reaches the newcomers.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$send = in_array('--send', $argv ?? [], true);
$dry  = !$send;

/* Only names the provider refused: a name that was registered fine but carries no records is not a
 * failure - the holder simply has not configured any yet. AND only the ones not mailed before, so the
 * tool can be run again after a new batch and it will not repeat itself. */
$rows = db_all(
    "SELECT id, name, registrant_email, admin_note
       FROM domains
      WHERE status = 'rejected'
        AND admin_note LIKE 'publish failed:%'
        AND admin_note NOT LIKE '%notified%'
      ORDER BY registrant_email ASC, name ASC"
);

$byEmail = [];
foreach ($rows as $r) {
    $mail = strtolower(trim((string)$r['registrant_email']));
    if ($mail === '' || !valid_email_addr($mail)) {
        continue;
    }
    $byEmail[$mail][] = $r;
}

$site = rtrim((string)setting('site_url', 'https://freedns.my'), '/');
printf("%d name(s) across %d address(es)%s\n", count($rows), count($byEmail), $dry ? ' (dry run)' : '');

$sent = 0;
$failed = 0;

foreach ($byEmail as $mail => $names) {
    $list = implode("\n", array_map(static fn(array $r): string => '    ' . $r['name'], $names));
    $one  = $names[0];

    $subject = 'freedns.my: your name could not be registered';
    $body = "Hello,\n\n"
        . "Thank you for requesting " . (count($names) > 1 ? "these names" : "this name") . " at freedns.my:\n\n"
        . $list . "\n\n"
        . "Unfortunately the registry cannot put " . (count($names) > 1 ? "them" : "it") . " into service. Our\n"
        . "domain provider rejects the request, and a name that cannot be published would never resolve, so\n"
        . "it is better to refuse it than to leave you waiting for something that will not work.\n\n"
        . "The usual reasons:\n"
        . "  * the name already exists at the provider (it may have been issued before and not yet released)\n"
        . "  * the provider reserves that prefix - \"ai\", \"google\" and a few others are not handed out\n\n"
        . "Nothing is charged and nothing else on your account changes. You can request a different name\n"
        . "right away, and please pick something distinctive rather than a very short generic word:\n"
        . "    " . $site . "/request.php\n\n"
        . "If you think this is a mistake, reply to this message with the name you wanted and we will look\n"
        . "at it by hand.\n\n"
        . "-- \n" . (string)setting('site_title', 'freedns.my') . "\n";

    if ($dry) {
        echo "  would mail " . $mail . " about " . count($names) . " name(s)\n";
        continue;
    }

    $ok  = send_mail($mail, $subject, $body, 'management');
    $err = (string)($GLOBALS['FD_MAIL_ERROR'] ?? '');
    if ($ok) {
        $sent++;
        /* Mark every name of this holder as notified so a later run does not write to them again. */
        foreach ($names as $one) {
            db_query('UPDATE domains SET admin_note = CONCAT(admin_note, ?) WHERE id = ?', [' · notified', (int)$one['id']]);
        }
        echo "  sent  " . $mail . " (" . count($names) . " name(s), slot " . ((int)(mail_settings()['slot'] ?? 0) + 1) . ")\n";
    } else {
        $failed++;
        echo "  FAIL  " . $mail . ": " . mb_substr($err, 0, 120) . "\n";
    }
    usleep(1400000);
}

echo "done: sent=" . $sent . " failed=" . $failed . "\n";
if ($sent > 0) {
    log_action('publish_failure_mail', 'mail', null, $sent . ' sent, ' . $failed . ' failed');
}
