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
require_once __DIR__ . '/details.php';
require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/ogimage.php';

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
 * After a rating is saved (proxy.php ?type=log): the work's page, its short link (lib/shortlink.php) and how
 * the rating compares with the visitors' result.
 * ['page' => path, 'short' => '/7ho', 'match' => ['agree' => k, 'of' => n, 'votes' => v] | null].
 * match is null until the current guide has a full result for the work. Also drops the
 * work's cached pages, so the link shows the new rating at once (the CDN may keep its copy ≤ 60 s).
 */
function workSavedNote(PDO $pdo, $workId, $type, callable $mine, $en)
{
    if (!in_array($type, WORK_PAGE_TYPES, true)) return null;
    $s = $pdo->prepare("SELECT title FROM works WHERE id = ?");
    $s->execute([$workId]);
    $title = $s->fetchColumn();
    if ($title === false) return null;

    $dir = sys_get_temp_dir() . '/cccc-work';
    @unlink("$dir/$workId-ar.json");
    @unlink("$dir/$workId-en.json");

    $match = null;
    $r = communityResult($pdo, $workId, $type === 'game', GUIDE_VERSION);
    if ($r['version'] === GUIDE_VERSION && !$r['prelim']) {
        $agree = 0;
        foreach ($r['flags'] as $f => $res) {
            if ($res['state'] === 'agreed' && $res['level'] === $mine($f)) $agree++;
        }
        $match = ['agree' => $agree, 'of' => count($r['flags']), 'votes' => $r['votes']];
    }
    require_once __DIR__ . '/shortlink.php';
    $code = shortCode($workId, $en);
    return ['page' => workPath($type, (int)$workId, $title, $en), 'short' => $code ? "/$code" : null, 'match' => $match];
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
    if (!$w || !in_array($w['content_type'], WORK_PAGE_TYPES, true)) return false;
    // A page needs a visitor's rating or an AI rating (lib/ai.php)
    $ai = aiResult($pdo, $id, $w['content_type'] === 'game');
    if ((int)$w['rater_count'] < 1 && !$ai) return false;
    $result = communityResult($pdo, $id, $w['content_type'] === 'game', GUIDE_VERSION);
    if (in_array($w['content_type'], ['book', 'manga'], true)) unset($result['badges']['nomusic']);   // read, not heard
    if ($result['total'] < 1 && !$ai) return false;
    $result['ai'] = $ai;
    $details = workDetails($pdo, $w);   // null if the source couldn't be read yet: page without them
    $result['since'] = wpSince($pdo, $id, $w['content_type'], $details, $result);
    // The tool's search (anime/manga) returns AniList ids: link with one when the work has it, so the
    // tool can pick the work (older ratings are under mal:/kitsu: ids, which it can't match)
    $w['link_id'] = $w['content_id'];
    if (in_array($w['content_type'], ['anime', 'manga'], true) && !str_starts_with($w['content_id'], 'anilist:')) {
        $s = $pdo->prepare("SELECT content_id FROM work_sources WHERE work_id = ? AND content_type = ? AND content_id LIKE 'anilist:%' LIMIT 1");
        $s->execute([$id, $w['content_type']]);
        $w['link_id'] = $s->fetchColumn() ?: $w['content_id'];
    }
    return [
        'path'  => workPath($w['content_type'], $id, $w['title'], $en),
        'html'  => renderWorkPage($w, $result, $details, $en),
        'built' => time(),
    ];
}

/**
 * The latest time new content of a work came out, from its stored details: a new season of a series
 * (TMDB; season 2 on), or the end of a series/anime/manga that was still coming out. ['date' => 'Y-m-d',
 * 'season' => N] | ['date' => 'Y-m-d', 'end' => true] | null (none known; movies, books, games).
 */
function wpNewContent($type, $details)
{
    $f = $details['facts'] ?? [];
    $ev = [];
    if ($type === 'tv') {
        foreach ($details['seasons_aired'] ?? [] as [$n, $d]) if ($n >= 2) $ev[] = ['date' => $d, 'season' => $n];
        if (in_array($f['tmdb_status'] ?? '', ['Ended', 'Canceled'], true) && !empty($f['last_air'])) $ev[] = ['date' => $f['last_air'], 'end' => true];
    } elseif ($type === 'anime' || $type === 'manga') {
        $end = (string)($f['end'] ?? '');   // 'Y-m-d', 'Y-m' or 'Y': the period's last day
        if (in_array($f['status'] ?? '', ['FINISHED', 'CANCELLED'], true) && preg_match('/^\d{4}(-\d{2})?(-\d{2})?$/', $end)) {
            $ev[] = ['date' => strlen($end) === 10 ? $end : (strlen($end) === 7 ? date('Y-m-t', strtotime("$end-01")) : "$end-12-31"), 'end' => true];
        }
    }
    if (!$ev) return null;
    usort($ev, fn($a, $b) => strcmp($b['date'], $a['date']));
    return $ev[0];
}

/**
 * The note next to «لا يحتوي» when most of the counted ratings were made on or before the day new content
 * came out (they couldn't see it): wpNewContent's answer, or null. Nothing is recounted; the reader is told.
 */
