<?php
declare(strict_types=1);

/**
 * freedns.my - names are registered from the console now.
 *
 * An account is opened with an invitation code; once it exists the holder registers names directly with the
 * request form, and an approved request goes live immediately (no review queue). This page keeps the old
 * address working and explains the change.
 */

require __DIR__ . '/inc/bootstrap.php';

if (empty($_GET['keep'])) {
    redirect(url('account/new-domain.php'));
}

$zh = function_exists('lang') && is_zh();
page_header($zh ? '申请域名' : 'Get a name');
?>
<p><?= h($zh ? '申请域名已经回到原来的表单。' : 'Name registration is back on the request form.') ?></p>
<p><a href="<?= h(url('account/new-domain.php')) ?>"><?= h($zh ? '去申请域名' : 'Open the request form') ?></a></p>
<?php
page_footer();