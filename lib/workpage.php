<?php
// Public work pages: /<type>/<id>-<slug> (Arabic) and /en/<type>/<id>-<slug> (English), built on
// the server so search engines can read them. Only works someone has rated have a page; manual
// entries don't (their titles are typed by visitors). Called from index.php; never served
// directly (Caddyfile blocks /lib). See Docs/platform_plan.md, step 3.
//
// The number is the work's identity (works.id). /anime/1234, an old or wrong slug, or the wrong
// type all redirect (301) to the one canonical address, so a renamed title never breaks a link.
//
// Caching: each built page is kept in the temp dir for WORK_PAGE_TTL seconds and the CDN may keep
// it as long. If the database is down, the last built copy is served however old it is, so a
// database hiccup doesn't take the pages down; with no copy at all the visitor gets a 503.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/works.php';
require_once __DIR__ . '/guide.php';
require_once __DIR__ . '/community.php';

const WORK_PAGE_TYPES = ['anime', 'manga', 'movie', 'tv', 'game', 'book'];
const WORK_PAGE_TTL = 60;
// Off until the page design is agreed: pages answer, but tell search engines not to index them
// and aren't listed anywhere (no sitemap, no links from the site).
const WORK_PAGES_INDEXABLE = false;
const SITE_URL = 'https://muhafid.com';

/** HTML-escape any text that came from the database or a visitor. Use it for ALL stored text. */
function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/** The readable part of the address: Latin letters and digits only ("" for an Arabic-only title). */
function workSlug($title)
{
    $s = preg_replace('/[^a-z0-9]+/', '-', normTitle($title));
    $s = trim(preg_replace('/-+/', '-', $s), '-');
    if (strlen($s) > 80) $s = rtrim(substr($s, 0, strrpos(substr($s, 0, 81), '-') ?: 80), '-');
    return $s;
}

/** The canonical path of a work's page, e.g. /anime/1234-frieren-beyond-journeys-end. */
function workPath($type, $id, $title, $en = false)
{
    $slug = workSlug($title);
    return ($en ? '/en' : '') . "/$type/" . (int)$id . ($slug !== '' ? "-$slug" : '');
}

/**
 * Answer a work-page request. $path is the request path without the leading slash
 * (e.g. "en/anime/1234-frieren"). Returns false when it isn't a work-page address
 * or there is no such page, so index.php sends its normal 404.
 */
function serveWorkPage($path)
{
    if (!preg_match('#^(en/)?([a-z]+)/(\d{1,10})(?:-[^/]*)?/?$#', $path, $m)) return false;   // any slug, or none: it redirects to the right one
    [, $en, $type, $id] = $m;
    $en = $en !== '';
    $id = (int)$id;
    if (!in_array($type, WORK_PAGE_TYPES, true) || $id < 1) return false;

    $cacheDir = sys_get_temp_dir() . '/cccc-work';
    $cacheFile = "$cacheDir/$id-" . ($en ? 'en' : 'ar') . '.json';
    $cached = null;
    if (is_file($cacheFile)) {
        $c = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($c) && isset($c['path'], $c['html'], $c['built'])) $cached = $c;
    }

    // After a failed connection, don't try again for 30 s: each try can wait up to 5 s, and
    // meanwhile every page can be answered from its cached copy at once.
    $downFlag = "$cacheDir/.db-down";
    if (!$cached || time() - $cached['built'] >= WORK_PAGE_TTL) {
        $pdo = null;
        if (!(is_file($downFlag) && time() - filemtime($downFlag) < 30)) {
            loadEnv(__DIR__ . '/../.env');   // local development; on the server the env is already set
            $pdo = getDB();
            if (!$pdo && (is_dir($cacheDir) || @mkdir($cacheDir, 0700, true))) @touch($downFlag);
        }
        if (!$pdo && $cached) header('X-Work-Page: stale');   // served from the last good copy
        if ($pdo) {
            try {
                $built = buildWorkPage($pdo, $id, $en);
            } catch (PDOException $e) {
                error_log('CCCC work page: ' . $e->getMessage());
                $built = null;   // database trouble: fall back to the cached copy below
            }
            if ($built === false) {
                @unlink($cacheFile);   // no page (any more): unrated, manual or removed
                return false;
            }
            if ($built !== null) {
                $cached = $built;
                if (is_dir($cacheDir) || @mkdir($cacheDir, 0700, true)) {
                    $tmp = "$cacheFile." . getmypid() . '.tmp';
                    if (@file_put_contents($tmp, json_encode($cached)) !== false) @rename($tmp, $cacheFile) || @unlink($tmp);
                }
            }
        }
        if (!$cached) {
            http_response_code(503);
            header('Retry-After: 60');
            header('Cache-Control: no-store');
            echo $en ? 'Temporarily unavailable. Please try again in a minute.' : 'الصفحة غير متاحة مؤقتًا. حاول بعد دقيقة.';
            return true;
        }
    }

    if ('/' . $path !== $cached['path']) {
        header('Location: ' . $cached['path'], true, 301);
        header('Cache-Control: public, max-age=3600');
        return true;
    }
    http_response_code(200);
    header('Cache-Control: public, max-age=' . WORK_PAGE_TTL);
    if (!WORK_PAGES_INDEXABLE) header('X-Robots-Tag: noindex');
    echo $cached['html'];
    return true;
}

