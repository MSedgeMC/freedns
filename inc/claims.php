<?php
declare(strict_types=1);

/**
 * freedns.my - names held for an address that has no account yet.
 *
 * The order is: somebody asks on GitHub, an operator adds the names to that person's address in the back
 * office, and the names sit there as pending rows owned by that address. The moment the address opens an
 * account, every pending name of that address becomes active and is published - the holder sees them in
 * the console straight away, with no second step.
 *
 * They live in the ordinary "domains" table with status = 'pending' and registrant_email set, and with
 * decided_by filled in to mark them as pre-approved by an operator rather than a public request waiting.
 */

/** Adds names to an address. Returns ['added' => int, 'skipped' => [name => reason]]. */
function claim_add_names(string $email, string $rawNames, string $zoneHint = '', string $operator = ''): array
{
    $email = trim($email);
    $added = 0;
    $skipped = [];

    if (!valid_email_addr($email)) {
        return ['added' => 0, 'skipped' => ['(address)' => 'not a valid e-mail address']];
    }

    $zones = [];
    foreach (zone_list(true) as $z) {
        $zones[strtolower((string)$z['name'])] = (string)$z['name'];
    }

    foreach (preg_split('/[\r\n,;\s]+/', $rawNames) ?: [] as $line) {
        $line = strtolower(trim($line));
        if ($line === '') {
            continue;
        }
        if (str_starts_with($line, '*.')) {
            $line = substr($line, 2);
        }
        if ($line[0] === '.') {
            $line = substr($line, 1);
        }
        if (substr_count($line, '.') < 1) {
            $skipped[$line] = 'needs a suffix';
            continue;
        }
        $dot   = strpos($line, '.');
        $label = substr($line, 0, $dot);
        $zone  = substr($line, $dot + 1);
        if (!isset($zones[$zone])) {
            $skipped[$line] = 'suffix not open';
            continue;
        }
        $zone = $zones[$zone];
        if (!valid_label($label) || strlen($label) < 2 || strlen($label) > 63) {
            $skipped[$line] = 'bad label';
            continue;
        }
        if (in_array($label, reserved_labels(), true)) {
            $skipped[$line] = 'reserved name';
            continue;
        }
        if (db_one('SELECT id FROM domains WHERE name = ?', [$label . '.' . $zone]) !== null) {
            $skipped[$line] = 'already registered';
            continue;
        }

        $code = generate_request_code();
        db_query(
            "INSERT INTO domains (name, label, zone, language, reserved, proxied, status, request_code,
                registrant_email, created_ip, created_at, updated_at, decided_at, decided_by)
             VALUES (?, ?, ?, 'en', 0, 0, 'pending', ?, ?, 'claim', NOW(), NOW(), NOW(), ?)",
            [$label . '.' . $zone, $label, $zone, $code, $email, $operator === '' ? 'admin' : $operator]
        );
        log_action('claim_added', 'domain', (int)db()->lastInsertId(), $label . '.' . $zone . ' for ' . $email);
        $added++;
    }

    return ['added' => $added, 'skipped' => $skipped];
}

/** Pending names of an address that an operator set up in advance. */
function claim_pending_for(string $email): array
{
    if (!valid_email_addr($email)) {
        return [];
    }

    return db_all(
        "SELECT * FROM domains
          WHERE status = 'pending' AND LOWER(registrant_email) = ? AND decided_by IS NOT NULL
          ORDER BY name ASC",
        [strtolower(trim($email))]
    );
}

/**
 * Called right after an account is created: turn that address's pending names into active ones and
 * publish them. Returns the number of names activated.
 */
function claim_activate_for_user(array $user): int
{
    $email = trim((string)($user['email'] ?? ''));
    if ($email === '') {
        return 0;
    }

    $rows = claim_pending_for($email);
    $done = 0;
    foreach ($rows as $row) {
        db_query(
            "UPDATE domains SET status = 'active', decided_at = NOW(), updated_at = NOW() WHERE id = ?",
            [(int)$row['id']]
        );
        log_action('claim_bound', 'domain', (int)$row['id'],
            (string)$row['name'] . ' bound to ' . $email . ' (account ' . (int)$user['id'] . ')');
        $done++;

        $fresh = db_one('SELECT * FROM domains WHERE id = ?', [(int)$row['id']]);
        if ($fresh !== null && function_exists('publish_domain')) {
            try {
                publish_domain((int)$row['id'], $fresh);
            } catch (Throwable $e) {
                log_action('claim_publish_failed', 'domain', (int)$row['id'], $e->getMessage());
            }
        }
    }

    return $done;
}