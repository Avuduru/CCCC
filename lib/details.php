<?php
// A work's details for its public page (cover, dates, episodes, synopsis…), fetched from its source
// and kept in work_details for a week (data/migrations/005). Images are never stored: the page links
// to the source's image server. Included by lib/workpage.php; never served (Caddyfile blocks /lib).
//
// Stored shape (DETAILS_VERSION 2), all optional except the keys listed in emptyDetails():
//   cover, banner      image URLs at the source
//   alt                other titles (native, romaji, original)
//   year               first year (int)
//   facts              key => value. Values are plain numbers/strings, ISO dates ('2023-09-29',
//                      '2023-09', '2023'), lists of names, or codes (status, format, season, source)
//                      that lib/workpage.php translates.
//   genres             names as the source writes them (English)
//   synopsis           ['en' => …, 'ar' => …] plain text; 'ar_machine' => true when we translated it
//   url                the work's page at the source
//   partial            true when part of it couldn't be fetched (retried within the hour)
//   gr                 books only: the one Goodreads look-up for this book (lib/books.php), kept across refreshes so
//                      Goodreads is read once per book: ['at' => 'Y-m-d', 'synopsis' => …, 'cover' => …] (empty when it had nothing)
//   seasons_aired      TMDB tv only: [[season number, 'Y-m-d' start], …] of the seasons that started airing
//                      (TMDB also lists planned seasons with planned dates); read by lib/workpage.php
//                      (wpNewContent). Missing in copies stored before it: no note until the weekly refresh.

const DETAILS_VERSION = 2;   // 2: source notes cut from synopses
const DETAILS_TTL = 7 * 86400;        // refetch after a week
const DETAILS_RETRY = 3600;           // a failed first fetch is retried after an hour

function emptyDetails()
{
    return ['v' => DETAILS_VERSION, 'alt' => [], 'facts' => [], 'genres' => [], 'synopsis' => []];
}

/**
 * The details for a work row (id, content_type, content_id, title), or null if none could be
 * fetched yet. Uses the stored copy while it's younger than a week; refetches otherwise and keeps
 * the old copy if the source fails.
 */
function workDetails(PDO $pdo, array $w)
{
    $old = null;
    $age = PHP_INT_MAX;
    try {
        $s = $pdo->prepare("SELECT data, TIMESTAMPDIFF(SECOND, fetched_at, NOW()) AS age FROM work_details WHERE work_id = ?");
        $s->execute([$w['id']]);
        if ($row = $s->fetch(PDO::FETCH_ASSOC)) {
            $old = json_decode($row['data'], true);
            $age = (int)$row['age'];
        }
    } catch (PDOException $e) {
        error_log('CCCC work_details read: ' . $e->getMessage());   // table missing: fetch, don't store
    }
    $usable = is_array($old) && ($old['v'] ?? 0) === DETAILS_VERSION;
    // Fresh copy, or a failure noted less than an hour ago (stored aged so it expires then)
    if ($age < DETAILS_TTL && ($usable || $old === false)) return $usable ? $old : null;

    $new = fetchDetails($w['content_type'], $w['content_id'], $w['title'], $usable ? $old : null);
    if ($new) {
        // Part of it missing (a second call failed): keep it, but try again within the hour
        storeDetails($pdo, $w['id'], $new, !empty($new['partial']) ? DETAILS_TTL - DETAILS_RETRY : 0);
        return $new;
    }
    // Source failed: keep the old copy another hour (or remember the failure for an hour)
    storeDetails($pdo, $w['id'], $usable ? $old : false, DETAILS_TTL - DETAILS_RETRY);
    return $usable ? $old : null;
}

function storeDetails(PDO $pdo, $workId, $data, $agedBy)
{
    try {
        $pdo->prepare("INSERT INTO work_details (work_id, data, fetched_at) VALUES (?, ?, NOW() - INTERVAL ? SECOND)
                       ON DUPLICATE KEY UPDATE data = VALUES(data), fetched_at = VALUES(fetched_at)")
            ->execute([$workId, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int)$agedBy]);
    } catch (PDOException $e) {
        error_log('CCCC work_details write: ' . $e->getMessage());
    }
}

/** GET/POST JSON. Returns the decoded body, or null on any failure (status ≠ 200, bad JSON). */
function detHttp($url, $headers = [], $post = null, $timeout = 8, $connect = 3)
{
    $ch = curl_init($url);
    $verify = getenv('APP_ENV') !== 'local';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => $connect,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
        CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        CURLOPT_USERAGENT => 'muhafid.com work pages', CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $post); }
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $code !== 200) return null;
    $d = json_decode($body, true);
    return is_array($d) ? $d : null;
}