/**
 * Build the page from the database: ['path' => canonical path, 'html' => …, 'built' => time],
 * or false when the work has no public page.
 */
function buildWorkPage(PDO $pdo, $id, $en)
{
    $s = $pdo->prepare("SELECT id, content_type, content_id, title, rater_count FROM works WHERE id = ?");
    $s->execute([$id]);
    $w = $s->fetch(PDO::FETCH_ASSOC);
    if (!$w || (int)$w['rater_count'] < 1 || !in_array($w['content_type'], WORK_PAGE_TYPES, true)) return false;
    $result = communityResult($pdo, $id, $w['content_type'] === 'game', GUIDE_VERSION);
    if ($result['total'] < 1) return false;
    return [
        'path'  => workPath($w['content_type'], $id, $w['title'], $en),
        'html'  => renderWorkPage($w, $result, $en),
        'built' => time(),
    ];
}

// ── Page text ────────────────────────────────────────────────────────────────

function wpText($en)
{
    return $en ? [
        'lang' => 'en', 'dir' => 'ltr', 'site' => 'Muhafid', 'other' => 'العربية',
        'types' => ['anime' => 'Anime', 'manga' => 'Manga', 'movie' => 'Movie', 'tv' => 'TV series', 'game' => 'Game', 'book' => 'Book'],
        'levels' => [0 => 'Not present', 1 => 'Core', 2 => 'Recurring', 3 => 'Passing'],
        'visitors' => "Visitors' rating", 'ratings' => 'Ratings: {n}',
        'content' => 'Content', 'exceptions' => 'Free of',
        'agree' => '{pct}% agree', 'disputed' => 'Disputed', 'or' => 'or',
        'more' => 'Needs more ratings: {n} of {min} so far.',
        'older' => 'Based on {n} ratings made under guide v{v}. The guide has changed since; this updates once enough new ratings come in.',
        'none_badges' => 'Not enough agreement on these yet.',
        'cta' => 'Rate it and make your card', 'guide' => 'What do the levels mean?',
        'source' => 'Work details: {src}', 'tmdb' => 'This product uses the TMDB API but is not endorsed or certified by TMDB.',
        'title_suffix' => '— content rating | Muhafid (CCCC)',
        'desc' => '{title}: what visitors found in it — blasphemy, sexual content, nudity, vices, magic and more. Rated on muhafid.com.',
        'home' => '/en', 'guide_url' => '/en/guide', 'back' => '← Back to the tool',
        'badge_names' => ['nomusic' => 'No music', 'noprofanity' => 'No profanity', 'noaffairs' => 'No dating/affairs'],
        'flag_names' => ['kufr' => 'Blasphemy', 'sex' => 'Sexual content', 'nudity' => 'Nudity', 'vices' => 'Vices',
            'magic' => 'Magic', 'lgbt' => 'LGBTQ+ themes', 'gore' => 'Disturbing', 'addiction' => 'Addictive design',
            'lootbox' => 'Gambling', 'p2w' => 'Pay-to-win'],
    ] : [
        'lang' => 'ar', 'dir' => 'rtl', 'site' => 'محافظ', 'other' => 'English',
        'types' => ['anime' => 'أنمي', 'manga' => 'مانجا', 'movie' => 'فيلم', 'tv' => 'مسلسل', 'game' => 'لعبة', 'book' => 'كتاب'],
        'levels' => [0 => 'غير موجود', 1 => 'أساسي', 2 => 'متكرر', 3 => 'عابر'],
        'visitors' => 'تقييم الزوار', 'ratings' => 'عدد التقييمات: {n}',
        'content' => 'المحتوى', 'exceptions' => 'خالٍ من',
        'agree' => 'اتفق {pct}%', 'disputed' => 'مختلف عليه', 'or' => 'أو',
        'more' => 'يحتاج إلى تقييمات أكثر: {n} من {min} حتى الآن.',
        'older' => 'مبني على {n} تقييمات وفق الدليل v{v}. تغيّر الدليل بعدها، وتتحدث النتيجة حين تكفي التقييمات الجديدة.',
        'none_badges' => 'لا اتفاق كافيًا عليها بعد.',
        'cta' => 'قيّمه واصنع بطاقتك', 'guide' => 'ماذا تعني المستويات؟',
        'source' => 'بيانات العمل من: {src}', 'tmdb' => 'يستخدم الموقع بيانات TMDB، دون أن يكون معتمدًا منها.',
        'title_suffix' => '— تصنيف المحتوى | محافظ (CCCC)',
        'desc' => '{title}: ما وجده الزوار فيه من كفريات وجنس وتعرٍّ ومفاسد وسحر وغيرها. مصنَّف على muhafid.com.',
        'home' => '/', 'guide_url' => '/guide', 'back' => '→ العودة إلى الأداة',
        'badge_names' => ['nomusic' => 'لا موسيقى', 'noprofanity' => 'لا ألفاظ نابية', 'noaffairs' => 'لا علاقات حب'],
        'flag_names' => ['kufr' => 'كفريات', 'sex' => 'جنس', 'nudity' => 'تعري', 'vices' => 'مفاسد', 'magic' => 'سحر',
            'lgbt' => 'شذوذ', 'gore' => 'صادم', 'addiction' => 'إدمانيات', 'lootbox' => 'قمار', 'p2w' => 'تبذير'],
    ];
}

