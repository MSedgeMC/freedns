<?php
declare(strict_types=1);

/**
 * freedns.my - console: an @vc.ci mailbox.
 *
 * Every verified account starts with one mailbox (the operator can raise that number per account in the
 * back office) and can gain one more by starring the GitHub repository. Mailboxes live on the local
 * BillionMail instance and are created immediately, with the password the holder chooses here.
 *
 * The page also repeats the webmail link and the IMAP/SMTP settings, so a client can be configured
 * without hunting through the panel.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

/* The @vc.ci mailbox service is withdrawn together with the vc.ci migration. */
if (function_exists('retired_page')) {
    retired_page('@vc.ci 邮箱');
}

fd_start_session();
$user = require_user();
$zh   = function_exists('is_zh') && is_zh();
$txt  = static fn(string $zhText, string $enText): string => $zh ? $zhText : $enText;

$mailDomain = strtolower(trim((string)setting('mail_domain', 'vc.ci')));
if ($mailDomain === '') {
    $mailDomain = 'vc.ci';
}
$sizeMb     = max(64, (int)setting('email_default_size_mb', '500'));
$defaultBox = max(0, (int)setting('email_default_boxes', '1'));
$starBonus  = max(0, (int)setting('email_star_bonus', '1'));
$webmail    = trim((string)setting('email_webmail_url', 'https://mail.jp.vc.ci/roundcube/'));
$clientHost = trim((string)setting('email_client_host', 'mail.jp.vc.ci'));
if ($clientHost === '') {
    $clientHost = 'mail.jp.vc.ci';
}
$serviceOn  = setting_bool('email_enabled', false) && bm_ready() && bm_key() !== '';

$ownQuota = $user['mailbox_quota'] ?? null;
$baseQuota = ($ownQuota !== null && (string)$ownQuota !== '' && (int)$ownQuota > 0)
    ? (int)$ownQuota : $defaultBox;
$bonusOn   = (int)($user['mailbox_bonus'] ?? 0) === 1;
$totalQuota = max(0, $baseQuota + ($bonusOn ? $starBonus : 0));

$errors = [];

