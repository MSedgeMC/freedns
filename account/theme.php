<?php
declare(strict_types=1);

/**
 * freedns.my - console: switching the interface.
 *
 * Three skins exist:
 *
 *   euorg     a plain layout in the style of nic.eu.org - white page, left aligned, serif text,
 *             monospace fields, blue links. No open-platform sign-in while it is on.
 *   classic   the site as it always looked.
 *   modern2   the card layout, still being built, hence the three confirmations before it is turned on.
 *
 * euorg and classic switch with one click; modern2 keeps the checkbox + typed phrase + confirm sequence.
 * The choice is per session (theme_store), and signing out returns to the default.
 */

require dirname(__DIR__) . '/inc/bootstrap.php';

$user   = require_user();
$zh     = function_exists('lang') && is_zh();
$errors = [];

$active  = theme_active();
$choices = theme_choices();

/* ?back=1: the one-click way back to the classic look. The 2.0 top bar, the 2.0 banner and
 * experimental.php all link here, and it needs no confirmations. */
if (strtolower(trim((string)($_GET['back'] ?? ''))) === '1') {
    theme_store('classic');
    log_action('theme_switch', 'settings', null, 'back to the classic interface');
    flash($zh ? '已切回旧版界面。' : 'Back on the classic interface.', 'ok');
    redirect(url('account/theme.php'));
}

/* ------------------------------------------------------------------ one-click skins */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $pick = strtolower(trim((string)($_GET['set'] ?? '')));
    if (in_array($pick, ['classic', 'yunamo', 'vc', 'plain'], true)) {
        theme_store($pick);
        log_action('theme_switch', 'settings', null, 'interface set to ' . $pick);
        flash('Interface switched to: ' . theme_label($pick), 'ok');
        redirect(url('account/theme.php'));
    }
}

/* ------------------------------------------------------------------ the 2.0 switch */

$target = strtolower(trim((string)($_POST['target'] ?? $_GET['target'] ?? '')));
if (!in_array($target, ['modern2', 'classic'], true)) {
    $target = 'modern2';
}
$phrase = theme_confirm_phrase($target);
$step   = 1;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_verify();
    $action = strtolower((string)($_POST['action'] ?? ''));

    if ($action === 'switch') {
        $step  = max(1, min(3, (int)($_POST['step'] ?? 1)));
        $agree = !empty($_POST['agree']);
        $typed = trim((string)($_POST['phrase'] ?? ''));
        $again = !empty($_POST['again']);

        if ($step === 1 && !$agree) {
            $errors[] = 'Step 1: tick the box first.';
            $step = 1;
        } elseif ($step === 1) {
            $step = 2;
        } elseif ($step === 2 && strtoupper($typed) !== $phrase) {
            $errors[] = 'Step 2: type ' . $phrase . ' by hand (case does not matter).';
            $step = 2;
        } elseif ($step === 2) {
            $step = 3;
        } elseif ($step === 3 && !$again) {
            $errors[] = 'Step 3: confirm once more.';
            $step = 3;
        } else {
            theme_store('modern2');
            log_action('theme_switch', 'settings', null, 'interface set to modern2 after three confirmations');
            flash('You are on the new interface for this session.', 'ok');
            redirect(url('account/theme.php'));
        }
    }
}

/* ------------------------------------------------------------------ render */

page_header('Interface');
?>
<?php if (function_exists('theme_active') && theme_active() === 'vc'): ?>
<h1>Interface</h1>
<?php endif; ?>

<p>
  This site offers three skins. Your choice applies to this session only; signing out brings the default
  back.
</p>

<table>
  <tr><th>Skin</th><th>What it looks like</th><th></th></tr>
  <?php foreach ($choices as $key => $info): ?>
  <tr>
    <td><strong><?= h(theme_label($key)) ?></strong></td>
    <td class="small">
      <?php if ($key === 'classic'): ?>
        The site as it has always looked.
      <?php elseif ($key === 'yunamo'): ?>
        A dark page with slate borders, sky-blue accents and pill buttons. Switches with one click.
      <?php elseif ($key === 'plain'): ?>
        A plain text page: no site header, no scripts, default browser type - the old registry look. Switches with one click.
      <?php elseif ($key === 'vc'): ?>
        White cards on a slate page, one blue for actions - the look the vc.ci panel uses. Switches with one click.
      <?php else: ?>
        The card layout, still being built - turning it on asks for three confirmations.
      <?php endif; ?>
    </td>
    <td>
      <?php if ($active === $key): ?>
        <strong>current</strong>
      <?php elseif (in_array($key, ['classic', 'yunamo', 'vc'], true)): ?>
        <a href="<?= h(url('account/theme.php?set=' . $key)) ?>">switch to this</a>
      <?php else: ?>
        <a href="#new-interface">three-step switch below</a>
      <?php endif; ?>
    </td>
  </tr>
  <?php endforeach; ?>
</table>

<?= error_list($errors) ?>

<h2 id="new-interface">Switch to the new 2.0 interface</h2>

<p class="small">
  Three confirmations, because the layout is unfinished and a half-done page is worse than a plain one.
</p>

<form method="post" action="<?= h(url('account/theme.php')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="switch">
  <input type="hidden" name="target" value="modern2">
  <input type="hidden" name="step" value="<?= (int)$step ?>">

  <?php if ($step === 1): ?>
    <p><label class="inline"><input type="checkbox" name="agree" value="1">
      I understand that the new interface is experimental and that some pages may look unfinished.</label></p>
    <p><input type="submit" value="Continue"></p>
  <?php elseif ($step === 2): ?>
    <p>Type <code><?= h($phrase) ?></code> to continue:</p>
    <p><input type="text" name="phrase" maxlength="60" autocomplete="off"></p>
    <p><input type="submit" value="Continue"></p>
  <?php else: ?>
    <p>Last step: press the button to switch for this session.</p>
    <p><label class="inline"><input type="checkbox" name="again" value="1"> Yes, switch now.</label></p>
    <p><input type="submit" value="Switch to the new interface"></p>
  <?php endif; ?>
</form>

<p class="small">
  <a href="<?= h(url('account/index.php')) ?>">Back to the console</a>
</p>
<?php
page_footer();
