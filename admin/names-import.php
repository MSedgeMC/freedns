<?php
declare(strict_types=1);

/**
 * freedns.my - back office: take a names file into the registry.
 *
 * The repository keeps data/names.txt, one "name,owner-address" per line, and a change to it is reviewed
 * as a pull request. This page turns such a file into reality: every line is queued against its address,
 * and a name whose address already has an account is activated at once.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Import names');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors = [];
$report = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $text = trim((string)($_POST['lines'] ?? ''));

    /* an uploaded file wins when one was sent */
    if (isset($_FILES['file']) && is_array($_FILES['file']) && (int)($_FILES['file']['error'] ?? 1) === 0) {
        $tmp = (string)($_FILES['file']['tmp_name'] ?? '');
        if ($tmp !== '' && is_readable($tmp)) {
            $text = trim((string)file_get_contents($tmp));
        }
    }

    if ($text === '') {
        $errors[] = $L('Paste the file or choose it first.', '请先粘贴内容或选择文件。');
    } else {
        $byEmail = [];
        foreach (preg_split('/[\r\n]+/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '//') || str_starts_with($line, '#')) {
                continue;
            }
            $comma = strrpos($line, ',');
            if ($comma === false) {
                continue;
            }
            $name  = strtolower(trim(substr($line, 0, $comma)));
            $email = strtolower(trim(substr($line, $comma + 1)));
            if ($name === '' || !valid_email_addr($email)) {
                $report[] = 'skip ' . $line;
                continue;
            }
            $byEmail[$email][] = $name;
        }

        $queued = 0;
        $activated = 0;
        foreach ($byEmail as $email => $names) {
            $result = claim_add_names((string)$email, implode("\n", $names), '', (string)$admin['username']);
            $queued += (int)$result['added'];
            foreach ($result['skipped'] as $n => $why) {
                $report[] = 'skip ' . $n . ': ' . $why;
            }

            $user = db_one('SELECT * FROM users WHERE email_lower = ?', [$email]);
            if ($user !== null) {
                $activated += claim_activate_for_user($user);
            }
        }

        log_action('names_imported', 'settings', null, 'queued ' . $queued . ', activated ' . $activated);
        flash($L($queued . ' name(s) queued, ' . $activated . ' activated immediately.',
            '已预留 ' . $queued . ' 个域名，立即生效 ' . $activated . ' 个。'), 'ok');
    }
}

page_header($L('Import names', '导入域名清单'));
?>
<h1><?= h($L('Import names', '导入域名清单')) ?></h1>

<p class="small">
  <?= h($L(
      'Paste data/names.txt (or upload it). Lines look like "alice.pvf.cc,alice@example.com"; lines starting '
      . 'with // or # are ignored. Names whose address already has an account are activated on the spot.',
      '粘贴或上传 data/names.txt。每行形如「alice.pvf.cc,alice@example.com」；以 // 或 # 开头的行忽略。'
      . '如果该邮箱已注册账号，域名会立即生效。'
  )) ?>
</p>

<?= error_list($errors) ?>

<?php if ($report !== []): ?>
<div class="msg info"><pre style="margin:0;white-space:pre-wrap"><?= h(implode("\n", array_slice($report, 0, 100))) ?></pre></div>
<?php endif; ?>

<form method="post" action="<?= h(url('admin/names-import.php')) ?>" enctype="multipart/form-data">
  <?= csrf_field() ?>
  <p>
    <label for="lines"><?= h($L('File contents', '文件内容')) ?></label>
    <textarea id="lines" name="lines" rows="14" placeholder="// freedns.my - names in this registry&#10;alice.pvf.cc,alice@example.com"><?= h((string)($_POST['lines'] ?? '')) ?></textarea>
  </p>
  <p>
    <label for="file"><?= h($L('...or upload names.txt', '...或上传 names.txt')) ?></label>
    <input type="file" id="file" name="file" accept=".txt,text/plain">
  </p>
  <p><input type="submit" value="<?= h($L('Import', '导入')) ?>"></p>
</form>

<p class="small">
  <?= h($L('To produce a fresh file from the database:', '要从数据库生成最新清单：')) ?>
  <code>php tools-export-names.php</code>
</p>
<?php
page_footer();