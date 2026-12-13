<?php
declare(strict_types=1);

/**
 * freedns.my - invite rewards.
 *
 * A personal invite code is credited to the inviter as soon as the invited account has at least one
 * active name with a real, reachable website behind it. One reward per invited account; the table's
 * unique key makes that idempotent even when the cron and a manual check overlap.
 */

function invite_reward_table_ready(): bool
{
    if (isset($GLOBALS['FD_INVITE_REWARD_TABLE'])) {
        return (bool)$GLOBALS['FD_INVITE_REWARD_TABLE'];
    }
    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'invite_rewards'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_INVITE_REWARD_TABLE'] = $ready;

    return $ready;
}

function invite_reward_stars(): int
{
    return max(1, min(1000, (int)setting('invite_reward_stars', '1')));
}

function invite_public_ip(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
}

/** Does the name resolve to a public address and answer HTTP(S) at all? */
function invite_real_website(string $name): bool
{
    $name = strtolower(trim($name));
    if ($name === '' || !str_contains($name, '.')) {
        return false;
    }

    $ips = [];
    if (function_exists('dns_get_record')) {
        $records = @dns_get_record($name, DNS_A | DNS_AAAA | DNS_CNAME);
        foreach (is_array($records) ? $records : [] as $record) {
            $type = strtoupper((string)($record['type'] ?? ''));
            if ($type === 'A' || $type === 'AAAA') {
                $ips[] = (string)($record['ip'] ?? $record['ipv6'] ?? '');
            } elseif ($type === 'CNAME') {
                $target = strtolower(trim((string)($record['target'] ?? '')));
                if ($target !== '') {
                    $v4 = @gethostbynamel($target);
                    foreach (is_array($v4) ? $v4 : [] as $ip) {
                        $ips[] = (string)$ip;
                    }
                    if (function_exists('dns_get_record')) {
                        foreach ((array)@dns_get_record($target, DNS_AAAA) as $r) {
                            $ips[] = (string)($r['ipv6'] ?? '');
                        }
                    }
                }
            }
        }
    }
    if ($ips === []) {
        $v4 = @gethostbynamel($name);
        foreach (is_array($v4) ? $v4 : [] as $ip) {
            $ips[] = (string)$ip;
        }
    }
    $ips = array_values(array_unique(array_filter($ips, static fn($ip): bool => invite_public_ip((string)$ip))));
    if ($ips === []) {
        return false;
    }

    if (!function_exists('curl_init')) {
        return false;
    }
    foreach (['https', 'http'] as $scheme) {
        $handle = curl_init($scheme . '://' . $name . '/');
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOBODY         => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 4,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_USERAGENT      => 'freedns.my invite check',
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        ]);
        $ok = curl_exec($handle);
        $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($ok !== false && $status > 0 && $status < 500) {
            return true;
        }
    }

    return false;
}

/** The first active name of this user that has web records and a reachable site. */
function invite_qualifying_domain(array $user): ?array
{
    $email = trim((string)($user['email'] ?? ''));
    if ($email === '') {
        return null;
    }
    $domains = db_all(
        "SELECT d.* FROM domains d
          WHERE LOWER(d.registrant_email) = LOWER(?) AND d.status = 'active'
          ORDER BY d.id ASC LIMIT 20",
        [$email]
    );
    foreach ($domains as $domain) {
        $hasWebRecord = (int)db_value(
            "SELECT COUNT(*) FROM records WHERE domain_id = ?
              AND UPPER(type) IN ('A','AAAA','CNAME')",
            [(int)$domain['id']],
            0
        );
        if ($hasWebRecord < 1) {
            continue;
        }
        if (invite_real_website((string)$domain['name'])) {
            return $domain;
        }
    }

    return null;
}

/**
 * Credits every pending invite whose invited account now has a real site.
 *
 * @return array{ok:bool,checked:int,rewarded:int,skipped:int,failed:int,messages:string[]}
 */
function invite_reward_sweep(int $limit = 100): array
{
    $out = ['ok' => true, 'checked' => 0, 'rewarded' => 0, 'skipped' => 0, 'failed' => 0, 'messages' => []];
    if (!invite_reward_table_ready()) {
        $out['ok'] = false;
        $out['messages'][] = 'invite_rewards table missing';

        return $out;
    }

    $people = db_all(
        "SELECT u.* FROM users u
           LEFT JOIN invite_rewards r ON r.invited_user_id = u.id
          WHERE u.referred_by IS NOT NULL AND u.referred_by <> ''
            AND u.status = 'active' AND r.id IS NULL
          ORDER BY u.id ASC LIMIT " . max(1, min(500, $limit))
    );
    foreach ($people as $invited) {
        $out['checked']++;
        $referrer = db_one('SELECT * FROM users WHERE invite_code = ? AND status = ? LIMIT 1',
            [(string)$invited['referred_by'], 'active']);
        if ($referrer === null || (int)$referrer['id'] === (int)$invited['id']) {
            $out['skipped']++;
            continue;
        }
        $domain = invite_qualifying_domain($invited);
        if ($domain === null) {
            $out['skipped']++;
            continue;
        }

        $pdo = db();
        try {
            $pdo->beginTransaction();
            $insert = db_query(
                'INSERT INTO invite_rewards (invited_user_id, referrer_user_id, domain_id, stars, created_at)
                 VALUES (?, ?, ?, ?, NOW())',
                [(int)$invited['id'], (int)$referrer['id'], (int)$domain['id'], invite_reward_stars()]
            );
            if ($insert->rowCount() < 1) {
                $pdo->rollBack();
                $out['skipped']++;
                continue;
            }
            $credit = stars_change((int)$referrer['id'], invite_reward_stars(), 'invite_reward', 'user',
                (int)$invited['id'], 'invite reward for ' . (string)$invited['username'] . ' / ' . (string)$domain['name']);
            if (empty($credit['ok'])) {
                throw new RuntimeException('could not credit referrer');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // A duplicate unique key means another worker already rewarded it.
            $out['skipped']++;
            continue;
        }
        $out['rewarded']++;
        log_action('invite_reward', 'user', (int)$referrer['id'],
            '+' . invite_reward_stars() . ' STAR for inviting ' . (string)$invited['username']
            . ' (' . (string)$domain['name'] . ')');
    }

    return $out;
}