/** Fetch and normalize a work's details from its source; null if the source can't be read. */
function fetchDetails($type, $cid, $title, $old = null)
{
    $d = null;
    if ($type === 'anime' || $type === 'manga') {
        if (preg_match('/^kitsu:(\d+)$/', $cid, $m)) $d = detKitsu($type, (int)$m[1]);
        elseif (preg_match('/^anilist:(\d+)$/', $cid, $m)) $d = detAniList($type, (int)$m[1], null);
        elseif (preg_match('/^(?:mal:)?(\d+)$/', $cid, $m)) $d = detAniList($type, null, (int)$m[1]);
    } elseif ($type === 'movie' || $type === 'tv') {
        if (ctype_digit($cid)) $d = detTmdb($type, $cid);
    } elseif ($type === 'game') {
        if (preg_match('/^[a-z0-9-]{1,200}$/i', $cid)) $d = detRawg($cid, $title);
    } elseif ($type === 'book') {
        require_once __DIR__ . '/books.php';
        if (preg_match('#^/works/OL\d+W$#', $cid)) $d = detOpenLibrary($cid);
        elseif (preg_match(BOOK_ID_RE, $cid)) $d = detBook($cid);
    }
    if (!$d) return null;
    $d = array_replace(emptyDetails(), $d);
    if ($type === 'book') $d = detBookGaps($d, $old, $title);
    // Arabic synopsis: the source's own if it has one, else a machine translation (marked as such)
    if (empty($d['synopsis']['ar']) && !empty($d['synopsis']['en'])) {
        $ar = detTranslate($d['synopsis']['en']);
        if ($ar !== null) { $d['synopsis']['ar'] = $ar; $d['synopsis']['ar_machine'] = true; }
    }
    return $d;
}

function detDate($y, $m = null, $d = null)
{
    if (!$y) return null;
    return sprintf('%04d', $y) . ($m ? sprintf('-%02d', $m) . ($d ? sprintf('-%02d', $d) : '') : '');
}

/** Source synopsis text -> plain paragraphs (drops HTML, "(Source: …)" notes, markdown links). */
function detCleanText($s)
{
    $s = preg_replace('#<br\s*/?>#i', "\n", (string)$s);
    $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = preg_split('/\n-{3,}/', $s)[0];
    $s = preg_replace('/\[([^\]]+)\]\((?:[^)]+)\)/', '$1', $s);
    $s = preg_replace('/\[([^\]]+)\]\[\d+\]/', '$1', $s);
    $s = preg_replace('/^\s*\[\d+\]:.*$/m', '', $s);
    // Cut the credit line and anything after it (AniList/MAL put "(Source: …)" then "Notes: …"), and note blocks
    $s = preg_split('/\n?[ \t]*\((?:Source|Written by)\b[^)]*\)/i', trim($s))[0];
    $s = preg_split('/\n[ \t]*(?:Notes?|Note\s*\d*)\s*:/i', $s)[0];
    $s = preg_replace("/[ \t]+\n/", "\n", $s);
    return trim(preg_replace("/\n{3,}/", "\n\n", $s));
}

