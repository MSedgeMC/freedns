<?php
declare(strict_types=1);

/**
 * freedns.my - the plain interface, in the manner of the EU.org registry console.
 *
 * Written by hand rather than restyling the console: white page, serif/sans text at a comfortable size,
 * a one-line menu bar, cyan rounded buttons, fieldsets for the form sections and monospaced output for the
 * checks. No theme stylesheet, no scripts, no site chrome.
 *
 * Only e-mail and password are offered here: no GitHub, no NodeLoc, on purpose.
 */

/* ------------------------------------------------------------------ page frame */

function euorg_escape(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function euorg_user(): ?array
{
    if (!function_exists('current_user')) {
        return null;
    }

    return current_user();
}

function euorg_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8');
    echo "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n"
        . '<meta charset="utf-8">' . "\n"
        . '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
        . '<title>' . euorg_escape($title) . "</title>\n"
        . "<style>\n"
        . "html{background:#fff;color:#000}\n"
        . "body{margin:0;padding:10px 12px 40px;background:#fff;color:#000;\n"
        . "  font:19px/1.4 Verdana,Geneva,\"DejaVu Sans\",Arial,sans-serif}\n"
        . "p{margin:12px 0}\n"
        . "a{color:#0000cc;text-decoration:underline}\n"
        . "a:visited{color:#551a8b}\n"
        . "h1{font-size:34px;line-height:1.15;font-weight:bold;margin:16px 0 14px}\n"
        . "h2{font-size:23px;line-height:1.2;font-weight:bold;margin:24px 0 10px}\n"
        . "hr{border:0;border-top:1px solid #999;margin:16px 0}\n"
        . "table{border-collapse:collapse;margin:10px 0;font-size:18px}\n"
        . "th,td{text-align:left;padding:4px 16px 4px 0;vertical-align:top}\n"
        . "th{font-weight:bold}\n"
        . "fieldset{border:1px solid #b9b9b9;margin:26px 0;padding:20px 16px 14px;min-width:0}\n"
        . "legend{font-size:19px;padding:0 6px}\n"
        . "label{display:inline-block}\n"
        . "input[type=text],input[type=password],input[type=email],select,textarea\n"
        . "  {font:18px Verdana,Geneva,sans-serif;border:1px solid #7a7a7a;background:#fff;color:#000;\n"
        . "   padding:2px 5px;max-width:100%}\n"
        . "input[type=checkbox],input[type=radio]{width:18px;height:18px;vertical-align:-2px}\n"
        . ".pillet{display:inline-block;background:#63c7e6;color:#fff;font-weight:bold;font-size:19px;\n"
        . "  padding:6px 14px;border:3px solid #bfe9f5;border-radius:10px;text-decoration:none;\n"
        . "  box-shadow:0 0 0 1px #63c7e6 inset}\n"
        . ".pillet:hover{background:#4fb9dc;color:#fff;text-decoration:none}\n"
        . ".pillet:visited{color:#fff}\n"
        . "input[type=submit]{background:#63c7e6;color:#fff;font:bold 19px Verdana,Geneva,sans-serif;\n"
        . "  padding:6px 16px;border:3px solid #bfe9f5;border-radius:10px;cursor:pointer}\n"
        . "input[type=submit]:hover{background:#4fb9dc}\n"
        . ".bar{font-size:18px;margin:0 0 8px}\n"
        . ".bar a,.bar span{margin-right:4px}\n"
        . ".bar b{font-weight:bold}\n"
        . "pre{font:15px/1.35 \"Courier New\",monospace;white-space:pre-wrap;margin:14px 0;color:#000}\n"
        . ".err{color:#b00;font-weight:bold}\n"
        . ".ok{color:#060}\n"
        . ".small{font-size:16px;color:#333}\n"
        . ".hint{font-size:16px;color:#333}\n"
        . "</style>\n</head>\n<body>\n";
}

function euorg_foot(): void
{
    echo "<hr>\n"
        . '<p class="small">freedns.my &mdash; free domain names &middot; '
        . '<a href="/euorg/index.php">home</a> &middot; '
        . '<a href="/euorg/account.php">domains</a> &middot; '
        . '<a href="/account/login.php">standard interface</a></p>' . "\n"
        . "</body>\n</html>\n";
}

/**
 * The one-line menu the registrar shows on every signed-in page:
 *
 *   Domains  USERNAME : Password  Two-Factor  Information  [Logout]
 */
function euorg_bar(?array $user, string $active = ''): void
{
    if ($user === null) {
        echo '<p class="bar"><a href="/euorg/index.php">Home</a> : '
            . '<a href="/euorg/login.php">Sign in</a> : '
            . '<a href="/euorg/register.php">Create an account</a></p>' . "\n<hr>\n";

        return;
    }

    $name = euorg_escape((string)$user['username']);
    echo '<p class="bar">'
        . ($active === 'domains' ? '<b>Domains</b>' : '<a href="/euorg/account.php">Domains</a>')
        . ' &nbsp;<span>' . $name . '</span> : '
        . '<a href="/account/forgot.php">Password</a> '
        . '<a href="/account/security.php">Two-Factor</a> '
        . '<a href="/euorg/account.php?do=info">Information</a> '
        . '<a class="pillet" href="/euorg/account.php?do=logout">Logout</a>'
        . "</p>\n<hr>\n";
}

/** The cyan "New Domain" pill. */
function euorg_new_domain_button(): void
{
    echo '<p><a class="pillet" href="/euorg/register.php">New Domain</a></p>' . "\n";
}

function euorg_messages(array $errors, array $notices = []): void
{
    foreach ($errors as $e) {
        echo '<p class="err">' . euorg_escape((string)$e) . "</p>\n";
    }
    foreach ($notices as $n) {
        echo '<p class="ok">' . euorg_escape((string)$n) . "</p>\n";
    }
}

/* ------------------------------------------------------------------ guard */

function euorg_require_user(): array
{
    fd_start_session();
    $user = euorg_user();
    if ($user === null) {
        header('Location: /euorg/login.php?next=' . urlencode((string)($_SERVER['REQUEST_URI'] ?? '/euorg/account.php')), true, 302);
        exit;
    }

    return $user;
}

function euorg_status_flag(string $status): string
{
    return [
        'active'    => '',
        'pending'   => 'REVIEW',
        'rejected'  => 'REFUSED',
        'suspended' => 'SUSPENDED',
        'deleted'   => 'DELETED',
    ][$status] ?? strtoupper($status);
}
