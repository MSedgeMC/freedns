<?php
declare(strict_types=1);

/**
 * freedns.my - password changes that need the registered mailbox.
 *
 * A signed-in holder who already has a password must confirm the change from the registration
 * address. Accounts that have never had a local password (GitHub/NodeLoc only) can set one directly.
 */

function password_change_table_ready(): bool
{
    if (isset($GLOBALS['FD_PASSWORD_CHANGES'])) {
        return (bool)$GLOBALS['FD_PASSWORD_CHANGES'];
    }
    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'password_changes'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_PASSWORD_CHANGES'] = $ready;

    return $ready;
}

function password_change_normalize_token(string $token): string
{
    return trim($token);
}

function password_change_lookup(string $token): ?array
{
    $token = password_change_normalize_token($token);
    if ($token === '' || !password_change_table_ready()) {
        return null;
    }
    $row = db_one('SELECT * FROM password_changes WHERE token_hash = ? LIMIT 1', [hash('sha256', $token)]);
    if ($row === null) {
        return null;
    }
    try {
        if ((int)db_value('SELECT (? <= NOW())', [(string)$row['expires_at']], 0) === 1) {
            db_query('DELETE FROM password_changes WHERE id = ?', [(int)$row['id']]);
            return null;
        }
    } catch (Throwable $e) {
        return null;
    }

    return $row;
}

/**
 * Start a password change: verify the current password, keep only a hash of the proposed new password
 * and mail a confirmation link to the registered address.
 *
 * @return array{ok:bool,error:string}
 */
function password_change_request(array $user, string $current, string $new, string $confirm): array
{
    if (!password_change_table_ready()) {
        return ['ok' => false, 'error' => 'schema'];
    }
    if (!user_has_password($user)) {
        return ['ok' => false, 'error' => 'no_password'];
    }
    if (!password_verify($current, (string)$user['password_hash'])) {
        return ['ok' => false, 'error' => 'current'];
    }
    if ($new !== $confirm) {
        return ['ok' => false, 'error' => 'mismatch'];
    }
    $problem = password_problem($new, (string)$user['username'], (string)$user['email']);
    if ($problem !== '') {
        return ['ok' => false, 'error' => $problem];
    }
    if (password_verify($new, (string)$user['password_hash'])) {
        return ['ok' => false, 'error' => 'same'];
    }

    $token = bin2hex(random_bytes(32));
    $hash  = hash('sha256', $token);
    try {
        db_query('DELETE FROM password_changes WHERE user_id = ?', [(int)$user['id']]);
        db_query(
            'INSERT INTO password_changes (user_id, token_hash, password_hash, expires_at, created_at)
             VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE), NOW())',
            [(int)$user['id'], $hash, password_hash($new, PASSWORD_DEFAULT)]
        );
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'save'];
    }

    $zh = trim((string)($user['language'] ?? '')) === 'zh';
    $site = (string)setting('site_title', 'freedns.my');
    $link = url('account/password.php?token=' . rawurlencode($token));
    $subject = $zh ? $site . '：确认修改密码' : $site . ': confirm password change';
    $body = $zh
        ? "你好 " . (string)$user['username'] . "，\n\n"
            . "有人请求修改这个账号的密码。如果这是你本人操作，请打开下面的链接确认：\n\n"
            . $link . "\n\n"
            . "链接 30 分钟内有效，只能使用一次。\n\n"
            . "如果不是你本人操作，请忽略这封邮件，密码不会改变。\n\n" . $site
        : "Hello " . (string)$user['username'] . ",\n\n"
            . "Someone requested a password change for this account. If that was you, open this link to confirm:\n\n"
            . $link . "\n\n"
            . "The link is valid for 30 minutes and can be used once.\n\n"
            . "If this was not you, ignore this mail; the password stays unchanged.\n\n" . $site;
    $sent = send_mail((string)$user['email'], $subject, $body);
    if (!$sent) {
        db_query('DELETE FROM password_changes WHERE user_id = ? AND token_hash = ?', [(int)$user['id'], $hash]);
        return ['ok' => false, 'error' => 'mail'];
    }
    log_action('password_change_requested', 'user', (int)$user['id'], (string)$user['username']);

    return ['ok' => true, 'error' => ''];
}

/** Apply a confirmed token. The caller may be signed in or arriving from the mail link. */
function password_change_confirm(string $token): array
{
    $row = password_change_lookup($token);
    if ($row === null) {
        return ['ok' => false, 'error' => 'invalid'];
    }
    $user = db_one('SELECT * FROM users WHERE id = ? LIMIT 1', [(int)$row['user_id']]);
    if ($user === null || (string)$user['status'] === 'suspended') {
        return ['ok' => false, 'error' => 'user'];
    }
    try {
        db_query('UPDATE users SET password_hash = ?, has_password = 1 WHERE id = ?',
            [(string)$row['password_hash'], (int)$user['id']]);
        db_query('DELETE FROM password_changes WHERE id = ?', [(int)$row['id']]);
        try {
            db_query('UPDATE users SET reset_token = NULL, reset_expires = NULL WHERE id = ?', [(int)$user['id']]);
        } catch (Throwable $e) {
            // older schema: keep going
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'save'];
    }
    unset($GLOBALS['FD_CURRENT_USER']);
    log_action('user_password_changed', 'user', (int)$user['id'],
        (string)$user['username'] . ' (e-mail confirmed)');

    return ['ok' => true, 'error' => '', 'user' => $user];
}

/** First password on a GitHub/NodeLoc-only account: no e-mail confirmation needed. */
function password_set_direct(array $user, string $new, string $confirm): array
{
    if (user_has_password($user)) {
        return ['ok' => false, 'error' => 'has_password'];
    }
    if ($new !== $confirm) {
        return ['ok' => false, 'error' => 'mismatch'];
    }
    $problem = password_problem($new, (string)$user['username'], (string)$user['email']);
    if ($problem !== '') {
        return ['ok' => false, 'error' => $problem];
    }
    try {
        db_query('UPDATE users SET password_hash = ?, has_password = 1 WHERE id = ?',
            [password_hash($new, PASSWORD_DEFAULT), (int)$user['id']]);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'save'];
    }
    unset($GLOBALS['FD_CURRENT_USER']);
    log_action('user_password_set', 'user', (int)$user['id'], (string)$user['username']);

    return ['ok' => true, 'error' => ''];
}
