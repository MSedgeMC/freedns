<?php
declare(strict_types=1);

/**
 * freedns.my - the shared part of "other registries".
 *
 * Three readers live here, and every page that shows another platform goes through them:
 *
 *   1. partner_list()     the hand-written list in the back office (the old table format);
 *   2. partner_catalog()  that list merged into the built-in directory in inc/partners-data.php;
 *   3. partner_featured() the ordered row of cards the home page shows.
 *
 * The list itself is a setting, one partner per line:
 *
 *     category | name | url | one line about it | limits | free or paid
 *
 * Ratings are deliberately not stored on the platform; they live in partner_ratings, keyed by a hash of
 * the address. Renaming a platform in the back office therefore keeps its scores, and two platforms can
 * never accidentally share a row just because they have the same display name.
 */

require_once __DIR__ . '/partners-data.php';
require_once __DIR__ . '/partners-blurbs.php';

/** Categories, with the heading each one is shown under. */
function partner_categories(): array
{
    return [
        'free2ld' => ['Free second level domains', '免费二级域名'],
        'dns'     => ['DNS hosting', 'DNS 托管'],
        'ddns'    => ['Dynamic DNS', '动态 DNS'],
        'paid'    => ['Commercial registrars', '收费注册商'],
    ];
}

/**
 * Parse the stored line format.
 *
 * Kept separate from partner_list() so the back office can read the Chinese setting directly: asking
 * partner_list() for Chinese when partners_list_zh is empty would hand back the English list through the
 * normal language fallback, and the next save would copy English into the Chinese slot.
 *
 * @return array<string, array<int, array<string, string>>>
 */
function partner_list_parse(string $raw): array
{
    $out = [];
    foreach (array_keys(partner_categories()) as $key) {
        $out[$key] = [];
    }

    $raw = trim($raw);
    if ($raw === '') {
        return $out;
    }

    foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $parts = array_map('trim', explode('|', $line));
        if (count($parts) < 3) {
            continue;
        }
        $category = strtolower($parts[0]);
        if (!array_key_exists($category, $out)) {
            continue;
        }
        if (preg_match('#^https?://#i', $parts[2]) !== 1) {
            continue;
        }
        $out[$category][] = [
            'name'   => $parts[1],
            'url'    => $parts[2],
            'note'   => $parts[3] ?? '',
            'limits' => $parts[4] ?? '',
            'cost'   => strtolower($parts[5] ?? ''),
        ];
    }

    return $out;
}

/**
 * The list, parsed from the settings.
 *
 * Unknown categories are dropped rather than guessed at, a line with fewer than three fields is skipped, a line
 * starting with # is ignored, and a link that is not http(s) loses its entry - so a mistyped line can never turn
 * into something else on the page.
 *
 * @return array<string, array<int, array<string, string>>>
 */
function partner_list(): array
{
    return partner_list_parse((string)setting_lang('partners_list'));
}

/** How many entries the hand-written list holds altogether. */
function partner_count(): int
{
    $total = 0;
    foreach (partner_list() as $rows) {
        $total += count($rows);
    }

    return $total;
}

/**
 * The identity a rating hangs on.
 *
 * Scheme, "www.", a query string, a fragment and a trailing slash are all removed first: switching a
 * platform from http to https, or adding ?ref= to its address, must not orphan the scores it already
 * has. The path is kept, because two services can share a host and differ by path (open-domains.net and
 * a sub-page on it would otherwise collapse into one).
 */
function partner_key(string $url): string
{
    $url = strtolower(trim($url));
    $url = preg_replace('#^https?://#', '', $url) ?? $url;
    $url = preg_replace('~[?#].*$~', '', $url) ?? $url;
    $url = preg_replace('#/+#', '/', $url) ?? $url;
    $url = rtrim($url, '/');
    if (str_starts_with($url, 'www.')) {
        $url = substr($url, 4);
    }

    return sha1($url);
}

/** The host shown when a platform is known only by its address. */
function partner_host(string $url): string
{
    $host = strtolower(trim((string)(parse_url($url, PHP_URL_HOST) ?: '')));

    return $host !== '' ? $host : $url;
}

