<?php
declare(strict_types=1);

/**
 * freedns.my - plain interface sign-in (nic.eu.org manner).
 *
 * E-mail (or user name) and password only. No GitHub, no NodeLoc, no other identity provider - that is the
 * point of this interface.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/euorg.php';

fd_start_session();

$errors = [];
$next   = safe_relative_url((string)($_GET['next'] ?? ''), '/euorg/account.php');
if (str_starts_with($next, '/euorg/') === false) {
    $next = '/euorg/account.php';
}

if (euorg_user() !== null) {
    header('Location: ' . $next, true, 302);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $login    = trim((string)($_POST['login'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($login === '' || $password === '') {
        $errors[] = 'Both fields are required.';
    } else {
        $result = user_login($login, $password);
        if (!empty($result['ok'])) {
            header('Location: ' . $next, true, 302);
            exit;
        }
        $errors[] = match ((string)($result['error'] ?? '')) {
            'val.user_pending'   => 'That account has not been confirmed yet. Check the mailbox you registered with.',
            'val.user_suspended' => 'That account is suspended.',
            default              => 'Wrong address or password.',
        };
    }
}

euorg_head('FreeDNS - sign in');
euorg_bar($user ?? null);
?>
<h2>Sign in</h2>

<?php euorg_messages($errors); ?>

<form method="post" action="/euorg/login.php">
  <?= csrf_field() ?>
  <input type="hidden" name="next" value="<?= euorg_escape($next) ?>">
  <table>
    <tr><td>E-mail or user name</td><td><input type="text" name="login" size="28" maxlength="190" autocomplete="username" required></td></tr>
    <tr><td>Password</td><td><input type="password" name="password" size="28" maxlength="200" autocomplete="current-password" required></td></tr>
    <tr><td></td><td><input type="submit" value="Sign in"></td></tr>
  </table>
</form>

<p class="small">
  <a href="/account/forgot.php">Forgotten password</a> &middot;
  <a href="/euorg/register.php">Create an account</a>
</p>
<p class="small">
  This interface offers e-mail and password only: GitHub and NodeLoc sign-in live on the
  <a href="/account/login.php">normal interface</a>.
</p>
<?php
euorg_foot();
