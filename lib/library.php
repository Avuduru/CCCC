<?php
// The library (/library) and "My filter" (/my-filter), Arabic and /en. Built on the server from the
// rated works; nothing here is per visitor: what suits whom is worked out in the browser
// (js/fit.js, from the visitor's filter kept on their device).
//
//   /library               shelves: most rated, rated recently; a search box. A switch adds a shelf
//                          per type ("By type"), kept on the device (js/library.js, js/theme.js)
//   /library?q=…           search in the rated works (title)
//   /library/top           all works by number of ratings
//   /library/<type>        one type, by number of ratings (?page=N)
//   /my-filter             pick what you avoid (js/myfilter.js saves it on the device)
//
// noindex like the work pages until they're opened to search engines (WORK_PAGES_INDEXABLE).
// Called from index.php; never served directly (Caddyfile blocks /lib).

require_once __DIR__ . '/workpage.php';

const LIB_PER_PAGE = 48;
const LIB_SHELF = 12;
const LIB_WARM = 3;   // works whose details (cover) are fetched after a page is sent, at most once a minute

function libText($en)
{
    return $en ? [
        'title' => 'Library', 'lead' => "Works visitors have rated: what's in them, before you watch, read or play.",
        'search_ph' => 'Search rated works…', 'search_btn' => 'Search', 'all' => 'All', 'types_label' => 'Type',
        'types' => ['anime' => 'Anime', 'movie' => 'Movies', 'tv' => 'TV', 'game' => 'Games', 'manga' => 'Manga', 'book' => 'Books'],
        'top' => 'Most rated', 'popular' => 'Well-known works', 'view_label' => 'Shelves', 'view_short' => 'Compact', 'view_type' => 'By type',
        'recent' => 'Rated recently', 'see_all' => 'See all',
        'ratings' => ['1 rating', '{n} ratings'], 'few' => 'Needs more ratings', 'ai' => 'AI rating',
        'results' => 'Results for “{q}”', 'no_results' => 'No rated work matches “{q}”.',
        'first' => 'Not here? Be the first to rate it', 'first_lead' => 'Search “{q}” in the sources, as:',
        'empty' => 'Nothing here yet.', 'page' => 'Page {p} of {n}', 'prev' => 'Previous', 'next' => 'Next',
        'desc' => 'Anime, films, series, games, manga and books rated by visitors for what they contain.',
        'suffix' => '| Muhafid (CCCC)',
        'f_title' => 'What do you avoid?', 'f_lead' => 'Pick what you don’t want, and every work will tell you: suits you, or not.',
        'f_games' => 'In games only', 'f_when' => 'When do we say it doesn’t suit you?',
        'f_loose' => 'If it’s core or recurring', 'f_strict' => 'Even if it’s only passing',
        'f_note' => 'Saved on this device only, no account. Change it any time from “My filter”.',
        'f_noscript' => 'This page needs JavaScript to save your filter on this device.',
        'f_desc' => 'Pick the content you avoid; every rated work then says whether it suits you.',
    ] : [
        'title' => 'المكتبة', 'lead' => 'أعمال صنّفها الزوار: ماذا تحتوي، قبل أن تشاهد أو تقرأ أو تلعب.',
        'search_ph' => 'ابحث في الأعمال المصنّفة…', 'search_btn' => 'بحث', 'all' => 'الكل', 'types_label' => 'النوع',
        'types' => ['anime' => 'أنمي', 'movie' => 'أفلام', 'tv' => 'مسلسلات', 'game' => 'ألعاب', 'manga' => 'مانجا', 'book' => 'كتب'],
        'top' => 'الأكثر تصنيفًا', 'popular' => 'أعمال مشهورة', 'view_label' => 'طريقة العرض', 'view_short' => 'مختصر', 'view_type' => 'حسب النوع',
        'recent' => 'قُيّم حديثًا', 'see_all' => 'عرض الكل',
        'ratings' => ['تصنيف واحد', 'تصنيفان', '{n} تصنيفات', '{n} تصنيفًا'], 'few' => 'يحتاج تصنيفات أكثر', 'ai' => 'تقدير آلي',
        'results' => 'نتائج «{q}»', 'no_results' => 'لا يوجد عمل مصنّف باسم «{q}».',
        'first' => 'لم تجده؟ كن أول من يصنّفه', 'first_lead' => 'ابحث عن «{q}» في المصادر، على أنه:',
        'empty' => 'لا شيء هنا بعد.', 'page' => 'صفحة {p} من {n}', 'prev' => 'السابق', 'next' => 'التالي',
        'desc' => 'أنمي وأفلام ومسلسلات وألعاب ومانجا وكتب، صنّفها الزوار بحسب ما تحتويه.',
        'suffix' => '| محافظ (CCCC)',
        'f_title' => 'ما الذي تتجنبه؟', 'f_lead' => 'اختر ما لا تريده، وسنقول لك في كل عمل: يناسبك أو لا يناسبك.',
        'f_games' => 'في الألعاب فقط', 'f_when' => 'متى نقول «لا يناسبك»؟',
        'f_loose' => 'إن كان أساسيًا أو متكررًا', 'f_strict' => 'حتى لو ظهر عابرًا',
        'f_note' => 'يُحفظ على جهازك فقط، بلا حساب. تغيّره متى شئت من «فلتري».',
        'f_noscript' => 'تحتاج هذه الصفحة إلى JavaScript لتحفظ فلترك على جهازك.',
        'f_desc' => 'اختر المحتوى الذي تتجنبه، فيقول لك كل عمل مصنّف إن كان يناسبك.',
    ];
}

