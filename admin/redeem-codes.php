<?php
declare(strict_types=1);

/**
 * freedns.my - back office: unified redemption codes.
 * The owner generates one-time codes for STAR, quota, permanent-domain vouchers and server vouchers,
 * sees who used them and can disable unused ones.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$admin = require_admin();
require_owner('Redeem codes');
$zh  = function_exists('is_zh') && is_zh();
$txt = static fn(string $en, string $zhText): string => $zh ? $zhText : $en;
$errors = [];
$notice = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));

    if ($action === 'generate') {
        $result = redeem_code_generate((int)$admin['id'], [
            'type'       => (string)($_POST['type'] ?? 'star'),
            'count'      => (int)($_POST['count'] ?? 1),
            'stars'      => (int)($_POST['stars'] ?? 0),
            'quota'      => (int)($_POST['quota'] ?? 0),
            'suffix'     => (string)($_POST['suffix'] ?? ''),
            'product_id' => (int)($_POST['product_id'] ?? 0),
            'expires_at' => (string)($_POST['expires_at'] ?? ''),
            'use_policy' => (string)($_POST['use_policy'] ?? 'once'),
            'max_uses'   => (int)($_POST['max_uses'] ?? 0),
            'voucher_qty'=> (int)($_POST['voucher_qty'] ?? 1),
            'note'       => (string)($_POST['note'] ?? ''),
        ]);
        if (!empty($result['ok'])) {
            $_SESSION['fd_new_redeem_codes'] = $result['codes'];
            flash($txt('Generated ' . count($result['codes']) . ' code(s). Copy them below; they are shown once.',
                '已生成 ' . count($result['codes']) . ' 个兑换码。请立即复制，只显示一次。'), 'ok');
            redirect('redeem-codes.php');
        }
        $errors[] = match ((string)$result['error']) {
            'bad_type'      => $txt('Choose a valid code type.', '请选择有效的兑换码类型。'),
            'bad_stars'     => $txt('STAR codes need a positive STAR amount.', 'STAR 兑换码需要填写正数 STAR 数量。'),
            'bad_quota'     => $txt('Quota codes need a positive quota amount.', '配额兑换码需要填写正数配额。'),
            'bad_suffix'    => $txt('That suffix format is not valid.', '后缀格式不正确。'),
            'unknown_suffix'=> $txt('That suffix is not in the suffix table.', '后缀不在后缀列表中。'),
            'bad_product'   => $txt('That server product does not exist.', '服务器商品不存在。'),
            'bad_expiry'    => $txt('The expiry date is not valid.', '有效期格式不正确。'),
            'bad_max_uses'  => $txt('A limited reusable code needs a max-use count above zero.', '限次重复码的总次数必须大于 0。'),
            'insert'        => $txt('Could not save a unique code; try again.', '无法保存唯一兑换码，请重试。'),
            'schema'        => $txt('The redeem_codes table is missing; import upgrade-redeem-codes.sql.',
                '缺少 redeem_codes 数据表，请导入 upgrade-redeem-codes.sql。'),
            default         => $txt('Could not generate the codes.', '生成兑换码失败。'),
        };
    } elseif ($action === 'disable') {
        $result = redeem_code_disable((int)($_POST['id'] ?? 0));
        if (!empty($result['ok'])) {
            flash($txt('Code disabled.', '兑换码已停用。'), 'ok');
            redirect('redeem-codes.php');
        }
        $errors[] = $txt('Only an unused code can be disabled.', '只有未使用的兑换码可以停用。');
    }
}

$newCodes = $_SESSION['fd_new_redeem_codes'] ?? null;
unset($_SESSION['fd_new_redeem_codes']);
$stats = redeem_code_stats();
$codes = redeem_code_list(300);
$products = [];
try {
    $products = db_all('SELECT id, name, active FROM star_server_products ORDER BY active DESC, sort ASC, id DESC');
} catch (Throwable $e) {
    $products = [];
}
$suffixes = [];
try {
    $suffixes = db_all('SELECT name, is_open FROM zones ORDER BY is_open DESC, sort_order ASC, name ASC');
} catch (Throwable $e) {
    $suffixes = [];
}

$typeZh = ['star' => 'STAR', 'invite' => '邀请奖励', 'quota' => '配额', 'perm' => '永久券', 'server' => '服务器券'];
$statusZh = ['unused' => '未使用', 'used' => '已使用', 'disabled' => '已停用'];

page_header($txt('Redeem codes', '兑换码管理'));
?>
<h1><?= h($txt('Redeem codes', '兑换码管理')) ?></h1>
<p class="sub"><?= h($txt('One redemption window for STAR, extra quota, permanent-domain vouchers and server vouchers.',
    '统一兑换码管理：STAR、配额、永久域名券、服务器券。')) ?></p>
<?= error_list($errors) ?>

<?php if (is_array($newCodes) && $newCodes !== []): ?>
<div class="msg ok">
  <strong><?= h($txt('New codes', '新兑换码')) ?></strong>
  <pre style="white-space:pre-wrap;user-select:all"><?= h(implode("\n", $newCodes)) ?></pre>
</div>
<?php endif; ?>

<div class="vc-card" style="margin-bottom:18px">
  <div class="vc-card-head"><h2><?= h($txt('Generate codes', '生成兑换码')) ?></h2></div>
  <div class="vc-card-body">
    <form method="post" action="redeem-codes.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="generate">
      <div class="fd-form-grid">
        <div class="vc-field">
          <label for="type"><?= h($txt('Type', '类型')) ?></label>
          <select id="type" name="type">
            <option value="star"><?= h($txt('STAR — fixed STAR amount', 'STAR — 固定 STAR 数量')) ?></option>
            <option value="invite"><?= h($txt('INV — invite-reward STAR', 'INV — 邀请奖励 STAR')) ?></option>
            <option value="quota"><?= h($txt('QUOTA — extra domain quota', 'QUOTA — 额外域名配额')) ?></option>
            <option value="perm"><?= h($txt('PERM — permanent-domain voucher', 'PERM — 永久域名券')) ?></option>
            <option value="server"><?= h($txt('SRV — server voucher', 'SRV — 服务器券')) ?></option>
          </select>
          <label for="count"><?= h($txt('Number of codes (1–100)', '生成数量（1–100）')) ?></label>
          <input type="number" id="count" name="count" min="1" max="100" value="1" required>
          <label for="stars"><?= h($txt('STAR amount (STAR / INV)', 'STAR 数量（STAR / INV）')) ?></label>
          <input type="number" id="stars" name="stars" min="1" max="100000" value="1">
          <label for="quota"><?= h($txt('Quota amount (QUOTA)', '配额数量（QUOTA）')) ?></label>
          <input type="number" id="quota" name="quota" min="1" max="1000" value="1">
          <label for="use_policy"><?= h($txt('STAR / INV / PERM use policy', 'STAR / INV / PERM 使用方式')) ?></label>
          <select id="use_policy" name="use_policy">
            <option value="once"><?= h($txt('One-time code (first user only)', '一次性：先到先得，只能兑换一次')) ?></option>
            <option value="per_user"><?= h($txt('Each user once, unlimited total', '每用户一次，总次数不限')) ?></option>
            <option value="per_user_limited"><?= h($txt('Each user once, with a total-use limit', '每用户一次，并限制总次数')) ?></option>
          </select>
          <label for="max_uses"><?= h($txt('Total-use limit (0 = unlimited; only for the limited mode)', '总次数上限（0 = 不限；仅“限总次数”模式使用）')) ?></label>
          <input type="number" id="max_uses" name="max_uses" min="0" max="100000" value="0">
          <label for="voucher_qty"><?= h($txt('Permanent vouchers per PERM code (1–100)', '每个 PERM 兑换码包含的永久券数量（1–100）')) ?></label>
          <input type="number" id="voucher_qty" name="voucher_qty" min="1" max="100" value="1">
        </div>
        <div class="vc-field">
          <label for="suffix"><?= h($txt('Restrict PERM to one suffix (optional)', 'PERM 限定后缀（可选）')) ?></label>
          <select id="suffix" name="suffix">
            <option value=""><?= h($txt('Any suffix', '任意后缀')) ?></option>
            <?php foreach ($suffixes as $zone): ?>
              <option value="<?= h((string)$zone['name']) ?>"><?= h((string)$zone['name']) ?><?= (int)$zone['is_open'] === 1 ? '' : h($txt(' (closed)', '（已关闭）')) ?></option>
            <?php endforeach; ?>
          </select>
          <label for="product_id"><?= h($txt('Server product (SRV; 0 = generic)', '服务器商品（SRV；0 = 通用券）')) ?></label>
          <select id="product_id" name="product_id">
            <option value="0"><?= h($txt('Generic — holder chooses a product in the shop', '通用券 — 用户之后在商城选择商品')) ?></option>
            <?php foreach ($products as $product): ?>
              <option value="<?= (int)$product['id'] ?>"><?= h((string)$product['name']) ?><?= (int)$product['active'] === 1 ? '' : h($txt(' (inactive)', '（已下架）')) ?></option>
            <?php endforeach; ?>
          </select>
          <label for="expires_at"><?= h($txt('Expiry (optional)', '有效期（可选）')) ?></label>
          <input type="datetime-local" id="expires_at" name="expires_at">
          <label for="note"><?= h($txt('Note (optional)', '备注（可选）')) ?></label>
          <input type="text" id="note" name="note" maxlength="255"
                 placeholder="<?= h($txt('Giveaway / support compensation / invite reward', '活动赠送 / 补偿 / 邀请奖励')) ?>">
        </div>
      </div>
      <p><input type="submit" class="btn btn-primary" value="<?= h($txt('Generate', '生成')) ?>"></p>
    </form>
  </div>
</div>

<p class="small">
  <?= h($txt('Unused:', '未使用：')) ?> <strong><?= (int)$stats['unused'] ?></strong> ·
  <?= h($txt('Expired:', '已过期：')) ?> <strong><?= (int)$stats['expired'] ?></strong> ·
  <?= h($txt('Used:', '已使用：')) ?> <strong><?= (int)$stats['used'] ?></strong> ·
  <?= h($txt('Disabled:', '已停用：')) ?> <strong><?= (int)$stats['disabled'] ?></strong>
</p>

<div class="vc-card">
  <div class="vc-card-head"><h2><?= h($txt('Recent codes', '最近兑换码')) ?></h2><span class="small"><?= (int)count($codes) ?></span></div>
  <div class="vc-card-body">
    <?php if ($codes === []): ?>
      <p class="vc-note"><?= h($txt('No codes generated yet.', '还没有生成兑换码。')) ?></p>
    <?php else: ?>
      <table>
        <tr>
          <th><?= h($txt('Code', '兑换码')) ?></th>
          <th><?= h($txt('Type', '类型')) ?></th>
          <th><?= h($txt('Value', '内容')) ?></th>
          <th><?= h($txt('Status', '状态')) ?></th>
          <th><?= h($txt('Expiry', '有效期')) ?></th>
          <th><?= h($txt('Used by', '使用人')) ?></th>
          <th><?= h($txt('Created', '创建')) ?></th>
          <th></th>
        </tr>
        <?php foreach ($codes as $row): ?>
        <tr>
          <td><code><?= h((string)$row['code']) ?></code></td>
          <td><?= h($zh ? ($typeZh[(string)$row['type']] ?? (string)$row['type']) : (string)$row['type']) ?></td>
          <td>
            <?php if ((string)$row['type'] === 'star' || (string)$row['type'] === 'invite'): ?>
              <?= (int)$row['stars'] ?> STAR
            <?php elseif ((string)$row['type'] === 'quota'): ?>
              +<?= (int)$row['quota'] ?> <?= h($txt('quota', '配额')) ?>
            <?php elseif ((string)$row['type'] === 'perm'): ?>
              <?= $row['suffix'] ? '.' . h((string)$row['suffix']) : h($txt('any suffix', '任意后缀')) ?>
              <?= (int)($row['voucher_qty'] ?? 1) > 1 ? ' × ' . (int)$row['voucher_qty'] : '' ?>
            <?php else: ?>
              <?= $row['product_name'] ? h((string)$row['product_name']) : h($txt('generic', '通用')) ?>
            <?php endif; ?>
          </td>
          <td><?= h($zh ? ($statusZh[(string)$row['status']] ?? (string)$row['status']) : (string)$row['status']) ?>
            <?php if (in_array((string)($row['use_policy'] ?? 'once'), ['per_user', 'per_user_limited'], true)): ?>
              <br><span class="small"><?= h($txt('per user', '每用户')) ?><?= (int)($row['used_count'] ?? 0) ?><?= (int)($row['max_uses'] ?? 0) > 0 ? '/' . (int)$row['max_uses'] : ' / ∞' ?></span>
            <?php endif; ?>
          </td>
          <td class="small"><?= h((string)($row['expires_at'] ?? '')) ?></td>
          <td class="small"><?= h((string)($row['used_username'] ?? '')) ?><?= $row['used_at'] ? '<br>' . h((string)$row['used_at']) : '' ?></td>
          <td class="small"><?= h((string)$row['created_at']) ?><?= $row['created_username'] ? '<br>' . h($txt('by ', '由 ')) . h((string)$row['created_username']) : '' ?></td>
          <td>
            <?php if ((string)$row['status'] === 'unused'): ?>
              <form method="post" action="redeem-codes.php"
                    onsubmit="return confirm('<?= h($txt('Disable this code?', '确定停用这个兑换码吗？')) ?>');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="disable">
                <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                <input type="submit" class="btn btn-outline btn-sm" value="<?= h($txt('Disable', '停用')) ?>">
              </form>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </div>
</div>

<p><a class="btn btn-outline" href="shop.php"><?= h($txt('Back to STAR shop', '返回 STAR 商城')) ?></a></p>
<?php
page_footer();
