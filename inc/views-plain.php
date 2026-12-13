<?php
declare(strict_types=1);

/**
 * freedns.my - the plain text interface.
 *
 * One of the three selectable skins. Its public pages deliberately borrow the shape of the oldest
 * registries on the web: no stylesheet, no viewport meta, no scripts, no site navigation bar - a
 * browser-default page that starts with a line of language links, one large heading, rules and
 * hyperlinks. Functional pages (sign-in, a new name, the console) get a very small style block so the
 * forms remain usable; everything is plain HTML either way.
 *
 * None of the words are copied from any other registry: the structure is old, the sentences are ours.
 */

/** Is the plain skin in force for this request? */
function plain_active(): bool
{
    return function_exists('theme_active') && theme_active() === 'plain';
}

/** Is this one of the functional pages that get the small helper stylesheet? */
function plain_is_form_page(): bool
{
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'));

    if (str_contains($script, '/account/') || str_contains($script, '/admin/')) {
        return true;
    }

    return in_array(basename($script), ['new-domain.php', 'manage.php', 'status.php', 'whois.php', 'request.php'], true);
}

/** The language line the old registries put above the title. */
function plain_language_line(): string
{
    $out = '';
    if (function_exists('lang_switcher_html')) {
        try {
            $out = (string)lang_switcher_html();
        } catch (Throwable $e) {
            $out = '';
        }
    }
    if ($out === '') {
        $current = function_exists('lang') ? (string)lang() : 'en';
        $other   = $current === 'zh' ? 'en' : 'zh';
        $out     = '<a href="' . h(function_exists('lang_url') ? lang_url($other, 'index.php') : '/') . '">'
            . ($other === 'zh' ? '&#20013;&#25991;' : 'English') . '</a>';
    }

    return '<p class="langline">' . $out . '</p>';
}

/**
 * The whole <head>+<body> opening of a plain page.
 *
 * @param bool $formPage adds the 20-line helper style block (tables, fields, buttons) and a viewport.
 */
function plain_page_header(string $title, bool $formPage = false): void
{
    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }

    $siteTitle = function_exists('setting_lang') ? trim((string)setting_lang('site_title')) : '';
    if ($siteTitle === '') {
        $siteTitle = 'freedns.my';
    }
    $contact = function_exists('setting') ? trim((string)setting('contact_email', '')) : '';

    echo "<!DOCTYPE html>\n<html>\n<head>\n";
    echo '<meta http-equiv="Content-type" content="text/html; charset=utf-8">' . "\n";
    echo '<meta name="description" content="' . h($siteTitle . ' - free domain names') . '">' . "\n";
    echo '<link rel="icon" type="image/x-icon" href="/favicon.ico">' . "\n";
    echo '<link rel="icon" type="image/svg+xml" href="/favicon.svg">' . "\n";
    if ($formPage) {
        echo '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n";
        echo "<style>\n"
            . "body{font-family:Verdana,Geneva,sans-serif;font-size:15px;line-height:1.5;margin:12px;color:#000;background:#fff}\n"
            . "a{color:#00c;text-decoration:underline}\n"
            . "a:visited{color:#551a8b}\n"
            . "h1{font-size:22px;margin:14px 0 10px}\n"
            . "h2{font-size:18px;margin:18px 0 8px}\n"
            . "table{border-collapse:collapse;margin:10px 0}\n"
            . "th,td{text-align:left;vertical-align:top;padding:4px 10px 4px 0;border-bottom:1px solid #ddd}\n"
            . "th{font-weight:bold;white-space:nowrap}\n"
            . "input[type=text],input[type=password],input[type=email],select,textarea{font:inherit;padding:3px 5px;border:1px solid #777;max-width:100%}\n"
            . "input[type=submit],button{font:inherit;padding:4px 12px;border:1px solid #0678c4;background:#0678c4;color:#fff;border-radius:6px;cursor:pointer}\n"
            . ".msg{padding:6px 8px;border:1px solid #999;margin:10px 0}\n"
            . ".msg.error{border-color:#900;color:#900}\n"
            . ".msg.ok{border-color:#060;color:#060}\n"
            . ".hint,.small{color:#444;font-size:13px}\n"
            . ".vc-card,.vc-page-head{border:0;padding:0;margin:0}\n"
            . ".vc-two{display:block}\n"
            . ".vc-rail-card{margin-top:18px}\n"
            . "</style>\n";
    }
    echo '<title>' . h($title) . " - " . h($siteTitle) . "</title>\n</head>\n<body>\n";

    echo plain_language_line();
    echo '<h1>' . h($title) . "</h1>\n";

    foreach (function_exists('take_flashes') ? take_flashes() : [] as $flash) {
        $type = in_array($flash['type'], ['info', 'ok', 'error'], true) ? $flash['type'] : 'info';
        echo '<p class="msg ' . h($type) . '">' . h((string)$flash['message']) . "</p>\n";
    }

    $GLOBALS['FD_PLAIN_CONTACT'] = $contact;
}

