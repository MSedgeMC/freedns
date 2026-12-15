<?php
declare(strict_types=1);

/**
 * freedns.my - back office: the sending mailboxes.
 *
 * Up to nine SMTP logins on the same provider: noreply, noreply2 … noreply9 and support @freedns.my.
 * These accounts send the management stream and act as a fallback if BillionMail is unavailable; the
 * support@freedns.my mailbox is tried first, the rest remain as fallbacks. Host, port and encryption are
 * shared.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Sending mailboxes');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors = [];
$tested = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));

    if ($action === 'save') {
        set_setting('smtp_host', trim((string)($_POST['smtp_host'] ?? '')));
        set_setting('smtp_port', (string)max(1, min(65535, (int)($_POST['smtp_port'] ?? 465))));
        set_setting('smtp_secure', in_array(($_POST['smtp_secure'] ?? 'ssl'), ['ssl', 'tls', 'none'], true)
            ? (string)$_POST['smtp_secure'] : 'ssl');
        set_setting('smtp_timeout', (string)max(5, min(60, (int)($_POST['smtp_timeout'] ?? 15))));
        set_setting('mail_transport', 'smtp');

        /* slot 1 keeps the original setting names so an existing installation keeps working */
        set_setting('smtp_user', trim((string)($_POST['smtp_user'] ?? '')));
        if (trim((string)($_POST['smtp_pass'] ?? '')) !== '') {
            set_setting('smtp_pass', (string)$_POST['smtp_pass']);
        }
        foreach ([2, 3, 4, 5, 6, 7, 8, 9] as $n) {
            set_setting('smtp_user_' . $n, trim((string)($_POST['smtp_user_' . $n] ?? '')));
            if (trim((string)($_POST['smtp_pass_' . $n] ?? '')) !== '') {
                set_setting('smtp_pass_' . $n, (string)$_POST['smtp_pass_' . $n]);
            }
        }
        set_setting('mail_mgmt_from', trim((string)($_POST['mail_mgmt_from'] ?? '')));

        log_action('mail_accounts_saved', 'mail', null, 'sending mailboxes updated');
        flash($L('Saved. Empty password fields were left unchanged.', '已保存。密码留空的不会覆盖原值。'), 'ok');
        redirect('mail-accounts.php');
    }

    if ($action === 'clear') {
        $n = (int)($_POST['slot'] ?? 0);
        if ($n === 1) {
            set_setting('smtp_pass', '');
        } elseif (in_array($n, [2, 3, 4, 5, 6, 7, 8, 9], true)) {
            set_setting('smtp_pass_' . $n, '');
        }
        flash($L('Password cleared for that slot.', '该账号的密码已清除。'), 'ok');
        redirect('mail-accounts.php');
    }

    if ($action === 'test') {
        $to = trim((string)($_POST['to'] ?? ''));
        if (!valid_email_addr($to)) {
            $errors[] = $L('Enter a valid recipient.', '请填写有效的收件邮箱。');
        } else {
            $ok  = send_mail($to, '[' . (string)setting('site_title', 'freedns.my') . '] test message',
                "This is a test from the freedns.my back office.\n\n"
                . "Stream: management (@freedns.my, support mailbox first)\n", 'management');
            $err = (string)($GLOBALS['FD_MAIL_ERROR'] ?? '');
            $tested = $ok
                ? $L('Accepted by the mail server. Check the inbox (and spam).', '邮件服务器已接受，去收件箱（含垃圾箱）看看。')
                : $L('Failed: ' . $err, '失败：' . $err);
            flash($tested, $ok ? 'ok' : 'error');
            redirect('mail-accounts.php');
        }
    }

    if ($action === 'reset_slot') {
        set_setting('mail_slot', '0');
        flash($L('Rotation reset: the next mail uses slot 1.', '轮换已归零：下一封从第 1 个账号发。'), 'ok');
        redirect('mail-accounts.php');
    }
}

$settings = mail_settings();
$accounts = (array)($settings['accounts'] ?? []);
$slotNow  = (int)($settings['slot'] ?? 0);

page_header($L('Sending mailboxes', '发信邮箱'));
?>
<h1><?= h($L('Sending mailboxes', '发信邮箱')) ?></h1>

<p class="small">
  <?= h($L(
      'These Aliyun mailboxes send management mail and remain as a fallback. The support mailbox is tried '
      . 'first; if one account fails, the next is tried before the message is dropped. Transactional mail '
      . '(verification, password reset, domain/record notices) now goes through BillionMail on the Mail page.',
      '这里的阿里企业邮箱负责管理沟通，并在 BillionMail 不可用时兜底。优先使用 support 邮箱；某个账号失败时会自动换下一个再试。'
      . '验证码、找回密码、域名/记录通知等事务邮件已改为通过 Mail 页面的 BillionMail 发送。'
  )) ?>
</p>

<?= error_list($errors) ?>

<div class="msg info">
  <?= h($L('Accounts configured: ', '已配置账号：')) ?>
  <?= (int)count($accounts) ?>
  &middot; <?= h($L('next mail uses slot ', '下一封使用第 ')) ?><?= (int)$slotNow + 1 ?>
  <?php foreach ($accounts as $i => $a): ?>
    &middot; <code><?= h((string)$a['user']) ?></code><?= ((string)$a['pass'] === '' ? ' ⚠ ' . h($L('no password', '未设密码')) : '') ?>
  <?php endforeach; ?>
</div>