/** Icon file stems (assets/icons/<stem><level>.png): the Arabic names; English files use the id. */
const WP_ICON_STEMS = ['kufr' => 'كفريات', 'sex' => 'جنس', 'nudity' => 'تعري', 'vices' => 'مفاسد', 'magic' => 'سحر',
    'lgbt' => 'شذوذ', 'gore' => 'صادم', 'addiction' => 'إدمانيّات', 'lootbox' => 'قمار', 'p2w' => 'تبذير',
    'nomusic' => 'موسيقى', 'noprofanity' => 'ألفاظ نابية', 'noaffairs' => 'علاقات حب'];

function wpIcon($id, $level, $en)
{
    // Level 0 / not decided: the plain white symbol (no label, so the Arabic file serves both sites)
    if ($level === null) return '/assets/icons/' . rawurlencode(WP_ICON_STEMS[$id] . '.png');
    if (isset(COMMUNITY_BADGES_SET[$id])) {
        return $en ? "/assets/icons/en/$id.png" : '/assets/icons/' . rawurlencode(WP_ICON_STEMS[$id] . '0.png');
    }
    return $en ? "/assets/icons/en/$id$level.png" : '/assets/icons/' . rawurlencode(WP_ICON_STEMS[$id] . $level . '.png');
}
const COMMUNITY_BADGES_SET = ['nomusic' => 1, 'noprofanity' => 1, 'noaffairs' => 1];

/** Where the work's details come from, with a link to it there: [name, url]. */
function wpSource($type, $cid)
{
    $src = workSourceName($type, $cid);
    $num = preg_replace('/^[a-z]+:/', '', $cid);
    switch ($src) {
        case 'anilist': return ['AniList', "https://anilist.co/$type/" . rawurlencode($num)];
        case 'kitsu': return ['Kitsu', "https://kitsu.app/$type/" . rawurlencode($num)];
        case 'mal': return ['MyAnimeList', "https://myanimelist.net/$type/" . rawurlencode($num)];
        case 'tmdb': return ['TMDB', "https://www.themoviedb.org/$type/" . rawurlencode($num)];
        case 'rawg': return ['RAWG', 'https://rawg.io/games/' . rawurlencode($cid)];
        case 'openlibrary': return ['Open Library', 'https://openlibrary.org' . (preg_match('#^/works/OL\d+W$#', $cid) ? $cid : '')];
    }
    return null;
}

