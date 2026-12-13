<?php
declare(strict_types=1);

/*
 * ko wrapper. The page logic lives in the site root, and this file only selects the language.
 * The number of levels matters - one too few and the file includes itself.
 */
$FD_FORCE_LANG = 'ko';
require dirname(__DIR__, 2) . '/account/upgrade.php';
