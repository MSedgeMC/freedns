<?php
declare(strict_types=1);

/**
 * freedns.my - the console inbox.
 *
 * The bell in the console top bar and the full "site messages" page share this file. Messages are
 * plain rows owned by one account; "read" is per account and never removes anything.
 */

function site_message_table_ready(): bool
{
    if (isset($GLOBALS['FD_SITE_MESSAGES'])) {
        return (bool)$GLOBALS['FD_SITE_MESSAGES'];
    }
    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'site_messages'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_SITE_MESSAGES'] = $ready;

    return $ready;
}

function site_message_safe_url(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $url) === 1) {
        return $url;
    }

    return url(ltrim($url, '/'));
}

function site_message_send(int $userId, string $title, string $body = '', string $url = '', string $kind = 'system',
    string $batchId = '', string $createdBy = 'system'): bool
{
    if ($userId <= 0 || !site_message_table_ready()) {
        return false;
    }
    $title = trim($title);
    if ($title === '') {
        return false;
    }
    if ($batchId === '') {
        $batchId = bin2hex(random_bytes(8));
    }
    try {
        db_query(
            'INSERT INTO site_messages (user_id, title, body, url, kind, batch_id, created_by, read_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NULL, NOW())',
            [
                $userId,
                mb_substr($title, 0, 190),
                $body !== '' ? $body : null,
                $url !== '' ? mb_substr($url, 0, 500) : null,
                mb_substr($kind !== '' ? $kind : 'system', 0, 32),
                mb_substr($batchId, 0, 32),
                mb_substr($createdBy !== '' ? $createdBy : 'system', 0, 64),
            ]
        );
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/** Send one announcement to every active account, in batches. Returns how many rows were written. */
function site_message_send_all(string $title, string $body = '', string $url = '', string $kind = 'system',
    ?string &$batchIdOut = null): int
{
    if (!site_message_table_ready()) {
        return 0;
    }
    $title = trim($title);
    if ($title === '') {
        return 0;
    }
    $ids = [];
    try {
        foreach (db_all("SELECT id FROM users WHERE status = 'active' ORDER BY id") as $row) {
            $ids[] = (int)$row['id'];
        }
    } catch (Throwable $e) {
        return 0;
    }
    $batchId = bin2hex(random_bytes(8));
    $batchIdOut = $batchId;
    $sent = 0;
    foreach (array_chunk($ids, 400) as $chunk) {
        $values = [];
        $params = [];
        foreach ($chunk as $id) {
            $values[] = '(?, ?, ?, ?, ?, ?, ?, NULL, NOW())';
            array_push($params, $id, mb_substr($title, 0, 190), $body !== '' ? $body : null,
                $url !== '' ? mb_substr($url, 0, 500) : null,
                mb_substr($kind !== '' ? $kind : 'system', 0, 32), $batchId, 'operator');
        }
        try {
            db_query('INSERT INTO site_messages (user_id, title, body, url, kind, batch_id, created_by, read_at, created_at)
                      VALUES ' . implode(',', $values), $params);
            $sent += count($chunk);
        } catch (Throwable $e) {
            // keep going with the next batch
        }
    }

    return $sent;
}

/** @return array{all:int,unread:int} */
function site_message_counts(int $userId): array
{
    if ($userId <= 0 || !site_message_table_ready()) {
        return ['all' => 0, 'unread' => 0];
    }
    try {
        $all = (int)db_value('SELECT COUNT(*) FROM site_messages WHERE user_id = ?', [$userId], 0);
        $unread = (int)db_value('SELECT COUNT(*) FROM site_messages WHERE user_id = ? AND read_at IS NULL', [$userId], 0);
        return ['all' => $all, 'unread' => $unread];
    } catch (Throwable $e) {
        return ['all' => 0, 'unread' => 0];
    }
}

function site_message_list(int $userId, string $filter = 'all', int $limit = 20, int $offset = 0): array
{
    if ($userId <= 0 || !site_message_table_ready()) {
        return [];
    }
    $where = 'user_id = ?';
    $params = [$userId];
    if ($filter === 'unread') {
        $where .= ' AND read_at IS NULL';
    } elseif ($filter === 'read') {
        $where .= ' AND read_at IS NOT NULL';
    }
    $limit = max(1, min(100, $limit));
    $offset = max(0, $offset);
    try {
        return db_all('SELECT * FROM site_messages WHERE ' . $where
            . ' ORDER BY created_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . $offset, $params);
    } catch (Throwable $e) {
        return [];
    }
}

function site_message_get(int $userId, int $id): ?array
{
    if ($userId <= 0 || $id <= 0 || !site_message_table_ready()) {
        return null;
    }
    try {
        return db_one('SELECT * FROM site_messages WHERE id = ? AND user_id = ? LIMIT 1', [$id, $userId]);
    } catch (Throwable $e) {
        return null;
    }
}

function site_message_mark_read(int $userId, int $id): void
{
    if ($userId <= 0 || $id <= 0 || !site_message_table_ready()) {
        return;
    }
    db_query('UPDATE site_messages SET read_at = NOW() WHERE id = ? AND user_id = ? AND read_at IS NULL',
        [$id, $userId]);
}

function site_message_mark_all_read(int $userId): void
{
    if ($userId <= 0 || !site_message_table_ready()) {
        return;
    }
    db_query('UPDATE site_messages SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL', [$userId]);
}

function site_message_excerpt(string $body, int $limit = 96): string
{
    $text = trim((string)preg_replace('/\s+/', ' ', strip_tags($body)));
    if ($text === '') {
        return '';
    }

    return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit) . '…' : $text;
}

/** The bell shown in vc_app_open(); harmless (an empty string) when there is no inbox table. */
function site_message_bell_html(): string
{
    if (!function_exists('current_user') || !site_message_table_ready()) {
        return '';
    }
    $user = current_user();
    if ($user === null) {
        return '';
    }
    $userId = (int)$user['id'];
    $counts = site_message_counts($userId);
    $items  = site_message_list($userId, 'all', 8, 0);
    $zh     = function_exists('is_zh') && is_zh();
    $base   = url('account/messages.php');
    $item = static function (array $row) use ($zh, $base): string {
        $unread = trim((string)($row['read_at'] ?? '')) === '';
        $title  = (string)($row['title'] ?? '');
        $excerpt = site_message_excerpt((string)($row['body'] ?? ''));
        $when = function_exists('format_date') ? format_date((string)($row['created_at'] ?? '')) : (string)($row['created_at'] ?? '');
        return '<a class="site-msg-item' . ($unread ? ' is-unread' : '') . '" data-msg-read="' . ($unread ? '0' : '1') . '"'
            . ' href="' . h($base . '?open=' . (int)$row['id']) . '">'
            . '<div class="site-msg-item-top"><strong>' . h($title) . '</strong><time>' . h($when) . '</time></div>'
            . ($excerpt !== '' ? '<p>' . h($excerpt) . '</p>' : '')
            . '</a>';
    };
    $listHtml = '';
    foreach ($items as $row) {
        $listHtml .= $item($row);
    }
    if ($listHtml === '') {
        $listHtml = '<div class="site-msg-empty">' . h($zh ? '还没有站内消息。' : 'No messages yet.') . '</div>';
    }
    $readCount = max(0, $counts['all'] - $counts['unread']);
    $badge = $counts['unread'] > 0
        ? '<span class="site-msg-badge">' . ($counts['unread'] > 99 ? '99+' : (string)$counts['unread']) . '</span>'
        : '';
    $markAll = '';
    if ($counts['unread'] > 0) {
        $markAll = '<form method="post" action="' . h($base) . '" class="site-msg-markall">'
            . csrf_field() . '<input type="hidden" name="action" value="mark_all">'
            . '<button type="submit" class="site-msg-linkbtn">' . h($zh ? '全部已读' : 'Mark all read') . '</button></form>';
    }

    return '<details class="site-msg" id="site-msg">'
        . '<summary class="site-msg-btn" aria-label="' . h($zh ? '站内消息' : 'Messages') . '">'
        . '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
        . '<path d="M18 8a6 6 0 1 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9"/><path d="M10 21h4"/></svg>'
        . $badge . '</summary>'
        . '<div class="site-msg-pop">'
        . '<div class="site-msg-head"><strong>' . h($zh ? '站内消息' : 'Messages') . '</strong>' . $markAll . '</div>'
        . '<div class="site-msg-tabs">'
        . '<button type="button" class="is-active" data-msg-filter="all">' . h($zh ? '全部' : 'All')
        . ' <span>' . (int)$counts['all'] . '</span></button>'
        . '<button type="button" data-msg-filter="unread">' . h($zh ? '未读' : 'Unread')
        . ' <span>' . (int)$counts['unread'] . '</span></button>'
        . '<button type="button" data-msg-filter="read">' . h($zh ? '已读' : 'Read')
        . ' <span>' . (int)$readCount . '</span></button></div>'
        . '<div class="site-msg-list">' . $listHtml . '</div>'
        . '<a class="site-msg-all" href="' . h($base) . '">' . h($zh ? '查看全部' : 'View all') . '</a>'
        . '</div></details>'
        . '<script>(function(){var root=document.getElementById("site-msg");if(!root)return;'
        . 'var tabs=root.querySelectorAll("[data-msg-filter]");var items=root.querySelectorAll("[data-msg-read]");'
        . 'function show(f){for(var i=0;i<items.length;i++){var unread=items[i].getAttribute("data-msg-read")==="0";'
        . 'items[i].style.display=(f==="all"||(f==="unread"&&unread)||(f==="read"&&!unread))?"":"none";}'
        . 'for(var j=0;j<tabs.length;j++){tabs[j].classList.toggle("is-active",tabs[j].getAttribute("data-msg-filter")===f);}}'
        . 'for(var k=0;k<tabs.length;k++){tabs[k].addEventListener("click",function(){show(this.getAttribute("data-msg-filter"));});}'
        . 'document.addEventListener("click",function(e){if(root.open&&!root.contains(e.target))root.open=false;});'
        . '})();</script>';
}
