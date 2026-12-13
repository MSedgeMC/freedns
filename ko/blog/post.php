<?php
declare(strict_types=1);

/**
 * freedns.my - one post in ko.
 *
 * The language switcher links to "/<lang>" + the current path, so /blog/post.php becomes
 * /ko/blog/post.php. This shell only forces the language and hands the work to the real
 * page, the same way /ko/index.php does for the registry.
 */

$FD_FORCE_LANG = 'ko';
require dirname(__DIR__, 2) . '/blog/post.php';