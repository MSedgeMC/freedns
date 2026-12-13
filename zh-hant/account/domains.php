<?php
declare(strict_types=1);

/*
 * zh-hant wrapper. The page logic lives in the site root, and this file only selects the language.
 * The number of levels matters - one too few and the file includes itself.
 */
$FD_FORCE_LANG = 'zh-hant';
require dirname(__DIR__, 2) . '/account/domains.php';
