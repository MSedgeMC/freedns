<?php
declare(strict_types=1);

/**
 * freedns.my - back office: the safety interstitial.
 *
 * A flagged name answers from this server instead of from its holder: every visit lands on safety.php with
 * the warning and a "continue" link to the real target kept here. Two things must be true for that to work:
 * this list has the name, and the name's A record points at this server.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Safety interstitial');

$zh = function_exists('admin_lang') ? admin_lang() === 'zh' : false;
$L  = static function (string $en, string $zhText) use ($zh): string {
    return $zh ? $zhText : $en;
};

$errors = [];
$ready  = db_one("SHOW TABLES LIKE 'safety_flags'") !== null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));
    $id     = (int)($_POST['id'] ?? 0);

    if ($action === 'add') {
        $host   = strtolower(trim((string)($_POST['host'] ?? '')));
        $target = trim((string)($_POST['target'] ?? ''));
        $note   = trim((string)($_POST['note'] ?? ''));
        $host   = preg_replace('/:\d+$/', '', preg_replace('#^https?://#i', '', $host)) ?? $host;
        $host   = rtrim($host, '/');

        if ($host === '' || !str_contains($host, '.')) {
            $errors[] = $L('Enter the full host, for example dkm1.pvf.cc.', '请填写完整域名，例如 dkm1.pvf.cc。');
        } elseif ($target === '') {
            $errors[] = $L('Enter the site the visitor is sent to when they continue.', '请填写访客点“继续”后要去的地址。');
        } elseif (!$ready) {
            $errors[] = $L('Import upgrade-safety.sql first.', '请先导入 upgrade-safety.sql。');
        } else {
            $target = preg_match('#^https?://#i', $target) ? $target : 'http://' . $target;
            $domain = db_one('SELECT id FROM domains WHERE name = ? LIMIT 1', [$host]);
            try {
                db_query(
                    'INSERT INTO safety_flags (domain_id, host, target, note, enabled, hits, created_by, created_at)
                     VALUES (?, ?, ?, ?, 1, 0, ?, NOW())
                     ON DUPLICATE KEY UPDATE target = VALUES(target), note = VALUES(note), enabled = 1',
                    [$domain !== null ? (int)$domain['id'] : null, $host, $target,
                     $note === '' ? null : mb_substr($note, 0, 180), (string)$admin['username']]
                );
                /* One click, three steps: queue the flag, repoint the apex A at this server, and let the
                 * root cron write the nginx block (a www process cannot write into the panel's vhost dir). */
                $note = [];
                if ($domain !== null && function_exists('dnshe_request')
                    && publish_provider((string)$domain['zone']) === 'dnshe') {
                    $ref  = (int)($domain['provider_ref'] ?? 0);
                    $zone = (string)$domain['zone'];
                    $self = trim((string)@file_get_contents('https://ifconfig.me')) ?: (string)($_SERVER['SERVER_ADDR'] ?? '');
                    if ($ref > 0 && $self !== '') {
                        $list = dnshe_request('dns_records', 'list', ['subdomain_id' => $ref], 'GET', $zone);
                        foreach ((array)($list['data']['records'] ?? []) as $rec) {
                            $nm = strtolower((string)$rec['name']);
                            if (strtoupper((string)$rec['type']) === 'A' && str_starts_with($nm, strtolower($host))) {
                                dnshe_request('dns_records', 'delete', ['id' => (int)$rec['id']], 'POST', $zone);
                                usleep(900000);
                            }
                        }
                        $created = dnshe_request('dns_records', 'create', [
                            'subdomain_id' => $ref, 'type' => 'A', 'name' => '@',
                            'content' => $self, 'ttl' => 600,
                        ], 'POST', $zone);
                        $note[] = $created['ok']
                            ? $L('A record pointed here', 'A 记录已指向本机')
                            : $L('A record failed', 'A 记录失败');
                    }
                }
                $note[] = $L('vhost queued (applies within a minute)', 'vhost 已排队（1 分钟内生效）');
                try {
                    db_query('UPDATE safety_flags SET applied = 0, apply_note = NULL WHERE host = ?', [$host]);
                } catch (Throwable $e) {
                    // the column may not exist yet; the flag itself is saved
                }

                log_action('safety_flag_add', 'domain', $domain !== null ? (int)$domain['id'] : 0, $host . ' -> ' . $target);
                flash($L('Flagged: ' . implode('; ', $note), '已加入：' . implode('；', $note)), 'ok');
                redirect('safety.php');
            } catch (Throwable $e) {
                $errors[] = $L('Could not save it.', '保存失败。');
            }
        }
    }

    if (($action === 'toggle' || $action === 'delete') && $id > 0 && $ready) {
        if ($action === 'delete') {
            db_query('DELETE FROM safety_flags WHERE id = ?', [$id]);
        } else {
            db_query('UPDATE safety_flags SET enabled = 1 - enabled WHERE id = ?', [$id]);
        }
        flash($L('Done.', '已处理。'), 'ok');
        redirect('safety.php');
    }
}

