<?php
declare(strict_types=1);

/**
 * freedns.my - back office: compose site messages and inspect what was sent.
 *
 * The log is grouped by campaign (title + body + URL + kind + day) so a broadcast fanned out into
 * several insert batches still appears once. Opening a campaign lists every recipient and whether
 * they have read it.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_owner('Site messages');
$zh    = function_exists('is_zh') && is_zh();
$error = '';
$done  = '';

if (!site_message_table_ready()) {
    page_header($zh ? '站内消息' : 'Site messages');
    echo '<div class="msg error">' . h($zh ? '站内消息数据表不存在，请先导入 upgrade-site-messages.sql。'
        : 'The site_messages table is missing; import upgrade-site-messages.sql.') . '</div>';
    page_footer();
    exit;
}

$hasBatch = false;
try {
    $hasBatch = db_one("SHOW COLUMNS FROM site_messages LIKE 'batch_id'") !== null;
} catch (Throwable $e) {
    $hasBatch = false;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $title = trim((string)($_POST['title'] ?? ''));
    $body  = trim((string)($_POST['body'] ?? ''));
    $link  = trim((string)($_POST['url'] ?? ''));
    $audience = (string)($_POST['audience'] ?? 'all');
    $targetEmail = trim((string)($_POST['email'] ?? ''));

    if ($title === '') {
        $error = $zh ? '请填写消息标题。' : 'Please enter a title.';
    } elseif ($audience === 'all') {
        $batchId = '';
        $sent = $hasBatch
            ? site_message_send_all($title, $body, $link, 'admin', $batchId)
            : site_message_send_all($title, $body, $link, 'admin');
        if ($sent > 0) {
            log_action('site_message_sent', 'settings', null, 'to all active accounts: ' . $title);
            if ($hasBatch && $batchId !== '') {
                $firstId = (int)db_value('SELECT MIN(id) FROM site_messages WHERE batch_id = ?', [$batchId], 0);
                if ($firstId > 0) {
                    redirect(url('admin/messages.php?campaign=' . $firstId));
                }
            }
            $done = $zh ? '已发送给 ' . $sent . ' 个活跃账号。' : 'Sent to ' . $sent . ' active account(s).';
        } else {
            $error = $zh ? '发送失败，请检查标题和数据库。' : 'Sending failed; check the title and the database.';
        }
    } else {
        $user = $targetEmail !== '' ? db_one('SELECT id, username, email FROM users WHERE email_lower = ? LIMIT 1', [strtolower($targetEmail)]) : null;
        if ($user === null) {
            $error = $zh ? '找不到这个邮箱对应的账号。' : 'No account uses that e-mail.';
        } else {
            $batchId = bin2hex(random_bytes(8));
            $ok = $hasBatch
                ? site_message_send((int)$user['id'], $title, $body, $link, 'admin', $batchId, (string)$admin['username'])
                : site_message_send((int)$user['id'], $title, $body, $link, 'admin');
            if ($ok) {
                log_action('site_message_sent', 'user', (int)$user['id'], $title . ' -> ' . $user['email']);
                if ($hasBatch) {
                    $firstId = (int)db_value('SELECT MIN(id) FROM site_messages WHERE batch_id = ?', [$batchId], 0);
                    if ($firstId > 0) {
                        redirect(url('admin/messages.php?campaign=' . $firstId));
                    }
                }
                $done = $zh ? '已发送给 ' . $user['username'] . '（' . $user['email'] . '）。'
                    : 'Sent to ' . $user['username'] . ' (' . $user['email'] . ').';
            } else {
                $error = $zh ? '发送失败。' : 'Sending failed.';
            }
        }
    }
}

/* ---------------------------------------------------------------- one campaign */
$campaignId = (int)($_GET['campaign'] ?? 0);
$sample = $campaignId > 0 ? db_one('SELECT * FROM site_messages WHERE id = ? LIMIT 1', [$campaignId]) : null;
$detail = null;
$recipients = [];
$totalRecipients = 0;
$readRecipients = 0;
$campaignBatches = 0;
$readFilter = strtolower((string)($_GET['read'] ?? 'all'));
if (!in_array($readFilter, ['all', 'read', 'unread'], true)) {
    $readFilter = 'all';
}
$pageNo = max(1, (int)($_GET['page'] ?? 1));
$perPage = 200;
$offset = ($pageNo - 1) * $perPage;
$sampleTitle = $sample === null ? '' : (string)$sample['title'];

