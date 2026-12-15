<?php
declare(strict_types=1);

/*
 * ms wrapper. The page logic lives in the site root; this file only selects the language.
 */
$FD_FORCE_LANG = 'ms';
require dirname(__DIR__, 2) . '/account/cloudflare-callback.php';
