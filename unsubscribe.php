<?php
declare(strict_types=1);

/**
 * freedns.my - the unsubscribe page.
 *
 * One address, one button. Adding it to the mail blacklist means it receives nothing from this site again -
 * including the registration confirmation and the password reset, which the page says plainly before it
 * happens, because somebody unsubscribing today may want to reset a password tomorrow.
 *
 * It is reachable without a session and requires no token: the worst a stranger can do is stop mail to an
 * address they already know, which is the same power a reply-to-unsubscribe has.
 */

require __DIR__ . '/inc/bootstrap.php';

$done  = false;
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));

    if (!valid_email_addr($email)) {
        $error = 'That does not look like an e-mail address.';
    } elseif (!mail_blacklist_ready()) {
        $error = 'The list is not available right now: the operator has to import upgrade-mailblock.sql.';
    } elseif (mail_blacklist_add($email, 'unsubscribe')) {
        $done = true;
    } else {
        $error = 'The address could not be added. Please write to ' . (string)setting('contact_email', 'support@freedns.my') . '.';
    }
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Unsubscribe - freedns.my</title>
<style>
html{background:#fff;color:#000}
body{margin:0;padding:12px 14px 40px;font:19px/1.42 Verdana,Geneva,"DejaVu Sans",Arial,sans-serif;color:#000}
p{margin:14px 0}
a{color:#0000cc;text-decoration:underline}
h1{font-size:32px;font-weight:bold;margin:16px 0 14px}
hr{border:0;border-top:2px solid #000;margin:20px 0}
input[type=text]{font:18px Verdana,Geneva,sans-serif;border:1px solid #7a7a7a;padding:4px 6px;background:#fff}
input[type=submit]{background:#63c7e6;color:#fff;font:bold 18px Verdana,Geneva,sans-serif;
  padding:5px 14px;border:3px solid #bfe9f5;border-radius:10px;cursor:pointer}
.err{color:#b00;font-weight:bold}
.ok{color:#060;font-weight:bold}
.small{font-size:16px;color:#333}
</style>
</head>
<body>
<h1>Unsubscribe</h1>
<hr>

<?php if ($done): ?>
<p class="ok">Done. This address will not receive any message from freedns.my again.</p>
<p>
  That includes the registration confirmation and the password reset. If you later need either of them,
  write to <a href="mailto:<?= h((string)setting('contact_email', 'support@freedns.my')) ?>"><?= h((string)setting('contact_email', 'support@freedns.my')) ?></a>
  and the operator will add the address back by hand.
</p>
<?php else: ?>
<p>
  freedns.my sends very little mail: an invitation code when one is requested, the registration
  confirmation, and the occasional note about the service. Add your address here and it stops entirely.
</p>

<?php if ($error !== ''): ?><p class="err"><?= h($error) ?></p><?php endif; ?>

<form method="post" action="/unsubscribe.php">
  <?= csrf_field() ?>
  <p>
    <label for="email">E-mail address</label>
    <input type="text" id="email" name="email" size="30" maxlength="190"
           value="<?= h((string)($_POST['email'] ?? '')) ?>" required>
    <input type="submit" value="Unsubscribe">
  </p>
</form>

<p class="small">
  This stops <b>all</b> mail to that address, including the account confirmation and the password reset.
  If you only want fewer notes, reply to the message you received instead.
</p>
<?php endif; ?>

<hr>
<p class="small">freedns.my &mdash; <a href="https://freedns.my/">main site</a></p>
</body>
</html>
