<?php
declare(strict_types=1);

/**
 * freedns.my - back office: name lists submitted by visitors.
 *
 * A visitor sends one address and any number of names. The batch waits here until an operator reads
 * it; approving creates every name as active and binds it to that address, which is what gives the
 * holder the console (the address is the ownership, as everywhere else in this registry).
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Name submissions');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors   = [];
$notice   = '';
$openId   = (int)($_GET['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $action  = strtolower((string)($_POST['action'] ?? ''));
    $batchId = (int)($_POST['batch_id'] ?? 0);
    $batch   = $batchId > 0 ? db_one('SELECT * FROM batch_requests WHERE id = ?', [$batchId]) : null;

    if ($batch === null) {
        $errors[] = $L('That submission does not exist.', '该提交不存在。');
    } elseif ($action === 'reject') {
        db_query("UPDATE batch_requests SET status = 'rejected', admin_note = ?, decided_by = ?, decided_at = NOW(), updated_at = NOW() WHERE id = ?",
            [trim((string)($_POST['note'] ?? '')), (string)$admin['username'], $batchId]);
        db_query("UPDATE batch_request_names SET state = 'rejected' WHERE batch_id = ?", [$batchId]);
        log_action('batch_rejected', 'settings', null, $batchId . ' by ' . (string)$admin['username']);
        flash($L('Submission rejected.', '已拒绝该提交。'), 'ok');
        redirect('batch-requests.php');
    } elseif ($action === 'approve') {
        $rows     = db_all('SELECT * FROM batch_request_names WHERE batch_id = ? ORDER BY id ASC', [$batchId]);
        $email    = (string)$batch['email'];
        $created  = 0;
        $skipped  = 0;

        foreach ($rows as $row) {
            if ((string)$row['state'] === 'created') {
                continue;
            }
            $name  = (string)$row['name'];
            $zone  = (string)$row['zone'];
            $label = (string)$row['label'];

            if (db_one('SELECT id FROM domains WHERE name = ?', [$name]) !== null) {
                db_query("UPDATE batch_request_names SET state = 'skipped', reason = ? WHERE id = ?",
                    [$L('already registered', '已被注册'), (int)$row['id']]);
                $skipped++;
                continue;
            }
            if (zone_by_name($zone) === null) {
                db_query("UPDATE batch_request_names SET state = 'skipped', reason = ? WHERE id = ?",
                    [$L('suffix not configured', '后缀未配置'), (int)$row['id']]);
                $skipped++;
                continue;
            }

            $code = generate_request_code();
            db_query(
                "INSERT INTO domains (name, label, zone, language, reserved, proxied, status, request_code,
                    registrant_name, registrant_email, organization, country, justification,
                    created_ip, created_at, updated_at, decided_at, decided_by)
                 VALUES (?, ?, ?, ?, 0, 0, 'active', ?, NULL, ?, NULL, NULL, ?, ?, NOW(), NOW(), NOW(), ?)",
                [
                    $name, $label, $zone, (string)($batch['language'] ?? 'en'), $code,
                    $email,
                    $batch['purpose'] === null ? null : (string)$batch['purpose'],
                    (string)($batch['created_ip'] ?? ''),
                    (string)$admin['username'],
                ]
            );
            $domainId = (int)db()->lastInsertId();
            db_query("UPDATE batch_request_names SET state = 'created', domain_id = ? WHERE id = ?",
                [$domainId, (int)$row['id']]);
            $created++;

            /* Publish it if the suffix has a provider; a failure is reported, not fatal. */
            $domainRow = db_one('SELECT * FROM domains WHERE id = ?', [$domainId]);
            if ($domainRow !== null && function_exists('publish_domain')) {
                try {
                    $result = publish_domain($domainId, $domainRow);
                    if (empty($result['ok'])) {
                        log_action('batch_publish_failed', 'domain', $domainId,
                            (string)($result['error'] ?? 'unknown'));
                    }
                } catch (Throwable $e) {
                    log_action('batch_publish_failed', 'domain', $domainId, $e->getMessage());
                }
            }
        }

        db_query("UPDATE batch_requests SET status = 'approved', admin_note = ?, decided_by = ?, decided_at = NOW(), updated_at = NOW() WHERE id = ?",
            [trim((string)($_POST['note'] ?? '')), (string)$admin['username'], $batchId]);
        log_action('batch_approved', 'settings', null, $batchId . ': created ' . $created . ', skipped ' . $skipped);
        flash($L($created . ' name(s) created for ' . $email . ', ' . $skipped . ' skipped.',
            '已为 ' . $email . ' 创建 ' . $created . ' 个域名，跳过 ' . $skipped . ' 个。'), 'ok');
        redirect('batch-requests.php');
    }
}

$rows = db_all(
    "SELECT b.*, (SELECT COUNT(*) FROM batch_request_names n WHERE n.batch_id = b.id) AS total,
            (SELECT COUNT(*) FROM batch_request_names n WHERE n.batch_id = b.id AND n.state = 'created') AS made
       FROM batch_requests b
      ORDER BY (b.status = 'pending') DESC, b.id DESC
      LIMIT 200"
);
$pending = (int)db_value("SELECT COUNT(*) FROM batch_requests WHERE status = 'pending'", [], 0);

