<?php
declare(strict_types=1);

/**
 * freedns.my - the endpoint the GitHub bot calls when it approves an invitation request.
 *
 * The bot runs in GitHub Actions: it reads the issue, checks the form, and only when everything is in
 * order does it call this endpoint. The call is signed with a shared secret (HMAC-SHA256 of the raw body
 * in X-Hub-Signature-256, the same scheme GitHub webhooks use), so the endpoint is useless to anybody who
 * does not hold the secret.
 *
 *   POST /api/invite-bot.php
 *   X-Hub-Signature-256: sha256=<hex>
 *   {"issue": 12, "handle": "someuser", "email": "someone@gmail.com", "purpose": "..."}
 *
 * Answer: {"ok":true,"issued":true,"masked":"FD-AB**-**CD"} - never the code itself, because a response
 * body can end up in a workflow log.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$reply = static function (int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $reply(405, ['ok' => false, 'error' => 'POST only']);
}

$secret = trim((string)setting('github_bot_secret', ''));
if ($secret === '' || strlen($secret) < 32) {
    $reply(503, ['ok' => false, 'error' => 'the bot endpoint is not configured']);
}

$raw = (string)file_get_contents('php://input');
$sig = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
$expected = 'sha256=' . hash_hmac('sha256', $raw, $secret);
if ($sig === '' || !hash_equals($expected, $sig)) {
    log_action('bot_rejected', 'mail', null, 'bad signature from ' . client_ip());
    $reply(401, ['ok' => false, 'error' => 'bad signature']);
}

$in = json_decode($raw, true);
if (!is_array($in)) {
    $reply(400, ['ok' => false, 'error' => 'body is not JSON']);
}

$issue   = (int)($in['issue'] ?? 0);
$handle  = trim((string)($in['handle'] ?? ''));
$email   = strtolower(trim((string)($in['email'] ?? '')));
$purpose = trim((string)($in['purpose'] ?? ''));

if ($issue <= 0 || $handle === '') {
    $reply(400, ['ok' => false, 'error' => 'issue and handle are required']);
}
if (!valid_email_addr($email)) {
    $reply(400, ['ok' => false, 'error' => 'the e-mail address is not valid']);
}
if (!function_exists('invite_create') || !invites_ready()) {
    $reply(503, ['ok' => false, 'error' => 'the invitation table is not available']);
}

/* One code per issue, and one per address per week: the bot may retry, the registry may not hand out two
   codes for the same request. The address lives in the note, which is also the operator's audit trail. */
$marker = 'issue #' . $issue;
if (db_one('SELECT id FROM invites WHERE note LIKE ? LIMIT 1', ['%' . $marker . '%']) !== null) {
    $reply(200, ['ok' => true, 'issued' => false, 'reason' => 'a code for this issue already exists']);
}
/* One code per address, ever. A second request for the same mailbox is answered with the old one rather
 * than creating a new invite that would never be needed. */
$recent = db_one('SELECT code, created_at FROM invites WHERE note LIKE ? ORDER BY id ASC LIMIT 1',
    ['%' . $email . '%']);
if ($recent !== null) {
    $reply(200, ['ok' => true, 'issued' => false, 'reason' => 'a code was already sent to this address']);
}

$note = $marker . ' · ' . $handle . ' · ' . $email . ' · ' . mb_substr($purpose, 0, 80);
$made = invite_create($note, 1, 1, 'github-bot');
$code = (string)($made[0] ?? '');
if ($code === '') {
    $reply(500, ['ok' => false, 'error' => 'the code could not be created']);
}

$site  = rtrim((string)setting('site_url', 'https://freedns.my'), '/');
$title = (string)setting('site_title', 'freedns.my');

$subject = 'Your invitation code for ' . $title;
$body = "Hello,\n\n"
    . "Your invitation request was approved. This code creates one account at " . $site . " and works once:\n\n"
    . "    " . $code . "\n\n"
    . "Create the account here (the code is asked for at the bottom of the form):\n"
    . "    " . $site . "/account/register.php\n\n"
    . "Use the same address you gave in the request, and keep the code to yourself: a code posted publicly\n"
    . "is withdrawn. The code does not expire on its own, but it is invalidated after the first use.\n\n"
    . "If you did not ask for this, ignore this message and the code stays unused.\n\n"
    . "-- \n" . $title . "\n";

$sent = send_mail($email, $subject, $body, 'management');
$fail = (string)($GLOBALS['FD_MAIL_ERROR'] ?? '');
if (!$sent) {
    db_query('UPDATE invites SET note = ? WHERE code = ?', [mb_substr($note, 0, 150) . ' · MAIL FAILED', $code]);
}
log_action('bot_invite', 'mail', null,
    'issue ' . $issue . ' ' . $handle . ' ' . $email . ($sent ? ' code sent' : ' mail failed: ' . $fail));

$masked = strlen($code) > 6
    ? substr($code, 0, 4) . str_repeat('*', max(0, strlen($code) - 8)) . substr($code, -4)
    : '****';

$reply(200, [
    'ok'     => true,
    'issued' => $sent,
    'masked' => $masked,
    'mail'   => $sent ? 'accepted' : 'failed',
    'error'  => $sent ? '' : mb_substr($fail, 0, 160),
]);