<form method="post" action="<?= h(url('admin/mail-accounts.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">

  <h2><?= h($L('Provider', '服务商')) ?></h2>
  <p>
    <label for="smtp_host"><?= h($L('SMTP host', 'SMTP 主机')) ?></label>
    <input type="text" id="smtp_host" name="smtp_host" maxlength="190" value="<?= h((string)setting('smtp_host', '')) ?>">
    <label for="smtp_port"><?= h($L('Port', '端口')) ?></label>
    <input type="text" id="smtp_port" name="smtp_port" maxlength="5" style="width:5em" value="<?= h((string)setting('smtp_port', '465')) ?>">
    <label for="smtp_secure"><?= h($L('Encryption', '加密')) ?></label>
    <select id="smtp_secure" name="smtp_secure">
      <?php foreach (['ssl' => 'SSL', 'tls' => 'STARTTLS', 'none' => $L('none', '无')] as $k => $label): ?>
      <option value="<?= h($k) ?>"<?= strtolower((string)setting('smtp_secure', 'ssl')) === $k ? ' selected' : '' ?>><?= h($label) ?></option>
      <?php endforeach; ?>
    </select>
    <label for="smtp_timeout"><?= h($L('Timeout (s)', '超时（秒）')) ?></label>
    <input type="text" id="smtp_timeout" name="smtp_timeout" maxlength="2" style="width:3em" value="<?= h((string)setting('smtp_timeout', '15')) ?>">
  </p>
  <p>
<label for="mail_mgmt_from"><?= h($L('Management From address (usually support@freedns.my)', '管理邮件发件地址（通常是 support@freedns.my）')) ?></label>
<input type="text" id="mail_mgmt_from" name="mail_mgmt_from" maxlength="190" value="<?= h((string)setting('mail_mgmt_from', 'support@freedns.my')) ?>">
  </p>

  <h2><?= h($L('Accounts', '账号')) ?></h2>
  <?php
  $slots = [
      1 => ['user' => 'noreply@freedns.my',  'key' => ''],
      2 => ['user' => 'noreply2@freedns.my', 'key' => '_2'],
      3 => ['user' => 'noreply3@freedns.my', 'key' => '_3'],
      4 => ['user' => 'support@freedns.my',  'key' => '_4'],
      5 => ['user' => 'noreply5@freedns.my', 'key' => '_5'],
      6 => ['user' => 'noreply6@freedns.my', 'key' => '_6'],
      7 => ['user' => 'noreply7@freedns.my', 'key' => '_7'],
      8 => ['user' => 'noreply8@freedns.my', 'key' => '_8'],
      9 => ['user' => 'noreply9@freedns.my', 'key' => '_9'],
  ];
  foreach ($slots as $n => $cfg):
      $userVal = (string)setting('smtp_user' . $cfg['key'], '');
      if ($userVal === '' && $n === 1) {
          $userVal = (string)setting('smtp_user', '');
      }
      $hasPass = (string)setting('smtp_pass' . $cfg['key'], '') !== '';
  ?>
  <p>
    <strong><?= h($L('Slot ', '账号 ')) ?><?= (int)$n ?></strong>
    <?= (int)$slotNow + 1 === $n ? '<span class="ok">' . h($L('(next)', '（下一个）')) . '</span>' : '' ?>
    <br>
    <label for="smtp_user<?= h($cfg['key']) ?>"><?= h($L('Address', '邮箱')) ?></label>
    <input type="text" id="smtp_user<?= h($cfg['key']) ?>" name="smtp_user<?= h($cfg['key']) ?>" maxlength="190"
           value="<?= h($userVal !== '' ? $userVal : $cfg['user']) ?>">
    <label for="smtp_pass<?= h($cfg['key']) ?>"><?= h($L('Password', '密码')) ?></label>
    <input type="password" id="smtp_pass<?= h($cfg['key']) ?>" name="smtp_pass<?= h($cfg['key']) ?>" maxlength="190"
           placeholder="<?= $hasPass ? h($L('saved - leave blank to keep', '已保存 - 留空则不修改')) : h($L('not set', '未设置')) ?>"
           autocomplete="new-password">
  </p>
  <?php endforeach; ?>

  <p><input type="submit" value="<?= h($L('Save', '保存')) ?>"></p>
</form>

<h2><?= h($L('Test', '测试')) ?></h2>
<form method="post" action="<?= h(url('admin/mail-accounts.php')) ?>" style="margin-bottom:1.2em">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="test">
  <label for="to"><?= h($L('Send a test to', '发测试信到')) ?></label>
  <input type="text" id="to" name="to" maxlength="190" placeholder="you@example.com">
  <input type="submit" value="<?= h($L('Send (rotates)', '发送（会自动轮换）')) ?>">
</form>

<form method="post" action="<?= h(url('admin/mail-accounts.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="reset_slot">
  <input type="submit" value="<?= h($L('Reset rotation to slot 1', '轮换归零（下一封用第 1 个）')) ?>">
</form>

<h2><?= h($L('Clear a stored password', '清除已保存的密码')) ?></h2>
<?php foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9] as $n): ?>
<form class="inline" method="post" action="<?= h(url('admin/mail-accounts.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="clear">
  <input type="hidden" name="slot" value="<?= (int)$n ?>">
  <input type="submit" value="<?= h($L('Clear slot ' . $n, '清除账号 ' . $n)) ?>">
</form>
<?php endforeach; ?>

<?php if ((string)($GLOBALS['FD_SMTP_LOG'][0] ?? '') !== ''): ?>
<h2><?= h($L('Last SMTP conversation', '最近一次 SMTP 对话')) ?></h2>
<pre class="code-block" style="overflow:auto;max-height:22em"><?php
    foreach ((array)$GLOBALS['FD_SMTP_LOG'] as $line) {
        echo h((string)$line) . "\n";
    }
?></pre>
<?php endif; ?>
<?php
page_footer();