/* ------------------------------------------------------------------ actions */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $serviceOn) {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create') {
        $local = strtolower(trim((string)($_POST['local_part'] ?? '')));
        $pass  = (string)($_POST['password'] ?? '');
        $pass2 = (string)($_POST['password2'] ?? '');
        $used  = (int)db_value("SELECT COUNT(*) FROM mail_boxes WHERE user_id = ? AND status IN ('active','pending')", [(int)$user['id']], 0);

        if ($local === '' || preg_match('/^[a-z0-9]([a-z0-9._-]{0,62}[a-z0-9])?$/', $local) !== 1) {
            $errors[] = $txt('邮箱前缀只能用字母、数字、点、下划线和短横线，且不能以符号开头或结尾。',
                'The part before @ may use letters, digits, dots, underscores and inner dashes only.');
        } elseif (strlen($local) < 3 || strlen($local) > 32) {
            $errors[] = $txt('邮箱前缀长度需要 3–32 个字符。', 'The part before @ must be 3-32 characters long.');
        } elseif (in_array($local, array_merge(['admin', 'postmaster', 'abuse', 'noreply', 'support'], function_exists('forbidden_prefixes') ? forbidden_prefixes() : []), true)
            || (function_exists('reserved_labels') && in_array($local, reserved_labels(), true))) {
            $errors[] = $txt('这个名字被保留，换一个前缀吧。', 'That name is reserved; pick another one.');
        } elseif ($used >= $totalQuota) {
            $errors[] = $txt('邮箱数量已达到上限。', 'Your mailbox allowance is already used up.');
        } elseif (strlen($pass) < 8) {
            $errors[] = $txt('密码至少 8 个字符。', 'The password must be at least 8 characters.');
        } elseif ($pass !== $pass2) {
            $errors[] = $txt('两次输入的密码不一致。', 'The two passwords do not match.');
        } else {
            $address = $local . '@' . $mailDomain;
            if (db_one('SELECT id FROM mail_boxes WHERE address = ? LIMIT 1', [$address]) !== null) {
                $errors[] = $txt('这个邮箱地址已经被使用了。', 'That address is already taken.');
            } else {
                $remote = bm_mailbox_create($address, $pass, $sizeMb);
                if (empty($remote['ok'])) {
                    $errors[] = $txt('邮件服务拒绝创建：', 'The mail server refused it: ') . $remote['error'];
                } else {
                    db_query(
                        "INSERT INTO mail_boxes (user_id, domain_id, local_part, address, size_mb, status, created_by, created_at, updated_at)
                         VALUES (?, NULL, ?, ?, ?, 'active', 'self', NOW(), NOW())",
                        [(int)$user['id'], $local, $address, $sizeMb]
                    );
                    $boxId = (int)db()->lastInsertId();
                    if (rainyun_crypto_ready()) {
                        db_query('UPDATE mail_boxes SET pass_cipher = ?, pass_set_at = NOW(), remote_state = ? WHERE id = ?',
                            [rainyun_encrypt($pass, 'mailbox:' . $boxId), 'created', $boxId]);
                    }
                    log_action('mailbox_self_created', 'mail', $boxId, $address . ' by ' . (string)$user['username']);
                    flash($txt('邮箱已创建：', 'Mailbox created: ') . $address, 'ok');
                    redirect(url('account/email.php'));
                }
            }
        }
    }

    if ($action === 'delete') {
        $box = db_one('SELECT * FROM mail_boxes WHERE id = ? AND user_id = ?', [(int)($_POST['id'] ?? 0), (int)$user['id']]);
        if ($box === null) {
            $errors[] = $txt('找不到这个邮箱。', 'That mailbox was not found.');
        } else {
            $remote = bm_mailbox_delete((string)$box['address']);
            if (empty($remote['ok'])) {
                $errors[] = $txt('邮件服务拒绝删除：', 'The mail server refused the deletion: ') . $remote['error'];
            } else {
                db_query('DELETE FROM mail_boxes WHERE id = ?', [(int)$box['id']]);
                log_action('mailbox_self_deleted', 'mail', (int)$box['id'], (string)$box['address'] . ' by ' . (string)$user['username']);
                flash($txt('邮箱已删除。', 'The mailbox has been deleted.'), 'ok');
                redirect(url('account/email.php'));
            }
        }
    }

    if ($action === 'star_bonus') {
        if ($bonusOn) {
            flash($txt('你已经通过 Star 获得过额外邮箱额度。', 'You already claimed the star bonus.'), 'info');
        } elseif (trim((string)($user['github_id'] ?? '')) === '') {
            $errors[] = $txt('请先绑定 GitHub 账户。', 'Link a GitHub account first.');
        } else {
            $check = github_current_user_star($user);
            if (empty($check['ok'])) {
                $errors[] = $check['error'] === 'token_missing' || $check['error'] === 'token_revoked'
                    ? $txt('GitHub 授权已失效，请重新授权 GitHub 后再试。', 'GitHub needs re-authorisation; link it again and try.')
                    : $txt('暂时无法校验 GitHub Star，请稍后再试。', 'The star could not be checked; try again later.');
            } elseif (empty($check['starred'])) {
                $errors[] = $txt(
                    '当前绑定的是 GitHub 账号 ' . (string)($user['github_login'] ?? '')
                        . '，它还没有 Star 仓库 ' . upgrade_repo() . '。请确认浏览器登录的是同一个 GitHub 账号，Star 后再试。',
                    'This site is linked to GitHub account ' . (string)($user['github_login'] ?? '')
                        . ', and that account has not starred ' . upgrade_repo()
                        . ' yet. Check that the browser is logged in as the same account, star the repo, then retry.');
            } else {
                db_query('UPDATE users SET mailbox_bonus = 1 WHERE id = ?', [(int)$user['id']]);
                log_action('mailbox_star_bonus', 'user', (int)$user['id'],
                    (string)$user['username'] . ' claimed +' . $starBonus . ' mailbox allowance');
                flash($txt('验证成功，邮箱额度 +' . $starBonus . '。', 'Verified: your mailbox allowance is +' . $starBonus . '.'), 'ok');
                redirect(url('account/email.php'));
            }
        }
    }
}

$boxes = [];
if ($serviceOn) {
    $boxes = db_all('SELECT * FROM mail_boxes WHERE user_id = ? AND status IN (\'active\',\'pending\') ORDER BY created_at ASC',
        [(int)$user['id']]) ?: [];
}
$used = count($boxes);

