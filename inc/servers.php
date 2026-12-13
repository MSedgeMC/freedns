<?php
declare(strict_types=1);

/**
 * freedns.my - free cloud servers (Rainyun RCS), ported from the vc.ci registry.
 *
 * The operator puts already-provisioned RCS instances into server_nodes; a holder buys one with STARs.
 * The RCS billing stays on the platform account, while this registry only keeps the allocation, the
 * expiry date and the console credentials. Renewal charges STARs and extends one month.
 *
 * Tables (see upgrade-servers.sql): server_plans, server_nodes, servers.
 */

function servers_tables_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = false;
    try {
        $ready = db_one("SHOW TABLES LIKE 'server_plans'") !== null
            && db_one("SHOW TABLES LIKE 'server_nodes'") !== null
            && db_one("SHOW TABLES LIKE 'servers'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

function server_now(): string
{
    return date('Y-m-d H:i:s');
}

/* ------------------------------------------------------------------ plans */

function server_plans(bool $listedOnly = false): array
{
    if (!servers_tables_ready()) {
        return [];
    }
    $where = $listedOnly ? "WHERE p.status = 'listed'" : '';

    return db_all(
        "SELECT p.*,
                (SELECT COUNT(*) FROM server_nodes n WHERE n.plan_id = p.id AND n.status = 'available') AS stock
           FROM server_plans p
           $where
          ORDER BY p.sort ASC, p.id ASC"
    );
}

function server_plan(int $id): ?array
{
    if (!servers_tables_ready() || $id <= 0) {
        return null;
    }

    return db_one(
        "SELECT p.*,
                (SELECT COUNT(*) FROM server_nodes n WHERE n.plan_id = p.id AND n.status = 'available') AS stock
           FROM server_plans p WHERE p.id = ?",
        [$id]
    );
}

/** @return array{ok:bool,error:string,id:int} */
function server_plan_save(array $data, ?int $id = null): array
{
    if (!servers_tables_ready()) {
        return ['ok' => false, 'error' => 'The server tables are not ready.', 'id' => 0];
    }
    $name = trim((string)($data['name'] ?? ''));
    if ($name === '' || strlen($name) > 120) {
        return ['ok' => false, 'error' => 'Give the plan a name (1-120 characters).', 'id' => 0];
    }

    $ints = ['cpu', 'memory_gb', 'disk_gb', 'bandwidth_up', 'bandwidth_down', 'traffic_gb',
        'ipv4', 'ipv6', 'price_stars', 'renew_stars', 'duration_months', 'sort'];
    $row = [
        'name'            => $name,
        'region'          => trim((string)($data['region'] ?? '')),
        'notes'           => trim((string)($data['notes'] ?? '')),
        'filing_required' => !empty($data['filing_required']) ? 1 : 0,
        'status'          => (string)($data['status'] ?? 'listed') === 'hidden' ? 'hidden' : 'listed',
        'updated_at'      => server_now(),
    ];
    foreach ($ints as $field) {
        $row[$field] = max(0, (int)($data[$field] ?? 0));
    }
    if ($row['cpu'] < 1) $row['cpu'] = 1;
    if ($row['memory_gb'] < 1) $row['memory_gb'] = 1;
    if ($row['disk_gb'] < 1) $row['disk_gb'] = 1;
    if ($row['ipv4'] < 1) $row['ipv4'] = 1;
    if ($row['duration_months'] < 1) $row['duration_months'] = 1;

    if ($id !== null && $id > 0) {
        if (server_plan($id) === null) {
            return ['ok' => false, 'error' => 'Plan not found.', 'id' => 0];
        }
        $sets = [];
        $args = [];
        foreach ($row as $key => $value) {
            $sets[] = '`' . $key . '` = ?';
            $args[] = $value;
        }
        $args[] = $id;
        db_query('UPDATE server_plans SET ' . implode(', ', $sets) . ' WHERE id = ?', $args);

        return ['ok' => true, 'error' => '', 'id' => $id];
    }

    $row['created_at'] = server_now();
    $cols = array_keys($row);
    $sql = 'INSERT INTO server_plans (`' . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
    db_query($sql, array_values($row));

    return ['ok' => true, 'error' => '', 'id' => (int)db()->lastInsertId()];
}

function server_plan_toggle(int $id): void
{
    $plan = server_plan($id);
    if ($plan === null) {
        return;
    }
    db_query('UPDATE server_plans SET status = ?, updated_at = ? WHERE id = ?',
        [(string)$plan['status'] === 'listed' ? 'hidden' : 'listed', server_now(), $id]);
}

/* ------------------------------------------------------------------ nodes */

function server_nodes(int $planId): array
{
    if (!servers_tables_ready() || $planId <= 0) {
        return [];
    }

    return db_all(
        "SELECT * FROM server_nodes WHERE plan_id = ?
          ORDER BY CASE WHEN status = 'available' THEN 0 ELSE 1 END, id ASC",
        [$planId]
    );
}

function server_node(int $nodeId): ?array
{
    return servers_tables_ready() && $nodeId > 0
        ? db_one('SELECT * FROM server_nodes WHERE id = ?', [$nodeId]) : null;
}

/** @return array{ok:bool,error:string,id:int} */
function server_node_add(int $planId, string $rcsId, bool $verify = true): array
{
    $rcsId = preg_replace('/\D+/', '', trim($rcsId)) ?? '';
    if ($rcsId === '' || strlen($rcsId) > 32) {
        return ['ok' => false, 'error' => 'Enter the numeric RCS instance id.', 'id' => 0];
    }
    if (server_plan($planId) === null) {
        return ['ok' => false, 'error' => 'Plan not found.', 'id' => 0];
    }
    if (db_one('SELECT id FROM server_nodes WHERE rcs_id = ?', [$rcsId]) !== null) {
        return ['ok' => false, 'error' => 'That RCS id is already in the pool.', 'id' => 0];
    }
    if ($verify) {
        $lookup = server_rainyun_lookup($rcsId);
        if (!$lookup['ok']) {
            return ['ok' => false, 'error' => $lookup['error'], 'id' => 0];
        }
    }
    db_query('INSERT INTO server_nodes (plan_id, rcs_id, status, created_at) VALUES (?, ?, ?, ?)',
        [$planId, $rcsId, 'available', server_now()]);

    return ['ok' => true, 'error' => '', 'id' => (int)db()->lastInsertId()];
}

function server_node_remove(int $nodeId): array
{
    $node = server_node($nodeId);
    if ($node === null) {
        return ['ok' => false, 'error' => 'Node not found.'];
    }
    if ((string)$node['status'] !== 'available') {
        return ['ok' => false, 'error' => 'This node is assigned; release the server first.'];
    }
    db_query('DELETE FROM server_nodes WHERE id = ?', [$nodeId]);

    return ['ok' => true, 'error' => ''];
}

/* ---------------------------------------------------------------- servers */

function servers_for_user(int $userId): array
{
    if (!servers_tables_ready() || $userId <= 0) {
        return [];
    }

    return db_all(
        "SELECT s.*, p.name AS plan_name, p.cpu, p.memory_gb, p.disk_gb,
                p.bandwidth_up, p.bandwidth_down, p.traffic_gb, p.ipv4, p.ipv6,
                p.region, p.filing_required, p.notes, p.renew_stars
           FROM servers s JOIN server_plans p ON p.id = s.plan_id
          WHERE s.user_id = ? ORDER BY s.id DESC",
        [$userId]
    );
}

function server_for_user(int $serverId, int $userId): ?array
{
    if (!servers_tables_ready() || $serverId <= 0 || $userId <= 0) {
        return null;
    }

    return db_one(
        "SELECT s.*, p.name AS plan_name, p.cpu, p.memory_gb, p.disk_gb,
                p.bandwidth_up, p.bandwidth_down, p.traffic_gb, p.ipv4, p.ipv6,
                p.region, p.filing_required, p.notes, p.renew_stars, p.price_stars,
                p.duration_months
           FROM servers s JOIN server_plans p ON p.id = s.plan_id
          WHERE s.id = ? AND s.user_id = ?",
        [$serverId, $userId]
    );
}

function server_any(int $serverId): ?array
{
    if (!servers_tables_ready() || $serverId <= 0) {
        return null;
    }

    return db_one(
        "SELECT s.*, p.name AS plan_name, u.username, u.email,
                p.cpu, p.memory_gb, p.disk_gb,
                p.bandwidth_up, p.bandwidth_down, p.traffic_gb, p.ipv4, p.ipv6,
                p.region, p.filing_required, p.notes, p.renew_stars
           FROM servers s
           JOIN server_plans p ON p.id = s.plan_id
           LEFT JOIN users u ON u.id = s.user_id
          WHERE s.id = ?",
        [$serverId]
    );
}

function server_month_add(string $base, int $months): string
{
    $timestamp = strtotime($base);
    if ($timestamp === false) {
        $timestamp = time();
    }

    return date('Y-m-d H:i:s', strtotime('+' . max(1, $months) . ' months', $timestamp));
}

function server_panel_url(): string
{
    $url = trim((string)setting('servers_panel_url', ''));

    return $url !== '' ? $url : 'https://app.rainyun.com/panel/login';
}

/**
 * Buys one available node from a plan.
 *
 * @return array{ok:bool,error:string,server:?array}
 */
function server_buy(int $userId, int $planId): array
{
    $plan = server_plan($planId);
    if ($plan === null || (string)$plan['status'] !== 'listed') {
        return ['ok' => false, 'error' => 'That plan is not on sale.', 'server' => null];
    }
    if ((int)$plan['stock'] < 1) {
        return ['ok' => false, 'error' => 'That plan is sold out. Ask an administrator to restock it.', 'server' => null];
    }
    if (star_balance($userId) < (int)$plan['price_stars']) {
        return ['ok' => false, 'error' => 'You need ' . (int)$plan['price_stars'] . ' STARs for this server.', 'server' => null];
    }

    $pdo = db();
    try {
        $pdo->beginTransaction();
        $node = db_one('SELECT * FROM server_nodes WHERE plan_id = ? AND status = ? ORDER BY id ASC LIMIT 1 FOR UPDATE',
            [$planId, 'available']);
        if ($node === null) {
            $pdo->rollBack();

            return ['ok' => false, 'error' => 'That plan is sold out.', 'server' => null];
        }

        $starts = server_now();
        $expires = server_month_add($starts, (int)$plan['duration_months']);
        db_query(
            "INSERT INTO servers (user_id, plan_id, node_id, rcs_id, status, starts_at, expires_at,
                panel_url, panel_username, panel_password, renew_count, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'active', ?, ?, ?, NULL, NULL, 0, ?, ?)",
            [$userId, $planId, (int)$node['id'], (string)$node['rcs_id'], $starts, $expires,
             server_panel_url(), $starts, $starts]
        );
        $serverId = (int)$pdo->lastInsertId();
        db_query('UPDATE server_nodes SET status = ?, server_id = ?, assigned_at = ? WHERE id = ?',
            ['assigned', $serverId, server_now(), (int)$node['id']]);

        if ((int)$plan['price_stars'] > 0) {
            $spend = stars_change($userId, -(int)$plan['price_stars'], 'server_purchase', 'server', $serverId,
                'server ' . $serverId . ' / RCS ' . $node['rcs_id']);
            if (empty($spend['ok'])) {
                throw new RuntimeException('stars');
            }
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return ['ok' => false, 'error' => 'Could not create the server. Try again.', 'server' => null];
    }

    log_action('server_buy', 'server', $serverId, 'RCS ' . $node['rcs_id'] . ' bought for ' . (int)$plan['price_stars'] . ' STAR');

    return ['ok' => true, 'error' => '', 'server' => server_for_user($serverId, $userId)];
}

/** Renews one month; expired servers become active again. */
function server_renew(int $serverId, int $userId): array
{
    $server = server_for_user($serverId, $userId);
    if ($server === null) {
        return ['ok' => false, 'error' => 'Server not found.'];
    }
    $cost = max(0, (int)($server['renew_stars'] ?? 0));
    if (star_balance($userId) < $cost) {
        return ['ok' => false, 'error' => 'You need ' . $cost . ' STARs to renew this server.'];
    }

    $expiresAt = (string)$server['expires_at'];
    $base = ((string)$server['status'] === 'expired' || strtotime($expiresAt) < time())
        ? server_now() : $expiresAt;
    $expires = server_month_add($base, 1);

    $pdo = db();
    try {
        $pdo->beginTransaction();
        if ($cost > 0) {
            $spend = stars_change($userId, -$cost, 'server_renew', 'server', $serverId,
                'renewal of RCS ' . $server['rcs_id']);
            if (empty($spend['ok'])) {
                throw new RuntimeException('stars');
            }
        }
        db_query('UPDATE servers SET expires_at = ?, status = ?, renew_count = renew_count + 1, updated_at = ? WHERE id = ?',
            [$expires, 'active', server_now(), $serverId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return ['ok' => false, 'error' => 'Could not renew the server. Try again.'];
    }

    if ((string)$server['status'] === 'expired') {
        server_rainyun_action((string)$server['rcs_id'], 'start');
    }
    log_action('server_renew', 'server', $serverId, 'renewed until ' . $expires);

    return ['ok' => true, 'error' => ''];
}

/** @return array{ok:bool,error:string} */
function server_action(int $serverId, int $userId, string $action, ?int $osId = null): array
{
    $server = server_for_user($serverId, $userId);
    if ($server === null) {
        return ['ok' => false, 'error' => 'Server not found.'];
    }
    if (!in_array($action, ['start', 'stop', 'reboot', 'reinstall'], true)) {
        return ['ok' => false, 'error' => 'Unknown action.'];
    }
    if ((string)$server['status'] === 'expired' && $action !== 'stop') {
        return ['ok' => false, 'error' => 'This server has expired. Renew it first.'];
    }
    if ((string)$server['status'] === 'suspended') {
        return ['ok' => false, 'error' => 'This server is suspended. Contact an administrator.'];
    }

    $body = [];
    if ($action === 'reinstall') {
        $osId = (int)$osId;
        if ($osId < 1) {
            return ['ok' => false, 'error' => 'Pick an operating system first.'];
        }
        $body = ['os_id' => $osId];
    }
    $result = server_rainyun_action((string)$server['rcs_id'], $action, $body);
    if (!$result['ok']) {
        return ['ok' => false, 'error' => (string)$result['error']];
    }
    log_action('server_' . $action, 'server', $serverId, 'RCS ' . $server['rcs_id']);

    return ['ok' => true, 'error' => ''];
}

/** Assigns an available node to a user from the back office. */
function server_assign(int $planId, int $nodeId, int $userId, int $months, string $panelUrl = '',
    string $panelUsername = '', string $panelPassword = ''): array
{
    $plan = server_plan($planId);
    $node = server_node($nodeId);
    if ($plan === null || $node === null || (int)$node['plan_id'] !== $planId
        || (string)$node['status'] !== 'available' || $userId <= 0) {
        return ['ok' => false, 'error' => 'Pick a user, a plan and an available node.', 'id' => 0];
    }
    $starts = server_now();
    $expires = server_month_add($starts, max(1, $months));
    $pdo = db();
    try {
        $pdo->beginTransaction();
        db_query(
            "INSERT INTO servers (user_id, plan_id, node_id, rcs_id, status, starts_at, expires_at,
                panel_url, panel_username, panel_password, renew_count, created_at, updated_at)
             VALUES (?, ?, ?, ?, 'active', ?, ?, ?, ?, ?, 0, ?, ?)",
            [$userId, $planId, $nodeId, (string)$node['rcs_id'], $starts, $expires,
             $panelUrl !== '' ? $panelUrl : server_panel_url(), $panelUsername !== '' ? $panelUsername : null,
             $panelPassword !== '' ? $panelPassword : null, $starts, $starts]
        );
        $serverId = (int)$pdo->lastInsertId();
        db_query('UPDATE server_nodes SET status = ?, server_id = ?, assigned_at = ? WHERE id = ?',
            ['assigned', $serverId, server_now(), $nodeId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        return ['ok' => false, 'error' => 'Could not assign that node.', 'id' => 0];
    }
    log_action('server_assign', 'server', $serverId, 'RCS ' . $node['rcs_id'] . ' -> user ' . $userId);

    return ['ok' => true, 'error' => '', 'id' => $serverId];
}

function server_update(int $serverId, array $fields): bool
{
    $server = server_any($serverId);
    if ($server === null) {
        return false;
    }
    $allowed = ['expires_at', 'status', 'panel_url', 'panel_username', 'panel_password'];
    $sets = [];
    $args = [];
    foreach ($allowed as $key) {
        if (!array_key_exists($key, $fields)) {
            continue;
        }
        $sets[] = '`' . $key . '` = ?';
        $args[] = $fields[$key];
    }
    if ($sets === []) {
        return true;
    }
    $sets[] = '`updated_at` = ?';
    $args[] = server_now();
    $args[] = $serverId;
    db_query('UPDATE servers SET ' . implode(', ', $sets) . ' WHERE id = ?', $args);
    log_action('server_update', 'server', $serverId, 'RCS ' . $server['rcs_id']);

    return true;
}

/* -------------------------------------------------------------- Rainyun */

function server_rainyun_key(): string
{
    $key = trim((string)setting('servers_rainyun_key', ''));

    return $key !== '' ? $key : trim((string)setting('rainyun_platform_key', ''));
}

function server_rainyun_lookup(string $rcsId): array
{
    if (!function_exists('rainyun_request')) {
        return ['ok' => false, 'server' => null, 'error' => 'The Rainyun client is not loaded.'];
    }
    $response = rainyun_request('GET', '/product/rcs/' . rawurlencode($rcsId) . '/', null,
        server_rainyun_key(), 20);
    if (empty($response['ok'])) {
        return ['ok' => false, 'server' => null, 'error' => (string)($response['error'] ?? 'Rainyun request failed.')];
    }
    $server = $response['data']['data']['Data'] ?? null;
    if (!is_array($server)) {
        return ['ok' => false, 'server' => null,
            'error' => 'Rainyun returned no instance data for RCS ' . $rcsId . '.'];
    }

    return ['ok' => true, 'server' => $server, 'error' => ''];
}

function server_rainyun_action(string $rcsId, string $action, array $body = []): array
{
    $paths = [
        'start'     => '/product/rcs/{id}/start',
        'stop'      => '/product/rcs/{id}/stop',
        'reboot'    => '/product/rcs/{id}/reboot',
        'reinstall' => '/product/rcs/{id}/changeos',
    ];
    if (!isset($paths[$action]) || !function_exists('rainyun_request')) {
        return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'Unknown server action.'];
    }
    $path = str_replace('{id}', rawurlencode($rcsId), $paths[$action]);

    return rainyun_request('POST', $path, $body, server_rainyun_key(), 30);
}

function server_live_detail(array $server): ?array
{
    $lookup = server_rainyun_lookup((string)$server['rcs_id']);

    return !empty($lookup['ok']) ? $lookup['server'] : null;
}

function server_live_summary(array $server): array
{
    $live = server_live_detail($server);
    if ($live === null) {
        return ['ok' => false, 'status' => 'unknown', 'label' => 'API offline', 'tone' => 'warn',
            'ipv4' => [], 'ipv6' => [], 'usage' => null, 'detail' => null];
    }

    $rawStatus = (string)($live['Status'] ?? '');
    $toneAndLabel = server_status_text($rawStatus);
    $ipv4 = [];
    $ipv6 = [];
    if (!empty($live['MainIPv4'])) {
        $ipv4[] = (string)$live['MainIPv4'];
    }
    foreach ((array)($live['EIPList'] ?? []) as $eip) {
        $ip = (string)($eip['IP'] ?? '');
        if ($ip === '') {
            continue;
        }
        if (strtoupper((string)($eip['Type'] ?? '')) === 'IPV6') {
            $ipv6[] = $ip;
        } else {
            $ipv4[] = $ip;
        }
    }

    return [
        'ok' => true,
        'status' => $rawStatus,
        'label' => $toneAndLabel['label'],
        'tone' => $toneAndLabel['tone'],
        'ipv4' => array_values(array_unique($ipv4)),
        'ipv6' => array_values(array_unique($ipv6)),
        'usage' => (array)($live['UsageData'] ?? []),
        'detail' => $live,
    ];
}

function server_status_text(string $status): array
{
    return match (strtolower($status)) {
        'running' => ['label' => 'Running', 'tone' => 'ok'],
        'stopped' => ['label' => 'Stopped', 'tone' => 'warn'],
        'stopping', 'starting', 'rebooting', 'reinstalling' => ['label' => ucfirst(strtolower($status)), 'tone' => 'warn'],
        'error', 'failed' => ['label' => 'Error', 'tone' => 'bad'],
        default => ['label' => $status !== '' ? ucfirst($status) : 'Unknown', 'tone' => 'warn'],
    };
}

function server_os_templates(string $region = ''): array
{
    if (!function_exists('rainyun_request')) {
        return [];
    }
    $response = rainyun_request('GET', '/product/rcs/os-templates', null, server_rainyun_key(), 20);
    if (empty($response['ok'])) {
        return [];
    }
    $rows = $response['data']['data'] ?? [];
    if (!is_array($rows)) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row) || empty($row['id']) || empty($row['chinese_name']) || empty($row['is_available'])) {
            continue;
        }
        if ($region !== '' && (string)($row['region'] ?? '') !== $region) {
            continue;
        }
        $out[] = $row;
    }
    usort($out, static fn(array $a, array $b): int => ((int)($a['order'] ?? 0)) <=> ((int)($b['order'] ?? 0)));

    return $out;
}

/** Human readable bytes, used by the server usage panel. */
function rainyun_bytes($bytes): string
{
    $bytes = (float)$bytes;
    if ($bytes <= 0) {
        return '0 B';
    }
    $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $i = (int)floor(log($bytes, 1024));
    $i = max(0, min(count($units) - 1, $i));

    return round($bytes / (1024 ** $i), 1) . ' ' . $units[$i];
}

function server_traffic_label(array $plan): string
{
    $traffic = (int)($plan['traffic_gb'] ?? 0);

    return $traffic > 0 ? $traffic . ' GB / month' : 'Unlimited';
}

/** Stops servers whose paid month has passed. Returns the number changed. */
function server_expiry_sweep(): int
{
    if (!servers_tables_ready()) {
        return 0;
    }
    $rows = db_all("SELECT * FROM servers WHERE status = 'active' AND expires_at < ? ORDER BY id ASC", [server_now()]);
    $count = 0;
    foreach ($rows as $server) {
        server_rainyun_action((string)$server['rcs_id'], 'stop');
        db_query("UPDATE servers SET status = 'expired', updated_at = ? WHERE id = ?", [server_now(), (int)$server['id']]);
        log_action('server_expired', 'server', (int)$server['id'], 'RCS ' . $server['rcs_id'] . ' expired');
        $count++;
    }

    return $count;
}
