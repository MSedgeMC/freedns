<?php
declare(strict_types=1);

/**
 * freedns.my - fill a fresh install with demo data.
 *
 * What it makes
 *   accounts  demo01@example.invalid ... with a random password, status active, no e-mail sent
 *   names     demo-001.<zone>, demo-002.<zone>, ... status active, decided by "seed"
 *   records   one CNAME to example.org (RFC 2606: never resolves) plus one A to 192.0.2.x
 *             (TEST-NET-1, reserved for documentation: it can never reach anybody)
 *
 * What it never does
 *   - no network access at all: nothing is published to Cloudflare / Spaceship / ANYNS / DNSHE
 *   - no e-mail is sent, so no verification link is needed
 *   - nothing outside the one suffix you pass with --zone
 *
 * Everything it creates is tagged, so --clean removes exactly what it made:
 *   domains.admin_note  = 'SEED-DEMO'
 *   users.email         ends with '@example.invalid'
 *
 * Usage
 *   sudo -u www /www/server/php/81/bin/php tools-seed-demo.php --zone=pvf.cc --count=20
 *   sudo -u www /www/server/php/81/bin/php tools-seed-demo.php --zone=pvf.cc --count=20 --apply
 *   sudo -u www /www/server/php/81/bin/php tools-seed-demo.php --clean --apply
 *
 * Without --apply it only reports what it would do.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/inc/bootstrap.php';

$apply = in_array('--apply', $argv, true);
$clean = in_array('--clean', $argv, true);
$zone  = '';
$count = 20;
$prefix = 'demo';

foreach ($argv as $arg) {
    if (str_starts_with($arg, '--zone='))   { $zone   = strtolower(trim(substr($arg, 7))); }
    if (str_starts_with($arg, '--count='))  { $count  = max(1, min(500, (int)substr($arg, 8))); }
    if (str_starts_with($arg, '--prefix=')) { $prefix = preg_replace('/[^a-z0-9-]/', '', strtolower(substr($arg, 9))); }
    if (str_starts_with($arg, '--confirm=')) { /* accepted, ignored */ }
}
if ($prefix === '') { $prefix = 'demo'; }

function say(string $label, string $value = ''): void
{
    printf("%-30s %s\n", $label, $value);
}

echo "=== freedns.my / demo data seeder ===\n\n";

/* ------------------------------------------------------------------ clean up */
if ($clean) {
    $domains = db_all("SELECT id, name FROM domains WHERE admin_note = 'SEED-DEMO'");
    $users   = db_all("SELECT id, username, email FROM users WHERE email LIKE '%@example.invalid'");
    say('demo domains found', (string)count($domains));
    say('demo accounts found', (string)count($users));

    if (!$apply) {
        echo "\nDry run. Add --apply to delete them.\n";
        exit(0);
    }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach ($domains as $d) {
            db_query('DELETE FROM records WHERE domain_id = ?', [(int)$d['id']]);
            db_query('DELETE FROM domains WHERE id = ?', [(int)$d['id']]);
            say('deleted name', (string)$d['name']);
        }
        foreach ($users as $u) {
            db_query('DELETE FROM users WHERE id = ?', [(int)$u['id']]);
            say('deleted account', (string)$u['email']);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, "Failed, nothing was deleted: " . $e->getMessage() . "\n");
        exit(2);
    }
    echo "\nDone.\n";
    exit(0);
}

/* ------------------------------------------------------------------ checks */
if ($zone === '') {
    fwrite(STDERR, "Pass --zone=<suffix>, for example --zone=pvf.cc\n");
    exit(1);
}
$zoneRow = db_one('SELECT id, name FROM zones WHERE name = ?', [$zone]);
if ($zoneRow === null) {
    fwrite(STDERR, "The suffix " . $zone . " does not exist in this registry.\n");
    exit(1);
}
say('suffix', $zone);
say('how many', (string)$count);
say('name prefix', $prefix . '-001.' . $zone);
say('mode', $apply ? 'APPLY (writes to the database)' : 'dry run (nothing is written)');