/** A card record with every field the readers below use. */
function partner_row(string $name, string $url, string $repo, bool $open, string $note = '',
                     string $limits = '', string $cost = 'free', string $source = 'directory'): array
{
    return [
        'key'    => partner_key($url),
        'name'   => $name !== '' ? $name : partner_host($url),
        'url'    => $url,
        'repo'   => $repo,
        'open'   => $open,
        'note'   => $note,
        'limits' => $limits,
        'cost'   => $cost,
        'source' => $source,
    ];
}

/**
 * The whole catalogue: the built-in directory, the back-office list, and any address that is only
 * mentioned in the featured setting. Everything is merged by partner_key().
 *
 * @return array<string, array<string, mixed>>
 */
function partner_catalog(): array
{
    static $cache = [];
    $lang = function_exists('lang') ? lang() : 'en';
    if (isset($cache[$lang])) {
        return $cache[$lang];
    }

    $out = [];

    foreach (partner_directory() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $url = trim((string)($row['url'] ?? ''));
        if (preg_match('#^https?://#i', $url) !== 1) {
            continue;
        }
        $host = strtolower((string)(parse_url($url, PHP_URL_HOST) ?: ''));
        if ($host === 'freedns.my' || str_ends_with($host, '.freedns.my')) {
            continue; // never recommend ourselves
        }
        $key = partner_key($url);
        if (isset($out[$key])) {
            continue;
        }
        $out[$key] = partner_row(
            trim((string)($row['name'] ?? '')),
            $url,
            trim((string)($row['repo'] ?? '')),
            !empty($row['open']),
            '',
            '',
            'free',
            'directory'
        );
    }

    foreach (partner_list() as $rows) {
        foreach ($rows as $row) {
            $url = trim((string)($row['url'] ?? ''));
            if (preg_match('#^https?://#i', $url) !== 1) {
                continue;
            }
            $key  = partner_key($url);
            $name = trim((string)($row['name'] ?? ''));
            $cost = strtolower(trim((string)($row['cost'] ?? 'free')));
            if (!in_array($cost, ['free', 'paid'], true)) {
                $cost = '';
            }
            if (isset($out[$key])) {
                // The operator's wording wins over the built-in facts, but the repository and the
                // open/closed flag stay: those are facts about the service, not editorial copy.
                $out[$key]['name']   = $name !== '' ? $name : $out[$key]['name'];
                $out[$key]['url']    = $url;
                $out[$key]['note']   = trim((string)($row['note'] ?? ''));
                $out[$key]['limits'] = trim((string)($row['limits'] ?? ''));
                $out[$key]['cost']   = $cost;
                $out[$key]['source'] = 'custom';
                continue;
            }
            $out[$key] = partner_row(
                $name,
                $url,
                '',
                true,
                trim((string)($row['note'] ?? '')),
                trim((string)($row['limits'] ?? '')),
                $cost,
                'custom'
            );
        }
    }

    // An editor may feature an address that is not in either list yet. It still needs a card (and a
    // rating target), so build a neutral one from the host name.
    foreach (partner_featured_urls() as $url) {
        $key = partner_key($url);
        if (!isset($out[$key])) {
            $out[$key] = partner_row('', $url, '', true, '', '', 'free', 'featured');
        }
    }

    $cache[$lang] = $out;

    return $out;
}

/** One catalogue entry by its stable key. */
function partner_by_key(string $key): ?array
{
    $key = strtolower(trim($key));

    return partner_catalog()[$key] ?? null;
}

/**
 * Is the ratings table installed?
 *
 * A missing table would otherwise reach db_schema_trouble(), which prints an upgrade page and exits in
 * the middle of the home page. Asking once per request keeps the directory readable on an installation
 * that has not imported upgrade-partner-ratings.sql yet; the stars simply show no score until it is.
 */