/** "5 تصنيفات" / "5 ratings". */
function libRatings($n, array $L)
{
    $w = $L['ratings'];
    if (count($w) === 2) return $n === 1 ? $w[0] : str_replace('{n}', $n, $w[1]);
    if ($n === 1) return $w[0];
    if ($n === 2) return $w[1];
    $m = $n % 100;
    return str_replace('{n}', $n, $m >= 3 && $m <= 10 ? $w[2] : $w[3]);
}

/**
 * Answer /library… and /my-filter (with or without en/). Returns false when the path isn't one of
 * them, so index.php sends its 404.
 */
function serveLibrary($path)
{
    if (preg_match('#^(en/)?my-filter/?$#', $path, $m)) {
        if (str_ends_with($path, '/')) return libRedirect('/' . rtrim($path, '/'));
        header('Cache-Control: public, max-age=300');
        if (!WORK_PAGES_INDEXABLE) header('X-Robots-Tag: noindex');
        echo renderFilterPage(($m[1] ?? '') === 'en/');   // an unmatched group may be missing from $m
        return true;
    }
    if (!preg_match('#^(en/)?library(?:/([a-z]+))?(/?)$#', $path, $m)) return false;
    $en = ($m[1] ?? '') === 'en/';
    $view = $m[2] ?? '';
    if ($view === 'clean') {   // the "all clear" list was removed (12-06): a vote count can't promise that; 302, it may come back
        header('Location: ' . ($en ? '/en' : '') . '/library', true, 302);
        header('Cache-Control: no-store');
        return true;
    }
    if ($view !== '' && $view !== 'top' && !in_array($view, WORK_PAGE_TYPES, true)) return false;
    if (($m[3] ?? '') === '/') {
        $qs = $_SERVER['QUERY_STRING'] ?? '';
        return libRedirect('/' . rtrim($path, '/') . ($qs !== '' ? '?' . $qs : ''));
    }

    // The search text: a plain string (not q[]=…), valid UTF-8, without direction-control characters,
    // trimmed (no-break spaces too), at most 80 characters
    $q = $_GET['q'] ?? '';
    $q = is_string($q) && mb_check_encoding($q, 'UTF-8') ? $q : '';
    $q = preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\p{Cc}]/u', '', $q);
    $q = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', mb_substr($q, 0, 80));
    $page = max(1, min(1000, is_string($_GET['page'] ?? null) ? (int)$_GET['page'] : 1));
    $focus = !empty($_GET['search']);
    if ($q !== '' && $view !== '') return libRedirect(($en ? '/en' : '') . '/library?q=' . rawurlencode($q));

    // Built pages are kept for a minute (searches aren't); if the database is down the last copy is
    // served, like the work pages.
    $cacheDir = sys_get_temp_dir() . '/cccc-work';
    $key = $q === '' ? "$cacheDir/lib-" . ($view ?: 'home') . "-$page-" . ($en ? 'en' : 'ar') . ($focus ? '-f' : '') . '.html' : null;
    $html = null;
    $fresh = false;
    if ($key && is_file($key) && time() - filemtime($key) < WORK_PAGE_TTL) $html = @file_get_contents($key) ?: null;

    $pdo = null;
    if ($html === null) {
        $downFlag = "$cacheDir/.db-down";
        if (!(is_file($downFlag) && time() - filemtime($downFlag) < 30)) {
            loadEnv(__DIR__ . '/../.env');
            $pdo = getDB();
            if (!$pdo && (is_dir($cacheDir) || @mkdir($cacheDir, 0700, true))) @touch($downFlag);
        }
        $built = null;
        if ($pdo) {
            try {
                $built = buildLibrary($pdo, $view, $page, $q, $focus, $en);
            } catch (PDOException $e) {
                error_log('CCCC library: ' . $e->getMessage());
            }
        }
        if ($built !== null && $built['page'] !== $page) {   // past the last page
            $to = ($en ? '/en' : '') . '/library' . ($view !== '' ? "/$view" : '');
            $qs = array_filter(['q' => $q, 'page' => $built['page'] > 1 ? $built['page'] : null], fn($v) => $v !== null && $v !== '');
            header('Location: ' . $to . ($qs ? '?' . http_build_query($qs, '', '&', PHP_QUERY_RFC3986) : ''), true, 302);
            header('Cache-Control: no-store');
            return true;
        }
        if ($built !== null) {
            $html = $built['html'];
            $fresh = $built;
            if ($key && (is_dir($cacheDir) || @mkdir($cacheDir, 0700, true))) {
                $tmp = "$key." . getmypid() . '.tmp';
                if (@file_put_contents($tmp, $html) !== false) @rename($tmp, $key) || @unlink($tmp);
            }
        } elseif ($key && is_file($key)) {
            $html = @file_get_contents($key) ?: null;
            header('X-Work-Page: stale');
        }
    }
    if ($html === null) {
        http_response_code(503);
        header('Retry-After: 60');
        header('Cache-Control: no-store');
        echo $en ? 'Temporarily unavailable. Please try again in a minute.' : 'الصفحة غير متاحة مؤقتًا. حاول بعد دقيقة.';
        return true;
    }
    http_response_code(200);
    header('Cache-Control: public, max-age=' . WORK_PAGE_TTL);
    if (!WORK_PAGES_INDEXABLE) header('X-Robots-Tag: noindex');
    echo $html;

    if ($fresh && $pdo) libWarmDetails($pdo, $fresh['missing']);
    return true;
}

