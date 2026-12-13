<?php
declare(strict_types=1);

/**
 * freedns.my - back office: cloud-server plan pool (Rainyun RCS), ported from vc.ci.
 *
 * The operator adds plans and pre-provisioned RCS ids, assigns a node to a holder, fills in the Rainyun
 * panel credentials and can later change the expiry/status. Users buy from the console with STARs.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Cloud servers');

$errors = [];
$ready  = function_exists('servers_tables_ready') && servers_tables_ready();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));

    if ($action === 'plan_save') {
        $id = (int)($_POST['id'] ?? 0);
        $result = server_plan_save($_POST, $id > 0 ? $id : null);
        if (!empty($result['ok'])) {
            flash($id > 0 ? 'Plan updated.' : 'Plan created.', 'ok');
            redirect('servers.php?plan=' . (int)$result['id']);
        }
        $errors[] = $result['error'];
    }

    if ($action === 'plan_toggle') {
        server_plan_toggle((int)($_POST['id'] ?? 0));
        redirect('servers.php');
    }

    if ($action === 'node_add') {
        $result = server_node_add((int)($_POST['plan_id'] ?? 0), (string)($_POST['rcs_id'] ?? ''),
            !empty($_POST['verify']));
        flash(!empty($result['ok']) ? 'Node added.' : (string)$result['error'],
            !empty($result['ok']) ? 'ok' : 'error');
        redirect('servers.php?plan=' . (int)($_POST['plan_id'] ?? 0));
    }

    if ($action === 'node_remove') {
        $result = server_node_remove((int)($_POST['node_id'] ?? 0));
        flash(!empty($result['ok']) ? 'Node removed.' : (string)$result['error'],
            !empty($result['ok']) ? 'ok' : 'error');
        redirect('servers.php?plan=' . (int)($_POST['plan_id'] ?? 0));
    }

    if ($action === 'assign') {
        $needle = trim((string)($_POST['user'] ?? ''));
        $user = ctype_digit($needle)
            ? db_one('SELECT * FROM users WHERE id = ?', [(int)$needle])
            : db_one('SELECT * FROM users WHERE username = ? OR email = ? LIMIT 1', [$needle, $needle]);
        if ($user === null) {
            flash('No account matches "' . $needle . '".', 'error');
            redirect('servers.php?plan=' . (int)($_POST['plan_id'] ?? 0));
        }
        $result = server_assign(
            (int)($_POST['plan_id'] ?? 0),
            (int)($_POST['node_id'] ?? 0),
            (int)$user['id'],
            max(1, (int)($_POST['months'] ?? 1)),
            trim((string)($_POST['panel_url'] ?? '')),
            trim((string)($_POST['panel_username'] ?? '')),
            (string)($_POST['panel_password'] ?? '')
        );
        flash(!empty($result['ok']) ? 'Server assigned.' : (string)$result['error'],
            !empty($result['ok']) ? 'ok' : 'error');
        redirect('servers.php?plan=' . (int)($_POST['plan_id'] ?? 0));
    }

    if ($action === 'server_update') {
        $id = (int)($_POST['id'] ?? 0);
        $expires = trim((string)($_POST['expires_at'] ?? ''));
        $status  = (string)($_POST['status'] ?? 'active');
        if ($expires !== '' && strtotime($expires) === false) {
            flash('The expiry date is not valid.', 'error');
            redirect('servers.php?server=' . $id);
        }
        if (!in_array($status, ['active', 'suspended', 'expired'], true)) {
            $status = 'active';
        }
        server_update($id, [
            'expires_at'     => $expires !== '' ? date('Y-m-d H:i:s', strtotime($expires)) : server_now(),
            'status'         => $status,
            'panel_url'      => trim((string)($_POST['panel_url'] ?? '')) ?: server_panel_url(),
            'panel_username' => trim((string)($_POST['panel_username'] ?? '')),
            'panel_password' => trim((string)($_POST['panel_password'] ?? '')),
        ]);
        flash('Server updated.', 'ok');
        redirect('servers.php?server=' . $id);
    }

    if ($action === 'api_key') {
        $key = trim((string)($_POST['api_key'] ?? ''));
        set_setting('servers_rainyun_key', $key);
        log_action('servers_api_key', 'settings', null, $key === '' ? 'cleared' : 'updated');
        flash($key === '' ? 'Rainyun key cleared.' : 'Rainyun key saved.', 'ok');
        redirect('servers.php');
    }
}

$plans = $ready ? server_plans(false) : [];
$selectedPlanId = (int)($_GET['plan'] ?? 0);
$plan = $ready && $selectedPlanId > 0 ? server_plan($selectedPlanId) : null;
$nodes = $plan !== null ? server_nodes((int)$plan['id']) : [];
$servers = $ready ? (db_all(
    "SELECT s.*, p.name AS plan_name, u.username, u.email
       FROM servers s
       JOIN server_plans p ON p.id = s.plan_id
       LEFT JOIN users u ON u.id = s.user_id
      ORDER BY s.id DESC LIMIT 300"
) ?: []) : [];
$selectedServerId = (int)($_GET['server'] ?? 0);
$editServer = $ready && $selectedServerId > 0 ? server_any($selectedServerId) : null;
$editPlan = null;
if ($plan !== null) {
    $editPlan = $plan;
} elseif ($ready) {
    $editPlan = null;
}
$keySet = function_exists('server_rainyun_key') && server_rainyun_key() !== '';

page_header('Cloud servers');
?>
<h1>Cloud servers</h1>
<p>
  Plans below are the public shop. Each server is one pre-provisioned Rainyun RCS id; assign a node to a
  holder, fill in the panel account and the holder sees it in the console. Users pay STARs, renewals charge
  the plan's renew price, and Rainyun billing stays on the platform account.
</p>
<?= error_list($errors) ?>
<?php if (!$ready): ?>
<div class="msg error">The server tables are missing. Import <code>upgrade-servers.sql</code> first.</div>
<?php endif; ?>

<h2>Rainyun API</h2>
<form method="post" action="servers.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="api_key">
  <label for="api_key">Platform API key (empty = clear)</label>
  <input type="password" id="api_key" name="api_key" autocomplete="new-password" placeholder="<?= $keySet ? 'A key is already saved' : 'Not configured' ?>">
  <p><input type="submit" value="Save key"></p>
  <p class="hint"><?= $keySet ? 'A Rainyun key is configured.' : 'No key yet: node verification and live status/actions will fail until it is filled in.' ?></p>
</form>

<h2>Plans</h2>
<table>
  <tr><th>Name</th><th>CPU / RAM / Disk</th><th>Price</th><th>Renew</th><th>Stock</th><th>Status</th><th></th></tr>
  <?php foreach ($plans as $p): ?>
  <tr>
    <td><strong><?= h((string)$p['name']) ?></strong><br><span class="small"><?= h((string)$p['region']) ?></span></td>
    <td><?= (int)$p['cpu'] ?> vCPU / <?= (int)$p['memory_gb'] ?> GB / <?= (int)$p['disk_gb'] ?> GB</td>
    <td><?= (int)$p['price_stars'] ?> STAR / <?= (int)$p['duration_months'] ?> month(s)</td>
    <td><?= (int)$p['renew_stars'] ?> STAR</td>
    <td><?= (int)$p['stock'] ?></td>
    <td><?= h((string)$p['status']) ?></td>
    <td><a href="servers.php?plan=<?= (int)$p['id'] ?>">Edit</a>
      <form method="post" action="servers.php" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="action" value="plan_toggle">
        <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
        <input type="submit" value="Toggle">
      </form>
    </td>
  </tr>
  <?php endforeach; ?>
</table>

<h3><?= $plan !== null ? 'Edit plan #' . (int)$plan['id'] : 'Create a plan' ?></h3>
<form method="post" action="servers.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="plan_save">
  <?php if ($plan !== null): ?><input type="hidden" name="id" value="<?= (int)$plan['id'] ?>"><?php endif; ?>
  <?php $pv = static fn(string $k, string $d = ''): string => (string)($plan[$k] ?? $d); ?>
  <label>Name</label><input type="text" name="name" size="40" required value="<?= h($pv('name')) ?>">
  <label>Region</label><input type="text" name="region" size="30" value="<?= h($pv('region')) ?>">
  <label>CPU cores / RAM GB / Disk GB</label>
  <input type="text" name="cpu" size="5" value="<?= h($pv('cpu', '1')) ?>">
  <input type="text" name="memory_gb" size="5" value="<?= h($pv('memory_gb', '1')) ?>">
  <input type="text" name="disk_gb" size="6" value="<?= h($pv('disk_gb', '10')) ?>">
  <label>Bandwidth up / down (Mbps, 0 = unlimited)</label>
  <input type="text" name="bandwidth_up" size="5" value="<?= h($pv('bandwidth_up', '0')) ?>">
  <input type="text" name="bandwidth_down" size="5" value="<?= h($pv('bandwidth_down', '0')) ?>">
  <label>Traffic GB/month (0 = unlimited)</label><input type="text" name="traffic_gb" size="6" value="<?= h($pv('traffic_gb', '0')) ?>">
  <label>IPv4 / IPv6 count</label>
  <input type="text" name="ipv4" size="4" value="<?= h($pv('ipv4', '1')) ?>">
  <input type="text" name="ipv6" size="4" value="<?= h($pv('ipv6', '0')) ?>">
  <label>Price STAR / renew STAR / duration months</label>
  <input type="text" name="price_stars" size="6" value="<?= h($pv('price_stars', '0')) ?>">
  <input type="text" name="renew_stars" size="6" value="<?= h($pv('renew_stars', '0')) ?>">
  <input type="text" name="duration_months" size="4" value="<?= h($pv('duration_months', '1')) ?>">
  <label>Sort</label><input type="text" name="sort" size="4" value="<?= h($pv('sort', '0')) ?>">
  <label>Status</label>
  <select name="status">
    <option value="listed"<?= $pv('status', 'listed') === 'listed' ? ' selected' : '' ?>>listed</option>
    <option value="hidden"<?= $pv('status') === 'hidden' ? ' selected' : '' ?>>hidden</option>
  </select>
  <label><input type="checkbox" name="filing_required" value="1"<?= (int)$pv('filing_required') === 1 ? ' checked' : '' ?>> Requires filing</label>
  <label>Notes</label><textarea name="notes" rows="3"><?= h($pv('notes')) ?></textarea>
  <p><input type="submit" value="<?= $plan !== null ? 'Save plan' : 'Create plan' ?>"></p>
</form>

<?php if ($plan !== null): ?>
<h2>Node pool: <?= h((string)$plan['name']) ?></h2>
<table>
  <tr><th>#</th><th>RCS id</th><th>Status</th><th>Server</th><th>Assigned</th><th></th></tr>
  <?php foreach ($nodes as $node): ?>
  <tr>
    <td><?= (int)$node['id'] ?></td>
    <td class="mono"><?= h((string)$node['rcs_id']) ?></td>
    <td><?= h((string)$node['status']) ?></td>
    <td><?= (int)($node['server_id'] ?? 0) ?: '-' ?></td>
    <td class="small"><?= h((string)($node['assigned_at'] ?? '-')) ?></td>
    <td><?php if ((string)$node['status'] === 'available'): ?>
      <form method="post" action="servers.php" style="display:inline">
        <?= csrf_field() ?><input type="hidden" name="action" value="node_remove">
        <input type="hidden" name="plan_id" value="<?= (int)$plan['id'] ?>">
        <input type="hidden" name="node_id" value="<?= (int)$node['id'] ?>">
        <input type="submit" value="Remove">
      </form>
    <?php endif; ?></td>
  </tr>
  <?php endforeach; ?>
</table>
<form method="post" action="servers.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="node_add">
  <input type="hidden" name="plan_id" value="<?= (int)$plan['id'] ?>">
  <label>RCS id</label><input type="text" name="rcs_id" size="18" required>
  <label><input type="checkbox" name="verify" value="1"> Verify with Rainyun (needs the platform key)</label>
  <input type="submit" value="Add node">
</form>

<h3>Assign a node</h3>
<form method="post" action="servers.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="assign">
  <input type="hidden" name="plan_id" value="<?= (int)$plan['id'] ?>">
  <label>User (username, e-mail or id)</label><input type="text" name="user" size="30" required>
  <label>Node</label>
  <select name="node_id" required>
    <option value="">Pick an available node</option>
    <?php foreach ($nodes as $node): if ((string)$node['status'] !== 'available') continue; ?>
    <option value="<?= (int)$node['id'] ?>">#<?= (int)$node['id'] ?> / <?= h((string)$node['rcs_id']) ?></option>
    <?php endforeach; ?>
  </select>
  <label>Months</label><input type="text" name="months" size="4" value="1">
  <label>Panel URL</label><input type="text" name="panel_url" size="50" placeholder="<?= h(server_panel_url()) ?>">
  <label>Panel username / password</label>
  <input type="text" name="panel_username" size="24">
  <input type="text" name="panel_password" size="24">
  <p><input type="submit" value="Assign server"></p>
</form>
<?php endif; ?>

<h2>All servers</h2>
<table>
  <tr><th>#</th><th>User</th><th>Plan</th><th>RCS</th><th>Status</th><th>Expires</th><th></th></tr>
  <?php foreach ($servers as $srv): ?>
  <tr>
    <td><?= (int)$srv['id'] ?></td>
    <td><?= h((string)($srv['username'] ?? '')) ?><br><span class="small"><?= h((string)($srv['email'] ?? '')) ?></span></td>
    <td><?= h((string)($srv['plan_name'] ?? '')) ?></td>
    <td class="mono"><?= h((string)$srv['rcs_id']) ?></td>
    <td><?= h((string)$srv['status']) ?></td>
    <td class="small"><?= h((string)$srv['expires_at']) ?></td>
    <td><a href="servers.php?server=<?= (int)$srv['id'] ?>">Edit</a></td>
  </tr>
  <?php endforeach; ?>
</table>

<?php if ($editServer !== null): ?>
<h2>Edit server #<?= (int)$editServer['id'] ?>: <?= h((string)($editServer['plan_name'] ?? '')) ?></h2>
<form method="post" action="servers.php">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="server_update">
  <input type="hidden" name="id" value="<?= (int)$editServer['id'] ?>">
  <label>Expires at (Y-m-d H:i:s)</label>
  <input type="text" name="expires_at" size="22" value="<?= h((string)$editServer['expires_at']) ?>">
  <label>Status</label>
  <select name="status">
    <?php foreach (['active', 'suspended', 'expired'] as $st): ?>
    <option value="<?= h($st) ?>"<?= (string)$editServer['status'] === $st ? ' selected' : '' ?>><?= h($st) ?></option>
    <?php endforeach; ?>
  </select>
  <label>Panel URL</label><input type="text" name="panel_url" size="50" value="<?= h((string)$editServer['panel_url']) ?>">
  <label>Panel username</label><input type="text" name="panel_username" size="30" value="<?= h((string)($editServer['panel_username'] ?? '')) ?>">
  <label>Panel password</label><input type="text" name="panel_password" size="30" value="<?= h((string)($editServer['panel_password'] ?? '')) ?>">
  <p><input type="submit" value="Save server"></p>
</form>
<?php endif; ?>

<p class="hint">The backend is ported from vc.ci: users buy with STARs, renewals charge the plan's renew price,
  and the Rainyun billing remains on the platform account.</p>
<?php
page_footer();