function wpFill($s, array $vars)
{
    foreach ($vars as $k => $v) $s = str_replace('{' . $k . '}', (string)$v, $s);
    return $s;
}

/** A versioned URL for a local file (same scheme as index.php's ?v=). */
function wpAsset($path)
{
    $file = __DIR__ . '/..' . $path;
    return is_file($file) ? $path . '?v=' . substr(hash_file('sha256', $file), 0, 10) : $path;
}

// ── The page ─────────────────────────────────────────────────────────────────

function renderWorkPage(array $w, array $r, $en)
{
    $t = wpText($en);
    $type = $w['content_type'];
    $id = (int)$w['id'];
    $title = $w['title'];
    $arPath = workPath($type, $id, $title, false);
    $enPath = workPath($type, $id, $title, true);
    $self = $en ? $enPath : $arPath;
    $pageTitle = "$title {$t['title_suffix']}";
    $desc = wpFill($t['desc'], ['title' => $title]);
    $source = wpSource($type, $w['content_id']);

    ob_start();
?>
<!DOCTYPE html>
<html lang="<?= $t['lang'] ?>" dir="<?= $t['dir'] ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= h($pageTitle) ?></title>
    <meta name="description" content="<?= h($desc) ?>">
<?php if (!WORK_PAGES_INDEXABLE): ?>
    <meta name="robots" content="noindex">
<?php endif; ?>
    <link rel="canonical" href="<?= h(SITE_URL . $self) ?>">
    <link rel="alternate" hreflang="ar" href="<?= h(SITE_URL . $arPath) ?>">
    <link rel="alternate" hreflang="en" href="<?= h(SITE_URL . $enPath) ?>">
    <link rel="alternate" hreflang="x-default" href="<?= h(SITE_URL . $arPath) ?>">
    <meta name="theme-color" content="#0e1014">
    <meta property="og:site_name" content="<?= h($t['site']) ?>">
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?= h($pageTitle) ?>">
    <meta property="og:description" content="<?= h($desc) ?>">
    <meta property="og:url" content="<?= h(SITE_URL . $self) ?>">
    <meta property="og:image" content="<?= SITE_URL ?>/assets/og/muhafid-<?= $t['lang'] ?>.jpg">
    <meta name="twitter:card" content="summary_large_image">
    <link rel="icon" type="image/png" href="<?= wpAsset('/assets/favicon.png') ?>">
    <link rel="preload" href="/assets/fonts/Handjet-Bold.ttf" as="font" type="font/ttf" crossorigin>
    <link rel="preload" href="/assets/fonts/Handjet-Regular.ttf" as="font" type="font/ttf" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Silkscreen:wght@400;700&family=JetBrains+Mono:wght@400;500;700&family=<?= $en ? 'IBM+Plex+Sans' : 'IBM+Plex+Sans+Arabic' ?>:wght@400;500;600&display=fallback" rel="stylesheet">
    <link rel="stylesheet" href="<?= wpAsset('/style.v3.css') ?>">
<?php if ($en): ?>
    <link rel="stylesheet" href="<?= wpAsset('/ltr.css') ?>">
<?php endif; ?>
    <link rel="stylesheet" href="<?= wpAsset('/work.css') ?>">
</head>
<body class="wp-body">
    <div class="wp-shell">
        <header class="topbar">
            <div class="topbar-brand">
                <a href="<?= $t['home'] ?>" class="wp-logo"><img src="<?= wpAsset('/assets/LOGO.png') ?>" alt="CCCC" class="brand-logo"></a>
                <div class="brand-meta">
<?php if ($en): ?>
                    <div class="brand-en" lang="ar" dir="rtl">التصنيف المحافظ للمحتوى الإبداعي</div>
                    <div class="brand-ar">Conservative Classification of Creative Content</div>
<?php else: ?>
                    <div class="brand-en">CONSERVATIVE CLASSIFICATION OF CREATIVE CONTENT</div>
                    <div class="brand-ar">التصنيف المحافظ للمحتوى الإبداعي</div>
<?php endif; ?>
                </div>
            </div>
            <nav class="wp-nav">
                <a class="wp-lang" href="<?= h($en ? $arPath : $enPath) ?>" lang="<?= $en ? 'ar' : 'en' ?>" hreflang="<?= $en ? 'ar' : 'en' ?>"><?= $t['other'] ?></a>
                <a class="wp-back" href="<?= $t['home'] ?>"><?= $t['back'] ?></a>
            </nav>
        </header>

        <main class="wp">
            <p class="wp-type"><?= h($t['types'][$type]) ?></p>
            <h1 dir="auto"><?= h($title) ?></h1>
            <p class="wp-count"><span class="wp-who"><?= h($t['visitors']) ?></span> · <?= h(wpFill($t['ratings'], ['n' => $r['total']])) ?></p>

<?php if ($r['version'] === null): ?>
            <p class="wp-note"><?= h(wpFill($t['more'], ['n' => $r['total'], 'min' => COMMUNITY_MIN_VOTES])) ?></p>
<?php else: ?>
<?php if (!$r['current']): ?>
            <p class="wp-note"><?= h(wpFill($t['older'], ['n' => $r['votes'], 'v' => $r['version']])) ?></p>
<?php endif; ?>
            <section class="wp-sec">
                <h2><?= h($t['content']) ?></h2>
                <ul class="wp-flags">
<?php foreach ($r['flags'] as $f => $res): ?>
<?php   $lvl = $res['state'] === 'agreed' ? $res['level'] : null; ?>
                    <li class="wp-flag wp-<?= $res['state'] === 'agreed' ? 'l' . $res['level'] : 'disputed' ?>">
                        <img src="<?= h(wpIcon($f, $lvl ?: null, $en)) ?>" alt="" width="56" height="56" loading="lazy">
                        <span class="wp-flag-name"><?= h($t['flag_names'][$f]) ?></span>
<?php   if ($res['state'] === 'agreed'): ?>
                        <span class="wp-flag-level"><?= h($t['levels'][$res['level']]) ?></span>
                        <span class="wp-flag-pct"><?= h(wpFill($t['agree'], ['pct' => $res['pct']])) ?></span>
<?php   else: ?>
                        <span class="wp-flag-level"><?= h($t['disputed']) ?></span>
                        <span class="wp-flag-pct"><?= h($t['levels'][$res['top'][0]['level']]) ?> <?= $res['top'][0]['pct'] ?>% <?= h($t['or']) ?> <?= h($t['levels'][$res['top'][1]['level']]) ?> <?= $res['top'][1]['pct'] ?>%</span>
<?php   endif; ?>
                    </li>
<?php endforeach; ?>
                </ul>
            </section>
            <section class="wp-sec">
                <h2><?= h($t['exceptions']) ?></h2>
<?php $given = array_filter($r['badges'], fn($b) => $b['given']); ?>
<?php if ($given): ?>
                <ul class="wp-badges">
<?php   foreach ($given as $b => $res): ?>
                    <li class="wp-badge"><img src="<?= h(wpIcon($b, 0, $en)) ?>" alt="" width="56" height="56" loading="lazy"><span><?= h($t['badge_names'][$b]) ?></span><span class="wp-flag-pct"><?= h(wpFill($t['agree'], ['pct' => $res['pct']])) ?></span></li>
<?php   endforeach; ?>
                </ul>
<?php else: ?>
                <p class="wp-muted"><?= h($t['none_badges']) ?></p>
<?php endif; ?>
            </section>
<?php endif; ?>

            <p class="wp-actions">
                <a class="wp-cta" href="<?= $t['home'] ?>"><?= h($t['cta']) ?></a>
                <a class="wp-guide" href="<?= $t['guide_url'] ?>"><?= h($t['guide']) ?></a>
            </p>
        </main>

        <footer class="wp-foot">
<?php if ($source): ?>
            <p><?= wpFill(h($t['source']), ['src' => '<a href="' . h($source[1]) . '" target="_blank" rel="noopener">' . h($source[0]) . '</a>']) ?></p>
<?php endif; ?>
<?php if ($source && $source[0] === 'TMDB'): ?>
            <p><?= h($t['tmdb']) ?></p>
<?php endif; ?>
        </footer>
    </div>
</body>
</html>
<?php
    return ob_get_clean();
}