/** The rule + the four links the old registries end every page with. */
function plain_page_footer(): void
{
    $contact = (string)($GLOBALS['FD_PLAIN_CONTACT'] ?? '');
    $links = [
        'index.php'   => 'Home',
        'domains.php' => 'Open domains',
        'doc.php'     => 'Policy',
        'account/new-domain.php' => 'Register',
    ];

    echo "<hr>\n";
    $parts = [];
    $i = 0;
    foreach ($links as $path => $label) {
        $parts[] = '<a href="' . h(function_exists('url') ? url($path) : '/' . $path) . '">' . h($label) . '</a>';
        $i++;
    }
    echo '<p>' . implode("\n", $parts) . "</p>\n";
    if ($contact !== '') {
        echo '<p>Contact: <a href="mailto:' . h($contact) . '">' . h($contact) . "</a></p>\n";
    }
    echo "</body>\n</html>\n";
}

/**
 * The home page body in the same shape as the old registry: a short quote, rules, a few paragraphs,
 * a bold sign-in/sign-up line and a list of pointers. No box, no image, no script.
 */
function plain_home_page(): string
{
    $contact = function_exists('setting') ? trim((string)setting('contact_email', '')) : '';
    $zones   = function_exists('zone_list') ? zone_list(true) : [];
    $gate    = function_exists('is_user') && is_user();

    $out  = '<blockquote>A domain name is an address. Anyone who publishes something - a page, a server, an archive - should be able to have one of his own, without paying a yearly fee for it.</blockquote>' . "\n";
    $out .= "<hr>\n";
    $out .= '<p>This registry hands out second-level names under a small set of suffixes. Names are free of charge, renewal is free, and no advertising is put on the holder\'s pages. It is run by one operator, on a best-effort basis.</p>' . "\n";
    $out .= '<p>Names are issued to an account. Registration is free and needs only a mailbox that can receive mail; once the account has confirmed the address, a name can be claimed from the console and it answers as soon as the records are published.</p>' . "\n";
    $out .= "<hr>\n";
    $out .= '<p><b>Sign-in or sign-up <a href="' . h(function_exists('url') ? url('account/login.php') : '/account/login.php') . '">here</a></b>.</p>' . "\n";
    $out .= "<hr>\n";
    $out .= '<p>You can read:</p>' . "\n<ul>\n";
    $out .= '<li>the <a href="' . h(function_exists('url') ? url('doc.php') : '/doc.php') . '">registration policy</a> that applies to every name here;</li>' . "\n";
    $out .= '<li>the <a href="' . h(function_exists('url') ? url('domains.php') : '/domains.php') . '">suffixes and names</a> that are open right now;</li>' . "\n";
    $out .= '<li>how to <a href="' . h(function_exists('url') ? url('account/new-domain.php') : '/account/new-domain.php') . '">get an account and claim a name</a>;</li>' . "\n";
    $out .= '<li>how to <a href="' . h(function_exists('url') ? url('abuse.php') : '/abuse.php') . '">report a name</a> that breaks those rules.</li>' . "\n";
    $out .= "</ul>\n";
    if ($zones !== []) {
        $out .= '<p>Currently open: ' . h(implode(', ', array_map(static fn(array $z): string => '.' . (string)$z['name'], $zones))) . ".</p>\n";
    }
    $out .= "<hr>\n";
    $out .= '<p>This site is not connected to any government, registry or company. No support is provided by telephone; written questions go to the contact address below.</p>' . "\n";

    return $out;
}
