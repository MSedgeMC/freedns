<?php
declare(strict_types=1);

/**
 * freedns.my - the landing page of the dark interface.
 *
 * A full-bleed hero: star field, a soft horizon glow, a two-line headline on the left and a card on the
 * right that checks whether a name is free. All of it is this site's own markup and its own words; the
 * inspiration is the layout of modern domain services, not their copy.
 *
 * Reached when the chosen interface is "yunamo" and the visitor opens /. Anything else falls through to
 * the ordinary home page.
 */

/* index.php already loaded the bootstrap; only load it when this file is opened on its own. */
if (!function_exists('db')) {
    require __DIR__ . '/inc/bootstrap.php';
}

$zones  = zone_list(true) ?: zone_list();
$zones  = array_values(array_filter($zones, static fn(array $z): bool => !empty($z['name'])));
$zone   = (string)($zones[0]['name'] ?? 'pvf.cc');
$typed  = strtolower(trim((string)($_POST['q'] ?? ($_GET['q'] ?? ''))));
$typed  = preg_replace('/[^a-z0-9-]/', '', $typed) ?? '';
$verdict = '';

if (isset($_POST['q']) || isset($_GET['q'])) {
    $zone = trim((string)($_POST['zone'] ?? ($_GET['zone'] ?? $zone)));
    if (!in_array($zone, array_map(static fn(array $z): string => (string)$z['name'], $zones), true)) {
        $zone = (string)($zones[0]['name'] ?? 'pvf.cc');
    }
    if ($typed === '') {
        $verdict = 'Type a name first.';
    } else {
        $fqdn = $typed . '.' . $zone;
        $taken = db_one("SELECT id FROM domains WHERE name = ? AND status NOT IN ('rejected', 'deleted') LIMIT 1", [$fqdn]) !== null;
        if ($taken) {
            $verdict = $fqdn . ' is taken.';
        } elseif (function_exists('publish_zone_ready') && publish_zone_ready($zone)) {
            $check = publish_name_records($zone, $fqdn);
            if (!empty($check['ok']) && !empty($check['taken'])) {
                $verdict = $fqdn . ' is already registered.';
            } else {
                $verdict = $fqdn . ' looks free.';
            }
        } else {
            $verdict = $fqdn . ' is not in the local registry.';
        }
    }
}

$user  = current_user();
$examples = ['myblog', 'demo', 'api'];
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#07080a">
<title>freedns.my &middot; a name of your own</title>
<style>
:root{
  --bg:#07080a; --fg:#e8eaee; --muted:#9aa3af; --dim:#6b7280;
  --line:#232830; --card:#0e1116; --field:#0b0d11;
  --sky:#00b3f0; --mint:#00ca92; --amber:#ffc22d;
}
*{box-sizing:border-box}
html,body{margin:0;padding:0;background:var(--bg);color:var(--fg);
  font-family:Geist,Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;
  -webkit-font-smoothing:antialiased}
a{color:inherit;text-decoration:none}
.wrap{position:relative;min-height:100vh;overflow:hidden}

/* star field + horizon glow */
.stars{position:absolute;inset:0;pointer-events:none;
  background-image:
    radial-gradient(1px 1px at 12% 18%,rgba(255,255,255,.55) 50%,transparent 51%),
    radial-gradient(1px 1px at 28% 42%,rgba(255,255,255,.35) 50%,transparent 51%),
    radial-gradient(1.4px 1.4px at 44% 12%,rgba(255,255,255,.6) 50%,transparent 51%),
    radial-gradient(1px 1px at 61% 33%,rgba(255,255,255,.3) 50%,transparent 51%),
    radial-gradient(1.2px 1.2px at 74% 16%,rgba(255,255,255,.45) 50%,transparent 51%),
    radial-gradient(1px 1px at 86% 48%,rgba(255,255,255,.3) 50%,transparent 51%),
    radial-gradient(1px 1px at 8% 62%,rgba(255,255,255,.28) 50%,transparent 51%),
    radial-gradient(1.3px 1.3px at 36% 70%,rgba(255,255,255,.4) 50%,transparent 51%),
    radial-gradient(1px 1px at 55% 58%,rgba(255,255,255,.25) 50%,transparent 51%),
    radial-gradient(1px 1px at 92% 70%,rgba(255,255,255,.3) 50%,transparent 51%);
  background-repeat:repeat;background-size:1200px 700px;opacity:.9}
.glow{position:absolute;left:50%;bottom:-42vh;width:170vw;height:80vh;transform:translateX(-50%);
  pointer-events:none;border-radius:50%;
  background:radial-gradient(closest-side,rgba(0,202,146,.30),rgba(0,179,240,.18) 45%,transparent 72%);
  filter:blur(18px)}
.wisp{position:absolute;left:52%;top:38%;width:46vw;height:46vh;pointer-events:none;
  background:radial-gradient(closest-side,rgba(0,179,240,.16),transparent 70%);filter:blur(30px)}

