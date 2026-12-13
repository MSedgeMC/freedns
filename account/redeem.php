<?php
declare(strict_types=1);

/**
 * freedns.my - unified redemption window.
 *
 * One input accepts:
 *   STAR-… / INV-…  STAR credit
 *   QUOTA-…         extra domain quota
 *   PERM-…          permanent-domain voucher (optionally restricted to one suffix)
 *   SRV-…           server voucher (generic or for one product)
 * Legacy FD- permanent/server vouchers are accepted here as well.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

fd_start_session();
$user = require_user();
$zh   = function_exists('is_zh') && is_zh();
$txt  = static fn(string $zhText, string $enText): string => $zh ? $zhText : $enText;

$errors = [];
$legacyVoucher = null;
$recent = [];
if (function_exists('redeem_code_table_ready') && redeem_code_table_ready()) {
    try {
        $recent = db_all(
            "SELECT code, type, stars, quota, suffix, status, used_at
               FROM redeem_codes WHERE used_by = ? ORDER BY used_at DESC, id DESC LIMIT 20",
            [(int)$user['id']]
        );
    } catch (Throwable $e) {
        $recent = [];
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? 'redeem');
    $submittedCode = (string)($_POST['code'] ?? '');
    $code = function_exists('redeem_code_normalize')
        ? redeem_code_normalize((string)($_POST['code'] ?? ''))
        : strtoupper(trim((string)($_POST['code'] ?? '')));

    if ($action === 'legacy_domain') {
        $domainId = (int)($_POST['domain_id'] ?? 0);
        $result = star_voucher_use_domain($user, $code, $domainId);
        if (!empty($result['ok'])) {
            flash($txt('兑换成功，域名已永久有效：', 'Redeemed; the domain is now permanent: ')
                . (string)$result['domain'], 'ok');
            redirect(url('account/redeem.php'));
        }
        $errors[] = match ((string)$result['error']) {
            'missing' => $txt('兑换券不存在。', 'That voucher does not exist.'),
            'owner'   => $txt('这张兑换券不属于你的账号。', 'That voucher belongs to another account.'),
            'kind'    => $txt('这张券不能用于域名永久升级。', 'That voucher cannot upgrade a domain.'),
            'used'    => $txt('这张兑换券已经用过了。', 'That voucher has already been used.'),
            'expired' => $txt('这张兑换券已过期。', 'That voucher has expired.'),
            'already' => $txt('这个域名已经是永久有效的。', 'That domain is already permanent.'),
            'status'  => $txt('只有生效中的域名可以升级。', 'Only active names can be upgraded.'),
            'suffix'  => $txt('这张券只能用于指定的后缀。', 'This voucher is limited to a different suffix.'),
            default   => $txt('兑换失败，请稍后再试。', 'The redemption failed; try later.'),
        };
    } else {
        if ($code === '') {
            $errors[] = $txt('请输入兑换码。', 'Enter a redemption code.');
        } else {
            $result = redeem_code_redeem($user, $code);
            if (!empty($result['ok'])) {
                $kind = (string)$result['type'];
                $voucherCode = (string)($result['voucher_code'] ?? '');
                if ($kind === 'perm' || $kind === 'server') {
                    $_SESSION['fd_redeem_success'] = [
                        'kind' => $kind,
                        'voucher_code' => $voucherCode,
                        'restrict_suffix' => (string)($result['restrict_suffix'] ?? ''),
                        'voucher_quantity' => (int)($result['voucher_quantity'] ?? 1),
                    ];
                } else {
                    flash($kind === 'star'
                        ? $txt('兑换成功，已增加 ' . (int)$result['stars'] . ' STAR。',
                            'Redeemed: ' . (int)$result['stars'] . ' STAR added.')
                        : ($kind === 'invite'
                            ? $txt('邀请奖励已到账：+' . (int)$result['stars'] . ' STAR。',
                                'Invite reward received: +' . (int)$result['stars'] . ' STAR.')
                            : $txt('兑换成功，配额已增加 ' . (int)$result['quota'] . ' 个。',
                                'Redeemed: ' . (int)$result['quota'] . ' quota slot(s) added.')),
                        'ok');
                }
                redirect(url('account/redeem.php'));
            }
            if ((string)$result['error'] === 'not_found') {
                $voucher = function_exists('star_voucher_lookup') ? star_voucher_lookup($code) : null;
                if ($voucher === null) {
                    $errors[] = $txt('兑换码不存在，请检查后重试。', 'That code does not exist; check it and try again.');
                } elseif ((int)$voucher['user_id'] !== (int)$user['id']) {
                    $errors[] = $txt('这张兑换券不属于你的账号。', 'That voucher belongs to another account.');
                } elseif ((string)$voucher['status'] !== 'unused') {
                    $errors[] = $txt('这张兑换券已经用过了。', 'That voucher has already been used.');
                } elseif ((string)$voucher['kind'] === 'server') {
                    $used = star_voucher_use_server($user, $code);
                    if (!empty($used['ok'])) {
                        flash($txt('服务器兑换券已使用，订单已提交：', 'Server voucher used; order submitted: ')
                            . (string)$used['product'], 'ok');
                        redirect(url('account/redeem.php'));
                    }
                    $errors[] = $txt('服务器券兑换失败，请到 STAR 商城使用，或稍后重试。',
                        'The server voucher could not be used here; try it in the STAR shop.');
                } elseif ((string)$voucher['kind'] === 'domain_permanent') {
                    $legacyVoucher = $voucher;
                } else {
                    $errors[] = $txt('暂不支持这种兑换券。', 'This voucher type is not supported here.');
                }
            } else {
                $errors[] = match ((string)$result['error']) {
                    'empty'    => $txt('请输入兑换码。', 'Enter a redemption code.'),
                    'used'     => $txt('这个兑换码已经使用过了。', 'This code has already been used.'),
                    'already_used' => $txt('你已经用这个码兑换过了，不能重复兑换。', 'You have already redeemed this code once.'),
                    'disabled' => $txt('这个兑换码已被停用。', 'This code has been disabled.'),
                    'expired'  => $txt('这个兑换码已过期。', 'This code has expired.'),
                    default    => $txt('兑换失败，请稍后再试。', 'The redemption failed; try later.'),
                };
            }
        }
    }
}

$domains = [];
if ($legacyVoucher !== null) {
    foreach (user_domains($user) as $candidate) {
        if ((string)($candidate['status'] ?? '') !== 'active' || trim((string)($candidate['expires_at'] ?? '')) === '') {
            continue;
        }
        $restrict = trim((string)($legacyVoucher['restrict_suffix'] ?? ''));
        if ($restrict !== '' && strcasecmp((string)($candidate['zone'] ?? ''), $restrict) !== 0) {
            continue;
        }
        $domains[] = $candidate;
    }
}

$success = $_SESSION['fd_redeem_success'] ?? null;
unset($_SESSION['fd_redeem_success']);
$balance = function_exists('star_balance') ? star_balance((int)$user['id']) : 0;

page_header($txt('兑换中心', 'Redeem a code'));
?>
<div class="vc-page-head">
  <div>
    <h1><?= h($txt('兑换中心', 'Redeem a code')) ?></h1>
    <p class="sub"><?= h($txt('输入兑换码，即可兑换 STAR、配额、永久域名券或服务器券。',
        'Enter a code to redeem STAR, domain quota, a permanent-domain voucher or a server voucher.')) ?></p>
  </div>
  <div class="vc-page-head-stats">
    <span class="vc-pill vc-pill-ok"><?= h($txt('余额', 'Balance')) ?>: <?= (int)$balance ?> STAR</span>
    <a class="btn btn-outline btn-sm" href="<?= h(url('account/shop.php')) ?>"><?= h($txt('返回 STAR 商城', 'Back to STAR shop')) ?></a>
  </div>
</div>

<?= error_list($errors) ?>

<?php if (is_array($success)): ?>
<?php
$fdIsPerm = (string)$success['kind'] === 'perm';
$fdQty = $fdIsPerm ? max(1, (int)($success['voucher_quantity'] ?? 1)) : 1;
?>
<div class="vc-card fd-voucher-success" id="redeem-success">
  <div class="vc-card-head">
    <h2><?= h($fdIsPerm ? $txt('永久域名券已到账', 'Permanent-domain vouchers ready')
        : $txt('服务器券已到账', 'Server voucher ready')) ?></h2>
    <span class="vc-pill vc-pill-warn"><?= h($txt('只显示一次', 'shown once')) ?></span>
  </div>
  <div class="vc-card-body">
    <div class="fd-voucher-warn">
      <strong><?= h($txt('请立即保存兑换码', 'Save the code now')) ?></strong><br>
      <?= h($txt('离开或刷新本页面后，兑换码不会再显示。请复制保存，或使用邮件中收到的副本。',
          'Once you leave or refresh this page the code is no longer shown. Copy it now, or use the copy in the e-mail.')) ?>
    </div>
    <div class="fd-voucher-codebox">
      <span class="fd-voucher-code-label"><?= h($txt('你的兑换码', 'Your voucher code')) ?></span>
      <code id="fd-voucher-code"><?= h((string)$success['voucher_code']) ?></code>
      <button type="button" class="btn btn-primary btn-sm" id="fd-voucher-copy"><?= h($txt('复制兑换码', 'Copy code')) ?></button>
    </div>
    <div class="fd-voucher-meta">
      <span><strong><?= h($txt('类型', 'Type')) ?></strong>
        <?= h($fdIsPerm ? $txt('永久域名券', 'permanent-domain voucher') : $txt('服务器券', 'server voucher')) ?></span>
      <?php if ($fdIsPerm): ?>
        <span><strong><?= h($txt('数量', 'Quantity')) ?></strong><?= (int)$fdQty ?> <?= h($txt('张', 'voucher(s)')) ?></span>
        <span><strong><?= h($txt('使用方式', 'How to use')) ?></strong><?= h($txt('同一码可在商城使用 ' . (int)$fdQty . ' 次，每次升级一个域名。',
            'The same code can be used ' . (int)$fdQty . ' time(s), one domain per use.')) ?></span>
      <?php endif; ?>
      <?php if (!empty($success['restrict_suffix'])): ?>
        <span><strong><?= h($txt('限定后缀', 'Suffix')) ?></strong>.<?= h((string)$success['restrict_suffix']) ?></span>
      <?php endif; ?>
    </div>
    <div class="fd-voucher-actions">
      <a class="btn btn-primary" href="<?= h(url('account/shop.php')) ?>#voucher-use"><?= h($txt('去商城使用', 'Use in the shop')) ?></a>
      <a class="btn btn-outline" href="<?= h(url('account/redeem.php')) ?>"><?= h($txt('返回兑换中心', 'Back to redeem')) ?></a>
    </div>
    <p class="hint"><?= h($txt('如果兑换码丢失，请联系站长；邮件只发送一次。',
        'If the code is lost, contact the operator; the e-mail is only sent once.')) ?></p>
  </div>
</div>
<script>
(function () {
  var btn = document.getElementById('fd-voucher-copy');
  var code = document.getElementById('fd-voucher-code');
  if (!btn || !code) { return; }
  btn.addEventListener('click', function () {
    var text = code.textContent || '';
    var done = function () {
      var old = btn.textContent;
      btn.textContent = <?= json_encode($txt('已复制', 'Copied'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
      setTimeout(function () { btn.textContent = old; }, 1800);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(done).catch(function () {
        var r = document.createRange(); r.selectNodeContents(code);
        var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(r);
        document.execCommand('copy'); done();
      });
    } else {
      var r = document.createRange(); r.selectNodeContents(code);
      var sel = window.getSelection(); sel.removeAllRanges(); sel.addRange(r);
      document.execCommand('copy'); done();
    }
  });
})();
</script>
<?php endif; ?>

<div class="vc-two">
  <div class="vc-card">
    <div class="vc-card-head"><h2><?= h($txt('输入兑换码', 'Enter a code')) ?></h2></div>
    <div class="vc-card-body">
      <form method="post" action="<?= h(url('account/redeem.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="redeem">
        <label for="redeem_code"><?= h($txt('兑换码', 'Redemption code')) ?></label>
        <input type="text" id="redeem_code" name="code" maxlength="64" required autocomplete="off"
               placeholder="STAR-XXXX-XXXX / PERM-XXXX-XXXX / SRV-XXXX-XXXX">
        <p class="hint"><?= h($txt('每个兑换码只能使用一次；请留意有效期。',
            'Each code can be used once; check its expiry date.')) ?></p>
        <p><input type="submit" class="btn btn-primary" value="<?= h($txt('立即兑换', 'Redeem')) ?>"></p>
      </form>
    </div>
  </div>

  <div class="vc-card">
    <div class="vc-card-head"><h2><?= h($txt('可兑换内容', 'What codes can contain')) ?></h2></div>
    <div class="vc-card-body">
      <p class="vc-note"><?= h($txt('同一窗口支持以下类型：', 'One window accepts the following:')) ?></p>
      <ul>
        <li><code>STAR-</code> — <?= h($txt('固定数量 STAR', 'a fixed amount of STAR')) ?></li>
        <li><code>INV-</code> — <?= h($txt('邀请奖励 STAR', 'invite-reward STAR')) ?></li>
        <li><code>QUOTA-</code> — <?= h($txt('额外域名配额', 'extra domain quota')) ?></li>
        <li><code>PERM-</code> — <?= h($txt('永久域名券', 'permanent-domain voucher')) ?></li>
        <li><code>SRV-</code> — <?= h($txt('服务器券', 'server voucher')) ?></li>
        <li><code>FD-</code> — <?= h($txt('兼容现有永久/服务器券', 'existing permanent/server vouchers')) ?></li>
      </ul>
    </div>
  </div>
</div>

<?php if ($legacyVoucher !== null): ?>
<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($txt('选择要升级的域名', 'Choose a domain to upgrade')) ?></h2></div>
  <div class="vc-card-body">
    <p><?= h($txt('已识别到一张旧版永久域名券，请选择域名完成升级。',
        'The legacy permanent-domain voucher was recognised; choose a domain to finish.')) ?></p>
    <?php if ($domains === []): ?>
      <p class="vc-note"><?= h($txt('你名下没有可升级的生效域名。', 'You have no active renewable names.')) ?></p>
    <?php else: ?>
      <form method="post" action="<?= h(url('account/redeem.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="legacy_domain">
        <input type="hidden" name="code" value="<?= h($submittedCode) ?>">
        <label for="legacy_domain"><?= h($txt('域名', 'Domain')) ?></label>
        <select id="legacy_domain" name="domain_id" required>
          <?php foreach (array_slice($domains, 0, 100) as $candidate): ?>
            <option value="<?= (int)$candidate['id'] ?>"><?= h((string)$candidate['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <p><input type="submit" class="btn btn-primary" value="<?= h($txt('使用旧版永久券', 'Use the legacy permanent voucher')) ?>"></p>
      </form>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($txt('最近兑换记录', 'Recent redemptions')) ?></h2></div>
  <div class="vc-card-body">
    <?php if ($recent === []): ?>
      <p class="vc-note"><?= h($txt('还没有兑换记录。', 'Nothing redeemed yet.')) ?></p>
    <?php else: ?>
      <table>
        <tr><th><?= h($txt('类型', 'Type')) ?></th><th><?= h($txt('内容', 'Value')) ?></th><th><?= h($txt('时间', 'When')) ?></th></tr>
        <?php foreach ($recent as $row): ?>
        <tr>
          <td><?= h((string)$row['type']) ?></td>
          <td>
            <?php if ((string)$row['type'] === 'star' || (string)$row['type'] === 'invite'): ?>
              +<?= (int)$row['stars'] ?> STAR
            <?php elseif ((string)$row['type'] === 'quota'): ?>
              +<?= (int)$row['quota'] ?> <?= h($txt('配额', 'quota')) ?>
            <?php else: ?>
              <?= h($row['suffix'] ? '.' . (string)$row['suffix'] : $txt('通用', 'general')) ?>
            <?php endif; ?>
          </td>
          <td class="small"><?= h((string)($row['used_at'] ?? '')) ?></td>
        </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </div>
</div>

<?php
page_footer();
