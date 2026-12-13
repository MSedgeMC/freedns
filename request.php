<?php
declare(strict_types=1);

/**
 * freedns.my - the old public request form is retired.
 *
 * Names are issued instantly from the console now (account/new-domain.php). This file stays so old
 * bookmarks, the language wrappers (zh/request.php, ...) and the sitemap keep working: it forwards to
 * the new page, asking visitors to sign in first when they are not.
 */

require __DIR__ . '/inc/bootstrap.php';

fd_start_session();

$query = [];
foreach (['zone', 'label', 'name'] as $key) {
    $value = trim((string)($_GET[$key] ?? ''));
    if ($value !== '') {
        $query[$key] = $value;
    }
}
$dest = 'account/new-domain.php' . ($query === [] ? '' : '?' . http_build_query($query));

if (function_exists('current_user') && current_user() === null) {
    $_SESSION['after_user_login'] = safe_relative_url((string)($_SERVER['REQUEST_URI'] ?? ''), url($dest));
    redirect(url('account/login.php'));
}

redirect(url($dest));