if ($sample !== null) {
    $where = "title = ? AND COALESCE(body,'') = ? AND COALESCE(url,'') = ? AND kind = ? AND DATE(created_at) = DATE(?)";
    $params = [
        (string)$sample['title'],
        (string)($sample['body'] ?? ''),
        (string)($sample['url'] ?? ''),
        (string)$sample['kind'],
        (string)$sample['created_at'],
    ];
    try {
        $detail = db_one(
            "SELECT MIN(created_at) AS first_sent, MAX(created_at) AS last_sent,
                    COUNT(*) AS recipients, SUM(read_at IS NOT NULL) AS read_n,
                    COUNT(DISTINCT batch_id) AS batches
               FROM site_messages WHERE " . $where,
            $params
        );
        $totalRecipients = $detail === null ? 0 : (int)$detail['recipients'];
        $readRecipients  = $detail === null ? 0 : (int)$detail['read_n'];
        $campaignBatches = $detail === null ? 0 : (int)$detail['batches'];
        $filterSql = $readFilter === 'read' ? ' AND m.read_at IS NOT NULL'
            : ($readFilter === 'unread' ? ' AND m.read_at IS NULL' : '');
        $whereJoin = "m.title = ? AND COALESCE(m.body,'') = ? AND COALESCE(m.url,'') = ? AND m.kind = ? AND DATE(m.created_at) = DATE(?)";
        $recipients = db_all(
            'SELECT m.id, m.user_id, m.read_at, m.created_at, u.username, u.email, u.status
               FROM site_messages m LEFT JOIN users u ON u.id = m.user_id
              WHERE ' . $whereJoin . $filterSql . '
              ORDER BY (m.read_at IS NULL) DESC, m.id ASC
              LIMIT ' . $perPage . ' OFFSET ' . $offset,
            $params
        );
    } catch (Throwable $e) {
        $error = ($zh ? '读取消息失败：' : 'Could not read the message: ') . $e->getMessage();
        $detail = null;
    }
}

/* ---------------------------------------------------------------- campaign list */
$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$listPer = 40;
$listOffset = ($page - 1) * $listPer;
$campaigns = [];
$campaignTotal = 0;
if ($sample === null) {
    $where = "1 = 1";
    $params = [];
    if ($q !== '') {
        $where = "(title LIKE ? OR body LIKE ?)";
        $params = ['%' . $q . '%', '%' . $q . '%'];
    }
    try {
        $campaignTotal = (int)db_value(
            "SELECT COUNT(*) FROM (
                SELECT 1 FROM site_messages WHERE " . $where . "
                GROUP BY title, COALESCE(body,''), COALESCE(url,''), kind, DATE(created_at)
            ) x",
            $params,
            0
        );
        $campaigns = db_all(
            "SELECT MIN(id) AS sample_id, MAX(title) AS title, MAX(kind) AS kind,
                    MAX(created_by) AS created_by, MIN(created_at) AS first_sent,
                    MAX(created_at) AS last_sent, COUNT(*) AS recipients,
                    COUNT(DISTINCT batch_id) AS batches, SUM(read_at IS NOT NULL) AS read_n
               FROM site_messages WHERE " . $where . "
              GROUP BY title, COALESCE(body,''), COALESCE(url,''), kind, DATE(created_at)
              ORDER BY MAX(id) DESC
              LIMIT " . $listPer . ' OFFSET ' . $listOffset,
            $params
        );
    } catch (Throwable $e) {
        $error = ($zh ? '读取发送记录失败：' : 'Could not read the send history: ') . $e->getMessage();
    }
}

page_header($zh ? '站内消息' : 'Site messages');
?>
<h1><?= h($zh ? '站内消息' : 'Site messages') ?></h1>
<hr>
<?php if ($error !== ''): ?><p class="msg error"><?= h($error) ?></p><?php endif; ?>
<?php if ($done !== ''): ?><p class="msg ok"><?= h($done) ?></p><?php endif; ?>

