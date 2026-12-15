<?php
declare(strict_types=1);

/**
 * freedns.my - save one star rating for another platform.
 *
 * Called by assets/partner-ratings.js from the home page and /partners.php. The same action is
 * available without JavaScript on rate-partner.php; this endpoint is only the fast path.
 *
 * Answers JSON and never redirects: a fetch() that lands on a login page would look like a saved
 * rating to the script. Every failure carries a machine-readable "error" and an HTTP status.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require_once dirname(__DIR__) . '/inc/partners.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/** @param array<string, mixed> $payload */
$send = static function (int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $send(405, ['ok' => false, 'error' => 'method']);
}

$data = $_POST;
$raw  = file_get_contents('php://input');
if (is_string($raw) && trim($raw) !== '') {
    $json = json_decode($raw, true);
    if (is_array($json)) {
        $data = array_merge($data, $json);
    }
}

$key   = strtolower(trim((string)($data['key'] ?? '')));
$stars = (int)($data['stars'] ?? 0);
$csrf  = (string)($data['csrf'] ?? '');
$lang  = strtolower(trim((string)($data['lang'] ?? '')));
$zh    = $lang !== ''
    ? in_array($lang, ['zh', 'zh-hant', 'zh_cn'], true)
    : (function_exists('is_zh') && is_zh());

$user = current_user();
if ($user === null) {
    $send(401, ['ok' => false, 'error' => 'auth']);
}

fd_start_session();
if ($csrf === '' || empty($_SESSION['fd_csrf']) || !hash_equals((string)$_SESSION['fd_csrf'], $csrf)) {
    $send(419, ['ok' => false, 'error' => 'csrf']);
}

if (preg_match('/^[a-f0-9]{40}$/', $key) !== 1) {
    $send(422, ['ok' => false, 'error' => 'key']);
}
if ($stars < 1 || $stars > 5) {
    $send(422, ['ok' => false, 'error' => 'stars']);
}

$partner = partner_by_key($key);
if ($partner === null) {
    $send(404, ['ok' => false, 'error' => 'partner']);
}

try {
    $result = partner_rating_save((int)$user['id'], $key, $stars);
} catch (Throwable $e) {
    $send(500, ['ok' => false, 'error' => 'save']);
}

$send(200, [
    'ok'     => true,
    'key'    => $key,
    'stars'  => $result['stars'],
    'avg'    => round($result['avg'], 2),
    'count'  => $result['count'],
    'saved'  => $zh ? '已保存' : 'Saved',
]);
