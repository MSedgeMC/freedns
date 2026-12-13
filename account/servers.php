<?php
declare(strict_types=1);

/**
 * freedns.my - console: free cloud servers (Rainyun RCS), ported from vc.ci.
 *
 * One page shows the servers this account already owns and the plans that still have a node in the pool.
 * Buying charges STARs and assigns one pre-provisioned RCS instance; the detail page shows live state.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

fd_start_session();
$user = require_user();
$zh   = function_exists('is_zh') && is_zh();
$txt  = static fn(string $zhText, string $enText): string => $zh ? $zhText : $enText;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && servers_tables_ready()) {
    csrf_verify();
    if ((string)($_POST['action'] ?? '') === 'buy') {
        $result = server_buy((int)$user['id'], (int)($_POST['plan'] ?? 0));
        if (!empty($result['ok'])) {
            flash($txt('服务器已开通，详情和面板账号见下方。', 'Server created; details and panel account are below.'), 'ok');
            redirect(url('account/server.php?id=' . (int)$result['server']['id']));
        }
        flash((string)$result['error'], 'error');
        redirect(url('account/servers.php'));
    }
}

$servers = servers_tables_ready() ? servers_for_user((int)$user['id']) : [];
$plans   = servers_tables_ready() ? server_plans(true) : [];
$balance = star_balance((int)$user['id']);

page_header($txt('云服务器', 'Cloud servers'));
?>
<div class="vc-page-head">
  <div>
    <h1><?= h($txt('云服务器', 'Cloud servers')) ?></h1>
    <p class="sub"><?= h($txt(
        '用 STAR 兑换已预置的 Rainyun 云服务器，续期和开关机都在这里管理。',
        'Buy a pre-provisioned Rainyun server with STARs, then manage its renewal and power state here.')) ?></p>
  </div>
  <div class="vc-page-head-stats">
    <span class="vc-pill vc-pill-ok"><?= h($txt('STAR 余额', 'STAR balance')) ?>: <?= (int)$balance ?></span>
  </div>
</div>

<?php if (!servers_tables_ready()): ?>
<div class="msg error"><?= h($txt('服务器数据表还没准备好，请联系站长。', 'The server tables are not ready; contact the operator.')) ?></div>
<?php else: ?>

<div class="vc-card">
  <div class="vc-card-head">
    <h2><?= h($txt('我的服务器', 'My servers')) ?></h2>
    <span class="small"><?= count($servers) ?> <?= h($txt('台', 'server(s)')) ?></span>
  </div>
  <div class="vc-card-body">
    <?php if ($servers === []): ?>
      <p class="vc-note"><?= h($txt('还没有云服务器。', 'No cloud server yet.')) ?></p>
    <?php else: ?>
    <table>
      <tr>
        <th><?= h($txt('套餐', 'Plan')) ?></th>
        <th>RCS</th>
        <th><?= h($txt('规格', 'Specs')) ?></th>
        <th><?= h($txt('状态', 'Status')) ?></th>
        <th><?= h($txt('到期', 'Expires')) ?></th>
        <th></th>
      </tr>
      <?php foreach ($servers as $server): ?>
      <tr>
        <td><strong><?= h((string)$server['plan_name']) ?></strong>
          <div class="small"><?= h((string)($server['region'] ?? '')) ?></div></td>
        <td class="mono"><?= h((string)$server['rcs_id']) ?></td>
        <td class="small"><?= (int)$server['cpu'] ?> vCPU / <?= (int)$server['memory_gb'] ?> GB / <?= (int)$server['disk_gb'] ?> GB</td>
        <td><span class="vc-pill <?= (string)$server['status'] === 'active' ? 'vc-pill-ok' : 'vc-pill-warn' ?>"><?= h((string)$server['status']) ?></span></td>
        <td class="small"><?= h((string)$server['expires_at']) ?></td>
        <td class="actions"><a class="btn btn-outline btn-sm" href="<?= h(url('account/server.php?id=' . (int)$server['id'])) ?>"><?= h($txt('管理', 'Manage')) ?></a></td>
      </tr>
      <?php endforeach; ?>
    </table>
    <?php endif; ?>
  </div>
</div>

<div class="vc-card">
  <div class="vc-card-head">
    <h2><?= h($txt('可购买套餐', 'Available plans')) ?></h2>
    <span class="small"><?= h($txt('库存实时', 'live stock')) ?></span>
  </div>
  <div class="vc-card-body">
    <?php if ($plans === []): ?>
      <p class="vc-note"><?= h($txt('站长还没有上架服务器套餐。', 'The operator has not listed any plans yet.')) ?></p>
    <?php else: ?>
      <div class="fd-server-grid">
        <?php foreach ($plans as $plan): ?>
        <div class="fd-server-card">
          <div class="fd-server-head"><strong><?= h((string)$plan['name']) ?></strong>
            <span class="vc-pill vc-pill-ok"><?= (int)$plan['price_stars'] ?> STAR</span></div>
          <p class="small"><?= (int)$plan['cpu'] ?> vCPU &middot; <?= (int)$plan['memory_gb'] ?> GB RAM &middot; <?= (int)$plan['disk_gb'] ?> GB SSD</p>
          <p class="small"><?= h((string)$plan['region']) ?> &middot; <?= h(server_traffic_label($plan)) ?></p>
          <p class="small"><?= h($txt('时长', 'Duration')) ?>: <?= (int)$plan['duration_months'] ?> <?= h($txt('个月', 'month(s)')) ?> &middot;
            <?= h($txt('续费', 'Renew')) ?>: <?= (int)$plan['renew_stars'] ?> STAR</p>
          <?php if ((int)$plan['filing_required'] === 1): ?>
            <p class="small"><?= h($txt('需要备案', 'Filing required')) ?></p>
          <?php endif; ?>
          <?php if (trim((string)($plan['notes'] ?? '')) !== ''): ?>
            <p class="hint"><?= h((string)$plan['notes']) ?></p>
          <?php endif; ?>
          <p class="small"><?= h($txt('库存', 'Stock')) ?>: <?= (int)$plan['stock'] ?></p>
          <form method="post" action="<?= h(url('account/servers.php')) ?>"
                onsubmit="return confirm('<?= h($txt('确定用 ' . (int)$plan['price_stars'] . ' STAR 购买这台服务器吗？', 'Buy this server for ' . (int)$plan['price_stars'] . ' STARs?')) ?>');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="buy">
            <input type="hidden" name="plan" value="<?= (int)$plan['id'] ?>">
            <input type="submit" class="btn btn-primary btn-sm"
              value="<?= h($txt('购买', 'Buy')) ?>"
              <?= ((int)$plan['stock'] === 0 || $balance < (int)$plan['price_stars']) ? 'disabled' : '' ?>>
          </form>
        </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php
page_footer();
