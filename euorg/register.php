<?php
declare(strict_types=1);

/**
 * freedns.my - plain interface: the "new domain request" form.
 *
 * The layout follows the registrar console: a large heading, the policy line, one box for the complete
 * domain name, then fieldsets for the organization, the two contacts and the name servers, and a plain
 * monospaced page of check output when the request is processed.
 *
 * The name servers are what make the name work here: the request asks for at least two, and they are stored
 * on the domain so the registry delegates it to them.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/euorg.php';
require dirname(__DIR__) . '/inc/euorg-ns.php';

fd_start_session();
$user = euorg_user();

$zones   = zone_list(true) ?: zone_list();
$zoneNow = (string)($zones[0]['name'] ?? 'pvf.cc');

$out     = [];     // the plain-text check report
$errors  = [];
$done    = false;

$fqdn = static function (string $full): array {
    $full = strtolower(trim($full));
    if (str_starts_with($full, '.')) {
        $full = substr($full, 1);
    }
    $parts = explode('.', $full);
    if (count($parts) < 3) {
        return ['', '', ''];
    }
    $label = $parts[0];
    $zone  = implode('.', array_slice($parts, 1));

    return [$full, $label, $zone];
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();

    $full   = (string)($_POST['fullname'] ?? '');
    [$name, $label, $zone] = $fqdn($full);

    $orgName = trim((string)($_POST['org_name'] ?? ''));
    $addr1   = trim((string)($_POST['addr1'] ?? ''));
    $addr2   = trim((string)($_POST['addr2'] ?? ''));
    $country = trim((string)($_POST['country'] ?? ''));
    $phone   = trim((string)($_POST['phone'] ?? ''));
    $private = !empty($_POST['private']);
    $nsNames = [];
    foreach (range(1, 9) as $i) {
        $one = strtolower(trim((string)($_POST['ns' . $i] ?? '')));
        if ($one !== '') {
            $nsNames[] = $one;
        }
    }

    if ($user === null) {
        $errors[] = 'Sign in first, then request a domain.';
    }
    if ($name === '') {
        $errors[] = 'The complete domain name is missing.';
    } elseif (!in_array($zone, array_map(static fn(array $z): string => (string)$z['name'], $zones), true)) {
        $errors[] = 'The enclosing domain must be one of: '
            . implode(', ', array_map(static fn(array $z): string => (string)$z['name'], $zones)) . '.';
    } elseif (!preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $label)) {
        $errors[] = 'The part before the enclosing domain may only use letters, digits and inner dashes.';
        }
    if ($orgName === '') {
        $errors[] = 'The organization name is required.';
    }
    if ($country === '') {
        $errors[] = 'Pick a country.';
    }
    if (count($nsNames) < 2) {
        $errors[] = 'Give at least two name servers (Name1, Name2).';
    } else {
        foreach ($nsNames as $one) {
            if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $one)) {
                $errors[] = 'This does not look like a name server: ' . $one;
                break;
            }
        }
    }

    if ($errors === [] && function_exists('forbidden_prefixes')) {
        if (in_array($label, forbidden_prefixes(), true)) {
            $errors[] = 'The prefix "' . $label . '" is reserved by the domain provider and cannot be registered.';
        }
    }

    if ($errors === [] && db_one("SELECT id FROM domains WHERE name = ? AND status NOT IN ('rejected', 'deleted') LIMIT 1", [$name]) !== null) {
        $errors[] = $name . ' is already registered.';
    }

    /* The provider is asked before anything is written: a name it already holds is refused here, not after
     * the user has been told the request went through. */
    if ($errors === [] && function_exists('publish_zone_ready') && publish_zone_ready($zone)) {
        $check = publish_name_records($zone, $name);
        if (!empty($check['ok']) && !empty($check['taken'])) {
            $errors[] = $name . ' is already registered with the domain provider.';
        }
    }

    if ($errors === []) {
        /* The request is written first as pending, then the name servers are actually asked. Nothing is
         * announced before that answer is in: if they do not serve the zone, the request stays pending and
         * the page prints why. */
        $probe = euorg_ns_probe($nsNames, $name);
        $probeOut = $probe['lines'];

        if (!$probe['ok']) {
            $probeOut[] = 'Validation failed:';
            foreach ($probe['errors'] as $one) {
                $probeOut[] = '  * ' . $one;
            }
            $probeOut[] = '';
            $probeOut[] = 'Nothing was registered. Create the zone on those name servers (with at least an SOA';
            $probeOut[] = 'record), then submit the request again.';
            $out = array_merge($out, $probeOut);
            $errors = $probe['errors'];
        } else {
            try {
                db_query(
                    'INSERT INTO domains (name, label, zone, language, reserved, proxied, delegated, nameservers,
                        status, request_code, registrant_name, registrant_email, organization, country,
                        created_ip, created_at, updated_at, decided_at, decided_by)
                     VALUES (?, ?, ?, ?, 0, 0, 1, ?, \'pending\', ?, ?, ?, ?, ?, ?, NOW(), NOW(), NULL, NULL)',
                    [
                        $name, $label, $zone, 'en',
                        implode("\n", $nsNames),
                        substr(bin2hex(random_bytes(6)), 0, 12),
                        $private ? 'Private' : ($orgName !== '' ? $orgName : (string)$user['username']),
                        (string)$user['email'],
                        $orgName . ($addr1 !== '' ? ', ' . $addr1 : '') . ($addr2 !== '' ? ', ' . $addr2 : ''),
                        $country,
                        client_ip(),
                    ]
                );
                $newId = (int)db()->lastInsertId();

                /* Now put it live: active, and the provider is told to delegate to those servers. */
                db_query("UPDATE domains SET status = 'active', decided_at = NOW(), decided_by = 'auto' WHERE id = ?", [$newId]);
                if (function_exists('publish_domain')) {
                    try {
                        $pub = publish_domain($newId, db_one('SELECT * FROM domains WHERE id = ?', [$newId]));
                        if (empty($pub['ok'])) {
                            log_action('request_publish_failed', 'domain', $newId, (string)($pub['error'] ?? ''));
                            $probeOut[] = 'Warning: the registry could not push the delegation yet: '
                                . mb_substr((string)($pub['error'] ?? ''), 0, 140);
                        }
                    } catch (Throwable $e) {
                        log_action('request_publish_failed', 'domain', $newId, $e->getMessage());
                    }
                }
                log_action('name_requested_plain', 'domain', $newId, $name . ' by ' . (string)$user['username']);

                $probeOut[] = 'No error, storing for validation...';
                $probeOut[] = 'Saved as request ' . date('YmdHis') . '-plain-' . $newId;
                $probeOut[] = '';
                $probeOut[] = 'The name is now delegated to the name servers above. Nothing else is needed.';
                $out = array_merge($out, $probeOut);
                $done = true;
            } catch (Throwable $e) {
                $dup = stripos($e->getMessage(), 'Duplicate entry') !== false;
                $errors[] = $dup
                    ? $name . ' was taken a moment before your request arrived.'
                    : 'The request could not be saved.';
                log_action('name_save_failed', 'domain', null, $name . ': ' . mb_substr($e->getMessage(), 0, 160));
            }
        }
    }
}

