<?php
declare(strict_types=1);

/**
 * freedns.my - back office: signing in with a Cloudflare account (OAuth 2.0).
 *
 * The operator creates an OAuth client at Cloudflare (Manage Account -> OAuth clients). The client
 * needs the `user-details.read` scope, Authorization Code flow and this redirect URI:
 *   https://freedns.my/account/cloudflare-callback.php
 *
 * For a public login (any Cloudflare user), the client has to be made public and the client URL's
 * domain ownership verified; a private client only lets members of the Cloudflare account sign in.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Cloudflare sign-in');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));

    if ($action === 'save') {
        $postedId     = trim((string)($_POST['client_id'] ?? ''));
        $postedSecret = trim((string)($_POST['client_secret'] ?? ''));
        $postedRedir  = trim((string)($_POST['redirect_uri'] ?? ''));
        $enabled      = isset($_POST['enabled']) ? '1' : '0';
        $allow        = isset($_POST['allow_signup']) ? '1' : '0';
        $secretAfter  = $postedSecret !== '' ? $postedSecret : cfl_client_secret();

        if ($enabled === '1' && ($postedId === '' || $secretAfter === '')) {
            $errors[] = $L(
                'Store the Cloudflare Client ID and Client Secret before switching sign-in on.',
                '启用之前请先填写 Cloudflare Client ID 与 Client Secret。'
            );
        }
        if ($postedSecret !== '' && strlen($postedSecret) < 16) {
            $errors[] = $L('That Client Secret looks too short to be real.', '这个 Client Secret 看起来太短了，请检查。');
        }
        if ($errors === []) {
            set_setting('cloudflare_client_id', $postedId);
            if ($postedSecret !== '') {
                set_setting('cloudflare_client_secret', $postedSecret);
            }
            set_setting('cloudflare_redirect_uri', $postedRedir);
            set_setting('cloudflare_enabled', $enabled);
            set_setting('cloudflare_allow_signup', $allow);
            log_action('cloudflare_saved', 'settings', null, 'Cloudflare sign-in settings updated');
            flash($L('Saved. An empty secret field was left unchanged.', '已保存。密钥留空不会覆盖原值。'), 'ok');
            redirect('cloudflare-login.php');
        }
    }

    if ($action === 'clear_secret') {
        set_setting('cloudflare_client_secret', '');
        flash($L('Client secret cleared.', 'Client Secret 已清除。'), 'ok');
        redirect('cloudflare-login.php');
    }

    if ($action === 'check') {
        $probe = cfl_http('GET', CFL_OPENID_CONFIG, ['Accept: application/json']);
        if (!$probe['ok'] || !is_array($probe['data'])) {
            $errors[] = $L('Could not read the Cloudflare OpenID configuration: ', '读取 Cloudflare OpenID 配置失败：') . (string)$probe['error'];
        } else {
            $d = $probe['data'];
            flash($L(
                'Cloudflare reachable. issuer=' . (string)($d['issuer'] ?? '')
                . ' · endpoints=' . (string)($d['authorization_endpoint'] ?? '') . ' / ' . (string)($d['token_endpoint'] ?? ''),
                'Cloudflare 可达。issuer=' . (string)($d['issuer'] ?? '')
                . ' · endpoints=' . (string)($d['authorization_endpoint'] ?? '') . ' / ' . (string)($d['token_endpoint'] ?? '')
            ), 'ok');
            redirect('cloudflare-login.php');
        }
    }
}

$configured = cfl_configured();
$columns    = cfl_columns_ready();
$linked     = 0;
if ($columns) {
    try {
        $linked = (int)db_value("SELECT COUNT(*) FROM users WHERE cloudflare_id IS NOT NULL AND cloudflare_id <> ''", [], 0);
    } catch (Throwable $e) {
        $linked = 0;
    }
}

page_header($L('Cloudflare sign-in', 'Cloudflare 登录'));
?>
<h1><?= h($L('Cloudflare sign-in', 'Cloudflare 登录')) ?></h1>

<p class="small">
  <?= h($L(
      'Sign in with Cloudflare uses an OAuth client created under Cloudflare Manage Account → OAuth clients. '
      . 'Use Authorization Code flow, token authentication client_secret_basic, and the scope User Details Read '
      . '(user-details.read). The e-mail and name come from the Cloudflare API /user endpoint; Cloudflare does '
      . 'not mark the address as verified there, so an existing local account is never linked automatically by '
      . 'e-mail — the holder signs in first and links it under Linked accounts.',
      'Cloudflare 登录使用 Cloudflare 后台「Manage Account → OAuth clients」创建的 OAuth 客户端。'
      . '流程选 Authorization Code，Token 认证选 client_secret_basic，权限勾选 User Details Read（user-details.read）。'
      . '邮箱和姓名来自 Cloudflare API 的 /user 接口；Cloudflare 不返回「邮箱已验证」标记，'
      . '所以已有本站账号不会仅凭邮箱自动绑定——用户需先用原方式登录，再到「关联账户」里绑定。'
  )) ?>
</p>

<?= error_list($errors) ?>

<div class="msg <?= ($configured && cfl_enabled() && $columns) ? 'ok' : 'info' ?>">
  <?= ($configured && cfl_enabled() && $columns)
      ? h($L('Configured and switched on · accounts linked: ', '已配置并启用 · 已绑定账号：') . $linked)
      : h($L('Not fully configured yet: fill in the Client ID and secret, import the SQL, then switch it on.',
             '还没配置完整：请填写 Client ID 与密钥、导入 SQL，然后勾选启用。')) ?>
  <?php if (!$columns): ?>
    <br><span class="err"><?= h($L('Missing columns: import upgrade-cloudflare-oauth.sql first.', '数据库缺列：请先导入 upgrade-cloudflare-oauth.sql。')) ?></span>
  <?php endif; ?>
</div>

<h2><?= h($L('Redirect URI to register at Cloudflare', '要在 Cloudflare 登记的回调地址')) ?></h2>
<pre class="code-block"><?= h(cfl_redirect_uri()) ?></pre>

<form method="post" action="<?= h(url('admin/cloudflare-login.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <p>
    <input type="checkbox" id="enabled" name="enabled" value="1"<?= cfl_enabled() ? ' checked' : '' ?>>
    <label class="inline" for="enabled"><?= h($L('Offer "Sign in with Cloudflare" in the console', '在用户控制台提供「使用 Cloudflare 登录」')) ?></label>
  </p>
  <p>
    <input type="checkbox" id="allow_signup" name="allow_signup" value="1"<?= cfl_allow_signup() ? ' checked' : '' ?>>
    <label class="inline" for="allow_signup"><?= h($L('Create a new account when the Cloudflare e-mail is not registered yet', 'Cloudflare 邮箱尚未注册时自动创建新账号')) ?></label>
  </p>
  <p>
    <label for="client_id"><?= h($L('Client ID', '客户端 ID')) ?></label>
    <input type="text" id="client_id" name="client_id" maxlength="190" value="<?= h(cfl_client_id()) ?>">
  </p>
  <p>
    <label for="client_secret"><?= h($L('Client Secret', '客户端密钥')) ?></label>
    <input type="password" id="client_secret" name="client_secret" maxlength="190" autocomplete="new-password"
           placeholder="<?= cfl_client_secret() !== '' ? h($L('saved - leave blank to keep', '已保存 - 留空不修改')) : h($L('not set', '未设置')) ?>">
  </p>
  <p>
    <label for="redirect_uri"><?= h($L('Redirect URI (blank = the default above)', '回调地址（留空 = 用上面的默认值）')) ?></label>
    <input type="text" id="redirect_uri" name="redirect_uri" maxlength="255" value="<?= h(cfl_setting('redirect_uri')) ?>">
  </p>
  <p><input type="submit" value="<?= h($L('Save', '保存')) ?>"></p>
</form>

<form method="post" action="<?= h(url('admin/cloudflare-login.php')) ?>" style="margin-bottom:1em">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="check">
  <input type="submit" value="<?= h($L('Check that Cloudflare is reachable', '检查 Cloudflare 是否可达')) ?>">
</form>

<form method="post" action="<?= h(url('admin/cloudflare-login.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="clear_secret">
  <input type="submit" value="<?= h($L('Clear the stored secret', '清除已保存的密钥')) ?>">
</form>

<h2><?= h($L('Cloudflare OAuth client checklist', 'Cloudflare OAuth 客户端设置清单')) ?></h2>
<ul class="small">
  <li><?= h($L('Manage Account → OAuth clients → Create client.', 'Cloudflare 后台 → Manage Account → OAuth clients → Create client。')) ?></li>
  <li><?= h($L('Response type: code · Grant type: authorization_code · Token authentication: client_secret_basic.',
             'Response type 选 code · Grant type 选 authorization_code · Token authentication 选 client_secret_basic。')) ?></li>
  <li><?= h($L('Redirect URL: the URI shown above (https://freedns.my/account/cloudflare-callback.php).',
             'Redirect URL 填上面显示的地址（https://freedns.my/account/cloudflare-callback.php）。')) ?></li>
  <li><?= h($L('Required scope: User Details Read (user-details.read). No other scope is needed for sign-in.',
             'Required scope 勾 User Details Read（user-details.read），登录不需要其它 scope。')) ?></li>
  <li><?= h($L('For the public sign-in button: set Client URL to https://freedns.my, make the client public, and complete the TXT domain-verification record Cloudflare shows.',
             '要让所有用户都能用：Client URL 填 https://freedns.my，把客户端改成 Public，并按 Cloudflare 提示添加域名验证 TXT 记录。')) ?></li>
  <li><?= h($L('Private clients only allow members of the same Cloudflare account to authorise — fine for testing, not for users.',
             'Private 客户端只允许同一个 Cloudflare 账号的成员授权——可用来测试，但不能给普通用户用。')) ?></li>
</ul>

<h2><?= h($L('Endpoints used', '使用的端点')) ?></h2>
<pre class="code-block" style="overflow:auto"><?php
    $lines = [
        'authorize   ' . CFL_AUTH_URL,
        'token       ' . CFL_TOKEN_URL,
        'profile     ' . CFL_USER_URL,
        'scope       ' . CFL_SCOPE,
        'redirect    ' . cfl_redirect_uri(),
    ];
    echo h(implode("\n", $lines));
?></pre>
<?php
page_footer();