<?php if ($detail !== null): ?>
  <p><a href="<?= h(url('admin/messages.php')) ?>">&larr; <?= h($zh ? '返回已发布消息' : 'Back to sent messages') ?></a></p>
  <h2><?= h($sampleTitle) ?></h2>
  <p class="small">
    <?= h($zh ? '发送时间：' : 'Sent: ') ?><?= h(format_date((string)$detail['first_sent'])) ?>
    &middot; <?= h($zh ? '收件人：' : 'Recipients: ') ?><?= (int)$totalRecipients ?>
    &middot; <?= h($zh ? '已读：' : 'Read: ') ?><?= (int)$readRecipients ?>
    &middot; <?= h($zh ? '未读：' : 'Unread: ') ?><?= max(0, $totalRecipients - $readRecipients) ?>
    <?php if ($campaignBatches > 1): ?>&middot; <?= h($zh ? '发送批次：' : 'Batches: ') ?><?= (int)$campaignBatches ?><?php endif; ?>
  </p>
  <?php if (trim((string)($sample['body'] ?? '')) !== ''): ?>
    <div class="msg info"><?= nl2br(h((string)$sample['body'])) ?></div>
  <?php endif; ?>
  <?php if (trim((string)($sample['url'] ?? '')) !== ''): ?>
    <p class="small"><?= h($zh ? '相关链接：' : 'URL: ') ?><code><?= h((string)$sample['url']) ?></code></p>
  <?php endif; ?>

  <h3><?= h($zh ? '收件人与阅读状态' : 'Recipients and read state') ?></h3>
  <p class="small">
    <a href="<?= h(url('admin/messages.php?campaign=' . $campaignId . '&read=all')) ?>"><?= h($zh ? '全部 ' : 'All ') ?><?= (int)$totalRecipients ?></a>
    &middot; <a href="<?= h(url('admin/messages.php?campaign=' . $campaignId . '&read=read')) ?>"><?= h($zh ? '已读 ' : 'Read ') ?><?= (int)$readRecipients ?></a>
    &middot; <a href="<?= h(url('admin/messages.php?campaign=' . $campaignId . '&read=unread')) ?>"><?= h($zh ? '未读 ' : 'Unread ') ?><?= max(0, $totalRecipients - $readRecipients) ?></a>
  </p>
  <table>
    <thead><tr>
      <th><?= h($zh ? '用户' : 'User') ?></th>
      <th><?= h($zh ? '邮箱' : 'E-mail') ?></th>
      <th><?= h($zh ? '账号状态' : 'Account') ?></th>
      <th><?= h($zh ? '阅读状态' : 'Read state') ?></th>
      <th><?= h($zh ? '阅读时间' : 'Read at') ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($recipients as $row): ?>
      <tr>
        <td><?= h((string)($row['username'] ?? ('#' . (int)$row['user_id']))) ?></td>
        <td class="small"><?= h((string)($row['email'] ?? '—')) ?></td>
        <td class="small"><?= h((string)($row['status'] ?? '—')) ?></td>
        <td><?= trim((string)($row['read_at'] ?? '')) !== ''
            ? '<span class="ok">' . h($zh ? '已读' : 'read') . '</span>'
            : '<strong>' . h($zh ? '未读' : 'unread') . '</strong>' ?></td>
        <td class="small"><?= trim((string)($row['read_at'] ?? '')) !== '' ? h(format_date((string)$row['read_at'])) : '—' ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($recipients === []): ?>
      <tr><td colspan="5"><?= h($zh ? '没有符合条件的收件人。' : 'No recipients match this filter.') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  <?php $pages = (int)ceil($totalRecipients / $perPage); ?>
  <?php if ($pages > 1): ?>
    <p class="small">
      <?php for ($p = 1; $p <= min($pages, 20); $p++): ?>
        <?php if ($p === $pageNo): ?><strong><?= $p ?></strong><?php else: ?>
          <a href="<?= h(url('admin/messages.php?campaign=' . $campaignId . '&read=' . $readFilter . '&page=' . $p)) ?>"><?= $p ?></a>
        <?php endif; ?>&middot;
      <?php endfor; ?>
    </p>
  <?php endif; ?>