function partner_ratings_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }

    try {
        $ready = db_one("SHOW TABLES LIKE 'partner_ratings'") !== null;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/** The card's one-line description, in the reader's language when one was written. */
function partner_blurb(array $partner, bool $zh): string
{
    if (($partner['source'] ?? '') === 'custom' && trim((string)($partner['note'] ?? '')) !== '') {
        return (string)$partner['note'];
    }

    static $byKey = null;
    if ($byKey === null) {
        $byKey = [];
        foreach (partner_blurbs() as $url => $copy) {
            $byKey[partner_key((string)$url)] = $copy;
        }
    }
    $copy = $byKey[(string)($partner['key'] ?? '')] ?? null;
    if (is_array($copy)) {
        $text = (string)($copy[$zh ? 'zh' : 'en'] ?? $copy['en'] ?? '');
        if ($text !== '') {
            return $text;
        }
    }

    if (trim((string)($partner['repo'] ?? '')) !== '') {
        return $zh ? '通过 GitHub 注册的免费子域名。' : 'A free subdomain, registered through GitHub.';
    }

    return $zh ? '免费子域名服务。' : 'A free subdomain service.';
}

/** A repository link, or '' when the entry has none. */
function partner_repo_url(string $repo): string
{
    $repo = trim($repo);
    if ($repo === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $repo) === 1) {
        return $repo;
    }

    return 'https://github.com/' . ltrim($repo, '/');
}

/** The letter shown when a platform has no usable icon. */
function partner_initial(array $partner): string
{
    $name = trim((string)($partner['name'] ?? ''));
    if ($name === '') {
        return '?';
    }
    $initial = function_exists('mb_substr') ? mb_substr($name, 0, 1, 'UTF-8') : substr($name, 0, 1);

    return function_exists('mb_strtoupper') ? mb_strtoupper($initial, 'UTF-8') : strtoupper($initial);
}

/** A stable hue for the letter tile, so a platform keeps its colour between pages. */
function partner_hue(array $partner): int
{
    $key = (string)($partner['key'] ?? '');

    return (int)(hexdec(substr($key, 0, 6)) % 360);
}

/**
 * The locally stored icon, or '' when the platform had no fetchable icon.
 *
 * The files live in assets/partner-icons/<key>.png. They were fetched once from the platform's own site
 * (or its web manifest / logo) and are served from this domain: no third-party request is made when a
 * visitor opens a card, no referrer leaks to the platform, and a platform that blocks hotlinking cannot
 * break the page. The ?v= stamp is the file's mtime, so a refreshed icon is picked up while the file is
 * still cacheable for the usual 30 days.
 */
function partner_icon_url(array $partner): string
{
    $key = strtolower((string)($partner['key'] ?? ''));
    if (preg_match('/^[a-f0-9]{40}$/', $key) !== 1) {
        return '';
    }
    $root = defined('FD_ROOT') ? FD_ROOT : dirname(__DIR__);
    $path = $root . '/assets/partner-icons/' . $key . '.png';
    if (!is_file($path)) {
        return '';
    }

    return app_base_url() . '/assets/partner-icons/' . $key . '.png?v='
        . (int)filemtime($path) . '-' . (int)filesize($path);
}

/**
 * The addresses the home page wants, in order.
 *
 * An absent setting means "use the default eight"; an empty setting means "show none", which is how an
 * operator can switch the whole section off without editing code. Lines starting with # are comments so
 * the box can carry a note to the next person.
 *
 * @return array<int, string>
 */
function partner_featured_urls(): array
{
    $all = settings_all();
    if (!array_key_exists('partners_featured', $all)) {
        return partner_default_featured();
    }

    $raw = trim((string)$all['partners_featured']);
    if ($raw === '') {
        return [];
    }

    $out = [];
    foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (preg_match('#^https?://#i', $line) !== 1) {
            continue;
        }
        $key = partner_key($line);
        if (isset($out[$key])) {
            continue;
        }
        $out[$key] = $line;
        if (count($out) >= 8) {
            break;
        }
    }

    return array_values($out);
}

/**
 * The featured rows, ready for the card renderer.
 *
 * @return array<int, array<string, mixed>>
 */
function partner_featured(): array
{
    $out = [];
    foreach (partner_featured_urls() as $url) {
        $partner = partner_by_key(partner_key($url));
        if ($partner !== null) {
            $out[] = $partner;
        }
    }

    return $out;
}