page_header($txt('邮箱', 'Email'));
?>
<div class="vc-page-head">
  <div>
    <h1><?= h($txt('我的邮箱', 'My mailboxes')) ?></h1>
    <p class="sub"><?= h($txt('@' . $mailDomain . ' 邮箱，随邮箱账号即时开通。', 'Mailboxes on @' . $mailDomain . ', created immediately.')) ?></p>
  </div>
  <span class="vc-pill <?= ($totalQuota > 0 && $used < $totalQuota) ? 'vc-pill-ok' : 'vc-pill-muted' ?>">
    <?= h($txt('额度', 'Allowance')) ?>: <?= (int)$used ?> / <?= (int)$totalQuota ?>
  </span>
</div>

<?= error_list($errors) ?>

<?php if (!$serviceOn): ?>
<div class="vc-card"><div class="vc-card-body">
  <p class="vc-note"><?= h($txt('邮箱服务暂未开放，请稍后再来。', 'The mailbox service is not open yet; come back later.')) ?></p>
</div></div>
<?php else: ?>

<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($txt('邮箱列表', 'Your mailboxes')) ?></h2></div>
  <div class="vc-card-body">
    <?php if ($boxes === []): ?>
      <p class="vc-note"><?= h($txt('还没有邮箱。', 'No mailbox yet.')) ?></p>
    <?php else: ?>
    <table>
      <tr>
        <th><?= h($txt('地址', 'Address')) ?></th>
        <th><?= h($txt('容量', 'Size')) ?></th>
        <th><?= h($txt('状态', 'Status')) ?></th>
        <th><?= h($txt('创建时间', 'Created')) ?></th>
        <th></th>
      </tr>
      <?php foreach ($boxes as $box): ?>
      <tr>
        <td><strong class="mono"><?= h((string)$box['address']) ?></strong></td>
        <td><?= (int)$box['size_mb'] ?> MB</td>
        <td><span class="vc-pill <?= (string)$box['status'] === 'active' ? 'vc-pill-ok' : 'vc-pill-warn' ?>"><?= h((string)$box['status']) ?></span></td>
        <td class="small"><?= h(format_date((string)$box['created_at'])) ?></td>
        <td class="actions">
          <form method="post" action="<?= h(url('account/email.php')) ?>" style="display:inline"
                onsubmit="return confirm('<?= h($txt('确定删除这个邮箱吗？', 'Delete this mailbox?')) ?>');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= (int)$box['id'] ?>">
            <input type="submit" class="btn btn-outline btn-sm" value="<?= h($txt('删除', 'Delete')) ?>">
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>
</div>

<?php if ($used < $totalQuota): ?>
<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($txt('创建邮箱', 'Create a mailbox')) ?></h2>
    <span class="small"><?= (int)$sizeMb ?> MB · <?= h($txt('免费', 'free')) ?></span></div>
  <div class="vc-card-body">
    <form method="post" action="<?= h(url('account/email.php')) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <div class="vc-field">
        <label for="local_part"><?= h($txt('邮箱前缀', 'Address')) ?></label>
        <div class="vc-input-group">
          <input id="local_part" name="local_part" type="text" maxlength="32" required
                 pattern="[a-z0-9][a-z0-9._-]*[a-z0-9]" autocomplete="off"
                 placeholder="<?= h($txt('你的名字', 'yourname')) ?>">
          <span class="vc-input-suffix">@<?= h($mailDomain) ?></span>
        </div>
      </div>
      <div class="vc-field">
        <label for="password"><?= h($txt('邮箱密码', 'Password')) ?></label>
        <input id="password" name="password" type="password" minlength="8" maxlength="190" required autocomplete="new-password">
      </div>
      <div class="vc-field">
        <label for="password2"><?= h($txt('再次输入密码', 'Repeat the password')) ?></label>
        <input id="password2" name="password2" type="password" minlength="8" maxlength="190" required autocomplete="new-password">
      </div>
      <p><input type="submit" class="btn btn-primary" value="<?= h($txt('立即创建', 'Create it')) ?>"></p>
    </form>
  </div>
</div>
<?php else: ?>
<div class="msg info"><?= h($txt('邮箱额度已经用完。Star 仓库可以再获得额度。', 'Your allowance is used up. Star the repository for one more.')) ?></div>
<?php endif; ?>