<?php else: ?>
  <form method="post" action="<?= h(url('admin/messages.php')) ?>" class="msg-admin-form">
    <?= csrf_field() ?>
    <div class="msg-admin-grid">
      <div class="msg-admin-panel">
        <h2><?= h($zh ? '发布站内消息' : 'Send a site message') ?></h2>
        <label for="title"><?= h($zh ? '标题' : 'Title') ?></label>
        <input type="text" id="title" name="title" maxlength="190" required>
        <label for="body"><?= h($zh ? '正文' : 'Body') ?></label>
        <textarea id="body" name="body" rows="10"></textarea>
        <label for="url"><?= h($zh ? '相关链接（可选）' : 'Related URL (optional)') ?></label>
        <input type="text" id="url" name="url" maxlength="500" placeholder="account/index.php">
      </div>
      <aside class="msg-admin-panel msg-admin-side">
        <h2><?= h($zh ? '发送设置' : 'Delivery') ?></h2>
        <label for="audience"><?= h($zh ? '收件人' : 'Audience') ?></label>
        <select id="audience" name="audience">
          <option value="all"><?= h($zh ? '全部活跃账号' : 'All active accounts') ?></option>
          <option value="one"><?= h($zh ? '指定账号' : 'One account') ?></option>
        </select>
        <label for="email"><?= h($zh ? '账号邮箱（指定账号时填写）' : 'Account e-mail (for one account)') ?></label>
        <input type="email" id="email" name="email" maxlength="190" placeholder="user@example.com">
        <p><input type="submit" class="btn btn-primary" value="<?= h($zh ? '发送站内消息' : 'Send message') ?>"></p>
        <p class="hint"><?= h($zh
            ? '发送后可在下方查看这条消息的收件人、已读人数和阅读时间。公告会立即出现在用户顶栏铃铛里。'
            : 'After sending, inspect recipients, read counts and read times below. The message appears in the bell immediately.') ?></p>
      </aside>
    </div>
  </form>

  <h2><?= h($zh ? '已发布消息' : 'Sent messages') ?></h2>
  <form method="get" action="<?= h(url('admin/messages.php')) ?>" class="msg-admin-search">
    <input type="search" name="q" value="<?= h($q) ?>" maxlength="190" placeholder="<?= h($zh ? '搜索标题或正文' : 'Search title or body') ?>">
    <input type="submit" value="<?= h($zh ? '搜索' : 'Search') ?>">
    <?php if ($q !== ''): ?><a href="<?= h(url('admin/messages.php')) ?>"><?= h($zh ? '清除' : 'Clear') ?></a><?php endif; ?>
  </form>
  <p class="small"><?= h($zh ? '共 ' : 'Total: ') ?><strong><?= $campaignTotal ?></strong><?= h($zh ? ' 个发送批次' : ' campaigns') ?></p>
  <table>
    <thead><tr>
      <th><?= h($zh ? '标题' : 'Title') ?></th>
      <th><?= h($zh ? '发送时间' : 'Sent') ?></th>
      <th><?= h($zh ? '类型' : 'Kind') ?></th>
      <th><?= h($zh ? '收件人' : 'Recipients') ?></th>
      <th><?= h($zh ? '已读 / 未读' : 'Read / unread') ?></th>
      <th><?= h($zh ? '操作' : 'Action') ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($campaigns as $row): ?>
      <?php $readN = (int)$row['read_n']; $allN = (int)$row['recipients']; ?>
      <tr>
        <td><?= h((string)$row['title']) ?></td>
        <td class="small"><?= h(format_date((string)$row['first_sent'])) ?></td>
        <td class="small"><?= h((string)($row['kind'] ?? 'system')) ?></td>
        <td><?= $allN ?></td>
        <td><span class="ok"><?= $readN ?></span> / <?= max(0, $allN - $readN) ?></td>
        <td><a href="<?= h(url('admin/messages.php?campaign=' . (int)$row['sample_id'])) ?>"><?= h($zh ? '查看已读用户' : 'View readers') ?></a></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($campaigns === []): ?>
      <tr><td colspan="6"><?= h($zh ? '还没有发布过站内消息。' : 'No site messages have been sent yet.') ?></td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  <?php $pages = (int)ceil($campaignTotal / $listPer); ?>
  <?php if ($pages > 1): ?>
    <p class="small">
      <?php for ($p = 1; $p <= min($pages, 20); $p++): ?>
        <?php if ($p === $page): ?><strong><?= $p ?></strong><?php else: ?>
          <a href="<?= h(url('admin/messages.php?q=' . urlencode($q) . '&page=' . $p)) ?>"><?= $p ?></a>
        <?php endif; ?>&middot;
      <?php endfor; ?>
    </p>
  <?php endif; ?>
<?php endif; ?>

<p><a href="<?= h(url('admin/index.php')) ?>"><?= h($zh ? '返回后台' : 'Back to the back office') ?></a></p>
<?php
page_footer();
