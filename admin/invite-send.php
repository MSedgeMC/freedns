<?php
declare(strict_types=1);

/**
 * freedns.my - back office: send one invitation code by hand.
 *
 * The GitHub bot mails its own codes; this page is for the requests the bot left as "needs-review" and for
 * anybody who mailed the operator directly. One address, one button: a single-use code is created with the
 * address in its note, mailed through the noreply rotation, and the page shows the code so the operator can
 * quote it if the mail bounces.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Send an invitation');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors = [];
$sentTo = null;
$sentCode = '';
$mailed = false;
$mailError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $note  = trim((string)($_POST['note'] ?? ''));

    if (!valid_email_addr($email)) {
        $errors[] = $L('That is not a valid e-mail address.', '邮箱格式不正确。');
    } elseif (!function_exists('invite_create') || !invites_ready()) {
        $errors[] = $L('The invitation table is missing: import upgrade-invites.sql.', '邀请码表不存在：请先导入 upgrade-invites.sql。');
    } else {
        /* One code per address, ever. Repeat requests can be handled by re-sending the existing code. */
        $existing = db_one(
            'SELECT code, used_count, created_at FROM invites WHERE note LIKE ? ORDER BY id ASC LIMIT 1',
            ['%' . $email . '%']
        );

        if ($existing !== null) {
            $errors[] = $L(
                'This address already received a code (' . (string)$existing['code'] . ' on '
                . (string)$existing['created_at'] . ', used ' . (int)$existing['used_count'] . ' time(s)). '
                . 'A second one is not created.',
                '这个邮箱已经发过码（' . (string)$existing['code'] . '，' . (string)$existing['created_at']
                . '，已使用 ' . (int)$existing['used_count'] . ' 次），不再重复生成。'
            );
        } else {
            $fullNote = 'manual · ' . $email . ($note !== '' ? ' · ' . mb_substr($note, 0, 100) : '');
            $made = invite_create($fullNote, 1, 1, (string)($admin['username'] ?? 'admin'));
            $sentCode = (string)($made[0] ?? '');
            if ($sentCode === '') {
                $errors[] = $L('The code could not be created.', '邀请码创建失败。');
            } else {
                $sentTo = $email;
                $site  = rtrim((string)setting('site_url', 'https://freedns.my'), '/');
                $title = (string)setting('site_title', 'freedns.my');
                $body = "Hello,\n\n"
                    . "Here is your invitation code for " . $title . ". It creates one account and works once:\n\n"
                    . "    " . $sentCode . "\n\n"
                    . "Create the account here (the code is asked for at the bottom of the form):\n"
                    . "    " . $site . "/account/register.php\n\n"
                    . "Use the same address this message was sent to. Keep the code to yourself - a code posted\n"
                    . "publicly is withdrawn.\n\n"
                    . "-- \n" . $title . "\n";
                $mailed = send_mail($email, 'Your invitation code for ' . $title, $body, 'management');
                $mailError = (string)($GLOBALS['FD_MAIL_ERROR'] ?? '');
                log_action('invite_sent_manual', 'mail', null,
                    $email . ' ' . $sentCode . ($mailed ? ' mailed' : ' mail failed: ' . $mailError));
                if (!$mailed) {
                    db_query('UPDATE invites SET note = ? WHERE code = ?',
                        [mb_substr($fullNote, 0, 150) . ' · MAIL FAILED', $sentCode]);
                }
            }
        }
    }
}

/* The last few codes, so the page is useful the moment it opens. */
$recent = invites_ready()
    ? db_all('SELECT code, note, used_count, max_uses, created_at FROM invites ORDER BY id DESC LIMIT 15')
    : [];

page_header($L('Send an invitation', '手动发邀请码'));
?>
<h1><?= h($L('Send an invitation', '手动发邀请码')) ?></h1>

<p class="small">
  <?= h($L(
      'The GitHub bot mails its own codes. Use this page for the requests it left as "needs-review", and for '
      . 'anybody who asked by mail. One address gets one code, ever - repeat requests are refused.',
      'GitHub 机器人会自己发码。这个页面用于它标成「needs-review」的申请，或者直接发邮件来要码的人。'
      . '一个邮箱只会发一次码，之后不再重复生成。'
  )) ?>
</p>

<?= error_list($errors) ?>

<?php if ($sentCode !== ''): ?>
<div class="msg <?= $mailed ? 'ok' : 'error' ?>">
  <p><strong><?= h($L('Code created', '已生成邀请码')) ?>:</strong> <code><?= h($sentCode) ?></code></p>
  <p>
    <?php if ($mailed): ?>
      <?= h($L('and mailed to ' . (string)$sentTo . '. Quote the code above if the message does not arrive.',
          '并已发送到 ' . (string)$sentTo . '。如果没有收到，可以直接把上面的码给对方。')) ?>
    <?php else: ?>
      <?= h($L('The mail could not be sent (' . $mailError . '). Send the code above by hand.',
          '邮件发送失败（' . $mailError . '）。请手动把上面的码发给对方。')) ?>
    <?php endif; ?>
  </p>
</div>
<?php endif; ?>

<h2><?= h($L('One code, one address', '一个邮箱一个码')) ?></h2>
<form method="post" action="<?= h(url('admin/invite-send.php')) ?>">
  <?= csrf_field() ?>
  <p>
    <label for="email"><?= h($L('E-mail address', '邮箱')) ?></label>
    <input type="text" id="email" name="email" maxlength="190" required placeholder="name@example.com">
  </p>
  <p>
    <label for="note"><?= h($L('Where it came from (optional)', '来源（可选）')) ?></label>
    <input type="text" id="note" name="note" maxlength="120" placeholder="<?= h($L('GitHub issue #12', 'GitHub issue #12')) ?>">
  </p>
  <p><input type="submit" value="<?= h($L('Create and mail the code', '生成并发送邀请码')) ?>"></p>
</form>

<h2><?= h($L('The last codes', '最近的邀请码')) ?></h2>
<?php if ($recent === []): ?>
<p class="small"><?= h($L('None yet.', '暂无。')) ?></p>
<?php else: ?>
<table>
  <tr><th><?= h($L('Code', '邀请码')) ?></th><th><?= h($L('Note', '备注')) ?></th>
      <th><?= h($L('Used', '已用')) ?></th><th><?= h($L('Created', '创建时间')) ?></th></tr>
  <?php foreach ($recent as $r): ?>
  <tr>
    <td><code><?= h((string)$r['code']) ?></code></td>
    <td class="small"><?= h((string)($r['note'] ?? '')) ?></td>
    <td><?= (int)$r['used_count'] ?>/<?= (int)$r['max_uses'] ?></td>
    <td class="small"><?= h((string)$r['created_at']) ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
<?php
page_footer();