function detAniList($type, $id, $idMal)
{
    $q = 'query($id:Int,$idMal:Int,$t:MediaType){Media(id:$id,idMal:$idMal,type:$t){
        id title{romaji english native} format status episodes duration chapters volumes
        season seasonYear startDate{year month day} endDate{year month day}
        coverImage{extraLarge large} bannerImage genres source countryOfOrigin siteUrl description(asHtml:false)
        studios(isMain:true){nodes{name}}
        staff(perPage:8,sort:RELEVANCE){edges{role node{name{full}}}} }}';
    $vars = ['t' => strtoupper($type)] + ($id ? ['id' => $id] : ['idMal' => $idMal]);
    $r = detHttp('https://graphql.anilist.co', ['Content-Type: application/json', 'Accept: application/json'],
        json_encode(['query' => $q, 'variables' => $vars]));
    $m = $r['data']['Media'] ?? null;
    if (!$m) return null;
    $t = $m['title'] ?? [];
    $main = ($t['english'] ?? '') ?: ($t['romaji'] ?? '');
    $alt = array_values(array_unique(array_filter([$t['romaji'] ?? '', $t['native'] ?? ''], fn($x) => $x && $x !== $main)));
    $f = [
        'format' => $m['format'] ?? null, 'status' => $m['status'] ?? null,
        'start' => detDate($m['startDate']['year'] ?? null, $m['startDate']['month'] ?? null, $m['startDate']['day'] ?? null),
        'end' => detDate($m['endDate']['year'] ?? null, $m['endDate']['month'] ?? null, $m['endDate']['day'] ?? null),
        'source' => $m['source'] ?? null, 'country' => $m['countryOfOrigin'] ?? null,
    ];
    if ($type === 'anime') {
        $f += ['episodes' => $m['episodes'] ?? null, 'duration' => $m['duration'] ?? null,
               'season' => ($m['season'] ?? null) && ($m['seasonYear'] ?? null) ? $m['season'] . ' ' . $m['seasonYear'] : null,
               'studios' => array_column($m['studios']['nodes'] ?? [], 'name')];
    } else {
        $authors = [];
        foreach ($m['staff']['edges'] ?? [] as $e) {
            if (preg_match('/^(Story|Art|Original Creator)/i', $e['role'] ?? '')) $authors[] = $e['node']['name']['full'] ?? '';
        }
        $f += ['chapters' => $m['chapters'] ?? null, 'volumes' => $m['volumes'] ?? null,
               'authors' => array_values(array_unique(array_filter($authors)))];
    }
    return [
        'cover' => $m['coverImage']['extraLarge'] ?? ($m['coverImage']['large'] ?? null),
        'banner' => $m['bannerImage'] ?? null,
        'alt' => $alt, 'year' => $m['startDate']['year'] ?? ($m['seasonYear'] ?? null),
        'facts' => array_filter($f, fn($v) => $v !== null && $v !== [] && $v !== ''),
        'genres' => $m['genres'] ?? [],
        'synopsis' => ['en' => detCleanText($m['description'] ?? '')],
        'url' => $m['siteUrl'] ?? null,
    ];
}

function detKitsu($type, $id)
{
    $r = detHttp("https://kitsu.io/api/edge/$type/$id?include=categories&fields%5Bcategories%5D=title", ['Accept: application/vnd.api+json']);
    $a = $r['data']['attributes'] ?? null;
    if (!$a) return null;
    $status = ['finished' => 'FINISHED', 'current' => 'RELEASING', 'upcoming' => 'NOT_YET_RELEASED', 'tba' => 'NOT_YET_RELEASED', 'unreleased' => 'NOT_YET_RELEASED'][$a['status'] ?? ''] ?? null;
    $f = ['format' => isset($a['subtype']) ? strtoupper($a['subtype']) : null, 'status' => $status,
          'start' => $a['startDate'] ?? null, 'end' => $a['endDate'] ?? null];
    $f += $type === 'anime'
        ? ['episodes' => $a['episodeCount'] ?? null, 'duration' => $a['episodeLength'] ?? null]
        : ['chapters' => $a['chapterCount'] ?? null, 'volumes' => $a['volumeCount'] ?? null];
    $genres = [];
    foreach ($r['included'] ?? [] as $inc) if (($inc['type'] ?? '') === 'categories') $genres[] = $inc['attributes']['title'] ?? '';
    $titles = $a['titles'] ?? [];
    $main = ($titles['en'] ?? '') ?: ($a['canonicalTitle'] ?? '');
    return [
        'cover' => $a['posterImage']['large'] ?? null, 'banner' => $a['coverImage']['large'] ?? null,
        'alt' => array_values(array_unique(array_filter([$titles['en_jp'] ?? '', $titles['ja_jp'] ?? ''], fn($x) => $x && $x !== $main))),
        'year' => !empty($a['startDate']) ? (int)substr($a['startDate'], 0, 4) : null,
        'facts' => array_filter($f, fn($v) => $v !== null && $v !== ''),
        'genres' => array_slice(array_values(array_filter($genres)), 0, 8),
        'synopsis' => ['en' => detCleanText($a['synopsis'] ?? '')],
        'url' => "https://kitsu.app/$type/$id",
    ];
}