/* ------------------------------------------------------------------ plan */
$ipBase   = mt_rand(1, 254);
$plan     = [];
for ($i = 1; $i <= $count; $i++) {
    $label = sprintf('%s-%03d', $prefix, $i);
    $fqdn  = $label . '.' . $zone;
    $email = sprintf('demo%02d@example.invalid', $i);
    $plan[] = [
        'label' => $label,
        'fqdn'  => $fqdn,
        'email' => $email,
        'ip'    => '192.0.2.' . (($ipBase + $i - 1) % 254 + 1),
        'exists' => db_one('SELECT id FROM domains WHERE name = ? LIMIT 1', [$fqdn]) !== null,
        'has_user' => db_one('SELECT id FROM users WHERE email_lower = ? LIMIT 1', [$email]) !== null,
    ];
}

$skip = 0;
foreach ($plan as $p) {
    if ($p['exists']) { $skip++; }
}
say('already there (will skip)', (string)$skip);
say('will create', (string)($count - $skip));

echo "\nFirst three:\n";
foreach (array_slice($plan, 0, 3) as $p) {
    printf("  %-24s %-26s CNAME example.org + A %s%s\n",
        $p['fqdn'], $p['email'], $p['ip'], $p['exists'] ? '   (exists, skipped)' : '');
}

if (!$apply) {
    echo "\nDry run. Add --apply to write it.\n";
    exit(0);
}

/* ------------------------------------------------------------------ write */
$insertUser = db()->prepare(
    'INSERT INTO users (username, username_lower, email, email_lower, password_hash, has_password,
        status, language, created_at, created_ip)
     VALUES (?, ?, ?, ?, ?, 1, ?, ?, NOW(), ?)'
);
$insertDomain = db()->prepare(
    'INSERT INTO domains (name, label, zone, language, reserved, proxied, delegated,
        status, request_code, provider_owned, registrant_name, registrant_email,
        justification, admin_note, created_at, updated_at, decided_at, decided_by, created_ip)
     VALUES (?, ?, ?, ?, 0, 0, 0,
        ?, ?, 0, ?, ?,
        ?, ?, NOW(), NOW(), NOW(), ?, ?)'
);
$insertRecord = db()->prepare(
    'INSERT INTO records (domain_id, sub, type, value, ttl, position, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())'
);

$made = 0;
$madeUsers = 0;
$pdo = db();
$pdo->beginTransaction();
try {
    foreach ($plan as $p) {
        if ($p['exists']) {
            continue;
        }
        if (!$p['has_user']) {
            $password = bin2hex(random_bytes(6));
            $insertUser->execute([
                $p['label'], strtolower($p['label']), $p['email'], strtolower($p['email']),
                password_hash($password, PASSWORD_DEFAULT),
                'active', 'en', '127.0.0.1',
            ]);
            $madeUsers++;
        }
        $insertDomain->execute([
            $p['fqdn'], $p['label'], $zone, 'en',
            'active',
            'SEED-' . strtoupper(substr(sha1('seed|' . $p['fqdn']), 0, 10)),
            ucfirst($p['label']) . ' (demo)',
            $p['email'],
            'Demo data created by tools-seed-demo.php',
            'SEED-DEMO',
            'seed', '127.0.0.1',
        ]);
        $domainId = (int)$pdo->lastInsertId();
        $made++;

        $insertRecord->execute([$domainId, '', 'CNAME', 'example.org', 3600, 1]);
        $insertRecord->execute([$domainId, '', 'A', $p['ip'], 3600, 2]);
        $insertRecord->execute([$domainId, 'www', 'CNAME', $p['fqdn'], 3600, 3]);
    }
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Failed, nothing was written: " . $e->getMessage() . "\n");
    exit(2);
}

echo "\n";
say('domains created', (string)$made);
say('accounts created', (string)$madeUsers);
say('remove later with', 'tools-seed-demo.php --clean --apply');
echo "\nNothing was published and no mail was sent. Records point at example.org / 192.0.2.x,\n"
   . "which are reserved for documentation and can never reach a real server.\n";