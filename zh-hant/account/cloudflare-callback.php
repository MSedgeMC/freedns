<?php
declare(strict_types=1);

/*
 * zh-hant wrapper. The page logic lives in the site root; this file only selects the language.
 */
$FD_FORCE_LANG = 'zh-hant';
require dirname(__DIR__, 2) . '/account/cloudflare-callback.php';