function detTmdb($type, $id)
{
    $key = getenv('TMDB_KEY');
    if (!$key) return null;
    $append = $type === 'movie' ? 'credits,translations' : 'translations';
    $m = detHttp("https://api.themoviedb.org/3/$type/$id?api_key=" . urlencode($key) . "&language=en-US&append_to_response=$append");
    if (!$m || empty($m['id'])) return null;
    $ar = '';
    foreach ($m['translations']['translations'] ?? [] as $tr) {
        if (($tr['iso_639_1'] ?? '') === 'ar' && !empty($tr['data']['overview'])) { $ar = $tr['data']['overview']; break; }
    }
    $names = fn($list) => array_values(array_filter(array_map(fn($x) => $x['name'] ?? '', $list ?? [])));
    $img = fn($p, $size) => $p ? "https://image.tmdb.org/t/p/$size$p" : null;
    if ($type === 'movie') {
        $directors = array_values(array_unique(array_map(fn($c) => $c['name'],
            array_filter($m['credits']['crew'] ?? [], fn($c) => ($c['job'] ?? '') === 'Director'))));
        $f = ['released' => $m['release_date'] ?? null, 'runtime' => $m['runtime'] ?: null, 'directors' => $directors,
              'countries' => $names($m['production_countries'] ?? []), 'tmdb_status' => $m['status'] ?? null];
        $main = $m['title'] ?? ''; $orig = $m['original_title'] ?? ''; $date = $m['release_date'] ?? '';
    } else {
        $f = ['first_air' => $m['first_air_date'] ?? null, 'last_air' => $m['last_air_date'] ?? null,
              'seasons' => $m['number_of_seasons'] ?? null, 'episodes' => $m['number_of_episodes'] ?? null,
              'duration' => $m['episode_run_time'][0] ?? null, 'networks' => $names($m['networks'] ?? []),
              'creators' => $names($m['created_by'] ?? []), 'tmdb_status' => $m['status'] ?? null];
        $main = $m['name'] ?? ''; $orig = $m['original_name'] ?? ''; $date = $m['first_air_date'] ?? '';
    }
    return [
        'cover' => $img($m['poster_path'] ?? null, 'w500'), 'banner' => $img($m['backdrop_path'] ?? null, 'w1280'),
        'alt' => $orig && $orig !== $main ? [$orig] : [],
        'year' => $date ? (int)substr($date, 0, 4) : null,
        'facts' => array_filter($f, fn($v) => $v !== null && $v !== [] && $v !== ''),
        'genres' => $names($m['genres'] ?? []),
        'synopsis' => array_filter(['en' => trim($m['overview'] ?? ''), 'ar' => trim($ar)]),
        'url' => "https://www.themoviedb.org/$type/$id",
    ] + ($type === 'tv' ? ['seasons_aired' => detSeasonsAired($m)] : []);
}

/** TMDB tv: the seasons (not "Specials") that started airing: a start date on or before the latest aired episode. */
function detSeasonsAired(array $m)
{
    $last = $m['last_air_date'] ?? '';
    $out = [];
    foreach ($m['seasons'] ?? [] as $s) {
        $n = (int)($s['season_number'] ?? 0);
        $d = (string)($s['air_date'] ?? '');
        if ($n >= 1 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $last !== '' && $d <= $last) $out[] = [$n, $d];
    }
    return $out;
}

function detRawg($slug, $title)
{
    $key = getenv('RAWG_KEY');
    if (!$key) return null;
    $g = detHttp('https://api.rawg.io/api/games/' . rawurlencode($slug) . '?key=' . urlencode($key));
    if (!$g || empty($g['name'])) return null;
    $names = fn($list, $sub = null) => array_values(array_filter(array_map(fn($x) => $sub ? ($x[$sub]['name'] ?? '') : ($x['name'] ?? ''), $list ?? [])));
    $f = ['released' => $g['released'] ?? null, 'platforms' => $names($g['platforms'] ?? [], 'platform'),
          'developers' => $names($g['developers'] ?? []), 'publishers' => $names($g['publishers'] ?? []),
          'playtime' => !empty($g['playtime']) ? (int)$g['playtime'] : null];
    return [
        'cover' => detGameCover($g['name']) ?? ($g['background_image'] ?? null),
        'banner' => $g['background_image'] ?? null,
        'year' => !empty($g['released']) ? (int)substr($g['released'], 0, 4) : null,
        'facts' => array_filter($f, fn($v) => $v !== null && $v !== []),
        'genres' => $names($g['genres'] ?? []),
        // RAWG often appends a Spanish copy after a line reading "Español"
        'synopsis' => ['en' => detCleanText(preg_split('/\n\s*Español\s*\n/u', $g['description_raw'] ?? '')[0])],
        'url' => 'https://rawg.io/games/' . rawurlencode($slug),
    ];
}

