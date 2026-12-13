<?php
declare(strict_types=1);

/**
 * freedns.my - back office: is anything broken right now?
 *
 * Four things can go wrong while a name is being registered or published, and each of them leaves the holder
 * with something that does not work while the page said it did. They are listed here together, newest first,
 * under a DNS health line taken from the daily check, so one look answers the question.
 *
 *   name_race_lost          two visitors asked for the same name in the same second
 *   name_save_failed        the row could not be written (not a duplicate)
 *   cf_precheck_conflict    the provider already held the name, so the request was refused
 *   request_publish_failed  the name was created but pushing it to the provider failed
 *   mail_failed             an outgoing message was rejected
 *
 * English only on purpose: mixing translations into this page used to leave half of it unreadable.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Registration alerts');

$kinds = [
    'request_publish_failed' => ['Publish failed', 'the name exists but the provider refused the records'],
    'cf_precheck_conflict'   => ['Already taken', 'the provider already held the name, request refused'],
    'name_race_lost'         => ['Lost a race', 'two visitors asked in the same second'],
    'name_save_failed'       => ['Could not save', 'the request row was not written'],
    'mail_failed'            => ['Mail failed', 'an outgoing message was rejected'],
];

$focus = strtolower(trim((string)($_GET['kind'] ?? '')));
if (!isset($kinds[$focus])) {
    $focus = '';
}

$days = max(1, min(365, (int)($_GET['days'] ?? 7)));

/* The daily DNS check writes one verdict per name, and one summary line per run. */
$dnsCounts = ['OK' => 0, 'NX' => 0, 'SERV' => 0, 'NONE' => 0];
if (is_readable('/tmp/dnscheck-latest.txt')) {
    foreach (file('/tmp/dnscheck-latest.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $tag = strtoupper((string)strtok(trim($line), ' '));
        if (isset($dnsCounts[$tag])) {
            $dnsCounts[$tag]++;
        }
    }
}
$dnsLast = '';
if (is_readable('/tmp/dnscheck-history.log')) {
    $dl = file('/tmp/dnscheck-history.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $dnsLast = trim((string)end($dl));
}

$placeholders = implode(',', array_fill(0, count($kinds), '?'));
$counts = [];
foreach (db_all(
    'SELECT action, COUNT(*) AS n, MAX(created_at) AS last FROM audit_log
      WHERE action IN (' . $placeholders . ') AND created_at > DATE_SUB(NOW(), INTERVAL ? DAY)
      GROUP BY action',
    array_merge(array_keys($kinds), [$days])
) as $row) {
    $counts[(string)$row['action']] = ['n' => (int)$row['n'], 'last' => (string)$row['last']];
}

$sql = 'SELECT a.*, d.name AS domain_name, d.status AS domain_status
          FROM audit_log a
          LEFT JOIN domains d ON d.id = a.target_id AND a.target_type = \'domain\'
         WHERE a.action IN (' . $placeholders . ') AND a.created_at > DATE_SUB(NOW(), INTERVAL ? DAY)';
$params = array_merge(array_keys($kinds), [$days]);
if ($focus !== '') {
    $sql .= ' AND a.action = ?';
    $params[] = $focus;
}
$sql .= ' ORDER BY a.id DESC LIMIT 200';
$rows = db_all($sql, $params);

page_header('Registration alerts');
?>
<h1>Registration alerts</h1>

<div class="msg <?= $dnsCounts['OK'] > 0 ? 'ok' : 'info' ?>">
  <strong>DNS health:</strong>
  <?php if ($dnsLast === '' && $dnsCounts['OK'] === 0): ?>
    no report yet &mdash; the checker runs daily at 05:10
  <?php else: ?>
    resolving <strong><?= (int)$dnsCounts['OK'] ?></strong> / <?= (int)array_sum($dnsCounts) ?>
    &middot; NXDOMAIN <?= (int)$dnsCounts['NX'] ?>
    &middot; SERVFAIL <?= (int)$dnsCounts['SERV'] ?>
    &middot; no records <?= (int)$dnsCounts['NONE'] ?>
    <?php if ($dnsLast !== ''): ?>
      <br><span class="small"><?= h($dnsLast) ?></span>
    <?php endif; ?>
  <?php endif; ?>
</div>

<p class="small">
  Everything that can go wrong between a visitor pressing "register" and the records answering.
  &middot; window:
  <?php foreach ([1, 7, 30, 90] as $d): ?>
    <a href="<?= h(url('admin/request-alerts.php?days=' . $d . ($focus !== '' ? '&kind=' . urlencode($focus) : ''))) ?>"
       <?= $d === $days ? 'style="font-weight:bold"' : '' ?>><?= (int)$d ?>d</a>
  <?php endforeach; ?>
</p>

<table>
  <tr>
    <th>Kind</th>
    <th>What it means</th>
    <th>Count</th>
    <th>Last</th>
    <th></th>
  </tr>
  <?php foreach ($kinds as $kind => [$label, $meaning]): ?>
  <tr>
    <td><code><?= h($kind) ?></code><br><strong><?= h($label) ?></strong></td>
    <td class="small"><?= h($meaning) ?></td>
    <td><?= (int)($counts[$kind]['n'] ?? 0) ?></td>
    <td class="small"><?= h((string)($counts[$kind]['last'] ?? '-')) ?></td>
    <td><a href="<?= h(url('admin/request-alerts.php?days=' . $days . '&kind=' . urlencode($kind))) ?>">show</a></td>
  </tr>
  <?php endforeach; ?>
</table>

<?php if ($focus !== ''): ?>
<p><a href="<?= h(url('admin/request-alerts.php?days=' . $days)) ?>">&larr; all kinds</a></p>
<?php endif; ?>

<h2><?= $focus === '' ? 'The newest 200' : h($kinds[$focus][0]) ?></h2>

<?php if ($rows === []): ?>
<p class="small">Nothing in this window - good.</p>
<?php else: ?>
<table>
  <tr>
    <th>When</th>
    <th>Kind</th>
    <th>Name</th>
    <th>Detail</th>
    <th>IP</th>
  </tr>
  <?php foreach ($rows as $r): ?>
  <tr>
    <td class="small"><?= h((string)$r['created_at']) ?></td>
    <td class="small"><code><?= h((string)$r['action']) ?></code></td>
    <td class="small">
      <?php if (!empty($r['domain_name'])): ?>
        <a href="<?= h(url('admin/domains.php?q=' . urlencode((string)$r['domain_name']))) ?>"><code><?= h((string)$r['domain_name']) ?></code></a>
        <?= $r['domain_status'] !== null ? '<span class="small">(' . h((string)$r['domain_status']) . ')</span>' : '' ?>
      <?php elseif ((int)$r['target_id'] > 0): ?>
        <span class="small">domain id <?= (int)$r['target_id'] ?></span>
      <?php else: ?>
        <span class="small">-</span>
      <?php endif; ?>
    </td>
    <td class="small"><?= h(mb_substr((string)($r['detail'] ?? ''), 0, 160)) ?></td>
    <td class="small"><?= h((string)($r['ip'] ?? '')) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<p class="small">
  A name whose publish failed is created but does not resolve yet. Re-run "publish" from the name's page once
  the provider-side problem is gone. The morning digest mails these numbers every day at 09:00.
</p>
<?php
page_footer();
