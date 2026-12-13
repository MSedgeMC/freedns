<?php
declare(strict_types=1);

/**
 * freedns.my - plain interface home page.
 *
 * The layout follows the old registry style (language links, one large title, rules between sections, a
 * short bulleted list of pointers). The words here are the registry's own: nothing is quoted from another
 * site.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/euorg.php';

fd_start_session();
$user = euorg_user();

euorg_head('FreeDNS, free domain names');
$fdBarUser = euorg_user();
euorg_bar($fdBarUser);
?>
<blockquote>
  A domain name is an address. Anybody who publishes something - a page, a server, an archive - should be
  able to have one of their own, without paying a yearly fee for the privilege.
</blockquote>

<hr class="thick">

<p>
  FreeDNS gives out second-level names under a small set of suffixes, free of charge, to individuals and
  small projects: a personal page, a home server, a handful of records.
</p>

<p>
  Names are handed out from an account. One invitation code creates that account; from then on the account
  requests names itself, and a name is live the moment it is registered. A name with no records at all is
  perfectly fine - records can be added later, or never.
</p>

<p>
  The registry is run by one operator, without advertising and without fees. What it asks in return is
  ordinary behaviour: no spam, no fraud, no names registered to squat on a word and sell it on.
</p>

<hr class="thick">

<p><b>Sign-in or sign-up <a href="/euorg/login.php">here</a>!</b></p>

<?php if ($user === null): ?>
<h2>Sign in</h2>
<form method="post" action="/euorg/login.php">
  <?= csrf_field() ?>
  <table>
    <tr><td>E-mail or user name</td><td><input type="text" name="login" size="26" maxlength="190" required></td></tr>
    <tr><td>Password</td><td><input type="password" name="password" size="26" maxlength="200" required></td></tr>
    <tr><td></td><td><input type="submit" value="Sign in"></td></tr>
  </table>
</form>
<p class="small">No account yet? <a href="/euorg/register.php">Create one with an invitation code</a>.</p>
<?php else: ?>
<h2>Menu</h2>
<ul>
  <li><a href="/euorg/account.php">My names</a> - the names in this account and their records;</li>
  <li><a href="/euorg/register.php">Request a name</a> - add another name to this account;</li>
  <li><a href="/account/theme.php">Interface</a> - return to the normal interface;</li>
  <li><a href="/euorg/account.php?do=logout">Sign out</a>.</li>
</ul>
<?php endif; ?>

<h2>What you can read</h2>
<ul>
  <li>the <a href="/legal.php">rules</a> that apply to every name here;</li>
  <li>the <a href="/domains.php">suffixes</a> currently open for registration;</li>
  <li>how to <a href="/euorg/register.php">get an account and request a name</a>;</li>
  <li>how to <a href="/abuse.php">report a name</a> that breaks those rules.</li>
</ul>
<?php
euorg_foot();