/** A tall game cover from SteamGridDB (the same kind the card uses), or null. */
function detGameCover($name)
{
    $key = getenv('STEAMGRIDDB_KEY');
    if (!$key) return null;
    $h = ["Authorization: Bearer $key"];
    $s = detHttp('https://www.steamgriddb.com/api/v2/search/autocomplete/' . rawurlencode($name), $h, null, 5);
    $gid = (int)($s['data'][0]['id'] ?? 0);
    if (!$gid) return null;
    $g = detHttp("https://www.steamgriddb.com/api/v2/grids/game/$gid?dimensions=600x900&styles=alternate,material,white_logo", $h, null, 5);
    return $g['data'][0]['url'] ?? null;
}

function detOpenLibrary($key)
{
    // Open Library is often slow to accept a connection (same 6 s / 10 s as the site's book search)
    $w = detHttp("https://openlibrary.org$key.json", [], null, 10, 6);
    if (!$w || empty($w['title'])) $w = null;
    // Authors' names, first year and page count come from the search index in one call
    // (the work record only has author keys, and often no date)
    $q = detHttp('https://openlibrary.org/search.json?q=' . rawurlencode("key:$key")
        . '&fields=key,first_publish_year,author_name,number_of_pages_median,cover_i&limit=1', [], null, 10, 6);
    $doc = $q['docs'][0] ?? [];
    // Either half may be slow; keep what came and try the rest again within the hour
    if ($w === null && !$doc) return null;
    $partial = $q === null || $w === null;
    $w = $w ?? [];
    $desc = $w['description'] ?? '';
    if (is_array($desc)) $desc = $desc['value'] ?? '';
    $cover = null;
    foreach (array_merge($w['covers'] ?? [], [$doc['cover_i'] ?? 0]) as $c) if ((int)$c > 0) { $cover = 'https://covers.openlibrary.org/b/id/' . (int)$c . '-L.jpg'; break; }
    $year = !empty($doc['first_publish_year']) ? (int)$doc['first_publish_year']
          : (preg_match('/\b(\d{4})\b/', (string)($w['first_publish_date'] ?? ''), $m) ? (int)$m[1] : null);
    return [
        'cover' => $cover,
        'year' => $year,
        'facts' => array_filter(['authors' => array_slice($doc['author_name'] ?? [], 0, 4), 'first_published' => $year ? (string)$year : null,
                                 'pages' => $doc['number_of_pages_median'] ?? null], fn($v) => $v !== null && $v !== []),
        'genres' => array_slice(array_values(array_filter($w['subjects'] ?? [], fn($s) => is_string($s) && mb_strlen($s) <= 40 && !str_contains($s, ':'))), 0, 8),
        'synopsis' => ['en' => detCleanText(is_string($desc) ? $desc : '')],
        'url' => "https://openlibrary.org$key",
        'partial' => $partial,
    ];
}

/** A book from Hardcover / Google Books / Goodreads (lib/books.php) -> details. */
function detBook($cid)
{
    $b = bookById($cid);
    if (!$b) return null;
    $desc = (string)$b['description'];
    $lang = $b['lang'] ? (['Arabic' => 'ar', 'English' => 'en'][$b['lang']] ?? $b['lang']) : null;
    $cover = bookFindCover($b);
    return [
        'cover' => $cover,
        'cover_small' => $cover !== null && $cover === $b['cover_url'] && !empty($b['cover_small']),
        'year' => $b['first_publish_year'] ? (int)$b['first_publish_year'] : null,
        'facts' => array_filter([
            'authors' => array_slice($b['author_name'], 0, 4),
            'first_published' => $b['first_publish_year'] ? (string)$b['first_publish_year'] : null,
            'pages' => $b['number_of_pages_median'] ?: null,
            'publishers' => $b['publisher'] ? [$b['publisher']] : null,
            'language' => $lang,
        ], fn($v) => $v !== null && $v !== []),
        'genres' => array_slice($b['categories'], 0, 8),
        'synopsis' => $desc === '' ? [] : (detMostlyArabic($desc) ? ['ar' => $desc] : ['en' => $desc]),
        'isbn' => $b['isbn'],
        'url' => $b['url'],
    ];
}

