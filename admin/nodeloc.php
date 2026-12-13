<?php
declare(strict_types=1);

/**
 * freedns.my - back office: signing in with NodeLoc (OpenID Connect).
 *
 * The provider publishes its endpoints at /.well-known/openid-configuration, so this page only needs the
 * client id, the client secret and (optionally) the redirect URI and scopes shown to the operator.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('NodeLoc sign-in');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));

    if ($action === 'save') {
        set_setting('nodeloc_client_id', trim((string)($_POST['client_id'] ?? '')));
        if (trim((string)($_POST['client_secret'] ?? '')) !== '') {
            set_setting('nodeloc_client_secret', (string)$_POST['client_secret']);
        }
        set_setting('nodeloc_redirect_uri', trim((string)($_POST['redirect_uri'] ?? '')));
        set_setting('nodeloc_scopes', trim((string)($_POST['scopes'] ?? 'openid profile email')));
        log_action('nodeloc_saved', 'settings', null, 'NodeLoc sign-in settings updated');
        flash($L('Saved. An empty secret field was left unchanged.', '已保存。密钥留空的不会覆盖原值。'), 'ok');
        redirect('nodeloc.php');
    }

    if ($action === 'clear_secret') {
        set_setting('nodeloc_client_secret', '');
        flash($L('Client secret cleared.', 'client_secret 已清除。'), 'ok');
        redirect('nodeloc.php');
    }

    if ($action === 'check') {
        $disco = nodeloc_http('GET', nodeloc_issuer() . '/.well-known/openid-configuration', ['Accept: application/json']);
        if (!$disco['ok'] || !is_array($disco['data'])) {
            $errors[] = $L('Could not read the provider configuration: ', '读取服务商配置失败：') . (string)$disco['error'];
        } else {
            $d = $disco['data'];
            flash($L(
                'Provider reachable. issuer=' . (string)($d['issuer'] ?? '')
                . ' · scopes=' . implode(' ', (array)($d['scopes_supported'] ?? []))
                . ' · PKCE=' . (isset($d['code_challenge_methods_supported']) ? implode(',', (array)$d['code_challenge_methods_supported']) : 'n/a'),
                '服务商可达。issuer=' . (string)($d['issuer'] ?? '')
                . ' · scopes=' . implode(' ', (array)($d['scopes_supported'] ?? []))
                . ' · PKCE=' . (isset($d['code_challenge_methods_supported']) ? implode(',', (array)$d['code_challenge_methods_supported']) : 'n/a')
            ), 'ok');
            redirect('nodeloc.php');
        }
    }
}

$configured = nodeloc_configured();
$cursor  = (int)db_value('SELECT COUNT(*) FROM users WHERE nodeloc_id IS NOT NULL', [], 0);

page_header($L('NodeLoc sign-in', 'NodeLoc 登录'));
?>
<h1><?= h($L('NodeLoc sign-in', 'NodeLoc 登录')) ?></h1>

<p class="small">
  <?= h($L(
      'OpenID Connect against nodeloc.com. Register this redirect URI at NodeLoc and paste the client id '
      . 'and secret below. The first sign-in creates a local account; an existing account with the same '
      . 'e-mail is linked instead of duplicated.',
      '使用 nodeloc.com 的 OpenID Connect。在 NodeLoc 后台登记下面的回调地址，然后把 client_id 与密钥填到这里。'
      . '第一次登录会自动建号；如果邮箱已存在则绑定到已有账号，不会重复建号。'
  )) ?>
</p>

<?= error_list($errors) ?>

<div class="msg <?= $configured ? 'ok' : 'info' ?>">
  <?= $configured
      ? h($L('Configured · accounts linked: ', '已配置 · 已绑定账号：') . $cursor)
      : h($L('Not configured yet: fill in the client id and secret.', '还没配置：请填写 client_id 与密钥。')) ?>
</div>

<h2><?= h($L('Redirect URI to register at NodeLoc', '要在 NodeLoc 登记的回调地址')) ?></h2>
<pre class="code-block"><?= h(nodeloc_redirect_uri()) ?></pre>

<form method="post" action="<?= h(url('admin/nodeloc.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <p>
    <label for="client_id"><?= h($L('Client ID', '客户端 ID')) ?></label>
    <input type="text" id="client_id" name="client_id" maxlength="190" value="<?= h((string)setting('nodeloc_client_id', '')) ?>">
  </p>
  <p>
    <label for="client_secret"><?= h($L('Client secret', '客户端密钥')) ?></label>
    <input type="password" id="client_secret" name="client_secret" maxlength="190" autocomplete="new-password"
           placeholder="<?= (string)setting('nodeloc_client_secret', '') !== '' ? h($L('saved - leave blank to keep', '已保存 - 留空不修改')) : h($L('not set', '未设置')) ?>">
  </p>
  <p>
    <label for="redirect_uri"><?= h($L('Redirect URI (blank = the default above)', '回调地址（空 = 用上面的默认值）')) ?></label>
    <input type="text" id="redirect_uri" name="redirect_uri" maxlength="255" value="<?= h((string)setting('nodeloc_redirect_uri', '')) ?>">
  </p>
  <p>
    <label for="scopes"><?= h($L('Scopes', '权限范围')) ?></label>
    <input type="text" id="scopes" name="scopes" maxlength="190" value="<?= h((string)setting('nodeloc_scopes', 'openid profile email')) ?>">
  </p>
  <p><input type="submit" value="<?= h($L('Save', '保存')) ?>"></p>
</form>

<form method="post" action="<?= h(url('admin/nodeloc.php')) ?>" style="margin-bottom:1em">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="check">
  <input type="submit" value="<?= h($L('Check the provider', '检查服务商是否可达')) ?>">
</form>

<form method="post" action="<?= h(url('admin/nodeloc.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="clear_secret">
  <input type="submit" value="<?= h($L('Clear the stored secret', '清除已保存的密钥')) ?>">
</form>

<h2><?= h($L('Provider endpoints', '服务商端点')) ?></h2>
<pre class="code-block" style="overflow:auto"><?php
    $lines = [
        'issuer      ' . nodeloc_issuer(),
        'authorize   ' . nodeloc_issuer() . '/oauth-provider/authorize',
        'token       ' . nodeloc_issuer() . '/oauth-provider/token',
        'userinfo    ' . nodeloc_issuer() . '/oauth-provider/userinfo',
        'logout      ' . nodeloc_issuer() . '/oauth-provider/logout',
        'jwks        ' . nodeloc_issuer() . '/.well-known/jwks.json',
        'scopes      ' . nodeloc_scopes(),
    ];
    echo h(implode("\n", $lines));
?></pre>
<?php
page_footer();
