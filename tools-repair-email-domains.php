<?php
declare(strict_types=1);

/**
 * freedns.my - repair names whose owner address was left behind by an old e-mail change.
 *
 * Accounts used to update only users.email, while names were looked up by domains.registrant_email.
 * This CLI reads the audit trail, finds addresses that no longer belong to any account, and moves only
 * unambiguous historical addresses back to the one account that used them. DRY-RUN by default.
 *
 *   php tools-repair-email-domains.php
 *   php tools-repair-email-domains.php --apply
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$apply = in_array('--apply', $argv ?? [], true);

/* Current account addresses. */
$users = [];
foreach (db_all('SELECT id, username, email FROM users') as $u) {
    $users[(int)$u['id']] = ['id' => (int)$u['id'], 'username' => (string)$u['username'],
        'email' => strtolower(trim((string)$u['email']))];
}
$currentEmails = [];
foreach ($users as $u) {
    $currentEmails[$u['email']] = true;
}

/* Every address seen in this account's email-change audit trail. */
$history = [];
foreach (db_all("SELECT target_id, detail FROM audit_log WHERE action = 'user_email_changed' AND target_id IS NOT NULL ORDER BY id ASC") as $row) {
    $detail = (string)$row['detail'];
    if (!preg_match('/^\s*(\S+@\S+?)\s*->\s*(\S+@\S+)/', $detail, $m)) {
        continue;
    }
    $uid = (int)$row['target_id'];
    if (!isset($users[$uid])) {
        continue;
    }
    foreach ([$m[1], $m[2]] as $email) {
        $email = strtolower(trim($email));
        if ($email !== $users[$uid]['email']) {
            $history[$uid][$email] = true;
        }
    }
}

/* Orphan owner addresses still sitting on domains. */
$orphans = db_all(
    'SELECT LOWER(d.registrant_email) AS email, COUNT(*) AS n
       FROM domains d
       LEFT JOIN users u ON LOWER(u.email_lower) = LOWER(d.registrant_email)
      WHERE u.id IS NULL
      GROUP BY LOWER(d.registrant_email)
      ORDER BY n DESC'
);

$plan = [];
$ambiguous = [];
$unresolved = [];
foreach ($orphans as $row) {
    $email = strtolower((string)$row['email']);
    if ($email === '' || isset($currentEmails[$email])) {
        continue;
    }
    $candidates = [];
    foreach ($history as $uid => $emails) {
        if (isset($emails[$email])) {
            $candidates[] = $uid;
        }
    }
    if (count($candidates) === 1) {
        $plan[$candidates[0]][$email] = (int)$row['n'];
    } elseif (count($candidates) > 1) {
        $ambiguous[$email] = ['count' => (int)$row['n'], 'users' => $candidates];
    } else {
        $unresolved[$email] = (int)$row['n'];
    }
}

echo 'repair-email-domains ' . ($apply ? 'APPLY' : 'DRY-RUN') . "\n";
echo 'orphan addresses: ' . count($orphans) . "\n";
echo 'safe plans: ' . count($plan) . ' accounts, ' . array_sum(array_map('count', $plan)) . " addresses\n";
foreach ($plan as $uid => $emails) {
    $u = $users[$uid];
    echo "\n#{$uid} {$u['username']} <{$u['email']}>\n";
    foreach ($emails as $email => $n) {
        echo "  {$n} domain(s): {$email}\n";
    }
}
if ($ambiguous !== []) {
    echo "\nAMBIGUOUS (not changed):\n";
    foreach ($ambiguous as $email => $info) {
        echo "  {$info['count']} domain(s): {$email} -> user ids " . implode(',', $info['users']) . "\n";
    }
}
if ($unresolved !== []) {
    echo "\nNO HISTORY (not changed):\n";
    foreach ($unresolved as $email => $n) {
        echo "  {$n} domain(s): {$email}\n";
    }
}

$total = 0;
foreach ($plan as $emails) {
    $total += array_sum($emails);
}
if (!$apply || $total === 0) {
    echo "\n" . ($apply ? 'Nothing to apply.' : 'Dry run only; add --apply after reviewing this list.') . "\n";
    exit(0);
}

$pdo = db();
$moved = 0;
try {
    $pdo->beginTransaction();
    foreach ($plan as $uid => $emails) {
        $newEmail = $users[$uid]['email'];
        foreach ($emails as $oldEmail => $n) {
            $stmt = db_query(
                'UPDATE domains SET registrant_email = ?, updated_at = NOW()
                  WHERE LOWER(registrant_email) = ?',
                [$newEmail, $oldEmail]
            );
            $moved += (int)$stmt->rowCount();
        }
        db_query('UPDATE users SET email = ?, email_lower = ? WHERE id = ?', [$newEmail, $newEmail, $uid]);
    }
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'repair failed: ' . $e->getMessage() . "\n");
    exit(1);
}

foreach ($plan as $uid => $emails) {
    log_action('user_email_domains_repaired', 'user', $uid,
        'moved ' . array_sum($emails) . ' domain(s) from historical address(es) to ' . $users[$uid]['email']);
}
echo "Moved {$moved} domain(s).\n";