<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($txt('Star 获取额外额度', 'One more mailbox via GitHub')) ?></h2></div>
  <div class="vc-card-body">
    <?php if ($bonusOn): ?>
      <p class="vc-note"><span class="vc-pill vc-pill-ok"><?= h($txt('已获得', 'Claimed')) ?></span>
        <?= h($txt('你已经通过 Star 获得 +' . $starBonus . ' 个邮箱额度。', 'You already claimed +' . $starBonus . ' mailbox allowance by starring.')) ?></p>
    <?php else: ?>
      <?php $starLoginBanner = (string)($user['github_login'] ?? ''); ?>
      <?php if ($starLoginBanner !== ''): ?>
      <div class="star-login-warn">
        <div class="head">⚠️ <?= h($txt('请先登录 GitHub，再点 Star', 'Log in to GitHub before starring')) ?></div>
        <div class="body"><?= $txt('本站绑定的是 GitHub 账号 ', 'This site is linked to GitHub account ') ?><strong><?= h($starLoginBanner) ?></strong><?= h($txt(
            '。请确认 GitHub 页面右上角登录的是同一个账号；如果用的是其他账号，点 Star 本站不会识别。',
            '. Make sure the GitHub page is logged in as this same account; a star from any other account will not be recognised here.')) ?></div>
        <div class="acts">
          <a class="btn btn-sm" href="https://github.com/login" target="_blank" rel="noopener noreferrer"><?= h($txt('登录 GitHub', 'Log in to GitHub')) ?></a>
          <a class="btn btn-sm" href="<?= h(upgrade_repo_url()) ?>" target="_blank" rel="noopener noreferrer"><?= h($txt('打开仓库点 Star', 'Open the repo and star it')) ?></a>
          <a class="btn btn-sm" href="https://github.com/<?= h(rawurlencode($starLoginBanner)) ?>?tab=stars" target="_blank" rel="noopener noreferrer"><?= h($txt('查看该账号 Star', 'Check this account\'s stars')) ?></a>
        </div>
      </div>
      <?php endif; ?>
      <p class="vc-note"><?= h($txt(
          '给仓库 ' . upgrade_repo() . ' 点 Star，然后点下面的按钮验证，可再获得 ' . $starBonus . ' 个邮箱额度。',
          'Star ' . upgrade_repo() . ' on GitHub, then press the button: verify and gain ' . $starBonus . ' more mailbox slot(s).')) ?></p>
      <p><a class="btn btn-outline" href="<?= h(upgrade_repo_url()) ?>" target="_blank" rel="noopener noreferrer"><?= h($txt('打开 GitHub 仓库', 'Open the repository')) ?></a></p>
      <form method="post" action="<?= h(url('account/email.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="star_bonus">
        <p><input type="submit" class="btn btn-primary" value="<?= h($txt('验证 Star 并领取', 'Verify the star and claim')) ?>"></p>
      </form>
      <?php if (trim((string)($user['github_id'] ?? '')) === ''): ?>
      <p class="hint"><?= h($txt('还没有绑定 GitHub？', 'No GitHub account linked yet?')) ?>
        <a href="<?= h(url('account/github.php?action=link')) ?>"><?= h($txt('绑定 GitHub', 'Link GitHub')) ?></a></p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($txt('登录与客户端设置', 'Webmail and mail clients')) ?></h2></div>
  <div class="vc-card-body">
    <table class="data">
      <tr><th><?= h($txt('网页邮箱', 'Webmail')) ?></th>
        <td><a href="<?= h($webmail) ?>" target="_blank" rel="noopener noreferrer"><?= h($webmail) ?></a></td></tr>
      <tr><th>IMAP</th><td class="mono"><?= h($clientHost) ?> · 993 (SSL/TLS)</td></tr>
      <tr><th>SMTP</th><td class="mono"><?= h($clientHost) ?> · 465 (SSL/TLS) / 587 (STARTTLS)</td></tr>
      <tr><th><?= h($txt('用户名', 'Username')) ?></th><td><?= h($txt('完整的邮箱地址，例如 yourname@', 'The full address, e.g. yourname@') . $mailDomain) ?></td></tr>
    </table>
    <p class="hint"><?= h($txt('网页邮箱也可以用同样的邮箱地址和密码登录。', 'The webmail uses the same address and password.')) ?></p>
  </div>
</div>

<?php endif; ?>
<?php
page_footer();
