<?php
declare(strict_types=1);

/**
 * freedns.my - welcome vouchers for newly verified accounts.
 *
 * Every new account receives a small bundle of permanent-domain vouchers after its e-mail is verified.
 * The bundle is announced by a single mail (the only time the plaintext codes exist) and expires after
 * the configured number of hours. Only rows with source='welcome' belong to this programme.
 */

function welcome_voucher_columns_ready(): bool
{
    if (isset($GLOBALS['FD_WELCOME_VOUCHER_COLUMNS'])) {
        return (bool)$GLOBALS['FD_WELCOME_VOUCHER_COLUMNS'];
    }
    $ready = false;
    try {
        $ready = db_one("SHOW COLUMNS FROM star_vouchers LIKE 'expires_at'") !== null
            && db_one("SHOW COLUMNS FROM star_vouchers LIKE 'source'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_WELCOME_VOUCHER_COLUMNS'] = $ready;

    return $ready;
}

function welcome_voucher_count(): int
{
    return max(1, min(100, (int)setting('welcome_voucher_count', '3')));
}

function welcome_voucher_hours(): int
{
    return max(1, min(720, (int)setting('welcome_voucher_hours', '24')));
}

/** @return array{usable:int,expired:int,expires_at:?string} */
function welcome_vouchers_state(array $user): array
{
    $out = ['usable' => 0, 'expired' => 0, 'expires_at' => null];
    if (!star_voucher_table_ready() || !welcome_voucher_columns_ready() || (int)($user['id'] ?? 0) <= 0) {
        return $out;
    }
    try {
        $out['usable'] = (int)db_value(
            "SELECT COUNT(*) FROM star_vouchers
              WHERE user_id = ? AND source = 'welcome' AND status = 'unused'
                AND (expires_at IS NULL OR expires_at > NOW())",
            [(int)$user['id']],
            0
        );
        $out['expired'] = (int)db_value(
            "SELECT COUNT(*) FROM star_vouchers
              WHERE user_id = ? AND source = 'welcome' AND status = 'unused'
                AND expires_at IS NOT NULL AND expires_at <= NOW()",
            [(int)$user['id']],
            0
        );
        $next = db_value(
            "SELECT MIN(expires_at) FROM star_vouchers
              WHERE user_id = ? AND source = 'welcome' AND status = 'unused'
                AND expires_at IS NOT NULL AND expires_at > NOW()",
            [(int)$user['id']],
            null
        );
        $out['expires_at'] = $next !== null && $next !== '' ? (string)$next : null;
    } catch (Throwable $e) {
        // keep zeroes
    }

    return $out;
}

function welcome_voucher_mail(array $user, array $codes, string $expiresAt): array
{
    $zh = (string)($user['language'] ?? '') === 'zh';
    $site = (string)setting('site_title', 'freedns.my');
    $subject = $zh
        ? $site . '：新用户永久域名券（' . welcome_voucher_hours() . ' 小时有效）'
        : $site . ': welcome permanent-domain vouchers (' . welcome_voucher_hours() . ' hours)';
    $lines = $zh
        ? [
            '你好 ' . (string)$user['username'] . '，',
            '',
            '感谢注册 ' . $site . '。你获得了 ' . count($codes) . ' 张新用户永久域名升级券。',
            '',
            '兑换码：',
            ...array_map(static fn($i, $code) => '  ' . ($i + 1) . '. ' . $code, array_keys($codes), $codes),
            '',
            '有效期至：' . $expiresAt . '（服务器时间，约 ' . welcome_voucher_hours() . ' 小时），过期作废。',
            '',
            '使用方式：登录控制台 → STAR 商城 → 「使用兑换券结账」，选择要升级的域名并填写兑换码。',
            '每张券只能用于一个域名，兑换码只显示这一次，请妥善保存。',
            '',
            rtrim(app_base_url(), '/') . '/account/shop.php',
            '',
            $site,
        ]
        : [
            'Hello ' . (string)$user['username'] . ',',
            '',
            'Thank you for registering at ' . $site . '. You received ' . count($codes) . ' welcome permanent-domain vouchers.',
            '',
            'Voucher codes:',
            ...array_map(static fn($i, $code) => '  ' . ($i + 1) . '. ' . $code, array_keys($codes), $codes),
            '',
            'Valid until: ' . $expiresAt . ' (server time, about ' . welcome_voucher_hours() . ' hours); unused codes expire.',
            '',
            'How to use: Console -> STAR shop -> "Use a voucher", choose the domain and enter one code.',
            'Each voucher upgrades one domain. The codes are shown only in this mail; keep it safe.',
            '',
            rtrim(app_base_url(), '/') . '/account/shop.php',
            '',
            $site,
        ];
    $sent = send_mail((string)$user['email'], $subject, implode("\n", $lines));

    return ['ok' => $sent, 'error' => $sent ? '' : (string)($GLOBALS['FD_MAIL_ERROR'] ?? 'mail failed')];
}

/**
 * Grants the welcome bundle once per account. Returns the plaintext codes so a caller can show them
 * immediately if it wants to; the normal caller relies on the mail.
 *
 * @return array{ok:bool,error:string,granted:int,codes:string[],email_sent:bool,email_error:string}
 */
function welcome_voucher_grant(array $user, bool $sendMail = true): array
{
    $out = ['ok' => false, 'error' => '', 'granted' => 0, 'codes' => [], 'email_sent' => false, 'email_error' => ''];
    if (!star_voucher_table_ready() || !welcome_voucher_columns_ready() || (int)($user['id'] ?? 0) <= 0) {
        $out['error'] = 'schema';
        return $out;
    }
    $existing = db_value("SELECT COUNT(*) FROM star_vouchers WHERE user_id = ? AND source = 'welcome'",
        [(int)$user['id']], 0);
    if ((int)$existing > 0) {
        $out['ok'] = true;
        $out['error'] = 'already';
        return $out;
    }

    $count = welcome_voucher_count();
    $expiresAt = (string)db_value('SELECT DATE_ADD(NOW(), INTERVAL ? HOUR)', [welcome_voucher_hours()], '');
    $pdo = db();
    try {
        $pdo->beginTransaction();
        for ($i = 0; $i < $count; $i++) {
            $code = 'FD-WX-' . strtoupper(bin2hex(random_bytes(4)));
            $hash = hash('sha256', $code);
            db_query(
                "INSERT INTO star_vouchers
                    (user_id, code_hash, kind, product_id, product_name, stars_paid, status,
                     email_sent, created_at, expires_at, source)
                 VALUES (?, ?, 'domain_permanent', NULL, ?, 0, 'unused', 0, NOW(), ?, 'welcome')",
                [(int)$user['id'], $hash, '新用户永久域名券', $expiresAt]
            );
            $out['codes'][] = $code;
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $out['error'] = 'insert: ' . $e->getMessage();
        return $out;
    }

    $out['granted'] = count($out['codes']);
    $mail = $sendMail
        ? welcome_voucher_mail($user, $out['codes'], $expiresAt)
        : ['ok' => false, 'error' => 'skipped'];
    $out['email_sent'] = (bool)$mail['ok'];
    $out['email_error'] = (string)$mail['error'];
    try {
        db_query(
            "UPDATE star_vouchers SET email_sent = ?, email_error = ?
              WHERE user_id = ? AND source = 'welcome' AND status = 'unused'",
            [$mail['ok'] ? 1 : 0, $mail['ok'] ? null : mb_substr((string)$mail['error'], 0, 255), (int)$user['id']]
        );
    } catch (Throwable $e) {
        // the vouchers themselves are more important than the delivery flag
    }
    log_action('welcome_vouchers_granted', 'user', (int)$user['id'],
        $out['granted'] . ' permanent-domain voucher(s), expires ' . $expiresAt
        . ', mail ' . ($mail['ok'] ? 'sent' : 'FAILED'));

    $out['ok'] = true;
    return $out;
}
