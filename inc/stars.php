<?php
declare(strict_types=1);

/**
 * freedns.my - STARs, the small currency of the shop.
 *
 * One STAR is bought with NodeLoc energy: the base rate is 20 energy per STAR until 2027-01-01, then 40. The account age chooses the
 * automatic discount (new accounts: 50% for the first 24 hours before 2027-01-01, then 40% for 12 hours; older accounts: a permanent 40%), and a coupon
 * code can be added on top of it. STARs are then spent on cloud-server products (delivered by the operator)
 * or on turning one name permanent.
 *
 * The payment side speaks NodeLoc's Epay-compatible interface (MD5 signature):
 *   POST https://www.nodeloc.com/payment/api/pay/create   -> pay_info (cashier URL)
 *   GET  notify_url                                      -> signed TRADE_SUCCESS notification
 * The merchant id, key and the currency/energy rate are settings: nothing is hard-coded, and until they are
 * filled in the shop says that the payment channel is not configured instead of guessing.
 */

function stars_schema_ready(): bool
{
    if (isset($GLOBALS['FD_STARS_READY'])) {
        return (bool)$GLOBALS['FD_STARS_READY'];
    }
    $ready = false;
    try {
        $ready = db_one("SHOW COLUMNS FROM users LIKE 'stars'") !== null
            && db_one("SHOW TABLES LIKE 'star_transactions'") !== null
            && db_one("SHOW TABLES LIKE 'star_orders'") !== null
            && db_one("SHOW TABLES LIKE 'star_coupons'") !== null
            && db_one("SHOW TABLES LIKE 'star_server_products'") !== null
            && db_one("SHOW TABLES LIKE 'star_server_orders'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }
    $GLOBALS['FD_STARS_READY'] = $ready;

    return $ready;
}

function star_shop_enabled(): bool
{
    return stars_schema_ready() && setting_bool('star_shop_enabled', true);
}

function star_energy_per_star(): int
{
    $base = max(1, (int)setting('star_energy_per_star', '20'));
    $raw  = trim((string)setting('star_energy_rate_start', '2027-01-01 00:00:00'));
    if ($raw === '') {
        return $base;
    }
    try {
        $when = new DateTime($raw, new DateTimeZone('Asia/Shanghai'));
    } catch (Throwable $e) {
        return $base;
    }
    if (time() < $when->getTimestamp()) {
        return $base;
    }

    // From the scheduled date on, the base rate changes; account/coupon discounts still apply on top.
    return max(1, (int)setting('star_energy_per_star_after', '40'));
}

/** Has a scheduled pricing/policy date (Asia/Shanghai) arrived? */
function star_schedule_started(string $settingKey, string $default): bool
{
    $raw = trim((string)setting($settingKey, $default));
    if ($raw === '') {
        return false;
    }
    try {
        $when = new DateTime($raw, new DateTimeZone('Asia/Shanghai'));
    } catch (Throwable $e) {
        return false;
    }

    return time() >= $when->getTimestamp();
}

function star_new_user_hours(): int
{
    $base = max(1, (int)setting('star_new_user_hours', '24'));
    if (star_schedule_started('star_new_user_policy_start', '2027-01-01 00:00:00')) {
        return max(1, (int)setting('star_new_user_hours_after', '12'));
    }

    return $base;
}

function star_new_discount(): int
{
    $base = max(0, min(100, (int)setting('star_new_discount', '50')));
    if (star_schedule_started('star_new_user_policy_start', '2027-01-01 00:00:00')) {
        return max(0, min(100, (int)setting('star_new_discount_after', '40')));
    }

    return $base;
}

function star_old_discount(): int
{
    return max(0, min(100, (int)setting('star_old_discount', '40')));
}

function star_coupon_cap(): int
{
    return max(1, min(100, (int)setting('star_coupon_cap', '100')));
}

/** When a coupon makes the order free, one order may not create more than this many STARs. */
function star_free_max_stars(): int
{
    return max(1, min(1000, (int)setting('star_free_max_stars', '20')));
}

function star_domain_permanent_price(): int
{
    return max(1, (int)setting('star_domain_permanent_price', '1'));
}

function star_balance(int $userId): int
{
    try {
        return (int)db_value('SELECT stars FROM users WHERE id = ?', [$userId], 0);
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Adds (or, with a negative delta, spends) STARs. Never lets the balance go below zero.
 *
 * @return array{ok:bool,error:string,balance:int}
 */
function stars_change(int $userId, int $delta, string $reason, ?string $refType = null, ?int $refId = null,
    string $note = ''): array
{
    if (!stars_schema_ready() || $userId <= 0 || $delta === 0) {
        return ['ok' => false, 'error' => 'schema', 'balance' => 0];
    }
    $stmt = db_query(
        'UPDATE users SET stars = stars + ?, stars_updated_at = NOW() WHERE id = ? AND stars + ? >= 0',
        [$delta, $userId, $delta]
    );
    if ($stmt->rowCount() < 1) {
        return ['ok' => false, 'error' => 'balance', 'balance' => star_balance($userId)];
    }
    $balance = star_balance($userId);
    db_query(
        'INSERT INTO star_transactions (user_id, delta, balance_after, reason, ref_type, ref_id, note, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())',
        [$userId, $delta, $balance, $reason, $refType, $refId, $note !== '' ? substr($note, 0, 255) : null]
    );

    return ['ok' => true, 'error' => '', 'balance' => $balance];
}

/** The automatic discount for this account. New accounts get the first-24-hours rate, everyone else the old one. */
function star_account_discount(array $user): array
{
    $created = trim((string)($user['created_at'] ?? ''));
    $age = 0;
    if ($created !== '') {
        try {
            $age = (int)db_value('SELECT TIMESTAMPDIFF(SECOND, ?, NOW())', [$created], 0);
        } catch (Throwable $e) {
            $age = 0;
        }
    }
    $isNew = $created !== '' && $age >= 0 && $age <= star_new_user_hours() * 3600;

    return $isNew
        ? ['new' => true, 'percent' => star_new_discount(), 'label' => 'new']
        : ['new' => false, 'percent' => star_old_discount(), 'label' => 'old'];
}

/** A coupon code that may be used right now, or an explanation why not. */
function star_coupon_find(string $code): array
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return ['ok' => false, 'error' => 'empty', 'coupon' => null];
    }
    $row = db_one('SELECT * FROM star_coupons WHERE UPPER(code) = ? LIMIT 1', [$code]);
    if ($row === null) {
        return ['ok' => false, 'error' => 'missing', 'coupon' => null];
    }
    if ((int)$row['active'] !== 1) {
        return ['ok' => false, 'error' => 'inactive', 'coupon' => $row];
    }
    if ((int)$row['percent_off'] <= 0) {
        return ['ok' => false, 'error' => 'bad', 'coupon' => $row];
    }
    if ((int)$row['max_uses'] > 0 && (int)$row['used_count'] >= (int)$row['max_uses']) {
        return ['ok' => false, 'error' => 'used', 'coupon' => $row];
    }
    $expires = trim((string)($row['expires_at'] ?? ''));
    if ($expires !== '' && strtotime($expires) !== false && strtotime($expires) < time()) {
        return ['ok' => false, 'error' => 'expired', 'coupon' => $row];
    }

    return ['ok' => true, 'error' => '', 'coupon' => $row];
}

/**
 * What one purchase would cost, in STARs, energy and money.
 *
 * @return array{ok:bool,error:string,stars:int,base_energy:int,discount:int,account_discount:int,
 *               coupon_discount:int,coupon_code:string,energy:int,money:float}
 */
/** Has this account already used this coupon? One coupon code = one use per account. */
function star_coupon_used_by_user(int $couponId, int $userId): bool
{
    if ($couponId <= 0 || $userId <= 0) {
        return false;
    }
    try {
        return db_one('SELECT id FROM star_coupon_uses WHERE coupon_id = ? AND user_id = ? LIMIT 1',
            [$couponId, $userId]) !== null;
    } catch (Throwable $e) {
        return false;
    }
}

/** Reserves a coupon for one account/order; the unique key prevents two orders using it at once. */
function star_coupon_reserve(int $couponId, int $userId, int $orderId): bool
{
    if ($couponId <= 0 || $userId <= 0) {
        return false;
    }
    try {
        db_query('INSERT INTO star_coupon_uses (coupon_id, user_id, order_id, created_at) VALUES (?, ?, ?, NOW())',
            [$couponId, $userId, $orderId]);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function star_coupon_release(int $couponId, int $userId, int $orderId): void
{
    try {
        db_query('DELETE FROM star_coupon_uses WHERE coupon_id = ? AND user_id = ? AND order_id = ?',
            [$couponId, $userId, $orderId]);
    } catch (Throwable $e) {
    }
}

function star_quote(array $user, int $stars, string $couponCode = ''): array
{
    $stars = max(1, min(1000, $stars));
    $base  = $stars * star_energy_per_star();
    $account = star_account_discount($user);
    $discount = $account['percent'];
    $couponCode = strtoupper(trim($couponCode));
    $couponDiscount = 0;
    if ($couponCode !== '') {
        $check = star_coupon_find($couponCode);
        if (empty($check['ok'])) {
            return ['ok' => false, 'error' => $check['error'], 'stars' => $stars, 'base_energy' => $base,
                'discount' => $discount, 'account_discount' => $discount, 'coupon_discount' => 0,
                'coupon_code' => $couponCode, 'energy' => 0, 'money' => 0.0];
        }
        if (star_coupon_used_by_user((int)$check['coupon']['id'], (int)$user['id'])) {
            return ['ok' => false, 'error' => 'used_account', 'stars' => $stars, 'base_energy' => $base,
                'discount' => $discount, 'account_discount' => $discount, 'coupon_discount' => 0,
                'coupon_code' => $couponCode, 'energy' => 0, 'money' => 0.0];
        }
        $couponDiscount = (int)$check['coupon']['percent_off'];
        $discount += $couponDiscount;
    }
    $discount = max(0, min(star_coupon_cap(), $discount));
    $freeOrder = $discount >= 100 || $couponDiscount >= 100;
    if ($freeOrder && $stars > star_free_max_stars()) {
        return ['ok' => false, 'error' => 'free_limit', 'stars' => $stars, 'base_energy' => $base,
            'discount' => $discount, 'account_discount' => $account['percent'],
            'coupon_discount' => $couponDiscount, 'coupon_code' => $couponCode, 'energy' => 0, 'money' => 0.0];
    }
    $energy = (int)ceil($base * (100 - $discount) / 100);
    $rate = max(0.0001, (float)setting('nodeloc_epay_energy_per_unit', '1'));

    return [
        'ok' => true, 'error' => '', 'stars' => $stars, 'base_energy' => $base,
        'discount' => $discount, 'account_discount' => $account['percent'],
        'coupon_discount' => $couponDiscount, 'coupon_code' => $couponCode,
        'energy' => max(0, $energy), 'money' => round(max(0, $energy) / $rate, 2),
    ];
}

function star_order_no(): string
{
    return 'STAR' . date('YmdHis') . strtoupper(bin2hex(random_bytes(3)));
}

/** Creates the pending top-up order, before the cashier is called. */
function star_order_create(array $user, array $quote): array
{
    $orderNo = star_order_no();
    db_query(
        "INSERT INTO star_orders (order_no, user_id, stars, base_energy, discount_percent, coupon_code,
            energy, money, status, provider, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', 'nodeloc', NOW())",
        [$orderNo, (int)$user['id'], (int)$quote['stars'], (int)$quote['base_energy'], (int)$quote['discount'],
         $quote['coupon_code'] !== '' ? $quote['coupon_code'] : null, (int)$quote['energy'], $quote['money']]
    );

    return db_one('SELECT * FROM star_orders WHERE order_no = ?', [$orderNo]) ?? [];
}

/** The Epay-compatible MD5 signature. Empty values, sign and sign_type are left out. */
function star_epay_sign(array $params, string $key): string
{
    unset($params['sign'], $params['sign_type']);
    $clean = [];
    foreach ($params as $k => $v) {
        if ($v === null || $v === '') {
            continue;
        }
        $clean[(string)$k] = (string)$v;
    }
    ksort($clean, SORT_STRING);
    $pairs = [];
    foreach ($clean as $k => $v) {
        $pairs[] = $k . '=' . $v;
    }

    return md5(implode('&', $pairs) . $key);
}

function star_epay_verify(array $params): bool
{
    $key = trim((string)setting('nodeloc_epay_key', ''));
    if ($key === '' || empty($params['sign'])) {
        return false;
    }
    $pid = trim((string)setting('nodeloc_epay_pid', ''));
    if ($pid !== '' && isset($params['pid']) && (string)$params['pid'] !== $pid) {
        return false;
    }

    return hash_equals(star_epay_sign($params, $key), strtolower((string)$params['sign']));
}

/** Calls the NodeLoc cashier and returns {ok,error,payment_url}. */
function star_epay_create(array $order): array
{
    $pid = trim((string)setting('nodeloc_epay_pid', ''));
    $key = trim((string)setting('nodeloc_epay_key', ''));
    if ($pid === '' || $key === '') {
        return ['ok' => false, 'error' => 'not_configured', 'payment_url' => ''];
    }
    $endpoint = trim((string)setting('nodeloc_epay_endpoint', 'https://www.nodeloc.com/payment/api/pay/create'));
    if ($endpoint === '') {
        $endpoint = 'https://www.nodeloc.com/payment/api/pay/create';
    }
    $notify = trim((string)setting('nodeloc_epay_notify', ''));
    if ($notify === '') {
        $notify = rtrim(app_base_url(), '/') . '/pay/nodeloc-notify.php';
    }
    $return = trim((string)setting('nodeloc_epay_return', ''));
    if ($return === '') {
        $return = rtrim(app_base_url(), '/') . '/account/shop.php?paid=1';
    }
    $params = [
        'pid'          => $pid,
        'out_trade_no' => (string)$order['order_no'],
        'name'         => 'STAR ' . (int)$order['stars'],
        'money'        => number_format((float)$order['money'], 2, '.', ''),
        'notify_url'   => $notify,
        'return_url'   => $return,
    ];
    $type = trim((string)setting('nodeloc_epay_type', ''));
    if ($type !== '') {
        $params['type'] = $type;
    }
    $params['sign'] = star_epay_sign($params, $key);
    $params['sign_type'] = 'MD5';

    $status = 0;
    $raw = '';
    $curlError = '';
    if (function_exists('curl_init')) {
        // NodeLoc's edge occasionally answers slowly or briefly drops a connection. One lost attempt must not
        // make the holder start over: retry a transport-level failure twice, with IPv4 pinned and a real
        // User-Agent (the CDN is friendlier to it than to PHP's default).
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query($params),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
                CURLOPT_ENCODING       => '',
                CURLOPT_USERAGENT      => 'freedns.my STAR shop/1.0 (+https://freedns.my)',
                CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            ]);
            $out = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $raw = is_string($out) ? $out : '';
            $curlError = curl_error($ch);
            curl_close($ch);
            if ($raw !== '' && $status > 0) {
                break;
            }
            if ($attempt < 2) {
                sleep($attempt);
            }
        }
    }
    $data = json_decode($raw, true);
    $url = '';
    if (is_array($data)) {
        foreach (['pay_info', 'payurl', 'url', 'payment_url'] as $keyName) {
            if (isset($data[$keyName]) && is_string($data[$keyName]) && $data[$keyName] !== '') {
                $url = $data[$keyName];
                break;
            }
        }
        if ($url === '' && isset($data['data']) && is_array($data['data'])) {
            foreach (['pay_info', 'payurl', 'url', 'payment_url'] as $keyName) {
                if (isset($data['data'][$keyName]) && is_string($data['data'][$keyName])) {
                    $url = $data['data'][$keyName];
                    break;
                }
            }
        }
    }
    if ($url !== '') {
        return ['ok' => true, 'error' => '', 'payment_url' => $url, 'raw' => $raw];
    }
    $error = 'HTTP ' . $status;
    if (is_array($data)) {
        $error = (string)($data['msg'] ?? $data['message'] ?? $data['error'] ?? $error);
    }
    if ($status === 0 || $status === 200) {
        $error = $curlError !== ''
            ? '无法连接 NodeLoc 收银台（' . $curlError . '），请稍后重试。'
            : ($raw !== '' ? '收银台没有返回支付地址：' . substr($raw, 0, 250) : '收银台没有返回支付地址，请稍后重试。');
    }
    log_action('star_payment_create_failed', 'star_order', (int)($order['id'] ?? 0),
        'status=' . $status . ' curl=' . $curlError . ' | ' . substr($raw, 0, 400));

    return ['ok' => false, 'error' => $error, 'payment_url' => '', 'raw' => $raw];
}

/**
 * Credits a paid order once. Safe to call repeatedly (the notification may be retried).
 *
 * @return array{ok:bool,error:string,order:array}
 */
function star_order_fulfill(string $orderNo, string $transactionId, string $raw = ''): array
{
    $order = db_one('SELECT * FROM star_orders WHERE order_no = ? LIMIT 1', [$orderNo]);
    if ($order === null) {
        return ['ok' => false, 'error' => 'order_missing', 'order' => []];
    }
    if ((string)$order['status'] === 'paid') {
        return ['ok' => true, 'error' => '', 'order' => $order];
    }
    $stmt = db_query(
        "UPDATE star_orders SET status = 'paid', transaction_id = ?, paid_at = NOW(), raw = ? 
          WHERE id = ? AND status = 'pending'",
        [substr($transactionId, 0, 190), $raw !== '' ? substr($raw, 0, 65000) : null, (int)$order['id']]
    );
    if ($stmt->rowCount() < 1) {
        $again = db_one('SELECT * FROM star_orders WHERE id = ?', [(int)$order['id']]);

        return ['ok' => $again !== null && (string)$again['status'] === 'paid', 'error' => 'not_pending',
            'order' => $again ?? []];
    }
    stars_change((int)$order['user_id'], (int)$order['stars'], 'topup', 'star_order', (int)$order['id'],
        'order ' . $orderNo);
    $couponCode = trim((string)($order['coupon_code'] ?? ''));
    if ($couponCode !== '') {
        db_query('UPDATE star_coupons SET used_count = used_count + 1 WHERE UPPER(code) = ?', [strtoupper($couponCode)]);
    }
    log_action('star_topup', 'user', (int)$order['user_id'],
        'order ' . $orderNo . ': +' . (int)$order['stars'] . ' STAR for ' . (int)$order['energy'] . ' energy');
    $order['status'] = 'paid';

    return ['ok' => true, 'error' => '', 'order' => $order];
}

/** A holder buys one server product with STARs. Delivery is manual: the order stays pending until staff ships it. */
function star_buy_server(array $user, int $productId): array
{
    $product = db_one('SELECT * FROM star_server_products WHERE id = ? AND active = 1 LIMIT 1', [$productId]);
    if ($product === null) {
        return ['ok' => false, 'error' => 'product'];
    }
    $stock = (int)$product['stock'];
    if ($stock === 0) {
        return ['ok' => false, 'error' => 'stock'];
    }
    $price = max(1, (int)$product['stars']);
    if (star_balance((int)$user['id']) < $price) {
        return ['ok' => false, 'error' => 'balance'];
    }
    $spend = stars_change((int)$user['id'], -$price, 'server', 'server_product', (int)$product['id'],
        (string)$product['name']);
    if (empty($spend['ok'])) {
        return ['ok' => false, 'error' => 'balance'];
    }
    if ($stock > 0) {
        $stmt = db_query('UPDATE star_server_products SET stock = stock - 1 WHERE id = ? AND stock > 0',
            [(int)$product['id']]);
        if ($stmt->rowCount() < 1) {
            stars_change((int)$user['id'], $price, 'refund', 'server_product', (int)$product['id'], 'sold out');

            return ['ok' => false, 'error' => 'stock'];
        }
    }
    db_query(
        "INSERT INTO star_server_orders (user_id, product_id, product_name, stars, status, created_at)
         VALUES (?, ?, ?, ?, 'pending', NOW())",
        [(int)$user['id'], (int)$product['id'], (string)$product['name'], $price]
    );
    log_action('star_server_order', 'user', (int)$user['id'],
        (string)$user['id'] . ' bought server product #' . (int)$product['id'] . ' for ' . $price . ' STAR');

    return ['ok' => true, 'error' => '', 'price' => $price];
}

/** Turns one renewable name into a permanent one for STARs. */
function star_upgrade_domain(array $user, array $domain): array
{
    if (trim((string)($domain['expires_at'] ?? '')) === '') {
        return ['ok' => false, 'error' => 'already'];
    }
    if ((string)($domain['status'] ?? '') !== 'active') {
        return ['ok' => false, 'error' => 'status'];
    }
    $price = star_domain_permanent_price();
    if (star_balance((int)$user['id']) < $price) {
        return ['ok' => false, 'error' => 'balance'];
    }
    $spend = stars_change((int)$user['id'], -$price, 'domain_permanent', 'domain', (int)$domain['id'],
        (string)$domain['name']);
    if (empty($spend['ok'])) {
        return ['ok' => false, 'error' => 'balance'];
    }
    db_query('UPDATE domains SET expires_at = NULL, updated_at = NOW() WHERE id = ?', [(int)$domain['id']]);
    log_action('domain_made_permanent', 'domain', (int)$domain['id'],
        (string)$domain['name'] . ' made permanent for ' . $price . ' STAR by user #' . (int)$user['id']);

    return ['ok' => true, 'error' => '', 'price' => $price];
}

/* ------------------------------------------------------------------ vouchers */

function star_voucher_table_ready(): bool
{
    try {
        return db_one("SHOW TABLES LIKE 'star_vouchers'") !== null;
    } catch (Throwable $e) {
        return false;
    }
}

/** Mails the one-time voucher code. The code itself is never stored in plain text. */
function star_voucher_email(array $user, string $code, string $kind, string $productName, int $price): array
{
    $zh = function_exists('is_zh') && is_zh();
    $site = (string)setting('site_title', 'freedns.my');
    $what = $kind === 'server'
        ? ($zh ? '服务器兑换券' : 'server voucher')
        : ($zh ? '域名永久升级兑换券' : 'permanent-domain voucher');
    $subject = $zh ? $site . '：' . $what : $site . ': ' . $what;
    $lines = $zh
        ? [
            '你好 ' . (string)$user['username'] . '，',
            '',
            '你已成功用 ' . $price . ' STAR 兑换：' . $what . ($productName !== '' ? '（' . $productName . '）' : '') . '。',
            '',
            '兑换券代码：' . $code,
            '',
            '请到「控制台 → STAR 商城 → 使用兑换券」填写上面的代码完成结账。',
            '兑换券代码只显示这一次，这封邮件也只发送一次，请妥善保存。',
            '',
            rtrim(app_base_url(), '/') . '/account/shop.php',
            '',
            $site,
        ]
        : [
            'Hello ' . (string)$user['username'] . ',',
            '',
            'You have redeemed ' . $price . ' STAR for: ' . $what . ($productName !== '' ? ' (' . $productName . ')' : '') . '.',
            '',
            'Voucher code: ' . $code,
            '',
            'Open Console -> STAR shop -> Use a voucher and enter the code to finish the checkout.',
            'The voucher code is shown only once and this e-mail is sent only once; keep it safe.',
            '',
            rtrim(app_base_url(), '/') . '/account/shop.php',
            '',
            $site,
        ];
    $sent = send_mail((string)$user['email'], $subject, implode("\n", $lines));

    return ['ok' => $sent, 'error' => $sent ? '' : (string)($GLOBALS['FD_MAIL_ERROR'] ?? 'mail failed')];
}

/**
 * Spends STARs and creates a one-time voucher. The caller shows the returned code to the holder once and the
 * e-mail carries a copy; only the hash is kept, so the code cannot be shown again later.
 *
 * @return array{ok:bool,error:string,code:string,id:int,email_sent:bool,email_error:string}
 */
function star_voucher_create(array $user, string $kind, ?int $productId, string $productName, int $price): array
{
    if (!star_shop_enabled() || !star_voucher_table_ready()) {
        return ['ok' => false, 'error' => 'schema', 'code' => '', 'id' => 0, 'email_sent' => false, 'email_error' => ''];
    }
    $kind = $kind === 'server' ? 'server' : 'domain_permanent';
    $price = max(1, $price);
    if (star_balance((int)$user['id']) < $price) {
        return ['ok' => false, 'error' => 'balance', 'code' => '', 'id' => 0, 'email_sent' => false, 'email_error' => ''];
    }
    $spend = stars_change((int)$user['id'], -$price, $kind === 'server' ? 'voucher_server' : 'voucher_domain',
        'voucher', $productId, $productName !== '' ? $productName : $kind);
    if (empty($spend['ok'])) {
        return ['ok' => false, 'error' => 'balance', 'code' => '', 'id' => 0, 'email_sent' => false, 'email_error' => ''];
    }

    $code = 'FD-' . strtoupper(bin2hex(random_bytes(4)));
    $hash = hash('sha256', $code);
    try {
        db_query(
            "INSERT INTO star_vouchers (user_id, code_hash, kind, product_id, product_name, stars_paid, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, 'unused', NOW())",
            [(int)$user['id'], $hash, $kind, $productId, $productName !== '' ? substr($productName, 0, 120) : null, $price]
        );
    } catch (Throwable $e) {
        stars_change((int)$user['id'], $price, 'refund', 'voucher', $productId, 'voucher insert failed');

        return ['ok' => false, 'error' => 'insert', 'code' => '', 'id' => 0, 'email_sent' => false, 'email_error' => ''];
    }
    $id = (int)db()->lastInsertId();
    $mail = star_voucher_email($user, $code, $kind, $productName, $price);
    db_query('UPDATE star_vouchers SET email_sent = ?, email_error = ? WHERE id = ?',
        [$mail['ok'] ? 1 : 0, $mail['ok'] ? null : substr((string)$mail['error'], 0, 255), $id]);
    log_action('star_voucher_create', 'voucher', $id,
        $kind . ' voucher for ' . $price . ' STAR, user #' . (int)$user['id'] . '; email ' . ($mail['ok'] ? 'sent' : 'FAILED'));

    return ['ok' => true, 'error' => '', 'code' => $code, 'id' => $id,
        'email_sent' => $mail['ok'], 'email_error' => (string)$mail['error']];
}

function star_voucher_lookup(string $code): ?array
{
    $code = strtoupper(trim($code));
    if (!star_voucher_table_ready() || $code === '') {
        return null;
    }

    return db_one('SELECT * FROM star_vouchers WHERE code_hash = ? LIMIT 1', [hash('sha256', $code)]);
}

/** Uses a permanent-domain voucher on one name. */
function star_voucher_use_domain(array $user, string $code, int $domainId): array
{
    $voucher = star_voucher_lookup($code);
    if ($voucher === null) {
        return ['ok' => false, 'error' => 'missing'];
    }
    if ((int)$voucher['user_id'] !== (int)$user['id']) {
        return ['ok' => false, 'error' => 'owner'];
    }
    if ((string)$voucher['kind'] !== 'domain_permanent') {
        return ['ok' => false, 'error' => 'kind'];
    }
    $voucherExpires = trim((string)($voucher['expires_at'] ?? ''));
    if ($voucherExpires !== '' && (int)db_value('SELECT (? < NOW())', [$voucherExpires], 0) === 1) {
        return ['ok' => false, 'error' => 'expired'];
    }
    if ((string)$voucher['status'] !== 'unused') {
        return ['ok' => false, 'error' => 'used'];
    }
    $domain = user_domain($user, $domainId);
    if ($domain === null) {
        return ['ok' => false, 'error' => 'domain'];
    }
    if (trim((string)($domain['expires_at'] ?? '')) === '') {
        return ['ok' => false, 'error' => 'already'];
    }
    if ((string)($domain['status'] ?? '') !== 'active') {
        return ['ok' => false, 'error' => 'status'];
    }
    $restrict = trim((string)($voucher['restrict_suffix'] ?? ''));
    if ($restrict !== '' && strcasecmp((string)($domain['zone'] ?? ''), $restrict) !== 0) {
        return ['ok' => false, 'error' => 'suffix'];
    }
    $usesTotal = max(1, (int)($voucher['uses_total'] ?? 1));
    $usesUsed  = max(0, (int)($voucher['uses_used'] ?? 0));
    if ($usesUsed >= $usesTotal) {
        return ['ok' => false, 'error' => 'used'];
    }
    $stmt = db_query(
        "UPDATE star_vouchers
            SET uses_used = uses_used + 1,
                status = IF(uses_used >= uses_total, 'used', 'unused'),
                used_at = NOW()
          WHERE id = ? AND status = 'unused' AND uses_used < uses_total",
        [(int)$voucher['id']]
    );
    if ($stmt->rowCount() < 1) {
        return ['ok' => false, 'error' => 'used'];
    }
    db_query('UPDATE domains SET expires_at = NULL, updated_at = NOW() WHERE id = ?', [(int)$domain['id']]);
    log_action('star_voucher_use_domain', 'voucher', (int)$voucher['id'],
        'voucher used on ' . (string)$domain['name'] . ' by user #' . (int)$user['id']);

    return ['ok' => true, 'error' => '', 'domain' => (string)$domain['name']];
}

/** Uses a server voucher; the product is the one bought with it, and the order waits for manual delivery. */
function star_voucher_use_server(array $user, string $code, int $productId = 0): array
{
    $voucher = star_voucher_lookup($code);
    if ($voucher === null) {
        return ['ok' => false, 'error' => 'missing'];
    }
    if ((int)$voucher['user_id'] !== (int)$user['id']) {
        return ['ok' => false, 'error' => 'owner'];
    }
    if ((string)$voucher['kind'] !== 'server') {
        return ['ok' => false, 'error' => 'kind'];
    }
    $voucherExpires = trim((string)($voucher['expires_at'] ?? ''));
    if ($voucherExpires !== '' && (int)db_value('SELECT (? < NOW())', [$voucherExpires], 0) === 1) {
        return ['ok' => false, 'error' => 'expired'];
    }
    if ((string)$voucher['status'] !== 'unused') {
        return ['ok' => false, 'error' => 'used'];
    }
    $chosenProductId = (int)($voucher['product_id'] ?? 0);
    if ($chosenProductId <= 0) {
        $chosenProductId = max(0, $productId);
    }
    if ($chosenProductId <= 0) {
        return ['ok' => false, 'error' => 'product_choice'];
    }
    $product = db_one('SELECT * FROM star_server_products WHERE id = ? AND active = 1 LIMIT 1',
        [$chosenProductId]);
    if ($product === null) {
        return ['ok' => false, 'error' => 'product'];
    }
    if ((int)$product['stock'] === 0) {
        return ['ok' => false, 'error' => 'stock'];
    }
    $stmt = db_query("UPDATE star_vouchers SET status = 'used', used_at = NOW() WHERE id = ? AND status = 'unused'",
        [(int)$voucher['id']]);
    if ($stmt->rowCount() < 1) {
        return ['ok' => false, 'error' => 'used'];
    }
    if ((int)$product['stock'] > 0) {
        $stock = db_query('UPDATE star_server_products SET stock = stock - 1 WHERE id = ? AND stock > 0',
            [(int)$product['id']]);
        if ($stock->rowCount() < 1) {
            db_query("UPDATE star_vouchers SET status = 'unused', used_at = NULL WHERE id = ?", [(int)$voucher['id']]);

            return ['ok' => false, 'error' => 'stock'];
        }
    }
    db_query(
        "INSERT INTO star_server_orders (user_id, product_id, product_name, stars, status, note, created_at)
         VALUES (?, ?, ?, ?, 'pending', ?, NOW())",
        [(int)$user['id'], (int)$product['id'], (string)$product['name'], (int)$voucher['stars_paid'],
         'voucher ' . (string)$voucher['id']]
    );
    log_action('star_voucher_use_server', 'voucher', (int)$voucher['id'],
        'voucher used for product #' . (int)$product['id'] . ' by user #' . (int)$user['id']);

    return ['ok' => true, 'error' => '', 'product' => (string)$product['name']];
}
