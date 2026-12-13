<?php
declare(strict_types=1);

/** freedns.my - console: two-factor authentication (optional, per account). */

require dirname(__DIR__) . '/inc/bootstrap.php';

$user   = require_user();
$zh     = function_exists('is_zh') && is_zh();
$txt    = static fn(string $en, string $zhText): string => $zh ? $zhText : $en;
$errors = [];

$ready  = totp_columns_ready();
$secret = totp_user_secret($user);
$on     = totp_user_on($user);

// The setup is kept in the session until a code from it was confirmed.
fd_start_session();
$pending = (string)($_SESSION['fd_totp_new'] ?? '');

$action = (string)($_POST['action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    csrf_verify();

    if ($action === 'begin') {
        $_SESSION['fd_totp_new'] = totp_secret_new();
        redirect(url('account/security.php'));
    }

    if ($action === 'cancel') {
        unset($_SESSION['fd_totp_new']);
        redirect(url('account/security.php'));
    }

    if ($action === 'recovery_ack') {
        unset($_SESSION['fd_totp_recovery_once']);
        redirect(url('account/security.php'));
    }

    if ($action === 'recovery_regenerate') {
        if (!totp_user_on($user)) {
            $errors[] = t('totp.not_on');
        } elseif (!totp_verify($secret, (string)($_POST['code'] ?? ''))) {
            $errors[] = t('totp.bad_code');
        } else {
            $codes = function_exists('totp_recovery_generate') ? totp_recovery_generate((int)$user['id'], 10) : [];
            if ($codes !== []) {
                $_SESSION['fd_totp_recovery_once'] = $codes;
                flash($txt('New recovery codes generated. Save them now.', '新的恢复码已生成，请立即保存。'), 'ok');
            } else {
                $errors[] = $txt('Could not generate recovery codes.', '恢复码生成失败。');
            }
            redirect(url('account/security.php'));
        }
    }

    if ($action === 'confirm') {
        $candidate = (string)($_SESSION['fd_totp_new'] ?? '');
        if ($candidate === '') {
            $errors[] = t('totp.no_setup');
        } elseif (!totp_verify($candidate, (string)($_POST['code'] ?? ''))) {
            $errors[] = t('totp.bad_code');
        } else {
            totp_user_enable((int)$user['id'], $candidate);
            unset($_SESSION['fd_totp_new']);
            $codes = function_exists('totp_recovery_generate') ? totp_recovery_generate((int)$user['id'], 10) : [];
            if ($codes !== []) {
                $_SESSION['fd_totp_recovery_once'] = $codes;
            }
            flash(t('totp.enabled'), 'ok');
            redirect(url('account/security.php'));
        }
    }

    if ($action === 'disable') {
        if (!totp_user_on($user)) {
            $errors[] = t('totp.not_on');
        } elseif (!totp_verify($secret, (string)($_POST['code'] ?? ''))) {
            $errors[] = t('totp.bad_code');
        } else {
            totp_user_disable((int)$user['id']);
            flash(t('totp.disabled'), 'ok');
            redirect(url('account/security.php'));
        }
    }
}

$pending = (string)($_SESSION['fd_totp_new'] ?? '');
$recoveryOnce = $_SESSION['fd_totp_recovery_once'] ?? [];
$recoveryLeft = ($on && function_exists('totp_recovery_remaining')) ? totp_recovery_remaining((int)$user['id']) : 0;

page_header(t('totp.heading'));
?>
<p><?= h(t('totp.intro')) ?></p>
<?= error_list($errors) ?>

<?php if (is_array($recoveryOnce) && $recoveryOnce !== []): ?>
<div class="vc-card" id="recovery-codes" style="border:2px solid #d97706">
  <div class="vc-card-head"><h2><?= h($txt('Save your recovery codes', '保存你的恢复码')) ?></h2></div>
  <div class="vc-card-body">
    <div class="msg info" style="margin-top:0">
      <strong><?= h($txt('These codes are shown only once.', '这些恢复码只显示一次。')) ?></strong>
      <?= h($txt('If you lose your phone, each code can be used once instead of the 6-digit authenticator code.',
          '如果手机丢失，每个恢复码可以代替 6 位验证码使用一次。请立即复制并保存在安全的地方。')) ?>
    </div>
    <pre class="wrap code-block" style="user-select:all"><?= h(implode("
", $recoveryOnce)) ?></pre>
    <p class="hint"><?= h($txt('Each code works once. Keep them offline; anyone with a code can sign in.',
        '每个恢复码只能使用一次，请离线保存；拿到恢复码的人可以登录你的账号。')) ?></p>
    <form method="post" action="<?= h(url('account/security.php')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="recovery_ack">
      <p><input type="submit" class="btn btn-primary" value="<?= h($txt('I have saved these codes', '我已保存这些恢复码')) ?>"></p>
    </form>
  </div>
</div>
<?php endif; ?>

<?php if (!$ready): ?>
<div class="msg error"><?= h(t('totp.no_table')) ?></div>
<?php else: ?>

<table>
  <tr><th><?= h(t('totp.state')) ?></th><td>
      <?= $on
          ? '<span class="ok">' . h(t('totp.state_on', (string)($user['totp_at'] ?? ''))) . '</span>'
          : h(t('totp.state_off')) ?></td></tr>
  <tr><th><?= h(t('totp.account')) ?></th><td><?= h((string)$user['username']) ?></td></tr>
</table>

<?php if ($on): ?>
<h2><?= h($txt('Recovery codes', '恢复码')) ?></h2>
<p><?= h($txt('Unused recovery codes: ', '未使用的恢复码：')) ?><strong><?= (int)$recoveryLeft ?></strong></p>
<p class="hint"><?= h($txt('Use a recovery code instead of the authenticator code if you lose access to the app. Regenerating invalidates all old recovery codes.',
    '如果无法使用验证器，可用恢复码代替验证码登录。重新生成会使所有旧恢复码失效。')) ?></p>
<form method="post" action="<?= h(url('account/security.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="recovery_regenerate">
  <label for="code_recovery"><?= h(t('totp.code')) ?></label>
  <input type="text" id="code_recovery" name="code" maxlength="6" inputmode="numeric" autocomplete="one-time-code">
  <p><input type="submit" value="<?= h($txt('Regenerate recovery codes', '重新生成恢复码')) ?>"></p>
</form>

<h2><?= h(t('totp.turn_off')) ?></h2>
<p class="hint"><?= h(t('totp.turn_off_hint')) ?></p>
<form method="post" action="<?= h(url('account/security.php')) ?>">
<?= csrf_field() ?>
<input type="hidden" name="action" value="disable">
<label for="code_off"><?= h(t('totp.code')) ?></label>
<input type="text" id="code_off" name="code" maxlength="6" inputmode="numeric" autocomplete="one-time-code" value="">
<p><input type="submit" value="<?= h(t('totp.disable')) ?>"></p>
</form>

<?php elseif ($pending !== ''): ?>
<h2><?= h(t('totp.setup')) ?></h2>
<ol>
  <li><?= h(t('totp.step_app')) ?></li>
  <li><?= h(t('totp.step_secret')) ?> <code><?= h($pending) ?></code></li>
  <li><?= h(t('totp.step_uri')) ?></li>
</ol>
<pre class="wrap code-block"><?= h(totp_uri((string)$user['email'], $pending)) ?></pre>
<form method="post" action="<?= h(url('account/security.php')) ?>">
<?= csrf_field() ?>
<input type="hidden" name="action" value="confirm">
<label for="code_on"><?= h(t('totp.code')) ?></label>
<input type="text" id="code_on" name="code" maxlength="6" inputmode="numeric" autocomplete="one-time-code" value="">
<p><input type="submit" value="<?= h(t('totp.confirm')) ?>"></p>
</form>
<form method="post" action="<?= h(url('account/security.php')) ?>">
<?= csrf_field() ?>
<input type="hidden" name="action" value="cancel">
<p><input type="submit" value="<?= h(t('totp.cancel')) ?>"></p>
</form>

<?php else: ?>
<h2><?= h(t('totp.turn_on')) ?></h2>
<p class="hint"><?= h(t('totp.turn_on_hint')) ?></p>
<form method="post" action="<?= h(url('account/security.php')) ?>">
<?= csrf_field() ?>
<input type="hidden" name="action" value="begin">
<p><input type="submit" value="<?= h(t('totp.begin')) ?>"></p>
</form>
<?php endif; ?>

<p class="hint"><?= h(t('totp.recovery')) ?></p>
<?php endif; ?>

<p><a href="<?= h(url('account/index.php')) ?>"><?= h(t('account.back_to_console')) ?></a></p>
<?php
page_footer();
