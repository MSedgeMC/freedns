<?php
declare(strict_types=1);

/**
 * freedns.my - JSON endpoint for the floating support chat.
 *
 * The full /chat.php page still works; this is only the small widget. The thread is always resolved from
 * the signed-in account or the guest address remembered in the session - a browser can never ask for
 * another person's thread.
 */

require __DIR__ . '/inc/bootstrap.php';

fd_start_session();
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function chat_widget_json(array $payload): void
{
    // The page can be served from a cache; the fresh token is returned here so the widget never
    // posts a token from an older session.
    $payload['csrf'] = function_exists('csrf_token') ? csrf_token() : '';
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function chat_widget_thread(?array $user): ?array
{
    if ($user !== null) {
        return chat_thread_for_user($user, false);
    }
    $email = trim((string)($_SESSION['fd_chat_email'] ?? ''));
    if ($email === '') {
        return null;
    }

    return chat_thread_for_guest($email, '', false);
}

function chat_widget_payload(?array $thread, bool $markSeen = false): array
{
    if ($thread === null) {
        return ['ok' => true, 'thread' => null, 'unread' => 0, 'messages' => []];
    }
    $unread = (int)($thread['unread_user'] ?? 0);
    if ($markSeen) {
        chat_mark_seen($thread, false);
        $thread = chat_thread_by_id((int)$thread['id']) ?? $thread;
    }
    $messages = [];
    foreach (chat_messages((int)$thread['id']) as $row) {
        $isStaff = (string)$row['author'] === 'staff';
        $messages[] = [
            'id'      => (int)$row['id'],
            'mine'    => !$isStaff,
            'staff'   => $isStaff,
            'name'    => $isStaff ? '' : (string)($row['author_name'] ?? ''),
            'body'    => (string)$row['body'],
            'created' => (string)$row['created_at'],
        ];
    }

    return [
        'ok'      => true,
        'thread'  => [
            'id'     => (int)$thread['id'],
            'status' => (string)($thread['status'] ?? 'open'),
        ],
        'unread'  => $unread,
        'messages'=> $messages,
    ];
}

if (!chat_enabled()) {
    chat_widget_json(['ok' => false, 'error' => 'disabled']);
}

$user   = current_user();
$action = strtolower((string)($_GET['action'] ?? $_POST['action'] ?? 'state'));
$thread = chat_widget_thread($user);

try {
    chat_sweep();

    if ($action === 'state') {
        chat_widget_json(chat_widget_payload($thread, false));
    }

    if ($action === 'poll') {
        chat_widget_json(chat_widget_payload($thread, true));
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        chat_widget_json(['ok' => false, 'error' => 'bad_request']);
    }

    $sentCsrf = (string)($_POST['csrf'] ?? '');
    $expected = function_exists('csrf_token') ? (string)csrf_token() : '';
    if ($expected === '' || !hash_equals($expected, $sentCsrf)) {
        chat_widget_json(['ok' => false, 'error' => 'csrf']);
    }

    $topic = trim((string)($_POST['topic'] ?? ''));
    $body  = trim((string)($_POST['message'] ?? ''));
    if ($body === '') {
        chat_widget_json(['ok' => false, 'error' => 'empty']);
    }
    if (mb_strlen($body) > FD_CHAT_MAX_LENGTH) {
        chat_widget_json(['ok' => false, 'error' => 'too_long']);
    }
    if ($topic !== '') {
        $body = '[' . mb_substr($topic, 0, 120) . ']' . "\n" . $body;
    }

    if ($action === 'start') {
        if ($thread === null) {
            if ($user !== null) {
                $thread = chat_thread_for_user($user, true);
                $author = 'user';
                $authorName = (string)$user['username'];
            } else {
                $email = trim((string)($_POST['email'] ?? ($_SESSION['fd_chat_email'] ?? '')));
                $name  = trim((string)($_POST['name'] ?? ''));
                if (!valid_email_addr($email)) {
                    chat_widget_json(['ok' => false, 'error' => 'email']);
                }
                if ($name === '') {
                    chat_widget_json(['ok' => false, 'error' => 'name']);
                }
                $thread = chat_thread_for_guest($email, $name, true);
                $_SESSION['fd_chat_email'] = strtolower($email);
                $author = 'guest';
                $authorName = $name;
            }
        } else {
            $author = $user !== null ? 'user' : 'guest';
            $authorName = $user !== null ? (string)$user['username']
                : (string)($thread['display_name'] ?? 'Guest');
        }
        if ($thread === null) {
            chat_widget_json(['ok' => false, 'error' => 'unavailable']);
        }
        $posted = chat_post($thread, $author, $authorName, $body, true);
        if (empty($posted['ok'])) {
            chat_widget_json(['ok' => false, 'error' => (string)$posted['error']]);
        }
        $thread = chat_thread_by_id((int)$thread['id']) ?? $thread;
        chat_widget_json(chat_widget_payload($thread, true));
    }

    if ($action === 'send') {
        if ($thread === null) {
            chat_widget_json(['ok' => false, 'error' => 'no_thread']);
        }
        $author = $user !== null ? 'user' : 'guest';
        $authorName = $user !== null ? (string)$user['username']
            : (string)($thread['display_name'] ?? 'Guest');
        $posted = chat_post($thread, $author, $authorName, $body, true);
        if (empty($posted['ok'])) {
            chat_widget_json(['ok' => false, 'error' => (string)$posted['error']]);
        }
        $thread = chat_thread_by_id((int)$thread['id']) ?? $thread;
        chat_widget_json(chat_widget_payload($thread, true));
    }

    chat_widget_json(['ok' => false, 'error' => 'bad_action']);
} catch (Throwable $e) {
    chat_widget_json(['ok' => false, 'error' => 'server']);
}