/**
 * A book page missing its synopsis or cover: one look at Goodreads (by ISBN), once per book — the result
 * (even "nothing") is kept in 'gr' and reused on every later refresh, so Goodreads isn't asked again.
 */
function detBookGaps(array $d, $old, $title = '')
{
    $gr = is_array($old) && isset($old['gr']) ? $old['gr'] : null;
    $needs = empty($d['synopsis']['ar']) && empty($d['synopsis']['en']) || empty($d['cover']) || !empty($d['cover_small']);
    if ($gr === null && $needs && !empty($d['isbn'])) {
        $page = null;
        foreach (array_slice($d['isbn'], 0, 2) as $isbn) {
            if ($page = grPage('/book/isbn/' . rawurlencode($isbn))) break;
            if (grResting()) break;
        }
        // Resting / out of today's pages: no 'gr' yet, so the next refresh tries again
        if ($page || !grResting()) {
            $gr = ['at' => gmdate('Y-m-d'), 'synopsis' => $page['description'] ?? null, 'cover' => $page['cover_url'] ?? null];
        }
    }
    if ($gr) {
        $d['gr'] = $gr;
        if (empty($d['synopsis']['ar']) && empty($d['synopsis']['en']) && !empty($gr['synopsis'])) {
            $d['synopsis'] = detMostlyArabic($gr['synopsis']) ? ['ar' => $gr['synopsis']] : ['en' => $gr['synopsis']];
        }
        if ((empty($d['cover']) || !empty($d['cover_small'])) && !empty($gr['cover'])) {
            $d['cover'] = $gr['cover'];
            $d['cover_small'] = false;
        }
    }
    $d = detBookCoverByTitle($d, $title, $old);
    unset($d['isbn'], $d['cover_small']);
    return $d;
}

/**
 * Still no cover (Open Library often has none for Arabic books): look the book up by title at Google Books,
 * then Hardcover, and take a cover only from a result with the same title and author (bookCoverMatch);
 * a full-size one if any, else a small one.
 * The answer, even "none", is kept in 'cover_alt' ('alt' is the work's other titles) and asked again
 * after BOOK_ALT_RETRY days.
 */
function detBookCoverByTitle(array $d, $title, $old)
{
    if (!empty($d['cover']) && empty($d['cover_small'])) return $d;
    $alt = is_array($old) && isset($old['cover_alt']) ? $old['cover_alt'] : null;
    if ($alt && empty($alt['cover']) && strtotime($alt['at'] . ' +' . BOOK_ALT_RETRY . ' days') <= time()) $alt = null;
    if ($alt === null && trim((string)$title) !== '') {
        $authors = $d['facts']['authors'] ?? [];
        $cover = $small = null;
        $asked = false;
        foreach (['gbSearch' => "intitle:$title", 'hcSearch' => $title] as $search => $q) {
            $docs = $search($q);
            if ($docs === null) continue;   // couldn't be asked (no key, budget spent): no answer from it
            $asked = true;
            foreach ($docs as $b) {
                if (empty($b['cover_url']) || !bookCoverMatch($title, $authors, $b)) continue;
                if (empty($b['cover_small'])) { $cover = $b['cover_url']; break 2; }
                $small ??= $b['cover_url'];   // some of Hardcover's are 98 px: better than none
            }
        }
        if ($asked) $alt = ['at' => gmdate('Y-m-d'), 'cover' => $cover ?? $small];
    }
    if ($alt) {
        $d['cover_alt'] = $alt;
        if (!empty($alt['cover'])) { $d['cover'] = $alt['cover']; $d['cover_small'] = false; }
    }
    return $d;
}

function detMostlyArabic($s)
{
    $ar = preg_match_all('/[\x{0600}-\x{06FF}]/u', (string)$s);
    $latin = preg_match_all('/[A-Za-z]/', (string)$s);
    return $ar > 0 && $ar >= 2 * $latin;
}

/** English -> Arabic, same service as the site's translate (Google's), or null. */
function detTranslate($text)
{
    $text = mb_substr($text, 0, 4500);
    $r = detHttp('https://translate.googleapis.com/translate_a/single?client=dict-chrome-ex&sl=en&tl=ar&dt=t&q=' . urlencode($text), [], null, 10);
    if (!isset($r[0]) || !is_array($r[0])) return null;
    $out = '';
    foreach ($r[0] as $seg) if (isset($seg[0])) $out .= $seg[0];
    return preg_match('/[\x{0600}-\x{06FF}]/u', $out) ? trim($out) : null;
}