/**
 * Rating totals, one row per platform: ['count' => int, 'avg' => float].
 *
 * The page asks once and renders every card from the result, so a directory with a hundred cards still
 * costs one query.
 *
 * @return array<string, array{count:int, avg:float}>
 */
function partner_rating_stats(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $cache = [];
    if (!partner_ratings_ready()) {
        return $cache;
    }
    try {
        $rows = db_all('SELECT partner_key, COUNT(*) AS n, AVG(stars) AS avg
                        FROM partner_ratings GROUP BY partner_key');
        foreach ($rows as $row) {
            $cache[(string)$row['partner_key']] = [
                'count' => (int)$row['n'],
                'avg'   => (float)$row['avg'],
            ];
        }
    } catch (Throwable $e) {
        // A missing table is handled with an explanatory page by db_schema_trouble(); anything else
        // (a dead database, a timeout) should not take the directory down.
        $cache = [];
    }

    return $cache;
}

/**
 * What one signed-in visitor gave each platform.
 *
 * @return array<string, int>
 */
function partner_rating_mine(?int $userId): array
{
    if ($userId === null || $userId <= 0 || !partner_ratings_ready()) {
        return [];
    }

    $out = [];
    try {
        foreach (db_all('SELECT partner_key, stars FROM partner_ratings WHERE user_id = ?', [$userId]) as $row) {
            $out[(string)$row['partner_key']] = (int)$row['stars'];
        }
    } catch (Throwable $e) {
        $out = [];
    }

    return $out;
}

/**
 * Stores (or changes) one rating and returns the fresh totals for that platform.
 *
 * @return array{count:int, avg:float, stars:int}
 */
function partner_rating_save(int $userId, string $key, int $stars): array
{
    if ($stars < 1 || $stars > 5) {
        throw new InvalidArgumentException('A rating is between 1 and 5 stars.');
    }
    if (!partner_ratings_ready()) {
        throw new RuntimeException('The partner_ratings table is not installed yet.');
    }
    $partner = partner_by_key($key);
    if ($partner === null) {
        throw new InvalidArgumentException('Unknown platform.');
    }

    db_query(
        'INSERT INTO partner_ratings (partner_key, partner_url, user_id, stars)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE stars = VALUES(stars), partner_url = VALUES(partner_url), updated_at = NOW()',
        [$partner['key'], (string)$partner['url'], $userId, $stars]
    );

    $row = db_one('SELECT COUNT(*) AS n, AVG(stars) AS avg FROM partner_ratings WHERE partner_key = ?',
        [$partner['key']]);

    return [
        'count' => (int)($row['n'] ?? 0),
        'avg'   => (float)($row['avg'] ?? 0),
        'stars' => $stars,
    ];
}

/** Five filled/empty stars for an average; no half-star glyph is needed because the score is shown too. */
function partner_stars_text(float $avg): string
{
    $full = max(0, min(5, (int)round($avg)));

    return str_repeat('★', $full) . str_repeat('☆', 5 - $full);
}

/**
 * The rating block inside a card.
 *
 * Signed-in visitors get five buttons: the script upgrades them, and the "page" link is the no-JavaScript
 * path to the same action. Signed-out visitors get a sign-in link that comes back here afterwards.
 */
function partner_rating_html(array $partner, array $stats, array $mine, bool $canRate, bool $zh): string
{
    $key   = (string)($partner['key'] ?? '');
    $row   = $stats[$key] ?? [];
    $avg   = (float)($row['avg'] ?? 0);
    $count = (int)($row['count'] ?? 0);
    $my    = (int)($mine[$key] ?? 0);
    $score = number_format($avg, 1, '.', '');

    $aria = $count > 0
        ? ($zh ? sprintf('平均 %.1f 分，共 %d 人评分', $avg, $count)
              : sprintf('Average %.1f out of 5 from %d ratings', $avg, $count))
        : ($zh ? '暂无评分' : 'No ratings yet');

    $rateUrl = url('rate-partner.php?key=' . rawurlencode($key));

    $html  = '<div class="partner-rate" data-key="' . h($key) . '"'
        . ' data-avg="' . h($score) . '" data-count="' . $count . '" data-user="' . $my . '"'
        . ' data-can-rate="' . ($canRate ? '1' : '0') . '">';
    $html .= '<div class="partner-rate-summary" aria-label="' . h($aria) . '">';
    $html .= '<span class="partner-rate-stars" aria-hidden="true">'
        . ($count > 0 ? partner_stars_text($avg) : '☆☆☆☆☆') . '</span>';
    if ($count > 0) {
        $html .= '<span class="partner-rate-score"><b>' . h($score) . '</b>'
            . '<span class="partner-rate-count">(' . $count . ')</span></span>';
    } else {
        $html .= '<span class="partner-rate-empty">' . h($zh ? '暂无评分' : 'No ratings yet') . '</span>';
    }
    $html .= '</div>';

    if ($canRate) {
        $html .= '<div class="partner-rate-input">'
            . '<span class="partner-rate-label">' . h($zh ? '评分' : 'Rate') . '</span>'
            . '<span class="partner-rate-buttons" role="group" aria-label="'
            . h($zh ? '给这个平台打 1 到 5 星' : 'Rate this platform from 1 to 5 stars') . '">';
        for ($i = 1; $i <= 5; $i++) {
            $html .= '<button type="button" class="partner-rate-star' . ($my >= $i ? ' is-on' : '') . '"'
                . ' data-stars="' . $i . '" aria-label="' . $i . ' / 5"'
                . ' title="' . h($zh ? $i . ' 星' : $i . ' star' . ($i === 1 ? '' : 's')) . '">★</button>';
        }
        $html .= '</span>'
            . '<a class="partner-rate-page" href="' . h($rateUrl) . '">' . h($zh ? '单独评分页' : 'rating page') . '</a>'
            . '<span class="partner-rate-note" aria-live="polite"></span>'
            . '</div>';
    } else {
        $html .= '<a class="partner-rate-signin" href="' . h($rateUrl) . '">'
            . h($zh ? '登录后评分' : 'Sign in to rate') . '</a>';
    }

    return $html . '</div>';
}

/**
 * The JSON configuration and the small script that turns the five buttons into an AJAX rating.
 *
 * Only printed for a signed-in visitor: without a session there are no buttons to upgrade, and the page
 * must not start a session (or set a cookie) just to show a score.
 */
function partner_rating_assets(bool $canRate, bool $zh): string
{
    if (!$canRate) {
        return '';
    }
    /*
     * The cards are built after page_header() has printed the document, so headers_sent() is true here.
     * That is fine for csrf_token(): $canRate means current_user() already opened the session, and the
     * token only has to be read, not accompanied by a new cookie. If no session is active (a caller that
     * resolved the user some other way), skip the script rather than hand the browser a token that the
     * server cannot remember; the "rating page" link next to the stars still works.
     */
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return '';
    }

    $cfg = [
        'endpoint' => app_base_url() . '/ajax/rate-partner.php',
        'ratePage' => url('rate-partner.php'),
        'csrf'     => csrf_token(),
        'lang'     => $zh ? 'zh' : 'en',
        'i18n'     => [
            'saving' => $zh ? '保存中…' : 'Saving…',
            'saved'  => $zh ? '已保存' : 'Saved',
            'error'  => $zh ? '保存失败，请重试。' : 'Could not save that. Try again.',
            'auth'   => $zh ? '登录状态已失效，请重新登录。' : 'Your session expired; please sign in again.',
        ],
    ];
    $json = json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    if ($json === false) {
        return '';
    }

    $path = (defined('FD_ROOT') ? FD_ROOT : dirname(__DIR__)) . '/assets/partner-ratings.js';
    $url  = app_base_url() . '/assets/partner-ratings.js'
        . (is_file($path) ? '?v=' . (int)filemtime($path) : '');

    return '<script type="application/json" id="partner-rating-config">' . $json . '</script>' . "\n"
        . '<script src="' . h($url) . '" defer></script>' . "\n";
}