function wpSince(PDO $pdo, $workId, $type, $details, array $r)
{
    if ($r['version'] === null || !($ev = wpNewContent($type, $details))) return null;
    try {
        $s = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(updated_at < ? + INTERVAL 1 DAY), 0) AS b
                            FROM classifications WHERE work_id = ? AND COALESCE(guide_version, 1) = ?");
        $s->execute([$ev['date'], $workId, $r['version']]);
        $c = $s->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('CCCC since note: ' . $e->getMessage());
        return null;
    }
    return (int)$c['b'] * 2 > (int)$c['n'] ? $ev : null;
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
        'agree' => '{k} of {n} agree', 'split' => '{a} for {ka}, {b} for {kb}', 'disputed' => 'Disputed', 'or' => 'or',
        'more' => 'Needs more ratings from people who finished it: {n} of {min} so far under the current guide.',
        'none_badges' => 'Not enough agreement on these yet.',
        'since_season' => 'from ratings up to season {n}', 'since_end' => 'from ratings made before it was complete',
        'absent' => 'Not in it', 'all_clear' => 'Visitors found none of the content categories in it.',
        'count' => ['episodes' => ['episode', 'episodes'], 'chapters' => ['chapter', 'chapters'], 'volumes' => ['volume', 'volumes'],
                    'seasons' => ['season', 'seasons'], 'pages' => ['page', 'pages']],
        'cta' => 'Rate it and make your card', 'guide' => 'What do the levels mean?',
        'source' => 'Work details: {src}', 'tmdb' => 'This product uses the TMDB API but is not endorsed or certified by TMDB.',
        'title_suffix' => '— content rating | Muhafid (CCCC)',
        'desc' => '{title}: what visitors found in it — blasphemy, sexual content, nudity, vices, magic and more. Rated on muhafid.com.',
        'home' => '/en', 'guide_url' => '/en/guide',
        'nav' => ['label' => 'Main', 'library' => 'Library', 'search' => 'Search', 'card' => 'Make a card', 'filter' => 'My filter', 'guide' => 'Guide', 'about' => 'About', 'menu' => 'Menu', 'signin' => 'Sign in', 'theme' => 'Day or night mode'],
        'tabs' => ['rating' => 'Content', 'story' => 'Story', 'details' => 'Details'],
        'votes_head' => 'How visitors rated it', 'agreed_of' => '{k} of {n} visitors agree', 'level_q' => 'What does “{level}” mean?',
        'in_games' => 'In games:', 'what_counts' => 'What counts as {name}? Read the guide', 'rate_self' => 'See it differently? Rate it yourself',
        'close' => 'Close', 'disputed_help' => 'The ratings don\'t agree on it, so it stays disputed until more visitors rate it.',
        'unsettled' => 'not settled yet', 'unsettled_help' => 'Most raters haven\'t picked the same level yet, so this shows the middle of their votes until more visitors rate it.',
        'partial' => 'This level comes only from people who didn\'t finish it.',
        'level_help' => [
            1 => ['The work is built on this content: skip every part with it and there\'s nothing left to follow.', 'You can\'t finish the game without it: in the main missions again and again, in the core gameplay, in the look of the character you play, or everywhere in the open world.'],
            2 => ['It keeps coming back across the work, even in most episodes or chapters, or takes up long stretches, but you can follow the work while skipping it.', 'You can finish the game while avoiding it, but avoiding it makes the game harder or changes the experience; or you keep running into it in side content and the open world.'],
            3 => ['It shows up a little here and there, or in one scene even if the story turns on it, and you can skip it and keep following the work.', 'It\'s in optional content that\'s easy to leave, or in a few scenes you can skip, or in one mission even if it\'s required.'],
            0 => ['Visitors found none of it in this work.', 'Visitors found none of it in this game.'],
        ],
        'synopsis' => 'Synopsis', 'details' => 'Details', 'cover_by' => 'Cover: {src}', 'genres' => 'Genres', 'machine' => '', 'rating_head' => 'Content rating', 'read_more' => 'Read more', 'read_less' => 'Show less',
        'facts' => ['format' => 'Format', 'episodes' => 'Episodes', 'duration' => 'Episode length', 'status' => 'Status',
            'aired' => 'Aired', 'season' => 'Season', 'studios' => 'Studio', 'source' => 'Based on', 'chapters' => 'Chapters',
            'volumes' => 'Volumes', 'published' => 'Published', 'authors' => 'Author', 'released' => 'Released', 'runtime' => 'Runtime',
            'directors' => 'Director', 'countries' => 'Country', 'seasons' => 'Seasons', 'networks' => 'Network',
            'creators' => 'Created by', 'platforms' => 'Platforms', 'developers' => 'Developer', 'publishers' => 'Publisher',
            'playtime' => 'Average playtime', 'first_published' => 'First published', 'pages' => 'Pages'],
        'months' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
        'min' => '{n} min', 'hm' => '{h}h {m}m', 'hours' => 'about {n} hours', 'now' => 'now', 'sep' => ', ',
        'codes' => [
            'status' => ['FINISHED' => 'Finished', 'RELEASING' => 'Ongoing', 'NOT_YET_RELEASED' => 'Not yet released', 'CANCELLED' => 'Cancelled',
                'HIATUS' => 'On hiatus', 'Returning Series' => 'Ongoing', 'Ended' => 'Ended', 'Canceled' => 'Cancelled', 'In Production' => 'In production',
                'Planned' => 'Planned', 'Pilot' => 'Pilot'],
            'format' => ['TV' => 'TV series', 'TV_SHORT' => 'TV short', 'MOVIE' => 'Movie', 'SPECIAL' => 'Special', 'OVA' => 'OVA', 'ONA' => 'ONA',
                'MUSIC' => 'Music video', 'MANGA' => 'Manga', 'NOVEL' => 'Light novel', 'ONE_SHOT' => 'One-shot', 'MANHWA' => 'Manhwa', 'MANHUA' => 'Manhua', 'OEL' => 'OEL manga', 'DOUJIN' => 'Doujin'],
            'season' => ['WINTER' => 'Winter', 'SPRING' => 'Spring', 'SUMMER' => 'Summer', 'FALL' => 'Fall'],
            'source' => ['ORIGINAL' => 'Original', 'MANGA' => 'Manga', 'LIGHT_NOVEL' => 'Light novel', 'VISUAL_NOVEL' => 'Visual novel',
                'VIDEO_GAME' => 'Video game', 'NOVEL' => 'Novel', 'WEB_NOVEL' => 'Web novel', 'DOUJINSHI' => 'Doujinshi', 'ANIME' => 'Anime',
                'GAME' => 'Game', 'COMIC' => 'Comic', 'MULTIMEDIA_PROJECT' => 'Multimedia project', 'PICTURE_BOOK' => 'Picture book', 'LIVE_ACTION' => 'Live action', 'OTHER' => 'Other'],
        ],
        'no_ratings' => 'No ratings yet', 'ai_label' => 'Starter AI rating', 'ai_none' => 'No visitor ratings yet.',
        'ai_some' => 'Until visitors have a result: {n} of {min} so far.', 'ai_wait' => 'Until visitors have a result.', 'grade_details' => 'Details', 'grade_clear' => 'None of the content categories', 'ai_vary' => 'Raters may differ by one level on close calls.',
        'ai_fold' => 'AI rating', 'all_clear_ai' => 'The AI rating found none of the content categories in it.', 'ai_why' => 'Why this level?', 'ai_short' => 'AI rating',
        'ai_about' => 'Written by an AI from published sources, following the guide, and checked by a second AI.',
        'badge_names' => ['nomusic' => 'No music', 'noprofanity' => 'No profanity', 'noaffairs' => 'No dating/affairs'],
        'flag_names' => ['kufr' => 'Blasphemy', 'sex' => 'Sexual content', 'nudity' => 'Nudity', 'vices' => 'Vices',
            'magic' => 'Magic', 'lgbt' => 'LGBTQ+ themes', 'gore' => 'Disturbing', 'addiction' => 'Addictive design',
            'lootbox' => 'Gambling', 'p2w' => 'Squandering'],
    ] : [
        'lang' => 'ar', 'dir' => 'rtl', 'site' => 'محافظ', 'other' => 'English',
        'types' => ['anime' => 'أنمي', 'manga' => 'مانجا', 'movie' => 'فيلم', 'tv' => 'مسلسل', 'game' => 'لعبة', 'book' => 'كتاب'],
        'levels' => [0 => 'غير موجود', 1 => 'أساسي', 2 => 'متكرر', 3 => 'عابر'],
        'visitors' => 'تصنيف الزوار', 'ratings' => 'عدد التصنيفات: {n}',
        'content' => 'المحتوى', 'exceptions' => 'خالٍ من',
        'agree' => 'اتفق {k} من {n}', 'split' => '{a} عند {ka}، {b} عند {kb}', 'disputed' => 'مختلف عليه', 'or' => 'أو',
        'more' => 'يحتاج إلى تصنيفات أكثر ممن أكملوه: {n} من {min} حتى الآن وفق الدليل الحالي.',
        'none_badges' => 'لا اتفاق كافيًا عليها بعد.',
        'since_season' => 'حسب تصنيفات حتى الموسم {n}', 'since_end' => 'حسب تصنيفات قبل اكتماله',
        'absent' => 'لا يحتوي', 'all_clear' => 'لم يجد الزوار فيه شيئًا من فئات المحتوى.',
        'count' => ['episodes' => ['حلقة واحدة', 'حلقتان', 'حلقات', 'حلقة'], 'chapters' => ['فصل واحد', 'فصلان', 'فصول', 'فصلًا'],
                    'volumes' => ['مجلد واحد', 'مجلدان', 'مجلدات', 'مجلدًا'], 'seasons' => ['موسم واحد', 'موسمان', 'مواسم', 'موسمًا'],
                    'pages' => ['صفحة واحدة', 'صفحتان', 'صفحات', 'صفحة']],
        'cta' => 'صنّفه واصنع بطاقتك', 'guide' => 'ماذا تعني المستويات؟',
        'source' => 'بيانات العمل من: {src}', 'tmdb' => 'يستخدم الموقع بيانات TMDB، دون أن يكون معتمدًا منها.',
        'title_suffix' => '— تصنيف المحتوى | محافظ (CCCC)',
        'desc' => '{title}: ما وجده الزوار فيه من كفريات وجنس وتعرٍّ ومفاسد وسحر وغيرها. مصنَّف على muhafid.com.',
        'home' => '/', 'guide_url' => '/guide',
        'nav' => ['label' => 'التنقل', 'library' => 'المكتبة', 'search' => 'بحث', 'card' => 'اصنع بطاقة', 'filter' => 'فلتري', 'guide' => 'الدليل', 'about' => 'عن المشروع', 'menu' => 'القائمة', 'signin' => 'تسجيل الدخول', 'theme' => 'الوضع النهاري أو الليلي'],
        'tabs' => ['rating' => 'المحتوى', 'story' => 'القصة', 'details' => 'التفاصيل'],
        'votes_head' => 'كيف صنّفه الزوار', 'agreed_of' => 'اتفق عليه {k} من {n}', 'level_q' => 'ما معنى «{level}»؟',
        'in_games' => 'في الألعاب:', 'what_counts' => 'ما الذي يُعدّ {name}؟ اقرأ الدليل', 'rate_self' => 'رأيك مختلف؟ صنّفه بنفسك',
        'close' => 'إغلاق', 'disputed_help' => 'اختلفت التصنيفات فيه، فيبقى مختلفًا عليه حتى يصنّفه زوار أكثر.',
        'unsettled' => 'لم يتفقوا بعد', 'unsettled_help' => 'لم يتفق أغلب المصنّفين على درجة واحدة بعد، فنعرض الدرجة الوسطى بين أصواتهم حتى يصنّفه زوار أكثر.',
        'partial' => 'هذه الدرجة ممن لم يكملوه فقط.',
        'level_help' => [
            1 => ['العمل مبني على هذا المحتوى: لو تخطيت كل جزء يظهر فيه، لن يبقى من العمل ما تتابعه.', 'لا تستطيع إنهاء اللعبة دونه: يتكرر في المهمات الرئيسية، أو هو جزء من أسلوب اللعب الأساسي، أو من مظهر الشخصية التي تلعب بها، أو تقابله في كل مكان في العالم المفتوح.'],
            2 => ['يعود مرة بعد مرة في أنحاء العمل، ولو في أغلب حلقاته أو فصوله، أو يشغل مقاطع طويلة، لكنك تستطيع متابعة العمل وأنت تتخطاه.', 'تستطيع إنهاء اللعبة وأنت تتجنبه، لكن تجنبه يجعلها أصعب أو يغيّر التجربة، أو تقابله كثيرا في المهمات الجانبية والعالم المفتوح.'],
            3 => ['يظهر قليلا هنا وهناك، أو في مشهد واحد مهما كانت أهميته في القصة، وتتخطاه وتتابع العمل.', 'يظهر في محتوى اختياري تستطيع تركه بسهولة، أو في مشاهد قليلة تتخطاها، أو في مهمة واحدة ولو كانت إجبارية.'],
            0 => ['لم يجد الزوار منه شيئًا في هذا العمل.', 'لم يجد الزوار منه شيئًا في هذه اللعبة.'],
        ],
        'synopsis' => 'القصة', 'details' => 'التفاصيل', 'cover_by' => 'الغلاف من: {src}', 'genres' => ['anime' => 'نوع الأنمي', 'manga' => 'نوع المانجا', 'tv' => 'نوع المسلسل', 'movie' => 'نوع الفيلم', 'game' => 'نوع اللعبة', 'book' => 'نوع الكتاب'],   // owner 12-10: «التصنيفات» clashed with the content classification
        'machine' => 'ترجمة آلية', 'rating_head' => 'تصنيف المحتوى', 'read_more' => 'اقرأ المزيد', 'read_less' => 'عرض أقل',
        'facts' => ['format' => 'الشكل', 'episodes' => 'الحلقات', 'duration' => 'مدة الحلقة', 'status' => 'الحالة',
            'aired' => 'العرض', 'season' => 'الموسم', 'studios' => 'الاستوديو', 'source' => 'مقتبس من', 'chapters' => 'الفصول',
            'volumes' => 'المجلدات', 'published' => 'النشر', 'authors' => 'المؤلف', 'released' => 'تاريخ الصدور', 'runtime' => 'المدة',
            'directors' => 'الإخراج', 'countries' => 'البلد', 'seasons' => 'المواسم', 'networks' => 'القناة',
            'creators' => 'من إنشاء', 'platforms' => 'المنصات', 'developers' => 'المطوّر', 'publishers' => 'الناشر',
            'playtime' => 'متوسط مدة اللعب', 'first_published' => 'أول نشر', 'pages' => 'الصفحات'],
        'months' => ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'],
        'min' => '{n} دقيقة', 'hm' => '{h} س {m} د', 'hours' => 'نحو {n} ساعة', 'now' => 'الآن', 'sep' => '، ',
        'codes' => [
            'status' => ['FINISHED' => 'منتهي', 'RELEASING' => 'مستمر', 'NOT_YET_RELEASED' => 'لم يصدر بعد', 'CANCELLED' => 'ملغى',
                'HIATUS' => 'متوقف مؤقتًا', 'Returning Series' => 'مستمر', 'Ended' => 'منتهي', 'Canceled' => 'ملغى', 'In Production' => 'قيد الإنتاج',
                'Planned' => 'مخطط له', 'Pilot' => 'حلقة تجريبية'],
            'format' => ['TV' => 'مسلسل تلفزيوني', 'TV_SHORT' => 'حلقات قصيرة', 'MOVIE' => 'فيلم', 'SPECIAL' => 'حلقة خاصة', 'OVA' => 'OVA', 'ONA' => 'ONA',
                'MUSIC' => 'فيديو موسيقي', 'MANGA' => 'مانجا', 'NOVEL' => 'رواية خفيفة', 'ONE_SHOT' => 'قصة قصيرة', 'MANHWA' => 'مانهوا', 'MANHUA' => 'مانهوا صينية', 'OEL' => 'مانجا إنجليزية', 'DOUJIN' => 'دوجين'],
            'season' => ['WINTER' => 'شتاء', 'SPRING' => 'ربيع', 'SUMMER' => 'صيف', 'FALL' => 'خريف'],
            'source' => ['ORIGINAL' => 'عمل أصلي', 'MANGA' => 'مانجا', 'LIGHT_NOVEL' => 'رواية خفيفة', 'VISUAL_NOVEL' => 'رواية مرئية',
                'VIDEO_GAME' => 'لعبة فيديو', 'NOVEL' => 'رواية', 'WEB_NOVEL' => 'رواية ويب', 'DOUJINSHI' => 'دوجينشي', 'ANIME' => 'أنمي',
                'GAME' => 'لعبة', 'COMIC' => 'قصص مصورة', 'MULTIMEDIA_PROJECT' => 'مشروع متعدد الوسائط', 'PICTURE_BOOK' => 'كتاب مصور', 'LIVE_ACTION' => 'عمل حي', 'OTHER' => 'أخرى'],
        ],
        'no_ratings' => 'لا تصنيفات بعد', 'ai_label' => 'تقدير آلي مبدئي', 'ai_none' => 'لا تصنيفات من الزوار بعد.',
        'ai_some' => 'حتى يكتمل تصنيف الزوار: {n} من {min} حتى الآن.', 'ai_wait' => 'حتى يكتمل تصنيف الزوار.', 'grade_details' => 'التفاصيل', 'grade_clear' => 'لا شيء من فئات المحتوى', 'ai_vary' => 'قد يختلف المصنّفون في الحالات القريبة بدرجة.',
        'ai_fold' => 'التقدير الآلي', 'all_clear_ai' => 'لم يجد التقدير الآلي فيه شيئًا من فئات المحتوى.', 'ai_why' => 'لماذا هذه الدرجة؟', 'ai_short' => 'تقدير آلي',
        'ai_about' => 'كتبه ذكاء اصطناعي من مصادر منشورة وفق الدليل، وراجعه ذكاء ثانٍ.',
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

// ── Details: formatting ──────────────────────────────────────────────────────

/** '2023-09-29' -> "29 سبتمبر 2023" / "Sep 29, 2023"; '2023-09' and '2023' too. */
function wpDate($iso, array $t)
{
    if (!preg_match('/^(\d{4})(?:-(\d{2}))?(?:-(\d{2}))?/', (string)$iso, $m)) return (string)$iso;
    $y = $m[1];
    $mon = !empty($m[2]) ? ($t['months'][(int)$m[2] - 1] ?? '') : '';
    $d = !empty($m[3]) ? (int)$m[3] : 0;
    if (!$mon) return $y;
    if ($t['lang'] === 'en') return $d ? "$mon $d, $y" : "$mon $y";
    return $d ? "$d $mon $y" : "$mon $y";
}

/** The rows of the details table, in order: [label, value text]. Unknown or empty facts are skipped. */
function wpFacts($type, array $f, array $t)
{
    $code = fn($group, $v) => $t['codes'][$group][$v] ?? (is_string($v) ? ucwords(strtolower(str_replace('_', ' ', $v))) : $v);
    $list = fn($v) => implode($t['sep'], array_map('strval', (array)$v));
    $range = function ($a, $b) use ($t) {
        if (!$a) return null;
        if (!$b || $b === $a) return wpDate($a, $t);
        return wpDate($a, $t) . ' – ' . wpDate($b, $t);
    };
    $rows = [];
    $add = function ($key, $value) use (&$rows, $t) {
        if ($value !== null && $value !== '' && $value !== []) $rows[] = [$t['facts'][$key], (string)$value, $key];
    };
    $min = fn($n) => $n ? wpFill($t['min'], ['n' => (int)$n]) : null;
    switch ($type) {
        case 'anime':
            $add('format', isset($f['format']) ? $code('format', $f['format']) : null);
            $add('episodes', $f['episodes'] ?? null);
            $add('duration', $min($f['duration'] ?? null));
            $add('status', isset($f['status']) ? $code('status', $f['status']) : null);
            $add('aired', $range($f['start'] ?? null, $f['end'] ?? null));
            if (!empty($f['season']) && preg_match('/^([A-Z]+) (\d{4})$/', $f['season'], $m)) $add('season', $code('season', $m[1]) . ' ' . $m[2]);
            $add('studios', !empty($f['studios']) ? $list($f['studios']) : null);
            $add('source', isset($f['source']) ? $code('source', $f['source']) : null);
            break;
        case 'manga':
            $add('format', isset($f['format']) ? $code('format', $f['format']) : null);
            $add('chapters', $f['chapters'] ?? null);
            $add('volumes', $f['volumes'] ?? null);
            $add('status', isset($f['status']) ? $code('status', $f['status']) : null);
            $add('published', $range($f['start'] ?? null, $f['end'] ?? null));
            $add('authors', !empty($f['authors']) ? $list($f['authors']) : null);
            break;
        case 'movie':
            $add('released', !empty($f['released']) ? wpDate($f['released'], $t) : null);
            $rt = (int)($f['runtime'] ?? 0);
            $add('runtime', $rt ? ($rt >= 60 ? wpFill($t['hm'], ['h' => intdiv($rt, 60), 'm' => $rt % 60]) : $min($rt)) : null);
            $add('directors', !empty($f['directors']) ? $list($f['directors']) : null);
            $add('countries', !empty($f['countries']) ? $list($f['countries']) : null);
            break;
        case 'tv':
            $add('aired', $range($f['first_air'] ?? null, $f['last_air'] ?? null));
            $add('status', isset($f['tmdb_status']) ? $code('status', $f['tmdb_status']) : null);
            $add('seasons', $f['seasons'] ?? null);
            $add('episodes', $f['episodes'] ?? null);
            $add('duration', $min($f['duration'] ?? null));
            $add('networks', !empty($f['networks']) ? $list($f['networks']) : null);
            $add('creators', !empty($f['creators']) ? $list($f['creators']) : null);
            break;
        case 'game':
            $add('released', !empty($f['released']) ? wpDate($f['released'], $t) : null);
            $add('platforms', !empty($f['platforms']) ? $list($f['platforms']) : null);
            $add('developers', !empty($f['developers']) ? $list($f['developers']) : null);
            $add('publishers', !empty($f['publishers']) ? $list($f['publishers']) : null);
            $add('playtime', !empty($f['playtime']) ? wpFill($t['hours'], ['n' => (int)$f['playtime']]) : null);
            break;
        case 'book':
            $add('authors', !empty($f['authors']) ? $list($f['authors']) : null);
            $add('first_published', $f['first_published'] ?? null);
            $add('pages', $f['pages'] ?? null);
            break;
    }
    return $rows;
}

/** Genre names in Arabic, from the same table the tool uses (js/translations.js); unknown ones stay. */
function wpGenre($name, $en)
{
    static $map = null;
    if ($en) return $name;
    if ($map === null) {
        $map = [];
        $js = @file_get_contents(__DIR__ . '/../js/translations.js') ?: '';
        if (preg_match('/genreTranslations\s*=\s*\{(.*?)\n\};/s', $js, $m)) {
            preg_match_all("/'([^']+)'\s*:\s*'([^']+)'/u", $m[1], $pairs, PREG_SET_ORDER);
            foreach ($pairs as $p) $map[strtolower($p[1])] = $p[2];
        }
    }
    return $map[strtolower($name)] ?? $name;
}

/** Only plain https image URLs go into the page (they end up in src= and in a CSS url()). */
function wpImage($url)
{
    return is_string($url) && preg_match('#^https://[a-z0-9.-]+/[^\s"\'()<>\\\\]*$#i', $url) ? $url : null;
}

function wpParagraphs($text)
{
    $out = '';
    foreach (preg_split("/\n\s*\n/", trim((string)$text)) as $p) {
        if (trim($p) !== '') $out .= '<p>' . nl2br(h(trim($p)), false) . '</p>';
    }
    return $out;
}

/** "28 episodes" / "28 حلقة": Arabic number agreement (1, 2, 3–10, 11+). */
function wpCount($n, $word, array $t)
{
    $n = (int)$n;
    $w = $t['count'][$word];
    if ($t['lang'] === 'en') return $n . ' ' . ($n === 1 ? $w[0] : $w[1]);
    if ($n === 1) return $w[0];
    if ($n === 2) return $w[1];
    $m = $n % 100;
    return $n . ' ' . ($m >= 3 && $m <= 10 ? $w[2] : $w[3]);
}

/** The number shown as "ratings: n": the ratings the result on the page is built from (the same "of n"
 *  the rows show); before there's a result, every rating that said something. Empty ones (a card made
 *  without picking anything) never count (owner 12-10: the top said 8 while the rows said "of 5"). */
function wpShownCount(array $r)
{
    return (int)(!empty($r['votes']) ? $r['votes'] : ($r['counted'] ?? 0));
}

/** The short facts under the title (phone only; on desktop the Details box sits beside them).
 *  Each is [kind, text]; the kind picks a soft tint: count, time, maker, status.
 *  Anime leaves out the format and the season (owner 12-10: the type line already says "anime · 2009"); length lives in Details. */
function wpKeyline($type, array $f, array $facts, array $t)
{
    $by = [];
    foreach ($facts as $row) $by[$row[2]] = $row[1];
    $n = fn($k) => !empty($f[$k]) && (int)$f[$k] > 0 ? (int)$f[$k] : null;
    $out = [];
    $push = function ($kind, $v) use (&$out) { if ($v !== null && $v !== '' && mb_strlen($v) <= 40) $out[] = [$kind, $v]; };
    switch ($type) {
        case 'anime':
            if ($n('episodes') && ($f['format'] ?? '') !== 'MOVIE') $push('count', wpCount($n('episodes'), 'episodes', $t));
            $push(($f['status'] ?? '') === 'RELEASING' ? 'live' : 'status', $by['status'] ?? null);   // owner 12-10: status instead of episode length
            $push('maker', $by['studios'] ?? null);
            break;
        case 'manga':
            $push('status', $by['format'] ?? null);
            if ($n('chapters')) $push('count', wpCount($n('chapters'), 'chapters', $t));
            if ($n('volumes')) $push('count', wpCount($n('volumes'), 'volumes', $t));
            $push('status', $by['status'] ?? null);
            break;
        case 'tv':
            if ($n('seasons')) $push('count', wpCount($n('seasons'), 'seasons', $t));
            if ($n('episodes')) $push('count', wpCount($n('episodes'), 'episodes', $t));
            $push('status', $by['status'] ?? null);
            $push('maker', $by['networks'] ?? null);
            break;
        case 'movie':
            $push('time', $by['runtime'] ?? null);
            $push('maker', $by['directors'] ?? null);
            break;
        case 'game':
            $push('time', $by['playtime'] ?? null);
            $push('maker', $by['developers'] ?? null);
            break;
        case 'book':
            $push('maker', $by['authors'] ?? null);
            if ($n('pages')) $push('count', wpCount($n('pages'), 'pages', $t));
            break;
    }
    return $out;
}

/** The thin bar under a category row: how the ratings split across the levels (core → none). */
function wpVoteBar(array $counts)
{
    $n = array_sum($counts);
    if ($n < 1) return '';
    $out = '<span class="wp-bar" aria-hidden="true">';
    foreach ([1, 2, 3, 0] as $l) {
        if ($counts[$l] > 0) $out .= '<i class="wp-b' . $l . '" style="width: ' . round($counts[$l] * 100 / $n, 1) . '%"></i>';
    }
    return $out . '</span>';
}

/** The panel a category row opens (js/sheet.js): the votes per level and what the level means in the guide. */
function wpSheet($f, array $res, $votes, $isGame, $en, $cta)
{
    $t = wpText($en);
    $agreed = $res['state'] === 'agreed';
    $mid = !$agreed && !empty($res['mid']);   // unsettled: the middle vote, shown faded
    $lvl = $agreed || $mid ? $res['level'] : null;
    $name = $t['flag_names'][$f];
    $c = $res['counts'];
    $max = max(1, max($c));
    ob_start();
?>
                    <dialog class="wp-sheet" id="sheet-<?= $f ?>" aria-labelledby="sheet-<?= $f ?>-h">
                        <div class="wp-sheet-in">
                            <div class="wp-sheet-head">
                                <img<?= $lvl === null ? ' class="ic-plain"' : ($mid ? ' class="wp-faded"' : '') ?> src="<?= h(wpIcon($f, $lvl, $en)) ?>" alt="" width="60" height="60">
                                <div>
                                    <h2 id="sheet-<?= $f ?>-h"><?= h($name) ?> <span class="wp-flag-level wp-<?= $lvl !== null ? 'l' . $lvl : 'disputed' ?><?= !empty($res['partial']) || $mid ? ' wp-dash' : '' ?>"><?= h($lvl !== null ? $t['levels'][$lvl] : $t['disputed']) ?></span></h2>
<?php if ($lvl !== null): ?>
                                    <p><?= h(wpFill($t['agreed_of'], ['k' => $c[$lvl], 'n' => $res['of'] ?? $votes])) ?><?= $mid ? ' · ' . h($t['unsettled']) : '' ?></p>
<?php endif; ?>
                                </div>
                                <form method="dialog"><button class="wp-sheet-x" aria-label="<?= h($t['close']) ?>"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg></button></form>
                            </div>
                            <h3><?= h($t['votes_head']) ?></h3>
                            <ul class="wp-votes">
<?php foreach ([1, 2, 3, 0] as $l): ?>
                                <li class="wp-v<?= $l ?><?= $lvl !== null && $l === $lvl ? ' wp-vtop' : '' ?>"><span><?= h($t['levels'][$l]) ?></span><span class="wp-vbar"><i style="width: <?= round($c[$l] * 100 / $max) ?>%"></i></span><b><?= (int)$c[$l] ?></b></li>
<?php endforeach; ?>
                            </ul>
                            <div class="wp-meaning">
<?php if (!empty($res['partial'])): ?>
                                <p class="wp-partial-note"><?= h($t['partial']) ?></p>
<?php endif; ?>
<?php if ($mid): ?>
                                <p><?= h($t['unsettled_help']) ?></p>
<?php endif; ?>
<?php if ($lvl !== null): ?>
                                <h3><?= h(wpFill($t['level_q'], ['level' => $t['levels'][$lvl]])) ?></h3>
                                <p><?= h($t['level_help'][$lvl][$isGame ? 1 : 0]) ?></p>
<?php   if (!$isGame && $lvl > 0): ?>
                                <p class="wp-games-note"><?= h($t['in_games']) ?> <?= h($t['level_help'][$lvl][1]) ?></p>
<?php   endif; ?>
<?php else: ?>
                                <p><?= h($t['disputed_help']) ?></p>
<?php endif; ?>
                                <a href="<?= $t['guide_url'] ?>"><?= h(wpFill($t['what_counts'], ['name' => $name])) ?></a>
                            </div>
                            <a class="wp-sheet-cta" href="<?= h($cta) ?>"><?= h($t['rate_self']) ?></a>
                        </div>
                    </dialog>
<?php
    return ob_get_clean();
}

/**
 * The grade under the title: one icon per category in it, coloured by level (core → passing), so it
 * can be read and quoted at a glance; the rows below hold the breakdown. A split shows the level most
 * raters picked, dashed (like a level only from raters who didn't finish). Each icon opens its panel.
 * Shown for a full result (the visitors', or the AI's until they have one); not for a preliminary one.
 */
function wpGrade(array $r, array $t, $en)
{
    $isAi = !empty($r['ai']) && $r['version'] === null;
    $g = $isAi ? $r['ai'] : $r;
    if ($g['version'] === null || $g['prelim']) return '';
    $items = [];
    foreach ($g['flags'] as $f => $res) {
        if ($res['state'] === 'agreed') { $l = $res['level']; $dash = !empty($res['partial']); }
        else { $l = $res['top'][0]['level']; $dash = true; }
        if ($l > 0) $items[$f] = [$l, $dash, $res['state'] !== 'agreed'];   // a split here is always unsettled (mid)
    }
    uasort($items, fn($a, $b) => $a[0] <=> $b[0]);
    $src = $isAi ? $t['ai_label'] : $t['visitors'] . ' · ' . wpFill($t['ratings'], ['n' => wpShownCount($r)]);
    $out = '';
    if ($items) {
        $out .= '                <ul class="wp-grade">';
        foreach ($items as $f => [$l, $dash, $split]) {
            $label = $t['flag_names'][$f] . ': ' . $t['levels'][$l] . ($split ? ' (' . $t['unsettled'] . ')' : '');
            $out .= '<li><button type="button" class="wp-g' . ($dash ? ' wp-g-dash' : '') . '" data-sheet="sheet-' . $f . '" aria-haspopup="dialog" title="' . h($label) . '">'
                  . '<img src="' . h(wpIcon($f, $l, $en)) . '" alt="' . h($label) . '" width="64" height="64"></button></li>';
        }
        $out .= "</ul>\n";
    } else {
        $src = $t['grade_clear'] . ' · ' . $src;
    }
    return $out . '                <p class="wp-grade-src">' . h($src) . ' · <a href="#rating">' . h($t['grade_details']) . "</a></p>\n";
}

/** The panel an AI-rated category opens: the level, the AI's reason, what the level means. */
function wpAiSheet($f, array $res, $note, $isGame, $en, $cta)
{
    $t = wpText($en);
    $name = $t['flag_names'][$f];
    $l = $res['level'];
    ob_start();
?>
                    <dialog class="wp-sheet" id="sheet-<?= $f ?>" aria-labelledby="sheet-<?= $f ?>-h">
                        <div class="wp-sheet-in">
                            <div class="wp-sheet-head">
                                <img src="<?= h(wpIcon($f, $l, $en)) ?>" alt="" width="60" height="60">
                                <div>
                                    <h2 id="sheet-<?= $f ?>-h"><?= h($name) ?> <span class="wp-flag-level wp-l<?= $l ?>"><?= h($t['levels'][$l]) ?></span></h2>
                                    <p><?= h($t['ai_label']) ?></p>
                                </div>
                                <form method="dialog"><button class="wp-sheet-x" aria-label="<?= h($t['close']) ?>"><svg aria-hidden="true" viewBox="0 0 24 24"><path d="M6 6l12 12M18 6L6 18"/></svg></button></form>
                            </div>
<?php if ($note !== ''): ?>
                            <h3><?= h($t['ai_why']) ?></h3>
                            <p class="wp-ai-why" dir="auto"><?= h($note) ?></p>
<?php endif; ?>
                            <div class="wp-meaning">
                                <h3><?= h(wpFill($t['level_q'], ['level' => $t['levels'][$l]])) ?></h3>
                                <p><?= h($t['level_help'][$l][$isGame ? 1 : 0]) ?></p>
                                <p class="wp-ai-about"><?= h($t['ai_about']) ?> <?= h($t['ai_vary']) ?></p>
                                <a href="<?= $t['guide_url'] ?>"><?= h(wpFill($t['what_counts'], ['name' => $name])) ?></a>
                            </div>
                            <a class="wp-sheet-cta" href="<?= h($cta) ?>"><?= h($t['rate_self']) ?></a>
                        </div>
                    </dialog>
<?php
    return ob_get_clean();
}

/** After visitors have a result: the AI rating folded into one line that opens to its levels. */
function wpAiFold(array $ai, $isGame, $en)
{
    $t = wpText($en);
    $in = array_filter($ai['flags'], fn($res) => $res['level'] > 0);
    uasort($in, fn($a, $b) => $a['level'] <=> $b['level']);
    $given = array_filter($ai['badges'], fn($b) => $b['given']);
    $out = '<details class="wp-ai-fold"><summary>' . h($t['ai_fold']) . '</summary>'
         . '<p class="wp-ai-about">' . h($t['ai_about']) . ' ' . h($t['ai_vary']) . '</p><ul class="wp-chips wp-ai-chips">';
    foreach ($in as $f => $res) {
        $note = aiNote($ai, $f, $en);
        $out .= '<li' . ($note !== '' ? ' title="' . h($note) . '"' : '') . '><img src="' . h(wpIcon($f, $res['level'], $en)) . '" alt="" width="24" height="24" loading="lazy">'
              . h($t['flag_names'][$f]) . ' <span class="wp-flag-level wp-l' . $res['level'] . '">' . h($t['levels'][$res['level']]) . '</span></li>';
    }
    if (!$in) $out .= '<li>' . h($t['all_clear_ai']) . '</li>';
    foreach ($given as $b => $res) {
        $out .= '<li class="wp-ai-badge"><img src="' . h(wpIcon($b, 0, $en)) . '" alt="" width="24" height="24" loading="lazy">' . h($t['badge_names'][$b]) . '</li>';
    }
    return $out . '</ul></details>';
}

/**
 * The community result in the short form js/fit.js reads (data-fit="…"): "sex:0 magic:1 gore:0/3".
 * id:level when agreed (0 = not in it), id:a/b for a disputed one (its top two levels), id:? not known yet
 * (a preliminary result). "" = no result yet.
 */
function wpFitAttr(array $r)
{
    if ($r['version'] === null) return '';
    $out = [];
    foreach ($r['flags'] as $f => $res) {
        $out[] = $f . ':' . ($res['state'] === 'agreed' ? $res['level'] : $res['top'][0]['level'] . '/' . $res['top'][1]['level']);
    }
    // A preliminary result only lists what was seen: the rest isn't known yet ("?")
    if ($r['prelim']) foreach ($r['ids'] as $f) if (!isset($r['flags'][$f])) $out[] = "$f:?";
    return implode(' ', $out);
}

// ── Page frame (work pages, library, my filter) ─────────────────────────────

const WP_TAB_ICONS = [
    'library' => '<path d="M4 5h4v15H4zM10 5h4v15h-4zM16.5 6l3.5-1 3 14-3.5 1z"/>',
    'search'  => '<circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/>',
    'card'    => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M12 9v6M9 12h6"/>',
    'filter'  => '<path d="M4 7h10M18 7h2M4 17h4M12 17h8"/><circle cx="16" cy="7" r="2"/><circle cx="10" cy="17" r="2"/>',
];

/**
 * The page around the content: head, top bar (desktop links), and on phones a tab bar at the bottom.
 * $o: en, title, desc, ar / enp (the page's Arabic and English paths), og (image), card (twitter card),
 *     css / js (extra local files), active (library | search | filter | ''), robots (bool: may index).
 * Returns [top, bottom]; the content goes between them.
 */
function wpShell(array $o)
{
    $en = $o['en'];
    $t = wpText($en);
    $self = $en ? $o['enp'] : $o['ar'];
    $p = $en ? '/en' : '';
    $nav = $t['nav'];
    $active = $o['active'] ?? '';
    $cur = fn($k) => $k === $active ? ' aria-current="page"' : '';
    $links = ['library' => "$p/library", 'filter' => "$p/my-filter", 'guide' => $t['guide_url'], 'about' => "$p/about"];
    $tabs = ['library' => "$p/library", 'search' => "$p/library?search=1", 'card' => $t['home'], 'filter' => "$p/my-filter"];

    ob_start();
?>
<!DOCTYPE html>
<html lang="<?= $t['lang'] ?>" dir="<?= $t['dir'] ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= h($o['title']) ?></title>
    <meta name="description" content="<?= h($o['desc']) ?>">
<?php if (empty($o['robots'])): ?>
    <meta name="robots" content="noindex">
<?php endif; ?>
    <link rel="canonical" href="<?= h(SITE_URL . $self) ?>">
    <link rel="alternate" hreflang="ar" href="<?= h(SITE_URL . $o['ar']) ?>">
    <link rel="alternate" hreflang="en" href="<?= h(SITE_URL . $o['enp']) ?>">
    <link rel="alternate" hreflang="x-default" href="<?= h(SITE_URL . $o['ar']) ?>">
    <meta name="theme-color" content="#0e1014">
    <script src="<?= wpAsset('/js/theme.js') ?>"></script>
    <meta property="og:site_name" content="<?= h($t['site']) ?>">
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?= h($o['title']) ?>">
    <meta property="og:description" content="<?= h($o['desc']) ?>">
    <meta property="og:url" content="<?= h(SITE_URL . $self) ?>">
    <meta property="og:image" content="<?= h($o['og'] ?? SITE_URL . '/assets/og/muhafid-' . $t['lang'] . '.jpg') ?>">
<?php if (!empty($o['og_size'])): ?>
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:type" content="image/jpeg">
<?php endif; ?>
    <meta name="twitter:card" content="<?= h($o['card'] ?? 'summary_large_image') ?>">
    <link rel="icon" type="image/png" href="<?= wpAsset('/assets/favicon.png') ?>">
    <link rel="preload" href="/assets/fonts/Handjet-Bold.ttf" as="font" type="font/ttf" crossorigin>
    <link rel="preload" href="/assets/fonts/Handjet-Regular.ttf" as="font" type="font/ttf" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Silkscreen:wght@400;700&family=JetBrains+Mono:wght@400;500;700&family=<?= $en ? 'IBM+Plex+Sans' : 'IBM+Plex+Sans+Arabic' ?>:wght@400;500;600&display=fallback" rel="stylesheet">
    <link rel="stylesheet" href="<?= wpAsset('/style.v3.css') ?>">
<?php if ($en): ?>
    <link rel="stylesheet" href="<?= wpAsset('/ltr.css') ?>">
<?php endif; ?>
    <link rel="stylesheet" href="<?= wpAsset('/library.css') ?>">
<?php foreach ($o['css'] ?? [] as $css): ?>
    <link rel="stylesheet" href="<?= wpAsset($css) ?>">
<?php endforeach; ?>
    <link rel="stylesheet" href="<?= wpAsset('/header.css') ?>">
    <script src="<?= wpAsset('/js/zoom.js') ?>"></script>
<?php foreach ($o['js'] ?? [] as $js): ?>
    <script type="module" src="<?= wpAsset($js) ?>"></script>
<?php endforeach; ?>
</head>
<body class="wp-body">
    <div class="fx-wrap">
        <header class="topbar fx">
            <div class="fx-row">
                <div class="fx-brand">
                    <a href="<?= $t['home'] ?>" class="fx-home"><img src="<?= wpAsset('/assets/LOGO.png') ?>" alt="CCCC" class="brand-logo"></a>
                    <div class="brand-meta">
                        <div class="brand-ar"><?= $en ? '<span>Conservative Classification</span> <span>of Creative Content</span>' : '<span>التصنيف المحافظ</span> <span>للمحتوى الإبداعي</span>' ?></div>
                        <div class="fx-url">MUHAFID.COM</div>
                    </div>
                </div>
                <nav class="fx-nav" aria-label="<?= h($nav['label']) ?>">
<?php foreach ($links as $k => $href): ?>
                    <a href="<?= h($href) ?>"<?= $cur($k) ?>><?= h($nav[$k]) ?></a>
<?php endforeach; ?>
                </nav>
                <div class="fx-keys">
                    <a class="fx-cta" href="<?= $t['home'] ?>"><?= h($nav['card']) ?></a>
                    <a class="fx-key" href="<?= $p ?>/library?search=1"<?= $cur('search') ?> aria-label="<?= h($nav['search']) ?>" title="<?= h($nav['search']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg></a>
                    <details class="fx-menu">
                        <summary class="fx-key" aria-label="<?= h($nav['menu']) ?>" title="<?= h($nav['menu']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg></summary>
                        <nav class="fx-sheet" aria-label="<?= h($nav['label']) ?>">
                            <a href="<?= $t['home'] ?>"><?= h($nav['card']) ?></a>
<?php foreach ($links as $k => $href): ?>
                            <a href="<?= h($href) ?>"<?= $cur($k) ?>><?= h($nav[$k]) ?></a>
<?php endforeach; ?>
                        </nav>
                    </details>
                    <!-- Accounts (later): the sign-in key, then the signed-in avatar -->
                    <button type="button" class="fx-key fx-theme" aria-label="<?= h($nav['theme']) ?>" title="<?= h($nav['theme']) ?>"><svg class="fx-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M2.5 12h2M19.5 12h2M5.3 5.3l1.4 1.4M17.3 17.3l1.4 1.4M5.3 18.7l1.4-1.4M17.3 6.7l1.4-1.4"/></svg><svg class="fx-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 14.5A8 8 0 1 1 9.5 4a6.5 6.5 0 0 0 10.5 10.5z"/></svg></button>
                    <button type="button" class="fx-key fx-avatar" data-account hidden aria-label="<?= h($nav['signin']) ?>" title="<?= h($nav['signin']) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8.5" r="3.6"/><path d="M5 20c.8-3.6 3.6-5.6 7-5.6s6.2 2 7 5.6"/></svg></button>
                </div>
            </div>
            <div class="fx-spec"><a class="fx-lang" href="<?= h($en ? $o['ar'] : $o['enp']) ?>" lang="<?= $en ? 'ar' : 'en' ?>" hreflang="<?= $en ? 'ar' : 'en' ?>"><?= $t['other'] ?></a></div>
        </header>
    </div>
    <div class="wp-shell">
<?php
    $top = ob_get_clean();
    ob_start();
?>
    </div>
    <nav class="tabbar" aria-label="<?= h($nav['label']) ?>">
<?php foreach ($tabs as $k => $href): ?>
        <a href="<?= h($href) ?>"<?= $cur($k) ?>><svg aria-hidden="true" viewBox="0 0 24 24"><?= WP_TAB_ICONS[$k] ?></svg><?= h($nav[$k]) ?></a>
<?php endforeach; ?>
    </nav>
</body>
</html>
<?php
    return [$top, ob_get_clean()];
}

// ── The page ─────────────────────────────────────────────────────────────────

function renderWorkPage(array $w, array $r, $d, $en)
{
    $t = wpText($en);
    $type = $w['content_type'];
    $id = (int)$w['id'];
    $title = $w['title'];
    $arPath = workPath($type, $id, $title, false);
    $enPath = workPath($type, $id, $title, true);
    $self = $en ? $enPath : $arPath;
    $pageTitle = "$title {$t['title_suffix']}";
    $source = wpSource($type, $w['content_id']);
    if ($source && !empty($d['url'])) $source[1] = $d['url'];

    $d = is_array($d) ? $d : emptyDetails();
    $cover = wpImage($d['cover'] ?? null);
    $banner = wpImage($d['banner'] ?? null);
    $facts = wpFacts($type, $d['facts'] ?? [], $t);
    $genres = array_map(fn($g) => wpGenre($g, $en), $d['genres'] ?? []);
    // Synopsis: the page's language if we have it, else the other one (marked with its language)
    $syn = $d['synopsis'] ?? [];
    $synLang = $en ? (!empty($syn['en']) ? 'en' : (!empty($syn['ar']) ? 'ar' : null))
                   : (!empty($syn['ar']) ? 'ar' : (!empty($syn['en']) ? 'en' : null));
    $synText = $synLang ? $syn[$synLang] : '';
    $synMachine = $synLang === 'ar' && !$en && !empty($syn['ar_machine']);
    $desc = $synText !== '' ? mb_substr(preg_replace('/\s+/u', ' ', $synText), 0, 155) . (mb_strlen($synText) > 155 ? '…' : '')
                            : wpFill($t['desc'], ['title' => $title]);
    $year = !empty($d['year']) ? (int)$d['year'] : null;
    $keyline = wpKeyline($type, $d['facts'] ?? [], $facts, $t);
    $backdrop = $banner ?: $cover;   // no banner: the cover, blurred
    $synLong = mb_strlen($synText) > 200;   // capped at a few lines in the hero (work.css .wp-clamp); js/sheet.js drops the "read more" if it all fits
    // The tool, opened on this work: it searches the title and picks the result with this source id (js/app.js)
    $ogImage = ogImageUrl($id, ogSpec($w, $r, $d, $en));
    $cta = $t['home'] . '?' . http_build_query(['type' => $type, 'id' => $w['link_id'] ?? $w['content_id'], 'q' => mb_substr($title, 0, 100)], '', '&', PHP_QUERY_RFC3986);

    [$top, $bottom] = wpShell([
        'en' => $en, 'title' => $pageTitle, 'desc' => $desc, 'ar' => $arPath, 'enp' => $enPath,
        // Link preview: the drawn image with the rating (lib/ogimage.php) once there is a result; before
        // that, the cover (or the site's image)
        'og' => $ogImage ?? $cover ?? SITE_URL . '/assets/og/muhafid-' . $t['lang'] . '.jpg',
        'card' => $ogImage || !$cover ? 'summary_large_image' : 'summary', 'og_size' => $ogImage !== null,
        'css' => ['/work.css'], 'js' => ['/js/fit.js', '/js/sheet.js'], 'active' => 'library', 'robots' => WORK_PAGES_INDEXABLE,
    ]);
    ob_start();
    echo $top;
?>
        <main class="wp">
            <section class="wp-hero<?= $backdrop ? ' wp-has-banner' : '' ?><?= $banner ? '' : ' wp-blur' ?><?= $cover ? '' : ' wp-nocover' ?>"<?= $backdrop ? ' style="--wp-banner: url(\'' . h($backdrop) . '\')"' : '' ?>>
<?php if ($cover): ?>
                <img class="wp-cover" src="<?= h($cover) ?>" alt="<?= h($title) ?>" width="230" height="345">
<?php endif; ?>
                <div class="wp-headtext">
                    <p class="wp-type"><?= h($t['types'][$type]) ?><?= $year ? ' · ' . $year : '' ?></p>
                    <h1 dir="auto"><?= h($title) ?></h1>
<?php if (!empty($d['alt'])): ?>
                    <p class="wp-alt" dir="auto"><?= h(implode(' · ', array_slice($d['alt'], 0, 2))) ?></p>
<?php endif; ?>
                </div>
<?php if ($keyline): ?>
                <ul class="wp-keyline"><?php foreach ($keyline as [$kind, $k]): ?><li class="wp-k-<?= $kind ?>"><bdi><?= h($k) ?></bdi></li><?php endforeach; ?></ul>
<?php endif; ?>
<?php if ($synText !== ''): ?>
                <div class="wp-herosyn" id="story">
<?php   if ($synLong): ?>
                    <input type="checkbox" id="wp-more" class="wp-more-box">
<?php   endif; ?>
                    <div class="wp-syn<?= $synLong ? ' wp-clamp' : '' ?>" lang="<?= $synLang ?>" dir="<?= $synLang === 'ar' ? 'rtl' : 'ltr' ?>"><?= wpParagraphs($synText) ?></div>
<?php   if ($synLong || $synMachine): ?>
                    <p class="wp-syn-foot"><?php if ($synLong): ?><label for="wp-more" class="wp-more"><span class="wp-more-open"><?= h($t['read_more']) ?></span><span class="wp-more-close"><?= h($t['read_less']) ?></span></label><?php endif; ?><?php if ($synMachine): ?><small class="wp-machine"><?= h($t['machine']) ?></small><?php endif; ?></p>
<?php   endif; ?>
                </div>
<?php endif; ?>
<?= wpGrade($r, $t, $en) ?>
<?php $fitR = !empty($r['ai']) && $r['version'] === null ? $r['ai'] : $r;   // what the page shows: visitors', else the AI's ?>
                <p class="wp-actions">
                    <a class="wp-cta" href="<?= h($cta) ?>"><?= h($t['cta']) ?></a>
<?php if ($fitR['version'] !== null): ?>
                    <a class="fit-chip" data-fit="<?= h(wpFitAttr($fitR)) ?>" hidden></a>
<?php endif; ?>
                </p>
            </section>

<?php $tabs = array_filter(['rating' => true, 'details' => $facts || $genres]); ?>
<?php if (count($tabs) > 1): ?>
            <nav class="wp-tabs" aria-label="<?= h($t['rating_head']) ?>">
<?php   foreach (array_keys($tabs) as $k): ?>
                <a href="#<?= $k ?>"><?= h($t['tabs'][$k]) ?></a>
<?php   endforeach; ?>
            </nav>
<?php endif; ?>
            <div class="wp-cols">
                <div class="wp-main">
                    <section class="wp-sec wp-rating" id="rating">
                        <div class="wp-sec-head">
                            <h2><?= h($t['rating_head']) ?></h2>
                            <span class="wp-count"><?= h($t['visitors']) ?> · <?= h(wpShownCount($r) ? wpFill($t['ratings'], ['n' => wpShownCount($r)]) : $t['no_ratings']) ?></span>
                        </div>
<?php
        // Until visitors have a result, the AI rating (if any) takes its place; then it folds into one line
        $ai = $r['ai'] ?? null;
        $isAi = $ai && $r['version'] === null;
        $vis = $r;
        if ($isAi) $r = $ai;
?>
<?php if ($r['version'] === null): ?>
                        <p class="wp-note"><?= h(wpFill($t['more'], ['n' => $r['current_n'], 'min' => COMMUNITY_MIN_VOTES])) ?></p>
<?php else: ?>
<?php   if ($isAi): ?>
                        <p class="wp-ai-note"><b><?= h($t['ai_label']) ?></b> · <?= h($vis['current_n'] > 0 ? wpFill($t['ai_some'], ['n' => $vis['current_n'], 'min' => COMMUNITY_MIN_VOTES]) : $t[$vis['total'] ? 'ai_wait' : 'ai_none']) ?> <?= h($t['ai_vary']) ?></p>
<?php   elseif ($r['prelim']): ?>
                        <p class="wp-note"><?= h(wpFill($t['more'], ['n' => $r['current_n'], 'min' => COMMUNITY_MIN_VOTES])) ?></p>
<?php   endif; ?>
<?php
        // What's in it (core → passing, disputed last) as rows; what isn't as small chips
        $present = array_filter($r['flags'], fn($res) => $res['state'] !== 'agreed' || $res['level'] !== 0);
        $absent = array_diff_key($r['flags'], $present);
        $rank = fn($res) => $res['state'] === 'agreed' ? $res['level'] : (!empty($res['mid']) ? $res['level'] + .5 : 9);
        uasort($present, fn($a, $b) => $rank($a) <=> $rank($b));
        $given = array_filter($r['badges'], fn($b) => $b['given']);
        // Most ratings predate new content: said once, next to the first "isn't in it" part shown
        $since = $isAi || empty($r['since']) ? '' : ' <span class="wp-since">· ' . h(isset($r['since']['season'])
            ? wpFill($t['since_season'], ['n' => $r['since']['season'] - 1]) : $t['since_end']) . '</span>';
?>
<?php   if ($present): ?>
                        <ul class="wp-flags">
<?php     foreach ($present as $f => $res): ?>
<?php       $agreed = $res['state'] === 'agreed'; $mid = !$agreed && !empty($res['mid']); ?>
                            <li><button type="button" class="wp-flag wp-<?= $agreed || $mid ? 'l' . $res['level'] : 'disputed' ?><?= $mid ? ' wp-unsettled' : '' ?><?= !empty($res['partial']) ? ' wp-partial' : '' ?><?= $isAi ? ' wp-flag-ai' : '' ?>" data-sheet="sheet-<?= $f ?>" aria-haspopup="dialog">
                                <img<?= $agreed || $mid ? '' : ' class="ic-plain"' ?> src="<?= h(wpIcon($f, $agreed || $mid ? $res['level'] : null, $en)) ?>" alt="" width="56" height="56" loading="lazy">
                                <span class="wp-flag-name"><?= h($t['flag_names'][$f]) ?></span>
<?php       if ($isAi): ?>
                                <span class="wp-flag-level"><?= h($t['levels'][$res['level']]) ?></span>
<?php       elseif ($agreed || $mid): ?>
                                <span class="wp-flag-pct"><?= h(wpFill($t['agree'], ['k' => $res['counts'][$res['level']], 'n' => $res['of']])) ?><?= $mid ? ' · ' . h($t['unsettled']) : '' ?></span>
                                <span class="wp-flag-level"><?= h($t['levels'][$res['level']]) ?></span>
<?php       else: ?>
                                <span class="wp-flag-pct"><?= h(wpFill($t['split'], ['a' => $t['levels'][$res['top'][0]['level']], 'ka' => $res['counts'][$res['top'][0]['level']],
                                    'b' => $t['levels'][$res['top'][1]['level']], 'kb' => $res['counts'][$res['top'][1]['level']]])) ?></span>
                                <span class="wp-flag-level"><?= h($t['disputed']) ?></span>
<?php       endif; ?>
                                <?= $isAi ? '' : wpVoteBar($res['counts']) ?>
                            </button></li>
<?php     endforeach; ?>
                        </ul>
<?php   elseif (!$r['prelim']): ?>
                        <p class="wp-clear"><?= h($t[$isAi ? 'all_clear_ai' : 'all_clear']) ?><?= $since ?></p><?php $since = ''; ?>
<?php   endif; ?>
<?php   if ($absent && $present): ?>
                        <h3><?= h($t['absent']) ?><?= $since ?></h3><?php $since = ''; ?>
                        <ul class="wp-chips wp-absent">
<?php     foreach ($absent as $f => $res): ?>
                            <li<?= $isAi ? '' : ' title="' . h(wpFill($t['agree'], ['k' => $res['counts'][0], 'n' => $res['of']])) . '"' ?>><img class="ic-plain" src="<?= h(wpIcon($f, null, $en)) ?>" alt="" width="24" height="24" loading="lazy"><?= h($t['flag_names'][$f]) ?></li>
<?php     endforeach; ?>
                        </ul>
<?php   endif; ?>
<?php   if ($given): ?>
                        <h3><?= h($t['exceptions']) ?><?= $since ?></h3><?php $since = ''; ?>
                        <ul class="wp-chips wp-badges">
<?php     foreach ($given as $b => $res): ?>
                            <li<?= $isAi ? '' : ' title="' . h(wpFill($t['agree'], ['k' => $res['k'], 'n' => $res['of']])) . '"' ?>><img src="<?= h(wpIcon($b, 0, $en)) ?>" alt="" width="28" height="28" loading="lazy"><?= h($t['badge_names'][$b]) ?></li>
<?php     endforeach; ?>
                        </ul>
<?php   endif; ?>
<?php endif; ?>
<?php if ($ai && !$isAi) echo wpAiFold($ai, $type === 'game', $en); ?>
                        <p class="wp-help"><a href="<?= $t['guide_url'] ?>"><?= h($t['guide']) ?></a></p>
                    </section>
<?php if ($r['version'] !== null) foreach ($present as $f => $res) echo $isAi ? wpAiSheet($f, $res, aiNote($ai, $f, $en), $type === 'game', $en, $cta)
                                                                          : wpSheet($f, $res, $r['votes'], $type === 'game', $en, $cta); ?>

                </div>

<?php if ($facts || $genres): ?>
                <aside class="wp-info" id="details">
<?php   if ($facts): ?>
                    <h2><?= h($t['details']) ?></h2>
                    <dl class="wp-facts">
<?php     foreach ($facts as [$label, $value]): ?>
                        <div><dt><?= h($label) ?></dt><dd><bdi><?= h($value) ?></bdi></dd></div>
<?php     endforeach; ?>
                    </dl>
<?php   endif; ?>
<?php   if ($genres): ?>
                    <h2><?= h(is_array($t['genres']) ? ($t['genres'][$type] ?? reset($t['genres'])) : $t['genres']) ?></h2>
                    <ul class="wp-genres">
<?php     foreach ($genres as $g): ?>
                        <li dir="auto"><?= h($g) ?></li>
<?php     endforeach; ?>
                    </ul>
<?php   endif; ?>
                </aside>
<?php endif; ?>
            </div>
        </main>

        <footer class="wp-foot">
<?php if ($source): ?>
            <p><?= wpFill(h($t['source']), ['src' => '<a href="' . h($source[1]) . '" target="_blank" rel="noopener">' . h($source[0]) . '</a>']) ?></p>
<?php endif; ?>
<?php if ($cover && str_starts_with($cover, 'https://cdn2.steamgriddb.com/')): ?>
            <p><?= wpFill(h($t['cover_by']), ['src' => '<a href="https://www.steamgriddb.com" target="_blank" rel="noopener">SteamGridDB</a>']) ?></p>
<?php endif; ?>
<?php if ($source && $source[0] === 'TMDB'): ?>
            <p><?= h($t['tmdb']) ?></p>
<?php endif; ?>
        </footer>
<?php
    echo $bottom;
    return ob_get_clean();
}
