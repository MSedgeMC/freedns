<?php
declare(strict_types=1);

/**
 * freedns.my - back office: names held for an address before its owner registers.
 *
 * The order is: a request arrives on GitHub, an operator types the address and the names here, and the
 * names wait as pending rows owned by that address. When the person finally opens an account with that
 * address, every name of theirs becomes active and is published - see inc/claims.php. If the account
 * already exists, the button below activates them right away.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Names by e-mail');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors = [];
$email  = '';
$names  = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));

    if ($action === 'add') {
        $email = trim((string)($_POST['email'] ?? ''));
        $names = trim((string)($_POST['names'] ?? ''));

        if ($names === '') {
            $errors[] = $L('Add at least one name.', '至少填一个域名。');
        } else {
            $result = claim_add_names($email, $names, '', (string)$admin['username']);
            $msg = $L($result['added'] . ' name(s) queued for ' . $email . '.',
                '已为该邮箱预留 ' . $result['added'] . ' 个域名。');
            if ($result['skipped'] !== []) {
                $bits = [];
                foreach ($result['skipped'] as $n => $why) {
                    $bits[] = $n . ' (' . $why . ')';
                }
                $msg .= ' ' . $L('Skipped: ', '跳过：') . implode(', ', $bits);
            }
            flash($msg, $result['added'] > 0 ? 'ok' : 'error');
            redirect('email-names.php?email=' . urlencode($email));
        }
    }

    if ($action === 'activate') {
        $email = trim((string)($_POST['email'] ?? ''));
        $user  = db_one('SELECT * FROM users WHERE email_lower = ?', [strtolower($email)]);
        if ($user === null) {
            $errors[] = $L('No account uses that address yet - the names will bind by themselves when it is created.',
                '还没有账号使用这个邮箱——等他注册后会自动绑定。');
        } else {
            $n = claim_activate_for_user($user);
            flash($L($n . ' name(s) activated for ' . $email . '.', '已为 ' . $email . ' 激活 ' . $n . ' 个域名。'), 'ok');
            redirect('email-names.php?email=' . urlencode($email));
        }
    }
}

if ($email === '') {
    $email = trim((string)($_GET['email'] ?? ''));
}
$claims = $email === '' ? [] : claim_pending_for($email);
$user   = $email === '' ? null : db_one('SELECT id, username, status FROM users WHERE email_lower = ?', [strtolower($email)]);

$recent = db_all(
    "SELECT registrant_email, COUNT(*) AS n, MIN(created_at) AS since
       FROM domains
      WHERE status = 'pending' AND decided_by IS NOT NULL AND registrant_email IS NOT NULL
      GROUP BY registrant_email
      ORDER BY since DESC
      LIMIT 50"
);

page_header($L('Names by e-mail', '按邮箱预留域名'));
?>
<h1><?= h($L('Names by e-mail', '按邮箱预留域名')) ?></h1>

<p class="small">
  <?= h($L(
      'Type the address from the GitHub request and the names for it. They wait here as pending names owned '
      . 'by that address; the moment the person registers with that address they become active and are published.',
      '填入 GitHub 申请里的邮箱，以及要给他的域名。这些域名会以待审核状态预留；该邮箱注册账号后自动生效并发布。'
  )) ?>
</p>

<?= error_list($errors) ?>

<h2><?= h($L('1. Queue names for an address', '一、为邮箱预留域名')) ?></h2>
<form method="post" action="<?= h(url('admin/email-names.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="add">
  <p>
    <label for="email"><?= h($L('E-mail address', '邮箱')) ?></label>
    <input type="text" id="email" name="email" maxlength="190" value="<?= h($email) ?>" placeholder="someone@example.com">
  </p>
  <p>
    <label for="names"><?= h($L('Names, one per line', '域名列表（每行一个）')) ?></label>
    <textarea id="names" name="names" rows="8" placeholder="alice.pvf.cc&#10;blog.kz.ci"><?= h($names) ?></textarea>
  </p>
  <p><input type="submit" value="<?= h($L('Queue them', '预留')) ?>"></p>
</form>

<?php if ($email !== ''): ?>
<h2><?= h($L('2. Pending names of ', '二、待生效域名：') . $email) ?></h2>
<p class="small">
  <?= $user === null
      ? h($L('No account with this address yet.', '该邮箱还没有账号。'))
      : h($L('Account: ' . (string)$user['username'] . ' (' . (string)$user['status'] . ')',
             '账号：' . (string)$user['username'] . '（' . (string)$user['status'] . '）')) ?>
</p>

<?php if ($claims === []): ?>
<p class="small"><?= h($L('Nothing queued for this address.', '这个邮箱还没有预留域名。')) ?></p>
<?php else: ?>
<table>
  <tr><th><?= h($L('Name', '域名')) ?></th><th><?= h($L('Added', '添加时间')) ?></th><th><?= h($L('By', '操作人')) ?></th></tr>
  <?php foreach ($claims as $c): ?>
  <tr>
    <td><code><?= h((string)$c['name']) ?></code></td>
    <td class="small"><?= h((string)$c['created_at']) ?></td>
    <td class="small"><?= h((string)($c['decided_by'] ?? '')) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php if ($user !== null): ?>
<form method="post" action="<?= h(url('admin/email-names.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="activate">
  <input type="hidden" name="email" value="<?= h($email) ?>">
  <p><input type="submit" value="<?= h($L('Activate them now', '立即激活')) ?>"></p>
</form>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>

<h2><?= h($L('Addresses with queued names', '有预留域名的邮箱')) ?></h2>
<?php if ($recent === []): ?>
<p class="small"><?= h($L('None yet.', '暂无。')) ?></p>
<?php else: ?>
<table>
  <tr><th><?= h($L('E-mail', '邮箱')) ?></th><th><?= h($L('Names', '数量')) ?></th><th><?= h($L('Since', '最早时间')) ?></th><th></th></tr>
  <?php foreach ($recent as $r): ?>
  <tr>
    <td class="small"><?= h((string)$r['registrant_email']) ?></td>
    <td><?= (int)$r['n'] ?></td>
    <td class="small"><?= h((string)$r['since']) ?></td>
    <td class="actions"><a href="<?= h(url('admin/email-names.php?email=' . urlencode((string)$r['registrant_email']))) ?>"><?= h($L('Open', '查看')) ?></a></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
<?php
page_footer();