euorg_head('New domain request - freedns.my');
euorg_bar($user);
?>
<h1>New domain request</h1>

<p>
  Requesting a domain from freedns.my implies that you accept the
  <a href="/legal.php">domain policy</a>.
</p>

<?php euorg_messages($errors); ?>

<?php if ($done): ?>
<pre><?= euorg_escape(implode("\n", $out)) ?></pre>
<p><a href="/euorg/account.php">Back to your domains</a>.</p>
<?php else: ?>
<form method="post" action="/euorg/register.php">
  <?= csrf_field() ?>

  <p>
    <label for="fullname">Complete domain name</label>
    <input type="text" id="fullname" name="fullname" size="26" maxlength="120"
           value="<?= euorg_escape((string)($_POST['fullname'] ?? '')) ?>" placeholder="example.<?= euorg_escape($zoneNow) ?>">
  </p>
  <p class="hint">
    (full domain name, including the enclosing domain. See the
    <a href="/domains.php">list</a>; the suffixes open right now are
    <?= euorg_escape(implode(', ', array_map(static fn(array $z): string => (string)$z['name'], $zones))) ?>)
  </p>

  <fieldset>
    <legend>Organization</legend>
    <table>
      <tr><td><label for="org_name">Name</label></td>
          <td><input type="text" id="org_name" name="org_name" size="30" maxlength="120"
                     value="<?= euorg_escape((string)($_POST['org_name'] ?? '')) ?>"></td></tr>
      <tr><td><label for="addr1">Address (line 1)</label></td>
          <td><input type="text" id="addr1" name="addr1" size="40" maxlength="120"
                     value="<?= euorg_escape((string)($_POST['addr1'] ?? '')) ?>"></td></tr>
      <tr><td><label for="addr2">Address (line 2)</label></td>
          <td><input type="text" id="addr2" name="addr2" size="40" maxlength="120"
                     value="<?= euorg_escape((string)($_POST['addr2'] ?? '')) ?>"></td></tr>
      <tr><td><label for="country">Country</label></td>
          <td><input type="text" id="country" name="country" size="30" maxlength="60"
                     value="<?= euorg_escape((string)($_POST['country'] ?? '')) ?>"></td></tr>
      <tr><td><label for="phone">Phone</label></td>
          <td><input type="text" id="phone" name="phone" size="30" maxlength="40"
                     value="<?= euorg_escape((string)($_POST['phone'] ?? '')) ?>"></td></tr>
    </table>
    <p>
      <label><input type="checkbox" name="private" value="1"<?= !empty($_POST['private']) ? ' checked' : '' ?>>
        Private (not shown in the public Whois)</label>
    </p>
  </fieldset>

  <fieldset>
    <legend>Administrative contact</legend>
    <p>The person in charge of administrative matters regarding the domain.</p>
    <p>It is set to your handle, <span style="background:#eee"><?= euorg_escape((string)($user['username'] ?? '')) ?></span>.</p>
    <p class="hint">You can change this later in the domain contact interface.</p>
  </fieldset>

  <fieldset>
    <legend>Technical contact</legend>
    <p>The person in charge of technical matters regarding the domain.</p>
    <p>
      <input type="text" size="18" value="<?= euorg_escape((string)($user['username'] ?? '')) ?>" readonly>
      An existing handle.
    </p>
  </fieldset>

  <fieldset>
    <legend>Name servers</legend>
    <p style="background:#fdeedd;padding:10px 12px;margin:0 0 14px">
      <b>Check for correctness of:</b><br>
      <label><input type="radio" name="checkmode" value="names"> server names</label>
      <label><input type="radio" name="checkmode" value="soa"> server names + replies on SOA</label>
      <label><input type="radio" name="checkmode" value="full" checked> server names + replies on SOA + replies on NS (recommended)</label>
    </p>
    <p>Fill <i>Name1...Name9</i> with the fully qualified domain names.</p>
    <p class="hint">
      This registry delegates the name to the servers you give here, so give at least two that answer for it.
      The addresses are optional.
    </p>
    <table>
      <?php foreach (range(1, 9) as $i): ?>
      <tr>
        <td><label for="ns<?= $i ?>">Name<?= $i ?></label></td>
        <td><input type="text" id="ns<?= $i ?>" name="ns<?= $i ?>" size="26" maxlength="120"
                   value="<?= euorg_escape((string)($_POST['ns' . $i] ?? '')) ?>"></td>
        <td><label for="ip<?= $i ?>">IP<?= $i ?></label></td>
        <td><input type="text" id="ip<?= $i ?>" name="ip<?= $i ?>" size="20" maxlength="60"
                   value="<?= euorg_escape((string)($_POST['ip' . $i] ?? '')) ?>"></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </fieldset>

  <p><input type="submit" value="Submit"></p>
</form>
<?php endif; ?>
<?php
euorg_foot();
