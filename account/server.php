<?php
declare(strict_types=1);

/**
 * freedns.my - console: one cloud server, with live Rainyun state and controls (ported from vc.ci).
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

fd_start_session();
$user = require_user();
$zh   = function_exists('is_zh') && is_zh();
$txt  = static fn(string $zhText, string $enText): string => $zh ? $zhText : $enText;
$id   = (int)($_GET['id'] ?? $_POST['id'] ?? 0);

$server = servers_tables_ready() ? server_for_user($id, (int)$user['id']) : null;
if ($server === null) {
    flash($txt('找不到这台服务器。', 'That server was not found.'), 'error');
    redirect(url('account/servers.php'));
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'renew') {
        $result = server_renew($id, (int)$user['id']);
        flash(!empty($result['ok']) ? $txt('续期成功。', 'Server renewed.') : (string)$result['error'],
            !empty($result['ok']) ? 'ok' : 'error');
        redirect(url('account/server.php?id=' . $id));
    }
    if (in_array($action, ['start', 'stop', 'reboot', 'reinstall'], true)) {
        $result = server_action($id, (int)$user['id'], $action, (int)($_POST['os_id'] ?? 0));
        flash(!empty($result['ok'])
            ? $txt('操作已发送到 Rainyun。', 'The action was sent to Rainyun.')
            : (string)$result['error'],
            !empty($result['ok']) ? 'ok' : 'error');
        redirect(url('account/server.php?id=' . $id));
    }
}

$live    = server_live_summary($server);
$balance = star_balance((int)$user['id']);
$renew   = max(0, (int)($server['renew_stars'] ?? 0));
$os      = [];
if (!empty($live['ok'])) {
    $region = (string)($live['detail']['Node']['Region'] ?? ($server['region'] ?? ''));
    $os = server_os_templates($region);
}
$usage = (array)($live['usage'] ?? []);
$cpu   = (float)($usage['CPU'] ?? 0);
$memTotal = (int)($usage['Memory']['Total'] ?? 0);
$memUsed  = (int)($usage['Memory']['Used'] ?? 0);
$diskTotal = (int)($usage['Disks']['/']['Total'] ?? 0);
$diskUsed  = (int)($usage['Disks']['/']['Used'] ?? 0);
$expired = strtotime((string)$server['expires_at']) < time();
$panelUrl = (string)($server['panel_url'] ?? '') ?: server_panel_url();

page_header($txt('服务器详情', 'Server details'));
?>
<div class="vc-page-head">
  <div>
    <h1><?= h((string)$server['plan_name']) ?></h1>
    <p class="sub">RCS <?= h((string)$server['rcs_id']) ?> &middot; <?= h((string)($server['region'] ?? '')) ?>
      &middot; <?= h($txt('开通于 ', 'since ')) ?><?= h(substr((string)$server['starts_at'], 0, 10)) ?></p>
  </div>
  <div class="vc-page-head-stats">
    <span class="vc-pill <?= $live['tone'] === 'ok' ? 'vc-pill-ok' : 'vc-pill-warn' ?>"><?= h((string)$live['label']) ?></span>
    <a class="btn btn-outline btn-sm" href="<?= h(url('account/servers.php')) ?>"><?= h($txt('返回', 'Back')) ?></a>
  </div>
</div>

<?php if (empty($live['ok'])): ?>
<div class="msg info"><?= h($txt('Rainyun API 暂时不可用，下面显示的是本店记录。', 'The Rainyun API is unavailable; the local allocation is shown below.')) ?></div>
<?php endif; ?>

<div class="fd-server-detail">
  <div>
    <div class="vc-card">
      <div class="vc-card-head"><h2><?= h($txt('服务器', 'Server')) ?></h2></div>
      <div class="vc-card-body">
        <table class="vc-kv-table">
          <tr><th><?= h($txt('套餐', 'Plan')) ?></th><td><?= h((string)$server['plan_name']) ?></td></tr>
          <tr><th><?= h($txt('规格', 'Specs')) ?></th><td><?= (int)$server['cpu'] ?> vCPU &middot; <?= (int)$server['memory_gb'] ?> GB RAM &middot; <?= (int)$server['disk_gb'] ?> GB SSD</td></tr>
          <tr><th><?= h($txt('流量', 'Traffic')) ?></th><td><?= h(server_traffic_label($server)) ?></td></tr>
          <tr><th>IPv4</th><td class="mono"><?= $live['ipv4'] !== [] ? h(implode(', ', $live['ipv4'])) : '-' ?></td></tr>
          <tr><th>IPv6</th><td class="mono"><?= $live['ipv6'] !== [] ? h(implode(', ', $live['ipv6'])) : '-' ?></td></tr>
        </table>
      </div>
    </div>

    <?php if (!empty($live['ok'])): ?>
    <div class="vc-card">
      <div class="vc-card-head"><h2><?= h($txt('资源使用', 'Usage')) ?></h2><span class="small">Rainyun</span></div>
      <div class="vc-card-body">
        <p class="small">CPU: <?= h((string)round(min(100, $cpu), 1)) ?>%</p>
        <div class="fd-usage-bar"><i style="width:<?= (int)min(100, $cpu) ?>%"></i></div>
        <?php if ($memTotal > 0): ?>
        <p class="small" style="margin-top:10px"><?= h($txt('内存', 'Memory')) ?>: <?= h(rainyun_bytes($memUsed)) ?> / <?= h(rainyun_bytes($memTotal)) ?></p>
        <div class="fd-usage-bar"><i style="width:<?= (int)min(100, $memUsed / $memTotal * 100) ?>%"></i></div>
        <?php endif; ?>
        <?php if ($diskTotal > 0): ?>
        <p class="small" style="margin-top:10px"><?= h($txt('磁盘', 'Disk')) ?>: <?= h(rainyun_bytes($diskUsed)) ?> / <?= h(rainyun_bytes($diskTotal)) ?></p>
        <div class="fd-usage-bar"><i style="width:<?= (int)min(100, $diskUsed / $diskTotal * 100) ?>%"></i></div>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <div class="vc-card">
      <div class="vc-card-head"><h2><?= h($txt('电源与系统', 'Power and system')) ?></h2></div>
      <div class="vc-card-body">
        <p>
          <?php foreach (['start' => $txt('开机', 'Start'), 'stop' => $txt('关机', 'Stop'), 'reboot' => $txt('重启', 'Reboot')] as $action => $label): ?>
          <form method="post" action="<?= h(url('account/server.php?id=' . $id)) ?>" style="display:inline">
            <?= csrf_field() ?><input type="hidden" name="action" value="<?= h($action) ?>">
            <button class="btn btn-outline btn-sm" type="submit"><?= h($label) ?></button>
          </form>
          <?php endforeach; ?>
        </p>
        <form method="post" action="<?= h(url('account/server.php?id=' . $id)) ?>"
              onsubmit="return confirm('<?= h($txt('重装会清空系统盘，确认继续？', 'Reinstall wipes the system disk. Continue?')) ?>');">
          <?= csrf_field() ?><input type="hidden" name="action" value="reinstall">
          <label for="os_id"><?= h($txt('重装系统', 'Reinstall system')) ?></label>
          <select id="os_id" name="os_id" required>
            <option value=""><?= h($txt('选择系统', 'Pick an image')) ?></option>
            <?php foreach ($os as $template): ?>
            <option value="<?= (int)$template['id'] ?>"><?= h((string)($template['chinese_name'] ?? $template['name'] ?? '')) ?></option>
            <?php endforeach; ?>
          </select>
          <p><button class="btn btn-outline btn-sm" type="submit"><?= h($txt('重装', 'Reinstall')) ?></button></p>
        </form>
      </div>
    </div>
  </div>

  <div>
    <div class="vc-card">
      <div class="vc-card-head"><h2><?= h($txt('续费', 'Billing')) ?></h2></div>
      <div class="vc-card-body">
        <table class="vc-kv-table">
          <tr><th><?= h($txt('到期', 'Expires')) ?></th><td class="mono"><?= h(substr((string)$server['expires_at'], 0, 10)) ?></td></tr>
          <tr><th><?= h($txt('续费价格', 'Renewal')) ?></th><td><?= $renew ?> STAR / <?= h($txt('月', 'month')) ?></td></tr>
          <tr><th><?= h($txt('余额', 'Balance')) ?></th><td><?= (int)$balance ?> STAR</td></tr>
        </table>
        <form method="post" action="<?= h(url('account/server.php?id=' . $id)) ?>">
          <?= csrf_field() ?><input type="hidden" name="action" value="renew">
          <p><input type="submit" class="btn btn-primary" value="<?= h($txt('续费 1 个月（' . $renew . ' STAR）', 'Renew 1 month (' . $renew . ' STAR)')) ?>"
            <?= $balance < $renew ? 'disabled' : '' ?>></p>
        </form>
        <?php if ($expired): ?><p class="hint"><?= h($txt('已到期，续费后会自动开机。', 'Expired; renewal will start it again.')) ?></p><?php endif; ?>
      </div>
    </div>

    <div class="vc-card">
      <div class="vc-card-head"><h2><?= h($txt('Rainyun 面板', 'Rainyun panel')) ?></h2></div>
      <div class="vc-card-body">
        <p class="small"><a href="<?= h($panelUrl) ?>" target="_blank" rel="noopener"><?= h($panelUrl) ?></a></p>
        <table class="vc-kv-table">
          <tr><th><?= h($txt('账号', 'Account')) ?></th><td><?= h((string)($server['panel_username'] ?? '') !== '' ? (string)$server['panel_username'] : $txt('等待站长填写', 'Waiting for the operator')) ?></td></tr>
          <tr><th><?= h($txt('密码', 'Password')) ?></th><td><?= h((string)($server['panel_password'] ?? '') !== '' ? (string)$server['panel_password'] : '—') ?></td></tr>
          <tr><th>RCS</th><td class="mono"><?= h((string)$server['rcs_id']) ?></td></tr>
        </table>
      </div>
    </div>
  </div>
</div>
<?php
page_footer();
