<?php
declare(strict_types=1);

/**
 * freedns.my - the safety interstitial.
 *
 * When a name is flagged, its A record is pointed here instead of at the holder. Every visit shows this
 * warning; "continue" is a second request that redirects to the real target kept in safety_flags, so the
 * visitor always passes the warning first. Nothing here needs a session or a cookie.
 */

require __DIR__ . '/inc/bootstrap.php';

$zh   = function_exists('lang') && is_zh();
$L    = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

/* ?h= wins when given (useful for tests and for the nginx rewrite); otherwise the real Host header. */
$host = trim((string)($_GET['h'] ?? ''));
if ($host === '') {
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
}
$host = strtolower($host);
$host = preg_replace('/:\d+$/', '', $host);
$host = preg_replace('/^www\./', '', $host);

$flag = null;
if ($host !== '' && db_one("SHOW TABLES LIKE 'safety_flags'") !== null) {
    $flag = db_one('SELECT * FROM safety_flags WHERE host = ? AND enabled = 1 LIMIT 1', [$host]);
}

/* No flag for this host: nothing to warn about, so do not invent a warning. */
if ($flag === null) {
    if (!headers_sent()) {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>404</title>'
        . '<style>body{font:16px/1.7 "Courier New",monospace;padding:12vh 8vw}</style></head><body>'
        . '<h1>404</h1><p>' . ($zh ? '这里没有页面。' : 'Nothing here.') . '</p>'
        . '<p><a href="https://freedns.my/">freedns.my</a></p></body></html>';
    exit;
}

$target = (string)$flag['target'];
if (!preg_match('#^https?://#i', $target)) {
    $target = 'https://' . $target;
}

/* "continue" - the second request - goes to the real target. */
if (!empty($_GET['go'])) {
    try {
        db_query('UPDATE safety_flags SET hits = hits + 1, last_hit_at = NOW() WHERE id = ?', [(int)$flag['id']]);
        log_action('safety_continue', 'domain', (int)($flag['domain_id'] ?? 0), $host . ' -> ' . $target);
    } catch (Throwable $e) {
        // a hit counter must never stop the visitor
    }
    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
        header('Location: ' . $target, true, 302);
    }
    exit;
}

if (!headers_sent()) {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
}
$targetHost = (string)parse_url($target, PHP_URL_HOST);
?>
<!DOCTYPE html>
<html lang="<?= $zh ? 'zh-CN' : 'en' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= htmlspecialchars($L('Safety notice', '安全提示')) ?> — <?= htmlspecialchars($host) ?></title>
<style>
*{box-sizing:border-box}
body{margin:0;padding:8vh 6vw;background:#fff;color:#111;
     font:16px/1.75 "Courier New",Courier,ui-monospace,Menlo,monospace}
.box{max-width:44rem;margin:0 auto;border:2px solid #111;padding:1.6rem 1.8rem}
h1{font-size:1.35rem;margin:0 0 .8rem;line-height:1.35}
p{margin:.6rem 0}
.warn{background:#fff3cd;border:1px solid #b8860b;padding:.7em .9em;margin:1rem 0}
ul{margin:.6rem 0 .6rem 1.2em;padding:0}
li{margin:.25rem 0}
a{color:#0000EE}
.go{display:inline-block;margin-top:.4rem;padding:.5em .9em;border:1px solid #111;
    background:#f7f7f7;text-decoration:none;color:#111}
.go:hover{background:#eee}
.small{font-size:.9rem;color:#555}
hr{border:0;border-top:1px solid #ddd;margin:1.2rem 0}
</style>
</head>
<body>
<div class="box">

<h1><?= htmlspecialchars($L('FreeDns has flagged this name', 'FreeDns 检测到该域名可能存在问题')) ?></h1>

<div class="warn">
  <p><strong><?= htmlspecialchars($L(
      'FreeDns has detected a possible problem with this domain. We recommend that you do not continue.',
      'FreeDns 检测到该域名可能存在问题，建议您取消访问。'
  )) ?></strong></p>
</div>

<p><?= htmlspecialchars($L('Domain: ', '域名：')) ?><code><?= htmlspecialchars($host) ?></code></p>
<p class="small"><?= htmlspecialchars($L(
    'This name is registered under a suffix operated by freedns.my. Our automated checks flagged the site '
    . 'behind it, so we show this notice before you go on. Continuing is your decision.',
    '这个域名属于 freedns.my 运营的后缀。我们的自动检测在该站上发现了可疑内容，所以在您继续之前先显示这条提示。'
    . '是否继续由您决定。'
)) ?></p>

<hr>

<p><strong><?= htmlspecialchars($L('What you can do', '你可以怎么做')) ?></strong></p>
<ul>
  <li><?= htmlspecialchars($L('Close this page - nothing else is needed.', '关闭页面即可，不需要做别的。')) ?></li>
  <li><?= htmlspecialchars($L('If you go on, you leave freedns.my and reach the site itself.', '继续访问即离开 freedns.my，进入该站点本身。')) ?></li>
  <li><?= htmlspecialchars($L('If you think this warning is wrong, tell us: ', '如果你认为这个提示是错的，请告诉我们：')) ?>
      <a href="https://freedns.my/abuse.php" rel="noopener">freedns.my/abuse.php</a></li>
</ul>

<?php if ($targetHost !== '') : ?>
<p>
  <a class="go" href="?go=1" rel="noopener noreferrer nofollow">
    <?= htmlspecialchars($L('Continue to ' . $host . ' (unsafe)', '继续访问 ' . $host . '（不安全）')) ?>
  </a>
</p>
<p class="small"><?= htmlspecialchars($L('You will be sent to: ', '将跳转到：')) ?><?= htmlspecialchars($targetHost) ?></p>
<?php endif; ?>

<hr>
<p class="small">
  <a href="https://freedns.my/"><?= htmlspecialchars($L('Back to freedns.my', '返回 freedns.my')) ?></a>
  &middot; <a href="https://freedns.my/abuse.php"><?= htmlspecialchars($L('Report abuse', '举报滥用')) ?></a>
</p>

</div>
</body>
</html>