/* nav */
.nav{position:relative;z-index:3;display:flex;align-items:center;gap:26px;
  padding:22px 40px;max-width:1560px;margin:0 auto}
.brand{display:flex;align-items:center;gap:10px;font-size:22px;font-weight:700;letter-spacing:-.02em}
.brand svg{display:block}
.navlinks{margin-left:auto;display:flex;align-items:center;gap:26px;font-size:15px;color:var(--muted)}
.navlinks a:hover{color:#fff}
.cta{background:#fff;color:#0a0b0d;border-radius:999px;padding:11px 22px;font-weight:600;font-size:15px}
.cta:hover{background:#e9edf2}

/* hero */
.hero{position:relative;z-index:2;max-width:1560px;margin:0 auto;padding:56px 40px 90px;
  display:grid;grid-template-columns:1.05fr .95fr;gap:48px;align-items:center;min-height:74vh}
.eyebrow{display:flex;align-items:center;gap:10px;color:var(--mint);font-size:14px;
  letter-spacing:.14em;font-weight:600}
.eyebrow i{width:9px;height:9px;border-radius:50%;background:var(--mint);display:inline-block}
h1{font-size:clamp(40px,5.4vw,80px);line-height:1.06;letter-spacing:-.03em;font-weight:800;margin:18px 0 22px}
h1 em{font-style:normal;color:var(--mint)}
.lede{font-size:19px;line-height:1.55;color:#c8ced8;max-width:34ch;margin:0}
.lede b{color:#fff;font-weight:600}

/* card */
.card{background:linear-gradient(180deg,#111419 0%,#0b0e13 100%);border:1px solid var(--line);
  border-radius:18px;padding:26px;box-shadow:0 30px 80px rgba(0,0,0,.55)}
.card h2{font-size:16px;font-weight:500;color:#c8ced8;margin:0 0 18px}
.sample{display:flex;align-items:center;gap:10px;font-size:26px;font-weight:700;letter-spacing:-.02em}
.sample .dot{width:26px;height:26px;border-radius:8px;background:rgba(0,202,146,.12);
  border:1px solid rgba(0,202,146,.35);display:grid;place-items:center;font-size:14px;color:var(--mint)}
.sample .arr{margin-left:auto;color:var(--muted);font-size:18px}
.sample-note{color:var(--dim);font-size:13px;margin:6px 0 0 36px}
.divider{height:1px;background:var(--line);margin:20px 0}
.label{color:var(--muted);font-size:13.5px;margin-bottom:10px}
.row{display:flex;border:1px solid var(--line);border-radius:12px;overflow:hidden;background:var(--field)}
.row input{flex:1;background:transparent;border:0;outline:none;color:#fff;font-size:17px;padding:16px 18px}
.row input::placeholder{color:#5b6472}
.row select{background:transparent;border:0;border-left:1px solid var(--line);color:#e8eaee;
  font-size:16px;padding:0 16px;outline:none;cursor:pointer}
.row select option{background:#0e1116;color:#e8eaee}
.go{width:100%;margin-top:14px;background:#fff;color:#0a0b0d;border:0;border-radius:12px;
  padding:17px;font-size:17px;font-weight:650;cursor:pointer;transition:background .15s}
.go:hover{background:#e9edf2}
.verdict{margin:14px 0 0;padding:11px 14px;border-radius:10px;font-size:14.5px;
  background:rgba(0,202,146,.08);border:1px solid rgba(0,202,146,.30);color:#9df0d4}
.verdict.bad{background:rgba(255,111,112,.08);border-color:rgba(255,111,112,.32);color:#ffb3b4}
.try{margin-top:18px;color:var(--dim);font-size:13.5px;display:flex;gap:16px;flex-wrap:wrap}
.try a{color:#9aa3af}
.try a:hover{color:#fff}

.pause{position:fixed;right:26px;top:96px;z-index:5;display:flex;align-items:center;gap:8px;
  border:1px solid var(--line);border-radius:999px;padding:9px 16px;color:var(--muted);
  font-size:13.5px;background:rgba(10,12,16,.72);backdrop-filter:blur(8px);cursor:pointer}
.pause:hover{color:#fff}

.foot{position:relative;z-index:2;max-width:1560px;margin:0 auto;padding:0 40px 46px;
  color:var(--dim);font-size:13.5px;display:flex;gap:22px;flex-wrap:wrap}
.foot a{color:#9aa3af}.foot a:hover{color:#fff}

@media (max-width:980px){
  .hero{grid-template-columns:1fr;padding:34px 20px 60px;min-height:0}
  .nav{padding:18px 20px;gap:14px;flex-wrap:wrap}
  .navlinks{order:3;width:100%;justify-content:flex-start;font-size:14px;gap:16px}
  .pause{display:none}
  .foot{padding:0 20px 34px}
}
</style>
</head>
<body>
<div class="wrap">
  <div class="stars" id="stars"></div>
  <div class="wisp"></div>
  <div class="glow"></div>

  <button class="pause" id="pause" type="button">&#10074;&#10074; Freeze motion</button>

  <nav class="nav">
    <a class="brand" href="/">
      <svg width="26" height="26" viewBox="0 0 24 24" fill="none" aria-hidden="true">
        <path d="M4 20V9l8-5 8 5v11" stroke="#00ca92" stroke-width="2" stroke-linecap="round"/>
        <path d="M9 20v-6h6v6" stroke="#e8eaee" stroke-width="2" stroke-linecap="round"/>
      </svg>
      freedns
    </a>
    <div class="navlinks">
      <a href="/doc.php">Docs</a>
      <a href="/status.php">Status</a>
      <a href="/blog/">News</a>
      <a href="/domains.php">Names</a>
      <a href="https://github.com/freedns-my/freedns" rel="noopener">GitHub</a>
      <a href="/?lang=zh">中文</a>
      <?php if ($user === null): ?>
        <a class="cta" href="/euorg/login.php">Get started</a>
      <?php else: ?>
        <a class="cta" href="/account/index.php">Console</a>
      <?php endif; ?>
    </div>
  </nav>

  <main class="hero">
    <section>
      <div class="eyebrow"><i></i> FREEDNS &middot; YOUR OWN NAME</div>
      <h1>A name of<br><em>your own</em>, for<br>whatever you build.</h1>
      <p class="lede">
        Free subdomains for side projects, demos and open-source work. Point one at any host and it is
        answering in minutes &mdash; <b>no card, no fees, no queue.</b>
      </p>
    </section>

    <section class="card">
      <h2>Leave a place for the next idea</h2>

      <div class="sample">
        <span class="dot">&#9723;</span>
        <span><?= htmlspecialchars($examples[0] . '.' . $zone, ENT_QUOTES, 'UTF-8') ?></span>
        <span class="arr">&#8599;</span>
      </div>
      <p class="sample-note">Sample name &middot; try yours below</p>

      <div class="divider"></div>

      <form method="post" action="<?= htmlspecialchars((string)($_SERVER['REQUEST_URI'] ?? '/?ui=yunamo'), ENT_QUOTES, 'UTF-8') ?>">
        <div class="label">Check availability</div>
        <div class="row">
          <input type="text" name="q" maxlength="63" placeholder="yourname"
                 value="<?= htmlspecialchars($typed, ENT_QUOTES, 'UTF-8') ?>" autocomplete="off" spellcheck="false">
          <select name="zone">
            <?php foreach ($zones as $z): ?>
              <option value="<?= htmlspecialchars((string)$z['name'], ENT_QUOTES, 'UTF-8') ?>"
                <?= (string)$z['name'] === $zone ? 'selected' : '' ?>>.<?= htmlspecialchars((string)$z['name'], ENT_QUOTES, 'UTF-8') ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <button class="go" type="submit">Check availability &rarr;</button>
      </form>

      <?php if ($verdict !== ''): ?>
        <p class="verdict<?= str_contains($verdict, 'is taken') || str_contains($verdict, 'already') ? ' bad' : '' ?>">
          <?= htmlspecialchars($verdict, ENT_QUOTES, 'UTF-8') ?>
          <?php if (str_contains($verdict, 'looks free')): ?>
            &mdash; <a href="/account/new-domain.php" style="color:#9df0d4;text-decoration:underline">register it</a>
          <?php endif; ?>
        </p>
      <?php endif; ?>

      <p class="try">
        try:
        <?php foreach ($examples as $e): ?>
          <a href="/?ui=<?= urlencode((string)($_GET['ui'] ?? 'yunamo')) ?>&q=<?= urlencode($e) ?>&zone=<?= urlencode($zone) ?>"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?> &#8599;</a>
        <?php endforeach; ?>
      </p>
    </section>
  </main>

  <div class="foot">
    <span>freedns.my &mdash; free domain names</span>
    <a href="/legal.php">Rules</a>
    <a href="/abuse.php">Report abuse</a>
    <a href="/euorg/index.php">Plain interface</a>
    <a href="/account/login.php">Sign in</a>
  </div>
</div>

<script>
(function () {
  var stars = document.getElementById('stars');
  var pause = document.getElementById('pause');
  var moving = true;
  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) { moving = false; }
  var t = 0;
  function frame() {
    if (moving) { t += 0.06; stars.style.transform = 'translateY(' + (Math.sin(t / 60) * 6) + 'px)'; }
    requestAnimationFrame(frame);
  }
  requestAnimationFrame(frame);
  if (pause) {
    pause.addEventListener('click', function () {
      moving = !moving;
      pause.textContent = moving ? '\u275A\u275A Freeze motion' : '\u25B6 Resume motion';
    });
  }
})();
</script>
</body>
</html>
