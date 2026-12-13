<?php
declare(strict_types=1);

/**
 * freedns.my - console: the site inbox.
 *
 * The bell in the top bar shows the latest few; this page is the full list and the place where a
 * message is marked read. Everything is per account and nothing is removed by reading.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

fd_start_session();

$user = require_user();
$zh   = function_exists('is_zh') && is_zh();
$txt  = static fn(string $en, string $zhText): string => $zh ? $zhText : $en;
$uid  = (int)$user['id'];

if (!site_message_table_ready()) {
    page_header($txt('Messages', '站内消息'));
    echo '<div class="msg error">' . h($zh ? '站内消息数据表还没有创建（upgrade-site-messages.sql）。'
        : 'The site messages table is missing; import upgrade-site-messages.sql.') . '</div>';
    page_footer();
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    if ((string)($_POST['action'] ?? '') === 'mark_all') {
        site_message_mark_all_read($uid);
        flash($txt('All messages are marked as read.', '所有站内消息已标记为已读。'), 'ok');
        redirect(url('account/messages.php'));
    }
}

$openId = (int)($_GET['open'] ?? 0);
$open   = $openId > 0 ? site_message_get($uid, $openId) : null;
if ($open !== null) {
    site_message_mark_read($uid, $openId);
    $open['read_at'] = $open['read_at'] ?: date('Y-m-d H:i:s');
}

$filter = strtolower((string)($_GET['tab'] ?? 'all'));
if (!in_array($filter, ['all', 'unread', 'read'], true)) {
    $filter = 'all';
}
$counts = site_message_counts($uid);
$rows   = site_message_list($uid, $filter, 100, 0);

page_header($txt('Messages', '站内消息'));
?>
<div class="vc-page-head">
  <div>
    <h1><?= h($txt('Messages', '站内消息')) ?></h1>
    <p class="sub"><?= h($txt('Notices from FreeDns about your account, names and records.',
        '来自 FreeDns 的账号、域名和解析通知。')) ?></p>
  </div>
  <div class="vc-page-head-actions">
    <?php if ($counts['unread'] > 0): ?>
      <form method="post" action="<?= h(url('account/messages.php')) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="mark_all">
        <button type="submit" class="btn btn-outline btn-sm"><?= h($txt('Mark all read', '全部标记已读')) ?></button>
      </form>
    <?php endif; ?>
    <a class="btn btn-outline btn-sm" href="<?= h(url('account/index.php')) ?>"><?= h($txt('Back to overview', '返回概览')) ?></a>
  </div>
</div>

<?php if ($open !== null): ?>
<div class="vc-card">
  <div class="vc-card-head">
    <h2><?= h((string)$open['title']) ?></h2>
    <span class="small"><?= h(format_date((string)$open['created_at'])) ?></span>
  </div>
  <div class="vc-card-body">
    <p><?= nl2br(h((string)($open['body'] ?? ''))) ?></p>
    <?php if (trim((string)($open['url'] ?? '')) !== ''): ?>
      <p><a class="btn btn-primary btn-sm" href="<?= h(site_message_safe_url((string)$open['url'])) ?>"><?= h($txt('Open link', '打开相关页面')) ?></a></p>
    <?php endif; ?>
    <p><a href="<?= h(url('account/messages.php?tab=' . $filter)) ?>"><?= h($txt('Back to messages', '返回消息列表')) ?></a></p>
  </div>
</div>
<?php endif; ?>

<div class="vc-card">
  <div class="vc-card-head">
    <div class="site-msg-page-tabs">
      <a class="<?= $filter === 'all' ? 'is-active' : '' ?>" href="<?= h(url('account/messages.php?tab=all')) ?>"><?= h($txt('All', '全部')) ?> <?= (int)$counts['all'] ?></a>
      <a class="<?= $filter === 'unread' ? 'is-active' : '' ?>" href="<?= h(url('account/messages.php?tab=unread')) ?>"><?= h($txt('Unread', '未读')) ?> <?= (int)$counts['unread'] ?></a>
      <a class="<?= $filter === 'read' ? 'is-active' : '' ?>" href="<?= h(url('account/messages.php?tab=read')) ?>"><?= h($txt('Read', '已读')) ?> <?= max(0, $counts['all'] - $counts['unread']) ?></a>
    </div>
  </div>
  <div class="vc-card-body no-pad">
    <?php if ($rows === []): ?>
      <p class="site-msg-empty"><?= h($txt('No messages in this tab.', '这里还没有站内消息。')) ?></p>
    <?php else: ?>
      <?php foreach ($rows as $row): ?>
        <?php $unread = trim((string)($row['read_at'] ?? '')) === ''; ?>
        <a class="site-msg-page-item<?= $unread ? ' is-unread' : '' ?>"
           href="<?= h(url('account/messages.php?' . http_build_query(['open' => (int)$row['id'], 'tab' => $filter]))) ?>">
          <div class="site-msg-item-top">
            <strong><?= h((string)$row['title']) ?></strong>
            <time><?= h(format_date((string)$row['created_at'])) ?></time>
          </div>
          <?php $excerpt = site_message_excerpt((string)($row['body'] ?? ''), 180); ?>
          <?php if ($excerpt !== ''): ?><p><?= h($excerpt) ?></p><?php endif; ?>
          <?php if ($unread): ?><span class="vc-pill vc-pill-ok"><?= h($txt('New', '新')) ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</div>
<?php
page_footer();