function libRedirect($to)
{
    header('Location: ' . $to, true, 301);
    header('Cache-Control: public, max-age=3600');
    return true;
}

/**
 * Every rated work with its community result, in two queries (all ratings are summarized in PHP:
 * fine at today's size, and the built pages are cached for a minute; revisit at ~50k ratings).
 * Returns id => [id, type, cid, title, n (ratings), last (time of the newest), r (summary)].
 */
function libWorks(PDO $pdo, $q = '')
{
    $types = "'" . implode("','", WORK_PAGE_TYPES) . "'";
    // Works visitors rated, and works with an AI rating (lib/ai.php: shown until visitors have a result)
    $ai = aiRows($pdo);
    $aiIds = $ai ? ' OR id IN (' . implode(',', array_map('intval', array_keys($ai))) . ')' : '';
    $sql = "SELECT id, content_type, content_id, title FROM works WHERE (rater_count >= 1$aiIds) AND content_type IN ($types)";
    $args = [];
    if ($q !== '') {
        if (normTitle($q) === '') return [];   // only symbols / emoji: nothing to look for (not "everything")
        $like = '%' . addcslashes(normTitle($q), '%_\\') . '%';
        $sql .= " AND (title_norm LIKE ? OR title LIKE ?)";
        $args = [$like, '%' . addcslashes($q, '%_\\') . '%'];
    }
    $s = $pdo->prepare($sql);
    $s->execute($args);
    $works = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $w) {
        $works[(int)$w['id']] = ['id' => (int)$w['id'], 'type' => $w['content_type'], 'cid' => $w['content_id'],
                                 'title' => $w['title'], 'rows' => [], 'last' => 0];
    }
    if (!$works) return [];

    $s = communityQuery($pdo, fn($cols) => "SELECT c.work_id, UNIX_TIMESTAMP(c.updated_at) AS ts, $cols
                      FROM classifications c JOIN works w ON w.id = c.work_id
                      WHERE w.rater_count >= 1 AND w.content_type IN ($types)");
    while ($row = $s->fetch(PDO::FETCH_ASSOC)) {
        $id = (int)$row['work_id'];
        if (!isset($works[$id])) continue;   // not in this search
        $works[$id]['rows'][] = $row;
        $works[$id]['last'] = max($works[$id]['last'], (int)$row['ts']);
    }
    foreach ($works as $id => &$w) {
        if (!$w['rows'] && !isset($ai[$id])) { unset($works[$id]); continue; }
        $w['n'] = count($w['rows']);
        $w['r'] = summarizeVotes($w['rows'], $w['type'] === 'game', GUIDE_VERSION);
        $w['ai'] = false;
        if ($w['r']['version'] === null && isset($ai[$id])) {   // no visitor result yet: the AI's
            $w['r'] = aiShape($ai[$id], $w['type'] === 'game');
            $w['ai'] = true;
        }
        unset($w['rows']);
    }
    unset($w);
    return $works;
}

