<?php
declare(strict_types=1);

/**
 * freedns.my - NodeLoc energy payment notification (Epay-compatible MD5 callback).
 *
 * NodeLoc calls this URL after a payment. The signature is checked with the merchant key from the back office,
 * the order number and the amount are compared with the pending order, and STARs are credited once. Every
 * failure is written to the audit log; the cashier gets a plain-text "success" only after the order is paid.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$params = array_merge($_GET, $_POST);
$raw = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';

if (!stars_schema_ready()) {
    http_response_code(503);
    echo 'not-ready';
    exit;
}
if (!star_epay_verify($params)) {
    log_action('star_notify_badsign', 'star_order', null, substr($raw, 0, 1000));
    http_response_code(400);
    echo 'bad-sign';
    exit;
}
$status = strtoupper((string)($params['trade_status'] ?? ''));
if (!in_array($status, ['TRADE_SUCCESS', 'SUCCESS', 'TRADE_FINISHED'], true)) {
    // A "waiting" notification is not an error; acknowledge it and wait for the real one.
    echo 'success';
    exit;
}
$orderNo = trim((string)($params['out_trade_no'] ?? ''));
$tradeNo = trim((string)($params['trade_no'] ?? $params['transaction_id'] ?? ''));
if ($orderNo === '' || $tradeNo === '') {
    log_action('star_notify_missing', 'star_order', null, substr($raw, 0, 1000));
    http_response_code(400);
    echo 'missing-order';
    exit;
}
$order = db_one('SELECT * FROM star_orders WHERE order_no = ? LIMIT 1', [$orderNo]);
if ($order === null) {
    log_action('star_notify_unknown', 'star_order', null, 'unknown order ' . $orderNo . ' | ' . substr($raw, 0, 800));
    http_response_code(404);
    echo 'unknown-order';
    exit;
}
$money = isset($params['money']) ? (float)$params['money'] : (isset($params['amount']) ? (float)$params['amount'] : -1.0);
if ($money >= 0 && number_format($money, 2, '.', '') !== number_format((float)$order['money'], 2, '.', '')) {
    log_action('star_notify_badamount', 'star_order', (int)$order['id'],
        'order ' . $orderNo . ' expected ' . $order['money'] . ' got ' . $money . ' | ' . substr($raw, 0, 800));
    http_response_code(400);
    echo 'bad-amount';
    exit;
}
$result = star_order_fulfill($orderNo, $tradeNo, $raw);
if (empty($result['ok'])) {
    log_action('star_notify_failed', 'star_order', (int)$order['id'],
        'order ' . $orderNo . ': ' . (string)$result['error']);
    http_response_code(500);
    echo 'fail';
    exit;
}
log_action('star_notify_paid', 'star_order', (int)$order['id'], 'order ' . $orderNo . ' paid, txn ' . $tradeNo);
echo 'success';
