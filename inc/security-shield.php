<?php
declare(strict_types=1);

/**
 * freedns.my - request-path shield.
 *
 * The public site has no reason to serve .env files, Git metadata, CMS installers, database dumps or
 * PHP-version pages. Refusing those requests here keeps the common scanner away from the application
 * before it reaches a session, the database or the hold page. The rule is path-only and deliberately
 * narrow; normal pages, language prefixes and ACME challenges are untouched.
 */

function security_shield_enabled(): bool
{
    return function_exists('setting_bool') ? setting_bool('security_shield_enabled', true) : true;
}

function security_shield_check(): void
{
    if (PHP_SAPI === 'cli' || !security_shield_enabled()) {
        return;
    }
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    $path = parse_url($uri, PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        return;
    }
    $path = strtolower(rawurldecode($path));
    if (str_starts_with($path, '/.well-known/acme-challenge/')) {
        return; // Let the certificate client through.
    }

    $blocked = false;

    // Dotfiles / secrets / source-control metadata.
    if (preg_match('~(?:^|/)\.(?:env|git|svn|hg|aws|npmrc|htpasswd)(?:[./]|$)~', $path)
        || str_contains($path, '/.git/')
        || str_contains($path, '/.aws/')
        || str_contains($path, '/.env')
        || str_contains($path, 'credentials.json')
        || str_contains($path, 'phpinfo')
        || str_contains($path, '/etc/passwd')
        || str_contains($path, '../')
        || str_contains($path, '..%2f')) {
        $blocked = true;
    }

    // Common CMS and database-manager probes.
    if (preg_match('~(?:^|/)(?:wp-login|wp-admin|xmlrpc|phpmyadmin|pma|adminer|wp-config|joomla|drupal|typo3|roundcube|server-status|actuator)(?:[./]|$)~', $path)) {
        $blocked = true;
    }

    // Obvious injection / shell probes.
    if (preg_match('~(?:cgi-bin|shell|cmd=|eval\(|base64|union.+select|information_schema|\.sql(?:$|/)|\.ini(?:$|/)|(?:^|/)backup(?:$|/)|(?:^|/)dump(?:$|/))~', $path)) {
        $blocked = true;
    }

    if (!$blocked) {
        return;
    }
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');
    }
    echo "403 Forbidden\n";
    exit;
}