/** Most counted ratings first (empty ones aren't, lib/community.php), then all ratings, then the most recently rated. */
function libSortTop(array &$list)
{
    usort($list, fn($a, $b) => $b['r']['counted'] <=> $a['r']['counted'] ?: $b['n'] <=> $a['n'] ?: $b['last'] <=> $a['last']);
}

/** Cover + year for the works on the page, from their stored details (none stored: no cover yet). */
function libDetails(PDO $pdo, array $ids)
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    $s = $pdo->prepare('SELECT work_id, data FROM work_details WHERE work_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $s->execute($ids);
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $d = json_decode($row['data'], true);
        $out[(int)$row['work_id']] = is_array($d) ? ['cover' => wpImage($d['cover'] ?? null), 'year' => (int)($d['year'] ?? 0) ?: null] : false;
    }
    return $out;   // id => details | false (source failed) ; missing id = never fetched
}

/**
 * After the page is sent: fetch the details (and so the cover) of a few shown works that have none
 * yet, so covers fill in over time without slowing anyone down. At most once a minute site-wide,
 * and only where the server can finish the response first (FrankenPHP / FastCGI).
 */
function libWarmDetails(PDO $pdo, array $missing)
{
    if (!$missing) return;
    if (function_exists('frankenphp_finish_request')) frankenphp_finish_request();
    elseif (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    else return;
    $lock = sys_get_temp_dir() . '/cccc-work/.warm';
    if (is_file($lock) && time() - filemtime($lock) < 60) return;
    @touch($lock);
    foreach (array_slice($missing, 0, LIB_WARM) as $w) {
        try {
            workDetails($pdo, ['id' => $w['id'], 'content_type' => $w['type'], 'content_id' => $w['cid'], 'title' => $w['title']]);
        } catch (Throwable $e) {
            error_log('CCCC library warm: ' . $e->getMessage());
        }
    }
}

/** ['html' => …, 'missing' => works shown without stored details]. */
function buildLibrary(PDO $pdo, $view, $page, $q, $focus, $en)
{
    $works = libWorks($pdo, $q);
    $shelves = [];
    $grid = null;
    $pages = 1;
    if ($q !== '' || $view !== '') {
        $list = array_values($works);
        if (in_array($view, WORK_PAGE_TYPES, true)) $list = array_values(array_filter($list, fn($w) => $w['type'] === $view));
        libSortTop($list);
        $pages = max(1, (int)ceil(count($list) / LIB_PER_PAGE));
        $page = min($page, $pages);
        $grid = array_slice($list, ($page - 1) * LIB_PER_PAGE, LIB_PER_PAGE);
        $shown = $grid;
    } else {
        $page = 1;   // the home has no pages
        $all = array_values($works);
        // Visitors' results first; works with only an AI rating («تقدير آلي») get their own shelf, one type after another
        $rated = array_values(array_filter($all, fn($w) => $w['r']['version'] !== null && empty($w['ai'])));
        libSortTop($rated);
        $aiByType = [];
        foreach ($all as $w) if (!empty($w['ai'])) $aiByType[$w['type']][] = $w;
        foreach ($aiByType as &$list) usort($list, fn($a, $b) => $a['id'] <=> $b['id']);   // import order = the list's rank
        unset($list);
        $popular = [];
        for ($i = 0; count($popular) < LIB_SHELF && $aiByType; $i++) {
            foreach ($aiByType as $type => $list) {
                if (!isset($list[$i])) { unset($aiByType[$type]); continue; }
                if (count($popular) < LIB_SHELF) $popular[] = $list[$i];
            }
        }
        $recent = array_values(array_filter($all, fn($w) => $w['n'] > 0));
        usort($recent, fn($a, $b) => $b['last'] <=> $a['last']);
        $byType = [];
        foreach (array_keys(libText($en)['types']) as $type) {   // the chips' order
            $of = array_values(array_filter($all, fn($w) => $w['type'] === $type));
            libSortTop($of);
            if ($of) $byType[$type] = array_slice($of, 0, LIB_SHELF);
        }
        $shelves = [
            'top' => array_slice($rated, 0, LIB_SHELF),
            'popular' => $popular,
            'recent' => array_slice($recent, 0, LIB_SHELF),
        ];
        $shown = array_merge($shelves['top'], $shelves['popular'], $shelves['recent'], ...array_values($byType));
        $shelves['types'] = $byType;
    }
    $details = libDetails($pdo, array_column($shown, 'id'));
    $missing = [];
    foreach ($shown as $w) if (!array_key_exists($w['id'], $details)) $missing[$w['id']] = $w;
    usort($missing, fn($a, $b) => $b['n'] <=> $a['n']);
    return [
        'html' => renderLibrary($view, $page, $pages, $q, $focus, $en, $grid, $shelves, $details),
        'missing' => array_values($missing),
        'page' => $page,
    ];
}

// ── Rendering ────────────────────────────────────────────────────────────────

/** The type chips, the work's place in a stable colour (a cover stand-in), and one card. */
/**
 * A smaller copy of a cover for the library's cards (shown about 150 px wide): SteamGridDB's own thumbnail
 * (267×400, ~70 KB, instead of the 600×900 original at ~0.8 MB) and TMDB's w342. Other hosts as they are.
 */
function libThumb($url)
{
    if (!is_string($url)) return $url;
    if (preg_match('#^https://cdn2\.steamgriddb\.com/grid/([0-9a-f]{32})\.(?:png|jpe?g)$#i', $url, $m)) return 'https://cdn2.steamgriddb.com/thumb/' . $m[1] . '.jpg';
    if (str_starts_with($url, 'https://image.tmdb.org/t/p/w500/')) return 'https://image.tmdb.org/t/p/w342/' . substr($url, 32);
    return $url;
}

function libPoster(array $w, $d)
{
    $hue = ($w['id'] * 47) % 360;
    $full = $d['cover'] ?? null;
    $cover = libThumb($full);
    $back = $cover !== $full ? ' data-full="' . h($full) . '"' : '';   // js/library.js falls back to it if the small copy is missing
    return '<span class="lb-poster' . ($cover ? '' : ' lb-nocover') . '" style="--lb-hue: ' . $hue . '">'
        . ($cover ? '<img src="' . h($cover) . '"' . $back . ' alt="" loading="lazy" decoding="async">' : '<span class="lb-ph" dir="auto">' . h($w['title']) . '</span>')
        . '<span class="fit-badge" aria-hidden="true" hidden></span>'
        . '</span>';
}

/** Icons for what visitors agree is in it (core first), up to four. */
function libIcons(array $w, $en)
{
    if ($w['r']['version'] === null) return '';
    $in = array_filter($w['r']['flags'], fn($res) => $res['state'] === 'agreed' && $res['level'] > 0);
    uasort($in, fn($a, $b) => $a['level'] <=> $b['level']);
    $t = wpText($en);
    $out = '';
    foreach (array_slice($in, 0, 4, true) as $f => $res) {
        $name = $t['flag_names'][$f] . ' — ' . $t['levels'][$res['level']];
        $out .= '<img src="' . h(wpIcon($f, $res['level'], $en)) . '" alt="' . h($name) . '" title="' . h($name) . '" width="22" height="22" loading="lazy">';
    }
    return $out ? '<span class="lb-icons">' . $out . '</span>' : '';
}

function libCard(array $w, $d, $en, array $L)
{
    $t = wpText($en);
    $fit = wpFitAttr($w['r']);
    $year = $d['year'] ?? null;
    $meta = $t['types'][$w['type']] . ($year ? ' · ' . $year : '') . ' · ' . (wpShownCount($w['r']) ? libRatings(wpShownCount($w['r']), $L) : (!empty($w['ai']) ? $L['ai'] : ''))
          . (!empty($w['ai']) && wpShownCount($w['r']) ? ' · ' . $L['ai'] : '');
    $line = $fit === '' ? '<span class="fit-line fit-few">' . h($L['few']) . '</span>' : '<span class="fit-line"></span>';
    return '<li class="lb-card"' . ($fit !== '' ? ' data-fit="' . h($fit) . '"' : '') . '>'
        . '<a href="' . h(workPath($w['type'], $w['id'], $w['title'], $en)) . '">'
        . libPoster($w, $d)
        . '<span class="lb-text"><span class="lb-title" dir="auto">' . h($w['title']) . '</span>'
        . '<span class="lb-meta">' . h($meta) . '</span>' . $line . libIcons($w, $en) . '</span>'
        . '</a></li>';
}

function renderLibrary($view, $page, $pages, $q, $focus, $en, $grid, array $shelves, array $details)
{
    $t = wpText($en);
    $L = libText($en);
    $p = $en ? '/en' : '';
    $base = "$p/library";
    $path = $base . ($view !== '' ? "/$view" : '');
    $heading = $q !== '' ? str_replace('{q}', $q, $L['results'])
        : ($view === '' ? $L['title'] : ($view === 'top' ? $L['top'] : $L['types'][$view]));
    $pageTitle = ($view === '' && $q === '' ? $L['title'] : "$heading — {$L['title']}") . ' ' . $L['suffix'];
    $suffix = $q !== '' ? '?q=' . rawurlencode($q) : ($page > 1 ? "?page=$page" : '');
    [$top, $bottom] = wpShell([
        'en' => $en, 'title' => $pageTitle, 'desc' => $L['desc'],
        'ar' => '/library' . ($view !== '' ? "/$view" : '') . $suffix, 'enp' => '/en/library' . ($view !== '' ? "/$view" : '') . $suffix,
        'js' => ['/js/fit.js', '/js/library.js'], 'active' => $focus ? 'search' : 'library', 'robots' => WORK_PAGES_INDEXABLE,
    ]);
    $d = fn($w) => $details[$w['id']] ?? null;
    ob_start();
    echo $top;
?>
        <main class="lb">
            <div class="lb-head">
                <h1><?= h($heading) ?></h1>
<?php if ($view === '' && $q === ''): ?>
                <p class="lb-lead"><?= h($L['lead']) ?></p>
<?php endif; ?>
            </div>

            <form class="lb-search" action="<?= $base ?>" method="get" role="search">
                <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg>
                <input type="search" name="q" value="<?= h($q) ?>" placeholder="<?= h($L['search_ph']) ?>" aria-label="<?= h($L['search_ph']) ?>" maxlength="80" enterkeyhint="search"<?= $focus ? ' autofocus' : '' ?>>
                <button type="submit"><?= h($L['search_btn']) ?></button>
            </form>

            <div class="lb-bar">
            <nav class="lb-chips" aria-label="<?= h($L['types_label']) ?>">
                <a href="<?= $base ?>"<?= $view === '' && $q === '' ? ' aria-current="page"' : '' ?>><?= h($L['all']) ?></a>
<?php foreach ($L['types'] as $type => $name): ?>
                <a href="<?= "$base/$type" ?>"<?= $view === $type ? ' aria-current="page"' : '' ?>><?= h($name) ?></a>
<?php endforeach; ?>
            </nav>
<?php if ($grid === null): ?>
            <div class="lb-view" role="group" aria-label="<?= h($L['view_label']) ?>" hidden>
                <button type="button" data-view="short"><?= h($L['view_short']) ?></button>
                <button type="button" data-view="type"><?= h($L['view_type']) ?></button>
            </div>
<?php endif; ?>
            </div>

            <div class="fit-summary" hidden></div>

<?php if ($grid !== null): ?>
<?php   if ($grid): ?>
            <ul class="lb-grid">
<?php     foreach ($grid as $w) echo '                ' . libCard($w, $d($w), $en, $L) . "\n"; ?>
            </ul>
<?php   else: ?>
            <p class="lb-empty"><?= h($q !== '' ? str_replace('{q}', $q, $L['no_results']) : $L['empty']) ?></p>
<?php   endif; ?>
<?php   if (mb_strlen($q) >= 2): ?>
            <section class="lb-first<?= $grid ? '' : ' lb-first-main' ?>" aria-labelledby="lb-first-h">
                <h2 id="lb-first-h"><?= h($L['first']) ?></h2>
                <p><?= h(str_replace('{q}', $q, $L['first_lead'])) ?></p>
                <div class="lb-first-types">
<?php     foreach ($L['types'] as $type => $name): ?>
                    <a href="<?= h($t['home'] . '?' . http_build_query(['type' => $type, 'q' => $q], '', '&', PHP_QUERY_RFC3986)) ?>"><?= h($name) ?></a>
<?php     endforeach; ?>
                </div>
            </section>
<?php   endif; ?>
<?php   if ($pages > 1): ?>
            <nav class="lb-pages" aria-label="<?= h(str_replace(['{p}', '{n}'], [$page, $pages], $L['page'])) ?>">
<?php     if ($page > 1): ?>
                <a href="<?= h($path . ($page > 2 ? '?page=' . ($page - 1) : '')) ?>" rel="prev"><?= h($L['prev']) ?></a>
<?php     endif; ?>
                <span><?= h(str_replace(['{p}', '{n}'], [$page, $pages], $L['page'])) ?></span>
<?php     if ($page < $pages): ?>
                <a href="<?= h($path . '?page=' . ($page + 1)) ?>" rel="next"><?= h($L['next']) ?></a>
<?php     endif; ?>
            </nav>
<?php   endif; ?>
<?php else: ?>
<?php   foreach (['top', 'popular'] as $s): if (!$shelves[$s]) continue; ?>
            <section class="lb-shelf">
                <div class="lb-shelf-head">
                    <h2><?= h($L[$s]) ?></h2>
<?php     if ($s === 'top'): ?>
                    <a href="<?= "$base/$s" ?>"><?= h($L['see_all']) ?></a>
<?php     endif; ?>
                </div>
                <ul class="lb-rail">
<?php     foreach ($shelves[$s] as $w) echo '                    ' . libCard($w, $d($w), $en, $L) . "\n"; ?>
                </ul>
            </section>
<?php   endforeach; ?>
<?php   foreach ($shelves['types'] as $type => $list): ?>
            <section class="lb-shelf lb-bytype">
                <div class="lb-shelf-head">
                    <h2><?= h($L['types'][$type]) ?></h2>
                    <a href="<?= "$base/$type" ?>"><?= h($L['see_all']) ?></a>
                </div>
                <ul class="lb-rail">
<?php     foreach ($list as $w) echo '                    ' . libCard($w, $d($w), $en, $L) . "\n"; ?>
                </ul>
            </section>
<?php   endforeach; ?>
<?php   if ($shelves['recent']): ?>
            <section class="lb-shelf">
                <div class="lb-shelf-head"><h2><?= h($L['recent']) ?></h2></div>
                <ul class="lb-grid lb-tiles">
<?php     foreach ($shelves['recent'] as $w) echo '                    ' . libCard($w, $d($w), $en, $L) . "\n"; ?>
                </ul>
            </section>
<?php   endif; ?>
<?php endif; ?>
        </main>
<?php
    echo $bottom;
    return ob_get_clean();
}

function renderFilterPage($en)
{
    $L = libText($en);
    $t = wpText($en);
    $p = $en ? '/en' : '';
    [$top, $bottom] = wpShell([
        'en' => $en, 'title' => $L['f_title'] . ' ' . $L['suffix'], 'desc' => $L['f_desc'],
        'ar' => '/my-filter', 'enp' => '/en/my-filter', 'js' => ['/js/myfilter.js'], 'active' => 'filter', 'robots' => WORK_PAGES_INDEXABLE,
    ]);
    $tile = function ($id, $small = false) use ($t, $en) {
        $off = wpIcon($id, null, $en);
        $on = wpIcon($id, 1, $en);
        return '<button type="button" class="mf-tile' . ($small ? ' mf-small' : '') . '" data-cat="' . $id . '" data-on="' . h($on) . '" data-off="' . h($off) . '" aria-pressed="false">'
            . '<img src="' . h($off) . '" alt="" width="36" height="36"><span>' . h($t['flag_names'][$id]) . '</span>'
            . ($small ? '' : '<span class="mf-tick" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M5 12l5 5 9-10"/></svg></span>')
            . '</button>';
    };
    ob_start();
    echo $top;
?>
        <main class="mf">
            <h1><?= h($L['f_title']) ?></h1>
            <p class="mf-lead"><?= h($L['f_lead']) ?></p>
            <p class="mf-noscript lb-empty"><?= h($L['f_noscript']) ?></p>
            <div class="mf-form" hidden>
                <div class="mf-grid">
<?php foreach (COMMUNITY_FLAGS as $id) echo '                    ' . $tile($id) . "\n"; ?>
                </div>
                <h2><?= h($L['f_games']) ?></h2>
                <div class="mf-grid mf-games">
<?php foreach (COMMUNITY_GAME_FLAGS as $id) echo '                    ' . $tile($id, true) . "\n"; ?>
                </div>
                <h2><?= h($L['f_when']) ?></h2>
                <div class="mf-mode" role="group" aria-label="<?= h($L['f_when']) ?>">
                    <button type="button" data-strict="0" aria-pressed="true"><?= h($L['f_loose']) ?></button>
                    <button type="button" data-strict="1" aria-pressed="false"><?= h($L['f_strict']) ?></button>
                </div>
                <div class="mf-bar">
                    <button type="button" class="mf-save" data-home="<?= $p ?>/library"></button>
                    <p class="mf-msg" role="alert" hidden></p>
                    <p class="mf-note"><?= h($L['f_note']) ?></p>
                </div>
            </div>
        </main>
<?php
    echo $bottom;
    return ob_get_clean();
}

/** The site's 404 page (index.php), in the same frame: where to go instead. */
function renderNotFound($en)
{
    $t = wpText($en);
    $p = $en ? '/en' : '';
    $L = $en ? ['title' => 'Page not found', 'lead' => "This page doesn't exist, or its address changed.",
                'library' => 'Browse the library', 'tool' => 'Make a card', 'search' => 'Search rated works…']
             : ['title' => 'لم نجد هذه الصفحة', 'lead' => 'الصفحة غير موجودة، أو تغيّر عنوانها.',
                'library' => 'تصفّح المكتبة', 'tool' => 'اصنع بطاقة', 'search' => 'ابحث في الأعمال المصنّفة…'];
    [$top, $bottom] = wpShell([
        'en' => $en, 'title' => $L['title'] . ' ' . libText($en)['suffix'], 'desc' => $L['lead'],
        'ar' => '/library', 'enp' => '/en/library', 'active' => '',
    ]);
    ob_start();
    echo $top;
?>
        <main class="lb lb-404">
            <p class="lb-404-code" aria-hidden="true">404</p>
            <h1><?= h($L['title']) ?></h1>
            <p class="lb-lead"><?= h($L['lead']) ?></p>
            <form class="lb-search" action="<?= $p ?>/library" method="get" role="search">
                <svg aria-hidden="true" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg>
                <input type="search" name="q" placeholder="<?= h($L['search']) ?>" aria-label="<?= h($L['search']) ?>" maxlength="80">
            </form>
            <p class="lb-404-links"><a href="<?= $p ?>/library"><?= h($L['library']) ?></a><a href="<?= $t['home'] ?>"><?= h($L['tool']) ?></a></p>
        </main>
<?php
    echo $bottom;
    return ob_get_clean();
}