page_header($L('Name submissions', '域名提交'));
?>
<h1><?= h($L('Name submissions', '域名提交')) ?></h1>

<p class="small">
  <?= h($L(
      'Visitors send one address and a list of names. Approving a batch creates every name as active and '
      . 'binds it to that address, which is the holder of those names from then on.',
      '访客提交一个邮箱和一串域名。通过后即为该邮箱创建这些域名（状态：已生效），该邮箱即成为持有人。'
  )) ?>
</p>

<div class="msg <?= $pending > 0 ? 'info' : 'ok' ?>">
  <?= h($L($pending . ' submission(s) waiting for review.', '待审核：' . $pending . ' 条。')) ?>
  &middot; <a href="<?= h(url('admin/names.php')) ?>"><?= h($L('Open the public form', '打开发布页')) ?></a>
</div>

<?= error_list($errors) ?>

<?php if ($rows === []): ?>
<p class="small"><?= h($L('Nothing has been submitted yet.', '还没有人提交。')) ?></p>
<?php else: ?>
<table>
  <tr>
    <th>#</th>
    <th><?= h($L('E-mail', '邮箱')) ?></th>
    <th><?= h($L('Names', '域名数')) ?></th>
    <th><?= h($L('Status', '状态')) ?></th>
    <th><?= h($L('Submitted', '提交时间')) ?></th>
    <th><?= h($L('Decided', '处理时间')) ?></th>
    <th class="actions"></th>
  </tr>
  <?php foreach ($rows as $b): ?>
  <tr>
    <td><?= (int)$b['id'] ?></td>
    <td class="small"><?= h((string)$b['email']) ?></td>
    <td><?= (int)$b['made'] ?> / <?= (int)$b['total'] ?></td>
    <td><?= (string)$b['status'] === 'pending'
        ? '<span class="err">' . h($L('pending', '待审核')) . '</span>'
        : h((string)$b['status']) ?></td>
    <td class="small"><?= h((string)$b['created_at']) ?></td>
    <td class="small"><?= h((string)($b['decided_at'] ?? '-')) ?></td>
    <td class="actions">
      <a href="<?= h(url('admin/batch-requests.php?id=' . (int)$b['id'])) ?>"><?= h($L('Open', '查看')) ?></a>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<?php
$one = null;
if ($openId > 0) {
    $one = db_one('SELECT * FROM batch_requests WHERE id = ?', [$openId]);
}
if ($one !== null):
    $names = db_all('SELECT * FROM batch_request_names WHERE batch_id = ? ORDER BY id ASC', [$openId]);
?>
<h2><?= h($L('Submission', '提交')) ?> #<?= (int)$one['id'] ?></h2>
<table>
  <tr><th><?= h($L('E-mail', '邮箱')) ?></th><td><?= h((string)$one['email']) ?></td></tr>
  <tr><th><?= h($L('Status', '状态')) ?></th><td><?= h((string)$one['status']) ?></td></tr>
  <tr><th><?= h($L('Submitted', '提交时间')) ?></th><td><?= h((string)$one['created_at']) ?> · <?= h((string)($one['created_ip'] ?? '')) ?></td></tr>
  <tr><th><?= h($L('Purpose', '用途')) ?></th><td><?= nl2br(h((string)($one['purpose'] ?? '-'))) ?></td></tr>
  <tr><th><?= h($L('Note', '备注')) ?></th><td><?= nl2br(h((string)($one['admin_note'] ?? '-'))) ?></td></tr>
</table>

<h3><?= h($L('Names', '域名列表')) ?></h3>
<table>
  <tr><th><?= h($L('Name', '域名')) ?></th><th><?= h($L('State', '状态')) ?></th><th><?= h($L('Reason', '说明')) ?></th></tr>
  <?php foreach ($names as $n): ?>
  <tr>
    <td><code><?= h((string)$n['name']) ?></code></td>
    <td><?= h((string)$n['state']) ?></td>
    <td class="small"><?= h((string)($n['reason'] ?? '')) ?></td>
  </tr>
  <?php endforeach; ?>
</table>

<?php if ((string)$one['status'] === 'pending'): ?>
<form method="post" action="<?= h(url('admin/batch-requests.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="batch_id" value="<?= (int)$one['id'] ?>">
  <p>
    <label for="note"><?= h($L('Note to keep with the decision (optional)', '处理备注（可空）')) ?></label>
    <input type="text" id="note" name="note" maxlength="190">
  </p>
  <p>
    <input type="submit" name="action" value="approve" onclick="return confirm(<?= h(json_encode($L('Create all these names for ' . (string)$one['email'] . '?', '确定为 ' . (string)$one['email'] . ' 创建这些域名吗？'), JSON_UNESCAPED_UNICODE)) ?>);">
    <input type="submit" name="action" value="reject" onclick="return confirm(<?= h(json_encode($L('Reject this submission?', '确定拒绝这条提交吗？'), JSON_UNESCAPED_UNICODE)) ?>);">
  </p>
</form>
<?php endif; ?>
<?php endif; ?>

<?php
page_footer();