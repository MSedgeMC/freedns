<?php
declare(strict_types=1);

/**
 * freedns.my - rate another free-name platform without JavaScript.
 *
 * The stars inside the cards on the home page and /partners.php call ajax/rate-partner.php. This page
 * is the same action as an ordinary form, and it is also the link a signed-out visitor follows: it asks
 * for a sign-in, then comes back here (require_user() remembers the request), so no rating is lost.
 */

require __DIR__ . '/inc/bootstrap.php';
require_once __DIR__ . '/inc/partners.php';

$zh   = function_exists('is_zh') && is_zh();
$key  = strtolower(trim((string)($_GET['key'] ?? $_POST['key'] ?? '')));
$partner = $key !== '' ? partner_by_key($key) : null;

if ($partner === null) {
    http_response_code(404);
}

$user  = null;
$error = '';

if ($partner !== null) {
    // Signed-out visitors are sent to the sign-in page, which returns them to this exact address.
    $user = require_user();
}

if ($partner !== null && $user !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_verify();
    $stars = (int)($_POST['stars'] ?? 0);
    if ($stars < 1 || $stars > 5) {
        $error = $zh ? '请选择 1 到 5 星。' : 'Pick a score from 1 to 5 stars.';
    } else {
        try {
            partner_rating_save((int)$user['id'], $key, $stars);
            flash($zh ? '评分已保存，你可以随时回来修改。' : 'Your rating was saved; you can change it any time.', 'ok');
            redirect(url('partners.php') . '#p-' . $key);
        } catch (Throwable $e) {
            $error = $zh ? '评分没有保存成功，请重试。' : 'The rating could not be saved. Try again.';
        }
    }
}

$stats = $partner !== null ? partner_rating_stats() : [];
$mine  = ($partner !== null && $user !== null) ? partner_rating_mine((int)$user['id']) : [];
$avg   = (float)($stats[$key]['avg'] ?? 0);
$count = (int)($stats[$key]['count'] ?? 0);
$my    = (int)($mine[$key] ?? 0);

if (!function_exists('theme_active') || theme_active() !== 'vc') {
    $GLOBALS['FD_EXTRA_CSS'][] = 'assets/partner-ratings.css';
}

page_header($partner !== null
    ? ($zh ? '给 ' . $partner['name'] . ' 评分' : 'Rate ' . $partner['name'])
    : ($zh ? '平台不存在' : 'Platform not found'));
?>
<?php if ($partner === null): ?>
<p><?= $zh
    ? '这个平台不在目录里，可能已经下架。'
    : 'That platform is not in the directory; it may have been removed.' ?></p>
<p><a href="<?= h(url('partners.php')) ?>">&larr; <?= $zh ? '返回平台目录' : 'Back to the directory' ?></a></p>
<?php else: ?>
<div class="partner-rate-page-block">
  <p class="partner-rate-page-kicker"><?= $zh ? '其它免费二级域名平台' : 'Other free-name platforms' ?></p>
  <h2 class="partner-rate-page-name">
    <a href="<?= h($partner['url']) ?>" target="_blank" rel="nofollow noopener noreferrer"><?= h($partner['name']) ?></a>
    <span class="partner-rate-page-url"><?= h($partner['url']) ?></span>
  </h2>
  <p class="partner-rate-page-desc"><?= h(partner_blurb($partner, $zh)) ?></p>

  <div class="partner-rate-page-score">
    <span class="partner-rate-stars" aria-hidden="true"><?= $count > 0 ? partner_stars_text($avg) : '☆☆☆☆☆' ?></span>
    <?php if ($count > 0): ?>
      <b><?= h(number_format($avg, 1, '.', '')) ?></b>
      <span>(<?= $count ?>)</span>
    <?php else: ?>
      <span><?= $zh ? '暂无评分' : 'No ratings yet' ?></span>
    <?php endif; ?>
  </div>

  <?php if ($error !== ''): ?><div class="msg error"><?= h($error) ?></div><?php endif; ?>

  <form method="post" action="<?= h(url('rate-partner.php?key=' . rawurlencode($key))) ?>" class="partner-rate-form">
    <?= csrf_field() ?>
    <input type="hidden" name="key" value="<?= h($key) ?>">
    <div class="partner-rate-choice" role="radiogroup"
         aria-label="<?= h($zh ? '给这个平台打 1 到 5 星' : 'Rate this platform from 1 to 5 stars') ?>">
      <span class="partner-rate-choice-title"><?= $zh ? '你的评分' : 'Your rating' ?></span>
      <span class="partner-rate-choice-stars">
        <?php for ($i = 5; $i >= 1; $i--): ?>
        <input type="radio" id="pr-star-<?= $i ?>" name="stars" value="<?= $i ?>"<?= $my === $i ? ' checked' : '' ?>>
        <label for="pr-star-<?= $i ?>" title="<?= h($zh ? $i . ' 星' : $i . ' star' . ($i === 1 ? '' : 's')) ?>">★</label>
        <?php endfor; ?>
      </span>
    </div>
    <p class="hint"><?= $zh
        ? '每个平台每人一条评分，可以随时回来修改；未登录只能看分数。'
        : 'One rating per person per platform, and you can change it later. Signed-out visitors can only see the score.' ?></p>
    <p><input type="submit" value="<?= h($zh ? '保存评分' : 'Save rating') ?>"></p>
  </form>

  <p class="hint">
    <a href="<?= h(url('partners.php')) ?>">&larr; <?= $zh ? '返回全部平台' : 'Back to all platforms' ?></a>
    &middot;
    <a href="<?= h($partner['url']) ?>" target="_blank" rel="nofollow noopener noreferrer"><?= $zh ? '访问该平台' : 'Visit the platform' ?> &rarr;</a>
  </p>
  <p class="hint"><?= $zh
      ? '评分来自已登录用户，仅代表个人看法；freedns.my 与这些平台没有隶属关系。'
      : 'Scores come from signed-in users and are opinions, not endorsements. freedns.my is not affiliated with these platforms.' ?></p>
</div>
<?php endif; ?>
<?php
page_footer();