$rows  = $ready ? db_all('SELECT * FROM safety_flags ORDER BY enabled DESC, id DESC LIMIT 300') : [];
$local = (string)($_SERVER['SERVER_ADDR'] ?? '');
$ip    = trim((string)@file_get_contents('https://ifconfig.me')) ?: $local;

page_header($L('Safety interstitial', '安全警告页'));
?>
<h1><?= h($L('Safety interstitial', '安全警告页')) ?></h1>

<p class="small">
  <?= h($L(
      'A flagged name answers from this server: the visitor sees the warning first, and "continue" sends them '
      . 'to the real target stored here. The name\'s A record has to point at this server for that to happen.',
      '被标记的域名由本服务器应答：访客先看到警告页，点“继续”才跳转到下面保存的真实地址。'
      . '前提是这个域名的 A 记录指向本服务器。'
  )) ?>
</p>

<?= error_list($errors) ?>

<?php if (!$ready): ?>
<div class="msg error"><?= h($L('Import upgrade-safety.sql first.', '请先导入 upgrade-safety.sql。')) ?></div>
<?php else: ?>

<div class="msg info">
  <?= h($L('This server answers on: ', '本服务器的地址：')) ?>
  <code><?= h($ip) ?></code>
  &middot; <?= h($L('nginx needs a server block for each flagged host pointing here.', '每个被标记的域名在 nginx 里需要一个 server 块指向这里。')) ?>
</div>

<h2><?= h($L('Flag a name', '新增警告')) ?></h2>
<form method="post" action="<?= h(url('admin/safety.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="add">
  <p>
    <label for="host"><?= h($L('Host', '域名')) ?></label>
    <input type="text" id="host" name="host" maxlength="190" placeholder="dkm1.pvf.cc" required>
  </p>
  <p>
    <label for="target"><?= h($L('Send "continue" to', '“继续”跳转到')) ?></label>
    <input type="text" id="target" name="target" maxlength="255" placeholder="http://203.0.113.7/">
  </p>
  <p>
    <label for="note"><?= h($L('Why', '原因')) ?></label>
    <input type="text" id="note" name="note" maxlength="180">
  </p>
  <p><input type="submit" value="<?= h($L('Flag it', '加入')) ?>"></p>
</form>

<h2><?= h($L('Flagged names', '已标记的域名')) ?></h2>
<?php if ($rows === []): ?>
<p class="small"><?= h($L('None.', '暂无。')) ?></p>
<?php else: ?>
<table>
  <tr><th>#</th><th><?= h($L('Host', '域名')) ?></th><th><?= h($L('Continue to', '跳转到')) ?></th>
      <th><?= h($L('Note', '原因')) ?></th><th><?= h($L('Hits', '访问数')) ?></th>
      <th><?= h($L('State', '状态')) ?></th><th class="actions"></th></tr>
  <?php foreach ($rows as $r): ?>
  <tr>
    <td><?= (int)$r['id'] ?></td>
    <td><code><?= h((string)$r['host']) ?></code></td>
    <td class="small"><code><?= h((string)$r['target']) ?></code></td>
    <td class="small"><?= h((string)($r['note'] ?? '')) ?></td>
    <td><?= (int)$r['hits'] ?></td>
    <td><?= (int)$r['enabled'] === 1 ? '<span class="ok">' . h($L('on', '生效')) . '</span>' : h($L('off', '停用')) ?></td>
    <td class="actions">
      <form class="inline" method="post" action="<?= h(url('admin/safety.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <input type="hidden" name="action" value="toggle">
        <input type="submit" value="<?= h((int)$r['enabled'] === 1 ? $L('disable', '停用') : $L('enable', '启用')) ?>">
      </form>
      <form class="inline" method="post" action="<?= h(url('admin/safety.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
        <input type="hidden" name="action" value="delete">
        <input type="submit" value="<?= h($L('remove', '删除')) ?>">
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>

<h2><?= h($L('nginx block to paste (per flagged host)', '每个标记域名要加的 nginx 配置')) ?></h2>
<pre class="code-block" style="overflow:auto">server {
    listen 80;
    server_name dkm1.pvf.cc www.dkm1.pvf.cc;
    root /www/wwwroot/freedns.my;
    index safety.php;

    location = /safety.php { include enable-php-82.conf; }
    location / { rewrite ^ /safety.php last; }
    location ~ /\. { deny all; }
}</pre>
<p class="small"><?= h($L(
    'HTTPS needs its own certificate for that host; adding the name to the freedns.my certificate as an extra '
    . 'SAN is the simple way.',
    'HTTPS 需要这个域名自己的证书；最简单是把它加进 freedns.my 证书的 SAN 里。'
)) ?></p>

<?php endif; ?>
<?php
page_footer();