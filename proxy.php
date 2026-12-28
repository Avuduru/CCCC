<?php
// Restrict CORS to the production domain; allow any origin only in local dev
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigins = ['https://muhafid.com', 'https://www.muhafid.com'];
if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: {$origin}");
} elseif (getenv('APP_ENV') === 'local') {
    header("Access-Control-Allow-Origin: *");
}
header("Content-Type: application/json; charset=UTF-8");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Strict-Transport-Security: max-age=31536000');
header('Cache-Control: no-store');   // API answers are never cached (the image proxy overrides this)
header_remove('X-Powered-By');

// --- Helper Functions ---

// Database connection + migrations, and work ids / titles (lib/ is never served)
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/works.php';
require_once __DIR__ . '/lib/guide.php';   // GUIDE_VERSION
require_once __DIR__ . '/lib/books.php';   // book search: Hardcover → Google Books → Open Library

/**
 * Filter out anime/Japanese content from TMDB results
 * For TV/Movie searches, we exclude all Japanese content to keep anime separate
 */
function filterAnimeFromTMDB($data)
{
    if (!isset($data['results']) || !is_array($data['results'])) {
        return $data;
    }

    $filtered = [];
    foreach ($data['results'] as $item) {
        $isJapanese = false;

        // Check if it's from Japan
        if (isset($item['origin_country']) && is_array($item['origin_country']) && in_array('JP', $item['origin_country'])) {
            $isJapanese = true;
        }

        // Also check original_language for Japanese
        if (isset($item['original_language']) && $item['original_language'] === 'ja') {
            $isJapanese = true;
        }

        // Only include non-Japanese items
        if (!$isJapanese) {
            $filtered[] = $item;
        }
    }

    $data['results'] = $filtered;
    return $data;
}

/**
 * Filter out games with NSFW tags from RAWG results
 */
function filterNSFWFromRAWG($data)
{
    if (!isset($data['results']) || !is_array($data['results'])) {
        return $data;
    }

    $nsfwTags = ['eroge', 'hentai']; // Only block actual porn games — mainstream games with mature tags should be classifiable
    $filtered = [];

    foreach ($data['results'] as $item) {
        $isNsfw = false;
        if (isset($item['tags']) && is_array($item['tags'])) {
            foreach ($item['tags'] as $tag) {
                if (isset($tag['slug']) && in_array(strtolower($tag['slug']), $nsfwTags)) {
                    $isNsfw = true;
                    break;
                }
            }
        }
        if (!$isNsfw) {
            $filtered[] = $item;
        }
    }

    $data['results'] = $filtered;
    return $data;
}

/**
 * Search normalisation: lower-case, "&" -> "and", punctuation to spaces, common game
 * abbreviations expanded (GTA -> grand theft auto) and Roman numerals II–XX, V, X turned
 * into numbers (VI -> 6), so "GTA 6", "gta vi" and "Grand Theft Auto VI" all compare equal.
 * A lone "I" is left alone (too common as a word).
 */
const SEARCH_ABBREVIATIONS = [
    'gta' => 'grand theft auto', 'cod' => 'call of duty', 'rdr' => 'red dead redemption',
    'gow' => 'god of war', 'ff' => 'final fantasy', 'mgs' => 'metal gear solid',
    'tlou' => 'the last of us', 'botw' => 'breath of the wild', 'totk' => 'tears of the kingdom',
    'ac' => 'assassins creed', 'nfs' => 'need for speed', 'ds' => 'dark souls',
];
const SEARCH_ROMAN = [
    'ii' => 2, 'iii' => 3, 'iv' => 4, 'v' => 5, 'vi' => 6, 'vii' => 7, 'viii' => 8, 'ix' => 9, 'x' => 10,
    'xi' => 11, 'xii' => 12, 'xiii' => 13, 'xiv' => 14, 'xv' => 15, 'xvi' => 16, 'xvii' => 17,
    'xviii' => 18, 'xix' => 19, 'xx' => 20,
];

function normalizeSearchTitle($s)
{
    $s = mb_strtolower((string)$s, 'UTF-8');
    $s = str_replace(['&', "'", '’'], [' and ', '', ''], $s);
    $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
    $out = [];
    foreach (preg_split('/\s+/', trim($s)) as $w) {
        if ($w === '') continue;
        if (isset(SEARCH_ABBREVIATIONS[$w])) $w = SEARCH_ABBREVIATIONS[$w];
        elseif (isset(SEARCH_ROMAN[$w])) $w = (string)SEARCH_ROMAN[$w];
        $out[] = $w;
    }
    return implode(' ', $out);
}

/**
 * Extra RAWG search texts for a game query: abbreviations expanded, and the same text with
 * its number written the other way (6 <-> VI), because RAWG's own search matches the text
 * literally ("GTA 6" finds Far Cry 6, not Grand Theft Auto VI). Returns up to 2 queries.
 */
function gameSearchQueries($query)
{
    $words = preg_split('/\s+/', trim(mb_strtolower((string)$query, 'UTF-8')));
    $expanded = [];
    foreach ($words as $w) $expanded[] = SEARCH_ABBREVIATIONS[$w] ?? $w;
    $primary = implode(' ', $expanded);
    $toRoman = array_flip(SEARCH_ROMAN);
    $swapped = [];
    foreach ($expanded as $w) {
        if (ctype_digit($w) && isset($toRoman[(int)$w])) $swapped[] = $toRoman[(int)$w];
        elseif (isset(SEARCH_ROMAN[$w])) $swapped[] = (string)SEARCH_ROMAN[$w];
        else $swapped[] = $w;
    }
    $alt = implode(' ', $swapped);
    return $alt !== $primary ? [$primary, $alt] : [$primary];
}

/**
 * Smart Search Sorting Algorithm
 * Ranks by how well the title matches first (exact > starts with > contains), then by
 * popularity on a log scale, so an exact title wins over a merely popular one (GTA VI over
 * GTA V while VI is new), yet a popular sequel still beats an obscure exact namesake.
 * Titles and query are compared normalised (see normalizeSearchTitle).
 */
function applySmartSort($data, $type, $query)
{
    $dataKey = 'results';
    if ($type === 'anime' || $type === 'manga') $dataKey = 'data';
    else if ($type === 'book') $dataKey = 'docs';

    if (!isset($data[$dataKey]) || !is_array($data[$dataKey])) return $data;

    $items = $data[$dataKey];
    $q = normalizeSearchTitle($query);

    foreach ($items as &$item) {
        $titles = [];
        $popularity = 0;

        if ($type === 'movie' || $type === 'tv') {
            $titles = [$item['title'] ?? $item['name'] ?? '', $item['original_title'] ?? $item['original_name'] ?? ''];
            $popularity = $item['popularity'] ?? 0;
        } else if ($type === 'game') {
            $titles = [$item['name'] ?? ''];
            $popularity = $item['added'] ?? 0;
        } else if ($type === 'anime' || $type === 'manga') {
            $titles = [$item['title'] ?? '', $item['title_english'] ?? ''];
            $popularity = $item['members'] ?? 0;
        } else if ($type === 'book') {
            $titles = [$item['title'] ?? ''];
            $popularity = ($item['readinglog_count'] ?? 0) + ($item['ratings_count'] ?? 0);
        }

        $tier = 0;   // 3 exact, 2 starts with, 1 contains, 0 neither — best over the work's titles
        foreach ($titles as $t) {
            $t = normalizeSearchTitle($t);
            if ($t === '' || $q === '') continue;
            if ($t === $q) $tier = max($tier, 3);
            elseif (strpos($t, $q) === 0) $tier = max($tier, 2);
            elseif (strpos($t, $q) !== false) $tier = max($tier, 1);
        }

        $item['_smart_score'] = $tier * 2 + log10(max(0, (float)$popularity) + 1);
    }
    unset($item);

    usort($items, function($a, $b) {
        return $b['_smart_score'] <=> $a['_smart_score'];
    });

    foreach ($items as &$item) {
        unset($item['_smart_score']);
    }

    $data[$dataKey] = array_slice($items, 0, 5);

    return $data;
}

/**
 * HowLongToBeat scraper functions
 * Discovers the dynamic API path/key from HLTB's JS bundle,
 * then searches for a game and returns completion times.
 */

function hltbHeaders($extra = [])
{
    return array_merge([
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36',
        'Accept: */*',
        'Referer: https://howlongtobeat.com/',
        'Origin: https://howlongtobeat.com',
    ], $extra);
}

/**
 * Low-level HLTB request. Returns ['code' => int, 'body' => string|null].
 */
function hltbRequest($url, $postBody = null, $extraHeaders = [], $timeout = 5)
{
    if (!function_exists('curl_init')) return ['code' => 0, 'body' => null]; // PHP cURL extension not enabled
    $verifySSL = getenv('APP_ENV') !== 'local';
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => $verifySSL,
        CURLOPT_SSL_VERIFYHOST => $verifySSL ? 2 : 0,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_HTTPHEADER => hltbHeaders($extraHeaders),
    ];
    if ($postBody !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = $postBody;
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => $body === false ? null : $body];
}

/**
 * HLTB moves its private search endpoint every few months (/api/search ->
 * /api/s -> /api/bleed -> /api/search/site ...). Instead of hardcoding it,
 * read it from the site's own JS bundles — the same approach the maintained
 * howlongtobeatpy library uses. Result is cached for 24h.
 */
function hltbDiscoverSearchPath()
{
    $home = hltbRequest('https://howlongtobeat.com/');
    if ($home['code'] !== 200 || !$home['body']) return null;

    preg_match_all('#src="(/_next/static/chunks/[^"]+\.js)"#', $home['body'], $m);
    foreach (array_unique($m[1]) as $chunk) {
        $js = hltbRequest('https://howlongtobeat.com' . $chunk, null, [], 6);
        if ($js['code'] !== 200 || !$js['body']) continue;
        // e.g. fetch("/api/search/site",{method:"POST",headers:{...,"x-auth-token":t}
        if (preg_match('#fetch\(\s*["\'`]/api/([a-zA-Z0-9_/]+)["\'`]\s*,\s*\{\s*method:\s*["\']POST["\'][^}]{0,200}x-auth-token#', $js['body'], $hit)) {
            return trim($hit[1], '/');
        }
    }
    return null;
}

/**
 * GET <path>/init -> {token, [hpKey, hpVal]}. Older HLTB versions also
 * returned a honeypot key/value pair that had to be echoed back; pick those
 * up if present so the same code keeps working if they return.
 */
function hltbInit($path)
{
    $ms = (int)round(microtime(true) * 1000);
    $res = hltbRequest("https://howlongtobeat.com/api/{$path}/init?t={$ms}");
    if ($res['code'] !== 200 || !$res['body']) return ['code' => $res['code'], 'auth' => null];
    $json = json_decode($res['body'], true);
    if (!is_array($json) || empty($json['token'])) return ['code' => $res['code'], 'auth' => null];

    $auth = ['token' => $json['token'], 'hpKey' => null, 'hpVal' => null];
    foreach ($json as $k => $v) {
        if ($k === 'token' || !is_string($v)) continue;
        if (stripos($k, 'key') !== false) $auth['hpKey'] = $v;
        elseif (stripos($k, 'val') !== false) $auth['hpVal'] = $v;
    }
    return ['code' => 200, 'auth' => $auth];
}

function hltbSearchRequest($path, $auth, $gameName)
{
    $include = ['mode' => 'include', 'values' => []];
    $payload = [
        'searchType' => 'games',
        'searchTerms' => preg_split('/\s+/', trim($gameName)),
        'searchPage' => 1,
        'size' => 5,
        'searchOptions' => [
            'games' => [
                'userId' => 0,
                'platform' => $include,
                'sortCategory' => 'popular',
                'rangeCategory' => 'main',
                'rangeTime' => ['min' => null, 'max' => null],
                'gameplay' => ['perspective' => $include, 'flow' => $include, 'genre' => $include],
                'year' => $include,
                'modifier' => '',
            ],
            'users' => ['sortCategory' => 'postcount'],
            'lists' => ['sortCategory' => 'follows'],
            'filter' => '',
            'sort' => 0,
            'randomizer' => 0,
        ],
        'useCache' => true,
    ];
    $headers = ['Content-Type: application/json', "x-auth-token: {$auth['token']}"];
    if ($auth['hpKey'] && $auth['hpVal']) {
        $payload[$auth['hpKey']] = $auth['hpVal'];
        $headers[] = "x-hp-key: {$auth['hpKey']}";
        $headers[] = "x-hp-val: {$auth['hpVal']}";
    }
    return hltbRequest("https://howlongtobeat.com/api/{$path}", json_encode($payload), $headers, 10);
}

function searchHltb($gameName)
{
    global $dataDir;

    $cacheFile = $dataDir . '/hltb_cache.json';
    $cache = [];
    if (file_exists($cacheFile)) {
        $cache = json_decode(@file_get_contents($cacheFile), true) ?: [];
    }
    $saveCache = function () use (&$cache, $cacheFile) {
        if (count($cache) > 500) {
            uasort($cache, function ($a, $b) { return ($a['ts'] ?? 0) - ($b['ts'] ?? 0); });
            $cache = array_slice($cache, -400, null, true);
        }
        @file_put_contents($cacheFile, json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
    };

    // 1. Result cache (30 days)
    $cacheKey = strtolower(trim($gameName));
    if (isset($cache[$cacheKey]['data']) && (time() - ($cache[$cacheKey]['ts'] ?? 0)) < 86400 * 30) {
        return $cache[$cacheKey]['data'];
    }

    // 2. Endpoint path: cached 24h, rediscovered when stale or when HLTB rejects it
    $fresh = isset($cache['_endpoint']['path']) && (time() - ($cache['_endpoint']['ts'] ?? 0)) < 86400;
    $path = $fresh ? $cache['_endpoint']['path'] : null;
    $discovered = false;

    for ($attempt = 0; $attempt < 2; $attempt++) {
        if (!$path) {
            // Rediscovery fetches every JS chunk of HLTB's site: at most once an hour, so a
            // broken endpoint can't make every request do it
            $recentDiscovery = (time() - ($cache['_discovery']['ts'] ?? 0)) < 3600;
            $path = (!$recentDiscovery ? hltbDiscoverSearchPath() : null) ?: ($cache['_endpoint']['path'] ?? 'search/site');
            if (!$recentDiscovery) $cache['_discovery'] = ['ts' => time()];
            $discovered = true;
            $cache['_endpoint'] = ['ts' => time(), 'path' => $path];
            $saveCache();
        }

        $init = hltbInit($path);
        if (!$init['auth']) {
            // 404 = endpoint moved: rediscover once
            if (!$discovered) { $path = null; continue; }
            return null;
        }

        $res = hltbSearchRequest($path, $init['auth'], $gameName);
        if ($res['code'] === 200) break;
        // 403 = token rejected, 404 = endpoint moved: retry once with fresh discovery + token
        if (in_array($res['code'], [403, 404], true) && !$discovered) { $path = null; continue; }
        return null;
    }
    if (!isset($res) || $res['code'] !== 200) return null;

    $data = json_decode($res['body'], true);
    if (!$data || empty($data['data'])) return null;

    // 3. Pick the best match: exact title if present, otherwise the most popular hit
    $game = $data['data'][0];
    foreach ($data['data'] as $g) {
        if (strcasecmp(trim($g['game_name'] ?? ''), trim($gameName)) === 0) { $game = $g; break; }
    }
    // comp_main is in seconds -> hours, rounded to nearest 0.5
    $mainSeconds = $game['comp_main'] ?? 0;
    $mainHours = $mainSeconds > 0 ? round($mainSeconds / 3600 * 2) / 2 : 0;

    $result = [
        'main_story' => $mainHours,
        'game_name' => $game['game_name'] ?? '',
    ];

    // 4. Cache the result
    $cache[$cacheKey] = ['ts' => time(), 'data' => $result];
    $saveCache();

    return $result;
}


/**
 * The visitor's address, for vote dedup and rate limiting. Behind a proxy, REMOTE_ADDR is
 * the proxy, and the real address is in a header — but which header is trustworthy depends
 * on the host, and the client controls any header when it can reach the origin directly
 * (e.g. the *.cranl.net deployment URL). So:
 *   - if TRUSTED_IP_HEADER is set (e.g. "X-Real-IP"), use that header — set it to whatever
 *     the host's edge guarantees it overwrites, so a client can't forge it;
 *   - otherwise fall back to the LAST X-Forwarded-For entry (the one the edge appends;
 *     earlier entries are client-supplied), then REMOTE_ADDR.
 * The value must parse as an IP, so a junk header can never poison the hash.
 */
function clientIp()
{
    $valid = function ($ip) { $ip = trim((string)$ip); return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null; };

    $header = getenv('TRUSTED_IP_HEADER');
    if ($header) {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $header));
        $parts = explode(',', $_SERVER[$key] ?? '');
        if ($ip = $valid(end($parts))) return $ip;
    }
    $fwd = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($ip = $valid(end($fwd))) return $ip;
    return $valid($_SERVER['REMOTE_ADDR'] ?? '') ?? 'unknown';
}

/**
 * The visitor's address as stored: HMAC-SHA256 keyed with IP_HASH_SECRET (env), so a leaked
 * database can't be reversed by hashing all ~4 billion IPv4 addresses. Without the secret it
 * falls back to the plain SHA-256 used before (legacyIpHash), so nothing breaks before it's set.
 */
function ipHash()
{
    $secret = (string)getenv('IP_HASH_SECRET');
    return strlen($secret) >= 16 ? hash_hmac('sha256', clientIp(), $secret) : legacyIpHash();
}
function legacyIpHash()
{
    return hash('sha256', clientIp());
}

/**
 * Clean text a visitor typed before it is stored (classifier name, card title, manual id, synopsis):
 *  - drops control characters and the invisible direction controls that can make text display
 *    reversed or reordered (U+202A–202E embeddings/overrides, U+2066–2069 isolates, BOM U+FEFF;
 *    in one-line fields also the LRM/RLM/ALM marks U+200E/200F/061C);
 *  - one-line fields: any run of whitespace becomes one space; multi-line: tidy line breaks;
 *  - cuts to $max LETTERS. The old byte cut (substr) counted each Arabic letter as 2 and could split
 *    one in half — the database then refused the whole rating.
 * ZWJ/ZWNJ (U+200C/200D) stay: they are real joining controls in Arabic-script text.
 */
function cleanText($s, $max, $multiline = false)
{
    $s = (string)$s;
    if (!mb_check_encoding($s, 'UTF-8')) $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    $s = preg_replace('/[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\x{0080}-\x{009F}]/u', '', $s);
    if ($multiline) {
        $s = preg_replace('/\r\n?/', "\n", $s);
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
        $s = preg_replace('/\n{3,}/', "\n\n", $s);
    } else {
        $s = preg_replace('/[\x{200E}\x{200F}\x{061C}]/u', '', $s);
        $s = preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $s);
    }
    return mb_substr(trim($s), 0, $max, 'UTF-8');
}

/**
 * The work's real title, from its source, by id — so the catalogue never stores a title the
 * browser made up (the card title is editable, and the API can be called directly).
 *   ['found' => true, 'title' => '…']  the source knows this id
 *   ['found' => false]                 the source says this id doesn't exist -> reject the rating
 *   null                               couldn't check (source down, no key) -> caller decides
 */
function canonicalTitle($type, $id)
{
    global $TMDB_KEY, $RAWG_KEY;
    // fetchUrl() wraps any non-200 reply as {"error":"Upstream API returned status N", ...}:
    // a 404 means "no such work", anything else (timeout, 429, 5xx) means "couldn't check".
    $get = function ($url, $headers = [], $post = null) {
        $d = json_decode((string)fetchUrl($url, $headers, $post, 4), true);
        if (!is_array($d)) return [0, null];
        if (isset($d['error']) && is_string($d['error']) && preg_match('/status (\d{3})/', $d['error'], $m)) return [(int)$m[1], null];
        if (isset($d['error']) && is_string($d['error'])) return [0, null];   // network error
        return [200, $d];
    };
    $found = fn($t) => ['found' => true, 'title' => (string)$t];
    if (($type === 'anime' || $type === 'manga') && preg_match('/^anilist:(\d+)$/', $id, $m)) {
        $q = json_encode(['query' => 'query($id:Int,$t:MediaType){Media(id:$id,type:$t){title{english romaji}}}',
                          'variables' => ['id' => (int)$m[1], 't' => strtoupper($type)]]);
        [$st, $d] = $get('https://graphql.anilist.co', ['Content-Type: application/json', 'Accept: application/json'], $q);
        $t = $d['data']['Media']['title'] ?? null;
        if ($t) return $found(($t['english'] ?? '') ?: ($t['romaji'] ?? ''));
        return $st === 404 ? ['found' => false] : null;
    }
    if (($type === 'anime' || $type === 'manga') && preg_match('/^kitsu:(\d+)$/', $id, $m)) {
        [$st, $d] = $get("https://kitsu.io/api/edge/$type/" . (int)$m[1], ['Accept: application/vnd.api+json']);
        $a = $d['data']['attributes'] ?? null;
        if ($a) return $found(($a['titles']['en'] ?? '') ?: ($a['canonicalTitle'] ?? ''));
        return $st === 404 ? ['found' => false] : null;
    }
    if (($type === 'anime' || $type === 'manga') && preg_match('/^mal:(\d+)$/', $id, $m)) {
        // Older ratings saved with a MyAnimeList id (from Jikan, whose public API shut down on
        // 2026-10-01): AniList knows every work by its MAL id too.
        $q = json_encode(['query' => 'query($id:Int,$t:MediaType){Media(idMal:$id,type:$t){title{english romaji}}}',
                          'variables' => ['id' => (int)$m[1], 't' => strtoupper($type)]]);
        [$st, $d] = $get('https://graphql.anilist.co', ['Content-Type: application/json', 'Accept: application/json'], $q);
        $t = $d['data']['Media']['title'] ?? null;
        if ($t) return $found(($t['english'] ?? '') ?: ($t['romaji'] ?? ''));
        return $st === 404 ? ['found' => false] : null;
    }
    if (($type === 'movie' || $type === 'tv') && ctype_digit($id) && $TMDB_KEY) {
        [$st, $d] = $get("https://api.themoviedb.org/3/$type/$id?api_key=$TMDB_KEY&language=en-US");
        $t = $type === 'movie' ? ($d['title'] ?? '') : ($d['name'] ?? '');
        if ($t !== '') return $found($t);
        return $st === 404 ? ['found' => false] : null;
    }
    if ($type === 'game' && preg_match('/^[a-z0-9-]{1,200}$/i', $id) && $RAWG_KEY) {
        [$st, $d] = $get("https://api.rawg.io/api/games/$id?key=$RAWG_KEY");
        if (!empty($d['name'])) return $found($d['name']);
        return $st === 404 ? ['found' => false] : null;
    }
    if ($type === 'book' && preg_match('#^/works/OL\d{1,12}W$#', $id)) {
        [$st, $d] = $get("https://openlibrary.org$id.json");
        if (!empty($d['title'])) return $found($d['title']);
        if (($d['type']['key'] ?? '') === '/type/redirect') return null;   // merged into another work: still real
        return $st === 404 ? ['found' => false] : null;
    }
    if ($type === 'book' && preg_match(BOOK_ID_RE, $id)) {
        // Hardcover / Google Books / Goodreads: a book that can't be read now may still exist
        $b = bookById($id);
        return $b && $b['title'] !== '' ? $found($b['title']) : null;
    }
    return null;   // manual entries (and sources without a key): nothing to check against
}

/**
 * Server-side cache for answers from outside services, in the temp dir (best effort: a dir
 * that can't be written just means no cache). Saves API quotas and time:
 *  - searches: 10 min; game searches 24 h (RAWG's free plan is 20,000 calls a month) when the
 *    search fully succeeded, otherwise 10 min so a gap heals quickly; only non-empty results;
 *  - game details 7 days; the chosen SteamGridDB cover 7 days ("none found" 1 day).
 * CACHE_VERSION is part of every key: bump it when filtering/sorting/slimming changes, so old
 * answers are never served. Each bucket keeps at most CACHE_MAX_FILES (oldest dropped first).
 */
const CACHE_VERSION = 5;   // 4: anime/manga results say whether the work is still coming out (airing); 5: books from Hardcover/Google
const CACHE_MAX_FILES = 3000;
const SEARCH_TYPES = ['movie', 'tv', 'game', 'anime', 'manga', 'book'];
function cacheFile($bucket, $key)
{
    return sys_get_temp_dir() . "/cccc-cache/$bucket/" . hash('sha256', CACHE_VERSION . '|' . $key) . '.json';
}
function cacheGet($bucket, $key, $ttl)
{
    $f = cacheFile($bucket, $key);
    $m = @filemtime($f);
    return ($m !== false && time() - $m < $ttl) ? @file_get_contents($f) : false;
}
// $keepFor < $ttl stores an entry that expires early (it's back-dated, so cacheGet sees it old)
function cachePut($bucket, $key, $body, $ttl, $keepFor = null)
{
    $f = cacheFile($bucket, $key);
    $dir = dirname($f);
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return;
    if (mt_rand(1, 50) === 1) cachePrune($dir, $ttl);
    $tmp = $f . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $body) === false) return;
    if (!@rename($tmp, $f)) { @unlink($tmp); return; }
    if ($keepFor !== null && $keepFor < $ttl) @touch($f, time() - ($ttl - $keepFor));
}
function cachePrune($dir, $ttl)
{
    $files = [];
    foreach (glob($dir . '/*.json') ?: [] as $f) {
        $m = @filemtime($f);
        if ($m === false) continue;
        if ($m < time() - $ttl) @unlink($f); else $files[$f] = $m;
    }
    if (count($files) > CACHE_MAX_FILES) {           // still too many: drop the oldest fifth
        asort($files);
        foreach (array_slice(array_keys($files), 0, count($files) - (int)(CACHE_MAX_FILES * 0.8)) as $f) @unlink($f);
    }
}
function searchKey($type, $query)
{
    return $type . '|' . preg_replace('/\s+/u', ' ', trim(mb_strtolower((string)$query, 'UTF-8')));
}
// Games and books barely change: 24 h (saves RAWG quota, and rides out Open Library's slow spells)
function searchTtl($type) { return in_array($type, ['game', 'book'], true) ? 86400 : 600; }
function searchCacheGet($type, $query)
{
    return cacheGet('search', searchKey($type, $query), searchTtl($type));
}
function searchCachePut($type, $query, $response, $complete = true)
{
    $d = json_decode((string)$response, true);
    $key = ['anime' => 'data', 'manga' => 'data', 'book' => 'docs'][$type] ?? 'results';
    if (!is_array($d) || isset($d['error']) || empty($d[$key])) return;
    cachePut('search', searchKey($type, $query), $response, searchTtl($type), $complete ? null : 600);
}

/**
 * Per-visitor budget for calls that reach RAWG (searches not answered by the cache, the
 * number-swapped second search, game details). Real use stays far below; one script can't
 * spend the site's monthly RAWG quota.
 */
function rawgAllowed()
{
    return !rateLimited('rawg', 30, 600) && !rateLimited('rawgday', 100, 86400);
}
function rawgBusy()
{
    http_response_code(429);
    header('Retry-After: 600');
    echo json_encode(['error' => 'Too many requests']);
    exit;
}
// Only the fields the site uses from a RAWG game (search result or details): a search answer
// drops from ~32 KB to ~2 KB, for the cache and for the visitor's download
function slimRawgGame($g, $details = false)
{
    $out = [
        'id' => $g['id'] ?? null, 'slug' => $g['slug'] ?? '', 'name' => $g['name'] ?? '',
        'released' => $g['released'] ?? null, 'background_image' => $g['background_image'] ?? null,
        'metacritic' => $g['metacritic'] ?? null, 'playtime' => $g['playtime'] ?? null,
        'platforms' => array_map(fn($p) => ['platform' => ['name' => $p['platform']['name'] ?? '']], array_values(array_filter($g['platforms'] ?? [], 'is_array'))),
        'genres' => array_map(fn($x) => ['name' => $x['name'] ?? ''], array_values(array_filter($g['genres'] ?? [], 'is_array'))),
    ];
    if ($details) $out['description_raw'] = $g['description_raw'] ?? '';
    return $out;
}

/**
 * Back-off for outside services (AniList, Jikan, …): after a failure, skip that service for a
 * while instead of making every request wait for its timeout — and, for AniList, instead of
 * hammering it while it has us rate-limited (it allows 30 requests/min per IP in its current
 * degraded mode, answers 429 + a 1-minute timeout, and may block IPs that keep going).
 * State is one small file per service in the temp dir holding the time it may be used again.
 */
function upstreamDown($name)
{
    $until = (int)@file_get_contents(sys_get_temp_dir() . "/cccc-down-$name");
    return $until > time();
}
function upstreamMark($name, $ok, $cooldown = 300)
{
    $f = sys_get_temp_dir() . "/cccc-down-$name";
    $ok ? @unlink($f) : @file_put_contents($f, (string)(time() + $cooldown));
}
// Status code inside fetchUrl()'s wrapped error ("Upstream API returned status 429"), else 0
function upstreamStatus($response)
{
    $d = json_decode((string)$response, true);
    return (is_array($d) && is_string($d['error'] ?? null) && preg_match('/status (\d{3})/', $d['error'], $m)) ? (int)$m[1] : 0;
}

/**
 * Sliding-window rate limit per visitor (hashed address), stored in data/ratelimit/.
 * Returns true when the visitor is over the limit for this bucket.
 */
function rateLimited($bucket, $limit, $windowSec)
{
    global $dataDir;
    $dir = $dataDir . '/ratelimit';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    // Now and then, drop files of visitors not seen for a day
    if (mt_rand(1, 200) === 1) {
        foreach (glob($dir . '/*') ?: [] as $f) if (@filemtime($f) < time() - 86400) @unlink($f);
    }
    $fh = @fopen($dir . '/' . $bucket . '-' . substr(ipHash(), 0, 32), 'c+');
    if (!$fh) return false;   // never block visitors because the limiter itself failed
    flock($fh, LOCK_EX);
    $now = time();
    $hits = json_decode(stream_get_contents($fh), true);
    $hits = array_values(array_filter(is_array($hits) ? $hits : [], function ($t) use ($now, $windowSec) { return $t > $now - $windowSec; }));
    $limited = count($hits) >= $limit;
    if (!$limited) $hits[] = $now;
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($hits));
    flock($fh, LOCK_UN);
    fclose($fh);
    return $limited;
}

function fetchUrl($url, $headers = [], $postData = null, $timeout = 6, $connectTimeout = null)
{
    if (empty($url))
        return json_encode(['error' => 'No URL provided']);

    $verifySSL = getenv('APP_ENV') !== 'local';

    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        // Masquerade as a real browser to prevent blocks
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36');
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        // A host that doesn't answer fails fast (3 s), unless the caller knows the source is slow to connect
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $connectTimeout ?? min(3, $timeout));
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verifySSL);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $verifySSL ? 2 : false);

        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }
        
        if ($postData !== null) {
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        }

        $output = curl_exec($ch);
        $error = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($output === false) {
            return json_encode(['error' => "CURL Error: $error"]);
        }

        if ($httpCode !== 200) {
            return json_encode([
                'error' => "Upstream API returned status $httpCode",
                'response' => json_decode($output, true) ?: $output
            ]);
        }

        return $output;
    } else {
        $headerStr = "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36\r\n";
        if (!empty($headers)) {
            $headerStr .= implode("\r\n", $headers) . "\r\n";
        }
        $opts = [
            'http' => [
                'method'  => $postData !== null ? 'POST' : 'GET',
                'header'  => $headerStr,
                'timeout' => $timeout,
            ],
            'ssl' => [
                'verify_peer'      => $verifySSL,
                'verify_peer_name' => $verifySSL,
            ]
        ];
        if ($postData !== null) {
            $opts['http']['content'] = $postData;
        }
        $context = stream_context_create($opts);
        $output = @file_get_contents($url, false, $context);
        if ($output === false) {
            return json_encode(['error' => 'HTTP request failed']);
        }
        return $output;
    }
}

// --- Configuration ---

loadEnv(__DIR__ . '/.env');

$TMDB_KEY = getenv('TMDB_KEY') ?: '';
$RAWG_KEY = getenv('RAWG_KEY') ?: '';
$STEAMGRIDDB_KEY = getenv('STEAMGRIDDB_KEY') ?: '';
$DEEPL_KEY = getenv('DEEPL_KEY') ?: '';
$GOOGLE_BOOKS_KEY = getenv('GOOGLE_BOOKS_KEY') ?: ''; // Book search, second source (lib/books.php)
$HARDCOVER_TOKEN = hcToken();                          // Book search, first source (lib/books.php)
$OWNER_KEY = getenv('OWNER_KEY') ?: '';                // The owner's home dashboard only (book_check)

// Safety net: no response may ever carry one of our API keys (e.g. inside an upstream
// pagination URL or error message). Every byte we send passes through this filter.
$secrets = array_values(array_filter([$TMDB_KEY, $RAWG_KEY, $STEAMGRIDDB_KEY, $DEEPL_KEY, $GOOGLE_BOOKS_KEY, $HARDCOVER_TOKEN, $OWNER_KEY, getenv('DB_PASS') ?: ''],
    function ($s) { return strlen($s) >= 8; }));
if ($secrets) {
    ob_start(function ($buffer) use ($secrets) { return str_replace($secrets, '[redacted]', $buffer); });
}

// --- Main Logic ---

// --- Initialize Data Storage ---
$dataDir = __DIR__ . '/data';
if (!is_dir($dataDir)) {
    mkdir($dataDir, 0755, true);
}
$logFile = $dataDir . '/classifications.jsonl';


// type=lookup (per-work consensus) stays off until the public per-work pages are built.
const LOOKUP_ENABLED = false;

$query = isset($_GET['query']) ? $_GET['query'] : '';
$type = isset($_GET['type']) ? $_GET['type'] : '';

// Translate receives its text base64url-encoded in `q` (only A-Z a-z 0-9 _ -, so a
// synopsis with "%", quotes or <> can't trip the WAF). Decode it into $query so the rest
// of the handler is unchanged. Plain ?query= still works as a fallback.
// A pasted book link (type=book_link) comes the same way: a URL in a query string trips the WAF.
if (($type === 'translate' || $type === 'book_link') && isset($_GET['q']) && is_string($_GET['q']) && strlen($_GET['q']) <= 12000) {
    $decoded = base64_decode(strtr($_GET['q'], '-_', '+/'), true);
    if ($decoded !== false && preg_match('//u', $decoded) === 1) $query = $decoded;  // valid UTF-8
}

if (!$type) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing type parameter']);
    exit;
}

// Ensure query is present for API searches
$needsQuery = !in_array($type, ['log', 'stats', 'lookup', 'book_check']);
if (!is_string($query) || !is_string($type) || ($needsQuery && $query === '')) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing query parameter']);
    exit;
}
// Long inputs only make sense for translation (a synopsis) and image URLs
$maxQuery = $type === 'translate' ? 6000 : (in_array($type, ['image_proxy', 'book_link'], true) ? 2048 : 300);
if (strlen($query) > $maxQuery) {
    http_response_code(413);
    echo json_encode(['error' => 'Query too long']);
    exit;
}

// Rate limits per visitor: calls that use our API quotas or fetch from other sites.
// A person searching and making cards stays far below these.
$apiTypes = ['movie', 'tv', 'movie_details', 'tv_details', 'game', 'game_details', 'game_cover', 'hltb',
             'anime', 'manga', 'book', 'book_details', 'book_item', 'book_link', 'translate'];
if ((in_array($type, $apiTypes, true) && rateLimited('api', 240, 600))
    || ($type === 'image_proxy' && rateLimited('img', 100, 600))) {
    http_response_code(429);
    header('Retry-After: 60');
    echo json_encode(['error' => 'Too many requests']);
    exit;
}

// One character ("O", "ا") is just someone starting to type: answer empty, don't spend an
// upstream call (AniList allows 30 a minute for the whole site)
if (in_array($type, SEARCH_TYPES, true) && mb_strlen(trim((string)$query), 'UTF-8') < 2) {
    $key = ['anime' => 'data', 'manga' => 'data', 'book' => 'docs'][$type] ?? 'results';
    echo json_encode([$key => []]);
    exit;
}

// Same search in the last 10 minutes: answer from the cache (see searchCacheGet)
if (in_array($type, SEARCH_TYPES, true) && ($cached = searchCacheGet($type, $query)) !== false) {
    header('X-Search-Cache: HIT');
    header('X-Cache: HIT');
    echo $cached;
    exit;
}

$url = '';

switch ($type) {
    case 'movie':
    case 'tv':
        // Changed language from ar-SA to en-US as requested
        $url = "https://api.themoviedb.org/3/search/$type?api_key=$TMDB_KEY&language=en-US&query=" . urlencode($query) . "&page=1";
        break;

    case 'movie_details':
    case 'tv_details':
        // TMDB ids are numbers; anything else could steer the request to other endpoints
        if (!ctype_digit((string)$query)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid id']);
            exit;
        }
        $url = 'https://api.themoviedb.org/3/' . ($type === 'movie_details' ? 'movie' : 'tv') . "/$query?api_key=$TMDB_KEY&language=en-US";
        break;

    case 'game':
        // RAWG API - comprehensive game database (free and paid games)
        // Fetch 20 to give room for NSFW filtering and smart sorting
        $gameQueries = gameSearchQueries($query);
        if (!rawgAllowed()) rawgBusy();
        $url = "https://api.rawg.io/api/games?key=$RAWG_KEY&search=" . urlencode($gameQueries[0]) . "&page_size=20";
        break;

    case 'game_details':
        // Fetch detailed game info including description
        // Query must be the game's RAWG slug or numeric id (nothing that changes the path)
        if (!preg_match('/^[a-z0-9-]{1,200}$/i', (string)$query)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid game id']);
            exit;
        }
        $detKey = strtolower((string)$query);
        if (($cached = cacheGet('game_details', $detKey, 604800)) !== false) {
            header('X-Cache: HIT');
            echo $cached;
            exit;
        }
        if (!rawgAllowed()) rawgBusy();
        $raw = json_decode((string)fetchUrl("https://api.rawg.io/api/games/$query?key=$RAWG_KEY"), true);
        if (!is_array($raw) || empty($raw['name'])) {
            echo json_encode(['error' => is_array($raw) && isset($raw['error']) ? 'Upstream error' : 'Game not found']);
            exit;
        }
        $out = json_encode(slimRawgGame($raw, true));
        cachePut('game_details', $detKey, $out, 604800);
        echo $out;
        exit;

    case 'game_cover':
        // SteamGridDB: the chosen cover per game is cached 7 days ("none found" 1 day)
        $coverKey = normalizeSearchTitle($query);
        if (($cached = cacheGet('game_cover', $coverKey, 604800)) !== false) {
            header('X-Cache: HIT');
            echo $cached;
            exit;
        }
        // Search for the game's SteamGridDB id first
        $searchUrl = "https://www.steamgriddb.com/api/v2/search/autocomplete/" . urlencode($query);
        $headers = ["Authorization: Bearer $STEAMGRIDDB_KEY"];

        $searchResponse = fetchUrl($searchUrl, $headers, null, 5);
        $searchData = json_decode($searchResponse, true);

        if ($searchData && isset($searchData['success']) && $searchData['success'] && !empty($searchData['data'])) {
            $gameId = (int)$searchData['data'][0]['id'];
            // Fetch vertical grids (600x900)
            $gridUrl = "https://www.steamgriddb.com/api/v2/grids/game/$gameId?dimensions=600x900&styles=alternate,material,white_logo";
            $grids = json_decode((string)fetchUrl($gridUrl, $headers, null, 5), true);
            if (!is_array($grids) || empty($grids['success'])) {
                echo json_encode(['success' => false, 'error' => 'Upstream error']);   // not cached
                exit;
            }
            $keep = array_map(fn($g) => ['url' => $g['url'] ?? '', 'thumb' => $g['thumb'] ?? '', 'width' => $g['width'] ?? null, 'height' => $g['height'] ?? null],
                              array_slice(array_values(array_filter($grids['data'] ?? [], 'is_array')), 0, 3));
            $out = json_encode(['success' => true, 'data' => $keep]);
            cachePut('game_cover', $coverKey, $out, 604800, $keep ? null : 86400);
            echo $out;
            exit;
        } elseif (is_array($searchData) && !empty($searchData['success'])) {
            $out = json_encode(['success' => false, 'error' => 'Game not found']);
            cachePut('game_cover', $coverKey, $out, 604800, 86400);              // "none found": 1 day
            echo $out;
            exit;
        } else {
            echo json_encode(['success' => false, 'error' => 'Upstream error']);   // not cached
            exit;
        }
        break;

    case 'hltb':
        // HowLongToBeat - search for game completion times
        $result = searchHltb($query);
        if ($result && $result['main_story'] > 0) {
            echo json_encode(['success' => true, 'data' => $result]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Game not found on HLTB']);
        }
        exit;

    case 'image_proxy':
        // Serves the covers the card needs from our own origin, so the export canvas
        // isn't tainted (CORS). It is NOT a general proxy:
        //  - only the image hosts our data sources use (anything else -> 403), so it
        //    can't fetch arbitrary pages or be pointed at internal services;
        //  - every hop (redirects included) is re-checked and the connection is pinned
        //    to the IP that was checked (no DNS-rebinding swap between check and fetch);
        //  - only raster images are passed on, with nosniff and a sandbox CSP, so a
        //    response can never run as a page on muhafid.com;
        //  - TMDB only in the sizes the site uses (w92–w1280): "original" files run to many MB,
        //    and every byte we relay counts against the hosting plan's monthly bandwidth;
        //  - 100 images per visitor per 10 minutes, 10 s timeout and a 5 MB cap.
        if (!function_exists('curl_init')) {
            http_response_code(500);
            echo json_encode(['error' => 'PHP cURL extension is not enabled']);
            exit;
        }
        // Exact host names only (no subdomain wildcards)
        $allowedImageHosts = [
            'image.tmdb.org',                                        // TMDB posters/backdrops
            'media.rawg.io',                                         // RAWG key art
            'cdn2.steamgriddb.com', 'cdn.steamgriddb.com',           // SteamGridDB covers
            's4.anilist.co',                                         // AniList covers
            'media.kitsu.app',                                       // Kitsu covers (anime/manga backup)
            'covers.openlibrary.org',                                // Open Library covers
            'books.google.com', 'books.googleusercontent.com',       // Google Books thumbnails
            'assets.hardcover.app',                                  // Hardcover covers
        ];
        // Goodreads covers sit on Amazon's image server: only Goodreads' book-cover folder there
        // (bookGrImageOk in lib/books.php), never the rest of that host
        // Open Library stores its covers on archive.org: covers.openlibrary.org redirects to
        // archive.org/download/<s|m|l>_covers_NNNN/..., which redirects to an iaNNN.us.archive.org
        // server. archive.org is allowed only as part of that chain, never as a starting point,
        // so the proxy can't relay arbitrary archive.org / Wayback Machine content.
        $startHost = '';
        $hostAllowed = function ($host, $path, $hop) use ($allowedImageHosts, &$startHost) {
            $host = strtolower(rtrim((string)$host, '.'));
            if (in_array($host, $allowedImageHosts, true)) return true;
            if ($host === 'm.media-amazon.com') return $hop === 0 && bookGrImageOk('https://m.media-amazon.com' . $path);
            if ($hop === 0 || $startHost !== 'covers.openlibrary.org') return false;
            if ($host === 'archive.org') return (bool)preg_match('#^/download/[sml]_covers_\d+/#', (string)$path);
            return (bool)preg_match('/^ia\d+\.us\.archive\.org$/', $host);
        };
        // All addresses the host resolves to must be public; returns the one to connect to
        $publicIp = function ($host) {
            $ips = [];
            if (filter_var($host, FILTER_VALIDATE_IP)) {
                $ips[] = $host;
            } else {
                foreach (@dns_get_record($host, DNS_A) ?: [] as $r) if (!empty($r['ip'])) $ips[] = $r['ip'];
                foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
                if (!$ips) $ips = @gethostbynamel($host) ?: [];
            }
            if (!$ips) return null;
            foreach ($ips as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return null;
            }
            foreach ($ips as $ip) if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $ip;
            return $ips[0];
        };
        $refuse = function ($code, $msg) {
            http_response_code($code);
            header('Content-Type: text/plain; charset=UTF-8');
            echo $msg;
            exit;
        };

        $url = $query;
        $verifySSL = getenv('APP_ENV') !== 'local';
        $maxBytes = 5 * 1024 * 1024;
        $imageData = null;
        $contentType = '';
        for ($hop = 0; $hop < 4; $hop++) {
            $parts = parse_url($url);
            $scheme = strtolower($parts['scheme'] ?? '');
            $host = $parts['host'] ?? '';
            if (!in_array($scheme, ['http', 'https'], true) || !$host || isset($parts['user']) || isset($parts['pass'])) {
                $refuse(400, 'Invalid image URL.');
            }
            if ($hop === 0) $startHost = strtolower(rtrim($host, '.'));
            if (!$hostAllowed($host, $parts['path'] ?? '', $hop)) $refuse(403, 'Image host not allowed.');
            if ($hop === 0 && strtolower(rtrim($host, '.')) === 'image.tmdb.org'
                && !preg_match('#^/t/p/w(92|154|185|342|500|780|1280)/[A-Za-z0-9_-]+\.(jpg|png|webp)$#', $parts['path'] ?? '')) {
                $refuse(403, 'Image size not allowed.');
            }
            $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
            if (!in_array($port, [80, 443], true)) $refuse(403, 'Image port not allowed.');
            $ip = $publicIp($host);
            if (!$ip) $refuse(403, 'Access to internal networks is forbidden.');

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RESOLVE => ["{$host}:{$port}:" . (strpos($ip, ':') !== false ? "[{$ip}]" : $ip)],
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,           // redirects are followed by this loop, re-checked
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_MAXFILESIZE => $maxBytes,
                CURLOPT_NOPROGRESS => false,
                CURLOPT_PROGRESSFUNCTION => function ($c, $dlTotal, $dlNow) use ($maxBytes) { return $dlNow > $maxBytes ? 1 : 0; },
                CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; muhafid.com image proxy)',
                CURLOPT_SSL_VERIFYPEER => $verifySSL,
                CURLOPT_SSL_VERIFYHOST => $verifySSL ? 2 : 0,
            ]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $next = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $contentType = strtolower((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
            curl_close($ch);

            if ($code >= 300 && $code < 400 && $next) { $url = $next; continue; }
            if ($code === 200 && $body !== false && $body !== '') $imageData = $body;
            break;
        }

        $mime = trim(explode(';', $contentType)[0]);
        if ($imageData === null) $refuse(404, 'Image not found');
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'], true)) {
            $refuse(415, 'Not an image.');
        }
        header("Content-Type: {$mime}");
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cache-Control: public, max-age=86400');
        echo $imageData;
        exit;

    case 'translate':
        $text = $query;
        if (empty($text)) {
            echo json_encode(['error' => 'No text provided']);
            exit;
        }

        // A real Arabic translation contains Arabic letters. Anything else is an error message
        // dressed up as a translation (MyMemory answers "QUERY LENGTH LIMIT EXCEEDED…" with
        // HTTP 200) and must never reach the card.
        $isArabic = fn($t) => is_string($t) && trim($t) !== '' && preg_match('/[\x{0600}-\x{06FF}]/u', $t);
        $ok = function ($t) {
            echo json_encode(['responseStatus' => 200, 'responseData' => ['translatedText' => $t]]);
            exit;
        };

        // 1. Google Translate (client=dict-chrome-ex). A long synopsis takes it 4–6 s from our
        // server, so it gets 10 s: a translation is fetched once per work and cached in the browser.
        $dictUrl = "https://translate.googleapis.com/translate_a/single?client=dict-chrome-ex&sl=en&tl=ar&dt=t&q=" . urlencode($text);
        $data = json_decode(fetchUrl($dictUrl, [], null, 10), true);
        if ($data && isset($data[0]) && is_array($data[0])) {
            $translatedText = '';
            foreach ($data[0] as $segment) {
                if (isset($segment[0])) $translatedText .= $segment[0];
            }
            if ($isArabic($translatedText)) $ok($translatedText);
        }

        // 2. Fallback: MyMemory. It refuses more than 500 characters, so a long text goes in
        // pieces cut at sentence ends (≤ 480 chars each); every piece must come back as Arabic.
        $pieces = [];
        $cur = '';
        foreach (preg_split('/(?<=[.!?…])\s+/u', trim($text)) as $sentence) {
            while (mb_strlen($sentence) > 480) {   // one very long sentence: cut it at a space
                $cut = mb_strrpos(mb_substr($sentence, 0, 480), ' ') ?: 480;
                $pieces[] = trim(($cur !== '' ? $cur . ' ' : '') . mb_substr($sentence, 0, $cut));
                $cur = '';
                $sentence = ltrim(mb_substr($sentence, $cut));
            }
            if ($cur !== '' && mb_strlen($cur) + 1 + mb_strlen($sentence) > 480) { $pieces[] = $cur; $cur = ''; }
            $cur = $cur === '' ? $sentence : $cur . ' ' . $sentence;
        }
        if ($cur !== '') $pieces[] = $cur;
        if (count($pieces) <= 6) {   // MyMemory's free quota is small; very long texts stay English
            $out = [];
            foreach ($pieces as $piece) {
                $mm = json_decode(fetchUrl("https://api.mymemory.translated.net/get?q=" . urlencode($piece) . "&langpair=en|ar", [], null, 5), true);
                $t = $mm['responseData']['translatedText'] ?? null;
                if ((int)($mm['responseStatus'] ?? 0) !== 200 || !$isArabic($t)) { $out = null; break; }
                $out[] = $t;
            }
            if ($out) $ok(implode(' ', $out));
        }

        echo json_encode(['error' => 'Translation failed']);
        exit;

    case 'anime':
    case 'manga':
        // AniList is the source, Kitsu the backup (see the waterfall below)
        $url = 'ANILIST_PRIMARY';
        break;

    case 'book':
        // Hardcover, then Google Books, then Open Library (lib/books.php). Over this visitor's budget
        // for the keyed sources: Open Library only (the search still answers).
        $url = 'BOOKS';
        break;

    case 'book_details':
    case 'book_item':
        // One book by the id the site stores (hc:… gb:… gr:… /works/OL…W):
        //  - book_details: its description and a cover (looked for at the other sources when it has none)
        //  - book_item: the whole book, as a search result (a work page's "rate it" when the search
        //    no longer lists that id first)
        if (!preg_match(BOOK_ID_RE, $query)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid book id']);
            exit;
        }
        $ckey = "$type|$query";
        if (($hit = cacheGet('book', $ckey, 7 * 86400)) !== false) { header('X-Cache: HIT'); echo $hit; exit; }
        // One visitor can't spend the site's daily Hardcover / Google budget on look-ups (a person picks a few books)
        if (rateLimited('bookone', 60, 600)) {
            http_response_code(429);
            header('Retry-After: 600');
            echo json_encode(['error' => 'Too many requests']);
            exit;
        }
        $b = bookById($query);
        if (!$b) {
            echo json_encode($type === 'book_item' ? ['docs' => []] : ['description' => '', 'cover' => null]);
            exit;
        }
        if ($type === 'book_details') {
            $out = json_encode(['description' => (string)bookFindDescription($b), 'cover' => bookFindCover($b)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $out = json_encode(['docs' => [$b]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        cachePut('book', $ckey, $out, 7 * 86400);
        echo $out;
        exit;

    case 'book_link':
        // A link to the book (Hardcover, Google Books, Open Library, Goodreads) or an ISBN, pasted
        // into the book search when typing the title didn't find it
        if (rateLimited('booklink', 20, 600)) {
            http_response_code(429);
            header('Retry-After: 600');
            echo json_encode(['error' => 'Too many requests']);
            exit;
        }
        $ckey = 'link|' . trim($query);
        if (($hit = cacheGet('book', $ckey, 7 * 86400)) !== false) { header('X-Cache: HIT'); echo $hit; exit; }
        $b = bookFromLink($query);
        $out = json_encode(['docs' => $b ? [$b] : []], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($b) cachePut('book', $ckey, $out, 7 * 86400);
        echo $out;
        exit;

    case 'book_check':
        // The owner's home dashboard: hand-entered books the daily look-up isn't sure about
        // (book_waiting 'unsure'), and the owner's yes / no. Locked by OWNER_KEY (CranL Environment,
        // the same value in the dashboard's dash.env), sent as the X-Owner-Key header.
        // No key set (or shorter than 32 characters), or the wrong one: answers as if it didn't exist.
        // A long random key can't be guessed, so there's nothing to rate-limit.
        $given = $_SERVER['HTTP_X_OWNER_KEY'] ?? '';
        if (strlen($OWNER_KEY) < 32 || !is_string($given) || $given === '' || !hash_equals($OWNER_KEY, $given)) {
            http_response_code(404);
            echo json_encode(['error' => 'Not found']);
            exit;
        }
        $pdo = getDB();
        if (!$pdo) { http_response_code(503); echo json_encode(['error' => 'No database']); exit; }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            // {"work_id": 123, "answer": "yes" | "no"}: yes = link it to the found book, no = keep looking (not that one)
            $in = json_decode(file_get_contents('php://input', false, null, 0, 1025), true);
            $wid = (int)($in['work_id'] ?? 0);
            $ans = $in['answer'] ?? '';
            if ($wid < 1 || !in_array($ans, ['yes', 'no'], true)) {
                http_response_code(400);
                echo json_encode(['error' => 'work_id and answer (yes/no) needed']);
                exit;
            }
            $st = $pdo->prepare("UPDATE book_waiting SET status = ? WHERE work_id = ? AND status = 'unsure'");
            $st->execute([$ans === 'yes' ? 'confirm' : 'reject', $wid]);
            if (!$st->rowCount()) { http_response_code(409); echo json_encode(['error' => 'Not waiting for an answer']); exit; }
            $done = bookWaitRun($pdo);   // apply it now (answers go first), not at tomorrow's run
            echo json_encode(['work_id' => $wid, 'result' => $done[$wid] ?? 'saved']);
            exit;
        }
        $rows = [];
        try {
            $q = $pdo->query("SELECT bw.work_id, bw.title, bw.link, bw.candidate, bw.candidate_title, bw.candidate_author,
                                     bw.updated_at, w.rater_count
                              FROM book_waiting bw JOIN works w ON w.id = bw.work_id
                              WHERE bw.status = 'unsure' ORDER BY bw.updated_at LIMIT 20");
            foreach ($q as $r) {
                $b = $r['candidate'] ? bookById($r['candidate']) : null;   // a few a month: cheap
                $rows[] = [
                    'work_id' => (int)$r['work_id'], 'typed' => $r['title'], 'link' => $r['link'],
                    'raters' => (int)$r['rater_count'], 'since' => $r['updated_at'],
                    'found' => ['id' => $r['candidate'], 'title' => $b['title'] ?? $r['candidate_title'],
                                'author' => $b['author_name'][0] ?? $r['candidate_author'],
                                'year' => $b['first_publish_year'] ?? null, 'url' => $b['url'] ?? null,
                                'cover' => $b['thumb_url'] ?? ($b['cover_url'] ?? null),
                                'source' => bookSourceName((string)$r['candidate']),
                                // already someone's own work under that id: yes stays "unsure" (a duplicate)
                                'taken' => (bool)findWorkId($pdo, 'book', (string)$r['candidate'])],
                ];
            }
        } catch (PDOException $e) {
            error_log('CCCC book_check: ' . $e->getMessage());   // migration 008 not run yet: nothing to show
        }
        echo json_encode(['unsure' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;

    case 'log':
        // Save classification data to MySQL (one vote per IP per work, UPSERT)
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            exit;
        }

        $raw   = file_get_contents('php://input', false, null, 0, 16385);
        if (strlen($raw) > 16384) {   // a real payload is well under 2 KB
            http_response_code(413);
            echo json_encode(['error' => 'Payload too large']);
            exit;
        }
        $input = json_decode($raw, true);
        $validTypes = ['anime', 'manga', 'movie', 'tv', 'game', 'book', 'manual'];
        if (!is_array($input) || !in_array($input['content_type'] ?? null, $validTypes, true) || !isset($input['ratings'])) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid payload']);
            exit;
        }

        // The work's id must look like the ids the site itself sends for that type
        $idPatterns = [
            'anime' => '/^(anilist|kitsu|mal):\d{1,10}$/', 'manga' => '/^(anilist|kitsu|mal):\d{1,10}$/',
            'movie' => '/^\d{1,10}$/', 'tv' => '/^\d{1,10}$/',
            'game'  => '/^[a-z0-9-]{1,200}$/i',
            'book'  => BOOK_ID_RE,
            'manual' => '/^manual:.{1,200}$/su',
        ];
        $cid = (string)($input['content_id'] ?? '');
        if (!preg_match($idPatterns[$input['content_type']], $cid)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid content id']);
            exit;
        }

        $pdo = getDB();
        if (!$pdo && getenv('APP_ENV') !== 'local') {
            // Production without a database: refuse rather than write an unbounded file
            http_response_code(503);
            echo json_encode(['error' => 'Storage unavailable']);
            exit;
        }
        if (!$pdo) {
            // Local development only: no database, so keep a JSONL log instead
            $logEntry = [
                'id'           => uniqid(),
                'content_id'   => $input['content_id'] ?? null,
                'content_type' => $input['content_type'],
                'title'        => $input['title'] ?? '',
                'ratings'      => $input['ratings'],
                'badges'       => $input['badges'] ?? [],
                'classifier'   => $input['classifier'] ?? '',
                'rating'       => $input['rating'] ?? '',
                'lang'         => $input['lang'] ?? '',
                'guide_version' => GUIDE_VERSION,
                'finished'     => $input['finished'] ?? null,
                'clean_confirmed' => !empty($input['clean_confirmed']) ? 1 : 0,
                'custom_synopsis' => !empty($input['custom_synopsis']) ? 1 : 0,
                'synopsis'     => !empty($input['custom_synopsis']) ? ($input['synopsis'] ?? '') : '',
                'orientation'  => $input['orientation'] ?? 'horizontal',
                'action'       => $input['action'] ?? 'export',
                'created_at'   => date('c')
            ];
            file_put_contents($logFile, json_encode($logEntry, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
            echo json_encode(['status' => 'ok', 'storage' => 'jsonl_fallback']);
            exit;
        }

        try {
            // ── 1. Resolve ratings & badges ──────────────────────────────
            $ratings = is_array($input['ratings']) ? $input['ratings'] : [];
            // A level is 0 (absent) or 1–3; anything else counts as absent
            $lvl = function ($k) use ($ratings) { $v = (int)($ratings[$k] ?? 0); return ($v >= 0 && $v <= 3) ? $v : 0; };
            $badges  = is_array($input['badges'])  ? $input['badges']  : [];
            if (in_array($input['content_type'], ['book', 'manga'], true)) unset($badges['nomusic']);   // read, not heard

            $contentId   = cleanText($input['content_id'] ?? 'manual', 255);
            $contentType = $input['content_type'];
            $title       = cleanText($input['title'] ?? '', 500);
            $classifier  = cleanText($input['classifier'] ?? '', 100);
            if ($contentType === 'manual' && mb_strlen($contentId) <= strlen('manual:')) {
                http_response_code(400);   // the title was nothing but invisible characters
                echo json_encode(['error' => 'Invalid content id']);
                exit;
            }
            $orientation = in_array($input['orientation'] ?? '', ['horizontal','vertical']) ? $input['orientation'] : 'horizontal';
            $action      = in_array($input['action'] ?? '', ['export','copy','rate']) ? $input['action'] : 'export';
            // Classifier's own /10 score (optional) and which site the rating came from
            $rating = null;
            if (isset($input['rating']) && preg_match('/^\d{1,2}(\.\d{1,2})?$/', (string)$input['rating'])) {
                $r = (float)$input['rating'];
                if ($r >= 0 && $r <= 10) $rating = $r;
            }
            $lang = in_array($input['lang'] ?? '', ['ar', 'en'], true) ? $input['lang'] : 'ar';
            // The classifier's own synopsis (only stored when they wrote it): plain text,
            // control characters stripped, capped. Never rendered server-side; escape on display.
            $customSyn = !empty($input['custom_synopsis']) ? 1 : 0;
            $synopsis = null;
            if ($customSyn && isset($input['synopsis']) && is_string($input['synopsis'])) {
                $syn = cleanText($input['synopsis'], 2000, true);
                if ($syn !== '') $synopsis = $syn;
            }

            // Keyed hash of the visitor's address (clientIp: the edge-appended one) — never stored raw
            $ipHash   = ipHash();
            // After IP_HASH_SECRET is set, a returning visitor's old (unkeyed) rows move to the keyed
            // hash the first time they rate again, so nobody is counted twice. IGNORE skips a row
            // that would clash (the same work already saved under the keyed hash).
            $legacyHash = legacyIpHash();
            if ($legacyHash !== $ipHash) {
                $pdo->prepare("UPDATE IGNORE classifications SET ip_hash = ? WHERE ip_hash = ?")->execute([$ipHash, $legacyHash]);
            }

            // Rate limit: at most 30 different works per visitor per 10 minutes
            $recent = $pdo->prepare("SELECT COUNT(*) FROM classifications WHERE ip_hash = ? AND updated_at > (NOW() - INTERVAL 10 MINUTE)");
            $recent->execute([$ipHash]);
            if ((int)$recent->fetchColumn() >= 30) {
                http_response_code(429);
                echo json_encode(['error' => 'Too many requests']);
                exit;
            }

            // ── 2. Find or add the work ──────────────────────────────────
            // Our own work id (works.id) is what the public pages will use. work_sources maps
            // every source id to it (findWorkId), so a work keeps its id if its source changes.
            // A NEW work's title comes from its source, by id (canonicalTitle) — never from the
            // browser: the card title is editable and the API can be called directly. An id the
            // source says doesn't exist is refused. Manual entries keep the typed title; if the
            // source can't be reached, the sent title is kept (capped) rather than losing the vote.
            // The title is set once, by the first vote; later voters can't rename a work.
            // A work is only ever saved here, when someone rates it (not when it's opened).
            $workId = findWorkId($pdo, $contentType, $contentId);
            if (!$workId) {
                if ($contentType !== 'manual') {
                    $canon = canonicalTitle($contentType, $contentId);
                    if ($canon && !$canon['found']) {
                        http_response_code(400);
                        echo json_encode(['error' => 'Unknown work']);
                        exit;
                    }
                    if ($canon && $canon['title'] !== '') $title = cleanText($canon['title'], 500);
                }
                // A duplicate key means a parallel save added it a moment ago: use that row
                $pdo->prepare(
                    "INSERT INTO works (content_id, content_type, title) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)"
                )->execute([$contentId, $contentType, $title]);
                $workId = (int)$pdo->lastInsertId();
                saveTitleNorm($pdo, $workId, $title);
                linkWorkSource($pdo, $workId, $contentType, $contentId);
            }

            // ── 3. Upsert the classification (one row per IP per work) ───
            $pdo->prepare(
                "INSERT INTO classifications
                    (work_id, ip_hash,
                     kufr, sex, nudity, vices, magic, lgbt, gore, addiction, lootbox, p2w,
                     badge_nomusic, badge_noprofanity, badge_noaffairs,
                     classifier, orientation, action)
                 VALUES
                    (?, ?,
                     ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                     ?, ?, ?,
                     ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                     kufr             = VALUES(kufr),
                     sex              = VALUES(sex),
                     nudity           = VALUES(nudity),
                     vices            = VALUES(vices),
                     magic            = VALUES(magic),
                     lgbt             = VALUES(lgbt),
                     gore             = VALUES(gore),
                     addiction        = VALUES(addiction),
                     lootbox          = VALUES(lootbox),
                     p2w              = VALUES(p2w),
                     badge_nomusic    = VALUES(badge_nomusic),
                     badge_noprofanity= VALUES(badge_noprofanity),
                     badge_noaffairs  = VALUES(badge_noaffairs),
                     classifier       = VALUES(classifier),
                     orientation      = VALUES(orientation),
                     action           = VALUES(action),
                     updated_at       = NOW()"
            )->execute([
                $workId, $ipHash,
                $lvl('kufr'),
                $lvl('sex'),
                $lvl('nudity'),
                $lvl('vices'),
                $lvl('magic'),
                $lvl('lgbt'),
                $lvl('gore'),
                $lvl('addiction'),
                $lvl('lootbox'),
                $lvl('p2w'),
                !empty($badges['nomusic'])     ? 1 : 0,
                !empty($badges['noprofanity']) ? 1 : 0,
                !empty($badges['noaffairs'])   ? 1 : 0,
                $classifier, $orientation, $action
            ]);

            // ── 4. Classifier /10 score, site language, synopsis, guide version ─
            // Follow-up UPDATEs, so the rating above is saved even if one of these fails.
            // The columns come from data/migrations/001_baseline.sql.
            try {
                $pdo->prepare("UPDATE classifications SET classifier_rating = ?, lang = ?, custom_synopsis = ?, synopsis = ?
                               WHERE work_id = ? AND ip_hash = ?")
                    ->execute([$rating, $lang, $customSyn, $synopsis, $workId, $ipHash]);
            } catch (PDOException $e) {
                error_log('CCCC score/lang/synopsis not saved: ' . $e->getMessage());
            }
            // The rating-guide version (GUIDE_VERSION, set server-side)
            try {
                $pdo->prepare("UPDATE classifications SET guide_version = ? WHERE work_id = ? AND ip_hash = ?")
                    ->execute([GUIDE_VERSION, $workId, $ipHash]);
            } catch (PDOException $e) {
                error_log('CCCC guide_version not saved: ' . $e->getMessage());
            }
            // "Did you finish it?" and the clean confirmation (lib/community.php; migration 006). Always
            // written, so rating again replaces an older answer (an old cached page sends none: NULL,
            // counted as finished). Its own UPDATE: if migration 006 hasn't run, only this is lost.
            $finished = in_array($input['finished'] ?? null, ['yes', 'ongoing', 'no'], true) ? $input['finished'] : null;
            $clean = !empty($input['clean_confirmed']) ? 1 : 0;
            try {
                $pdo->prepare("UPDATE classifications SET finished = ?, clean_confirmed = ? WHERE work_id = ? AND ip_hash = ?")
                    ->execute([$finished, $clean, $workId, $ipHash]);
            } catch (PDOException $e) {
                error_log('CCCC finished/clean_confirmed not saved: ' . $e->getMessage());
            }

            // A book nobody's source had, entered by hand from the book search: looked up again daily
            // (book_waiting, lib/books.php). Only for a new hand-entered work.
            if ($contentType === 'manual' && ($input['manual_kind'] ?? null) === 'book') {
                bookWaitAdd($pdo, (int)$workId, $title, $input['book_link'] ?? null);
            }

            // ── 5. Sync rater_count (unique IPs who rated this work) ─────
            $pdo->prepare(
                "UPDATE works
                 SET rater_count = (SELECT COUNT(*) FROM classifications WHERE work_id = ?),
                     updated_at  = NOW()
                 WHERE id = ?"
            )->execute([$workId, $workId]);

            // The work's page + how this rating compares with the visitors' (the tool's "saved" note)
            $note = null;
            try {
                require_once __DIR__ . '/lib/workpage.php';
                $note = workSavedNote($pdo, (int)$workId, $contentType, $lvl, $lang === 'en');
            } catch (Throwable $e) {
                error_log('CCCC saved note: ' . $e->getMessage());
            }
            echo json_encode(['status' => 'ok', 'work_id' => (int)$workId, 'storage' => 'mysql'] + ($note ?? []));
            bookWaitDaily(fn() => $pdo);   // once a day, after the answer has gone out

        } catch (PDOException $e) {
            error_log('CCCC log error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Database error']);
        }
        exit;

    case 'stats':
        // Return aggregate stats — from MySQL if available, JSONL fallback.
        // Counts only (no names, no IPs, no per-work ratings). Cached 60 s: the owner's
        // dashboard polls it, and it is public.
        if (($hit = cacheGet('stats', 'stats', 60)) !== false) { echo $hit; exit; }
        $pdo = getDB();

        if ($pdo) {
            try {
                $totalRaters = (int)$pdo->query("SELECT SUM(rater_count) FROM works")->fetchColumn();
                $totalWorks  = (int)$pdo->query("SELECT COUNT(*) FROM works WHERE rater_count > 0")->fetchColumn();
                $byType = [];
                foreach ($pdo->query("SELECT content_type, SUM(rater_count) as cnt FROM works GROUP BY content_type") as $row) {
                    $byType[$row['content_type']] = (int)$row['cnt'];
                }
                $top = [];
                foreach ($pdo->query("SELECT title, content_type, rater_count FROM works WHERE content_type <> 'manual' ORDER BY rater_count DESC LIMIT 10") as $row) {
                    $top[] = $row;
                }
                $out = [
                    'total_raters' => $totalRaters,
                    'total_works'  => $totalWorks,
                    'by_type'      => $byType,
                    'top_works'    => $top,
                    'source'       => 'mysql',
                    'schema_version' => schemaVersion($pdo),   // latest data/migrations file applied
                ];
                // The classifier /10 score + language — only once the columns exist (added
                // automatically on the first rating save). Guarded so stats works before then.
                try {
                    $r = $pdo->query("SELECT COUNT(classifier_rating) AS scored, ROUND(AVG(classifier_rating), 2) AS avg_score FROM classifications")->fetch();
                    $out['scored_count'] = (int)$r['scored'];
                    $out['avg_score']    = $r['avg_score'] !== null ? (float)$r['avg_score'] : null;
                    $byLang = [];
                    foreach ($pdo->query("SELECT lang, COUNT(*) AS cnt FROM classifications WHERE lang IS NOT NULL GROUP BY lang") as $row) {
                        $byLang[$row['lang']] = (int)$row['cnt'];
                    }
                    $out['by_lang'] = $byLang;
                    $out['custom_synopses'] = (int)$pdo->query("SELECT COUNT(*) FROM classifications WHERE custom_synopsis = 1")->fetchColumn();
                } catch (PDOException $e) { /* columns not added yet */ }
                // Ratings per guide version (separate guard: this column arrives later)
                $out['guide_version'] = GUIDE_VERSION;
                try {
                    $byGuide = [];
                    foreach ($pdo->query("SELECT guide_version, COUNT(*) AS cnt FROM classifications WHERE guide_version IS NOT NULL GROUP BY guide_version") as $row) {
                        $byGuide['v' . (int)$row['guide_version']] = (int)$row['cnt'];
                    }
                    $out['by_guide_version'] = $byGuide;
                } catch (PDOException $e) { /* column not added yet */ }
                // Activity over time, in the database's clock (db_now tells the reader which).
                // new = first rating of a work by that person (created_at); updated = a re-export.
                try {
                    $out['db_now'] = $pdo->query("SELECT DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s')")->fetchColumn();
                    $daily = [];
                    foreach ($pdo->query(
                        "SELECT DATE(c.created_at) AS d, w.content_type AS t, c.action AS a, COUNT(*) AS n
                         FROM classifications c JOIN works w ON w.id = c.work_id
                         WHERE c.created_at >= CURDATE() - INTERVAL 89 DAY
                         GROUP BY d, t, a ORDER BY d") as $row) {
                        $d = $row['d'];
                        $daily[$d] ??= ['day' => $d, 'new' => 0, 'by_type' => [], 'by_action' => []];
                        $daily[$d]['new'] += (int)$row['n'];
                        $daily[$d]['by_type'][$row['t']] = ($daily[$d]['by_type'][$row['t']] ?? 0) + (int)$row['n'];
                        $daily[$d]['by_action'][$row['a']] = ($daily[$d]['by_action'][$row['a']] ?? 0) + (int)$row['n'];
                    }
                    $out['daily'] = array_values($daily);
                    $hourly = [];
                    foreach ($pdo->query(
                        "SELECT DATE_FORMAT(created_at, '%Y-%m-%d %H:00') AS h, COUNT(*) AS n FROM classifications
                         WHERE created_at >= NOW() - INTERVAL 48 HOUR GROUP BY h ORDER BY h") as $row) {
                        $hourly[] = ['hour' => $row['h'], 'new' => (int)$row['n']];
                    }
                    $out['hourly'] = $hourly;
                    $out['last_rating_at'] = $pdo->query("SELECT DATE_FORMAT(MAX(updated_at), '%Y-%m-%d %H:%i:%s') FROM classifications")->fetchColumn() ?: null;
                    $out['activity_3h'] = (int)$pdo->query("SELECT COUNT(*) FROM classifications WHERE updated_at >= NOW() - INTERVAL 3 HOUR")->fetchColumn();
                    $out['updated_24h'] = (int)$pdo->query(
                        "SELECT COUNT(*) FROM classifications WHERE updated_at >= NOW() - INTERVAL 24 HOUR AND updated_at > created_at")->fetchColumn();
                    $out['by_action'] = [];
                    foreach ($pdo->query("SELECT action, COUNT(*) AS n FROM classifications GROUP BY action") as $row) {
                        $out['by_action'][$row['action']] = (int)$row['n'];
                    }
                    $out['by_orientation'] = [];
                    foreach ($pdo->query("SELECT orientation, COUNT(*) AS n FROM classifications GROUP BY orientation") as $row) {
                        $out['by_orientation'][$row['orientation']] = (int)$row['n'];
                    }
                    // How often each tile is marked (any level) and each badge given, across all ratings
                    $cols = ['kufr', 'sex', 'nudity', 'vices', 'magic', 'lgbt', 'gore', 'addiction', 'lootbox', 'p2w'];
                    $sel = implode(', ', array_map(fn($c) => "SUM($c > 0) AS $c", $cols))
                         . ', SUM(badge_nomusic) AS nomusic, SUM(badge_noprofanity) AS noprofanity, SUM(badge_noaffairs) AS noaffairs, COUNT(*) AS total';
                    $r = $pdo->query("SELECT $sel FROM classifications")->fetch();
                    $out['tiles'] = array_map('intval', $r);
                } catch (PDOException $e) { error_log('CCCC stats timeline: ' . $e->getMessage()); }
                // Hand-entered books still being looked up (book_waiting, migration 008): counts per status,
                // so the owner's dashboard can show how many wait for a yes/no ('unsure')
                try {
                    $out['books_waiting'] = [];
                    foreach ($pdo->query("SELECT status, COUNT(*) AS n FROM book_waiting GROUP BY status") as $row) {
                        $out['books_waiting'][$row['status']] = (int)$row['n'];
                    }
                } catch (PDOException $e) { unset($out['books_waiting']); }
                $json = json_encode($out);
                cachePut('stats', 'stats', $json, 60);
                echo $json;
            } catch (PDOException $e) {
                error_log('CCCC stats error: ' . $e->getMessage());
                echo json_encode(['error' => 'Database error']);
            }
        } else {
            // Fallback: read from JSONL
            if (!file_exists($logFile)) {
                echo json_encode(['total_raters' => 0, 'by_type' => [], 'source' => 'jsonl']);
                exit;
            }
            $lines    = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $byType   = [];
            $byAction = [];
            foreach ($lines as $line) {
                $entry = json_decode($line, true);
                if ($entry) {
                    $t = $entry['content_type'] ?? 'unknown';
                    $a = $entry['action']       ?? 'export';
                    $byType[$t]   = ($byType[$t]   ?? 0) + 1;
                    $byAction[$a] = ($byAction[$a] ?? 0) + 1;
                }
            }
            echo json_encode([
                'total_raters' => count($lines),
                'by_type'      => $byType,
                'by_action'    => $byAction,
                'source'       => 'jsonl'
            ]);
        }
        exit;

    case 'lookup':
        // Consensus ratings for one work, kept for the future per-work pages. Switched off
        // until those pages exist: no page uses it, and it would let anyone harvest every
        // work's ratings. When re-enabling, keep it to totals (no names, no individual rows)
        // and add a per-IP rate limit like `log`.
        if (!LOOKUP_ENABLED) {
            http_response_code(404);
            echo json_encode(['error' => 'Not available']);
            exit;
        }
        // Usage: proxy.php?type=lookup&query=CONTENT_ID&content_type=anime
        $lookupId   = $query;
        $lookupType = is_string($_GET['content_type'] ?? null) ? $_GET['content_type'] : '';

        if (!$lookupId || !$lookupType) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing query or content_type']);
            exit;
        }

        $pdo = getDB();
        if (!$pdo) {
            echo json_encode(['found' => false, 'reason' => 'db_unavailable']);
            exit;
        }

        try {
            $stmt = $pdo->prepare("SELECT * FROM works WHERE content_id = ? AND content_type = ?");
            $stmt->execute([$lookupId, $lookupType]);
            $work = $stmt->fetch();

            if (!$work || (int)$work['rater_count'] === 0) {
                echo json_encode(['found' => false]);
                exit;
            }

            $workId     = $work['id'];
            $totalCount = (int)$work['rater_count'];
            $categories = ['kufr','sex','nudity','vices','magic','lgbt','gore','addiction','lootbox','p2w'];
            $consensus  = [];
            $scoreTotal = 0;

            // Majority vote (mode) per category — presence threshold 30%
            foreach ($categories as $cat) {
                $stmt = $pdo->prepare(
                    "SELECT `{$cat}` AS level, COUNT(*) AS votes
                     FROM classifications
                     WHERE work_id = ? AND `{$cat}` > 0
                     GROUP BY `{$cat}`
                     ORDER BY votes DESC, `{$cat}` ASC
                     LIMIT 1"
                );
                $stmt->execute([$workId]);
                $row = $stmt->fetch();

                if ($row && ($row['votes'] / $totalCount) >= 0.30) {
                    $level = (int)$row['level'];
                    $pts   = $level === 1 ? 3 : ($level === 2 ? 2 : 1);
                    $consensus[$cat] = [
                        'level'   => $level,
                        'votes'   => (int)$row['votes'],
                        'percent' => round(($row['votes'] / $totalCount) * 100) . '%'
                    ];
                    $scoreTotal += $pts;
                }
            }

            // Badge consensus
            $badgeKeys = ['badge_nomusic','badge_noprofanity','badge_noaffairs'];
            $badgeOut  = [];
            foreach ($badgeKeys as $badge) {
                $stmt = $pdo->prepare(
                    "SELECT COUNT(*) AS cnt FROM classifications WHERE work_id = ? AND `{$badge}` = 1"
                );
                $stmt->execute([$workId]);
                $cnt = (int)$stmt->fetchColumn();
                if ($cnt > 0 && ($cnt / $totalCount) >= 0.30) {
                    $key = str_replace('badge_', '', $badge);
                    $badgeOut[$key] = [
                        'count'   => $cnt,
                        'percent' => round(($cnt / $totalCount) * 100) . '%'
                    ];
                }
            }

            echo json_encode([
                'found'           => true,
                'work'            => [
                    'title'        => $work['title'],
                    'content_type' => $work['content_type'],
                    'content_id'   => $work['content_id'],
                    'rater_count'  => $totalCount
                ],
                'consensus'       => $consensus,
                'badges'          => $badgeOut,
                'severity_score'  => $scoreTotal
            ], JSON_UNESCAPED_UNICODE);

        } catch (PDOException $e) {
            error_log('CCCC lookup error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Database error']);
        }
        exit;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Invalid type']);
        exit;
}

function fetchAniListFallback($query, $type) {
    $format = $type === 'anime' ? 'ANIME' : 'MANGA';
    
    // GraphQL query to fetch exact fields needed and automatically filter NSFW (isAdult: false).
    // The search text goes in as a variable, never spliced into the query itself.
    $graphql = 'query ($search: String) {
      Page(page: 1, perPage: 20) {
        media(search: $search, type: ' . $format . ', isAdult: false, sort: POPULARITY_DESC) {
          id
          title { romaji english }
          coverImage { extraLarge large }
          description
          averageScore
          episodes
          chapters
          volumes
          genres
          status
        }
      }
    }';

    $payload = json_encode(['query' => $graphql, 'variables' => ['search' => (string)$query]]);
    $headers = [
        'Content-Type: application/json',
        'Accept: application/json'
    ];

    if (upstreamDown('anilist')) return ['error' => 'AniList cooling down'];
    $response = fetchUrl('https://graphql.anilist.co', $headers, $payload, 3);
    $anilistData = json_decode($response, true);

    if (!$anilistData || isset($anilistData['error'])) {
        // 429 = AniList's rate limit (1-minute timeout); anything else = down/slow for now
        upstreamMark('anilist', false, upstreamStatus($response) === 429 ? 65 : 30);
        return ['error' => $anilistData['error'] ?? 'AniList API Error'];
    }
    upstreamMark('anilist', true);

    $jikanFormat = ['data' => []];

    if (isset($anilistData['data']['Page']['media'])) {
        foreach ($anilistData['data']['Page']['media'] as $item) {
            $jikanFormat['data'][] = [
                'mal_id' => $item['id'], // NOTE: this is an AniList ID, not a MAL ID — see id_source
                'id_source' => 'anilist',
                'title' => !empty($item['title']['english']) ? $item['title']['english'] : (!empty($item['title']['romaji']) ? $item['title']['romaji'] : 'Unknown Title'),
                'title_english' => $item['title']['english'] ?? '',
                'images' => [
                    'jpg' => [
                        'image_url' => $item['coverImage']['large'] ?? '',
                        'small_image_url' => $item['coverImage']['large'] ?? '',
                        'large_image_url' => $item['coverImage']['extraLarge'] ?? ''
                    ]
                ],
                'synopsis' => strip_tags($item['description'] ?? ''),
                'score' => isset($item['averageScore']) ? ($item['averageScore'] / 10) : 0,
                'episodes' => $item['episodes'] ?? 0,
                'chapters' => $item['chapters'] ?? 0,
                'volumes' => $item['volumes'] ?? 0,
                'genres' => array_map(function($g) { return ['name' => $g]; }, $item['genres'] ?? []),
                'airing' => workAiring($item['status'] ?? null),
                'members' => 0 // Fallback for SmartSort
            ];
        }
    }
    
    return $jikanFormat;
}

/**
 * Is the work still coming out, by its source's status? true (airing, between seasons, on a break,
 * not out yet), false (ended or cancelled), null (unknown). The tool offers «أكملته» only when it
 * isn't still coming out, and «العمل مستمر» only when it isn't over (js/ui.js, finish row).
 * AniList: RELEASING/HIATUS/NOT_YET_RELEASED/FINISHED/CANCELLED; Kitsu: current/upcoming/tba/
 * unreleased/finished; TMDB tv (read in the browser from tv_details): see js/ui.js tmdbAiring.
 */
function workAiring($status)
{
    $s = strtolower((string)$status);
    if (in_array($s, ['releasing', 'hiatus', 'not_yet_released', 'current', 'upcoming', 'tba', 'unreleased'], true)) return true;
    if (in_array($s, ['finished', 'cancelled'], true)) return false;
    return null;
}

/**
 * Kitsu search (backup when AniList fails), normalized to the same shape as AniList/Jikan
 * results. Free, no key. Adult titles are dropped (nsfw flag or R18 age rating).
 */
const KITSU_GENRES = ['Action', 'Adventure', 'Comedy', 'Drama', 'Fantasy', 'Horror', 'Mystery', 'Romance',
    'Science Fiction', 'Slice of Life', 'Sports', 'Supernatural', 'Thriller', 'Psychological', 'Mecha',
    'Music', 'Historical', 'Military', 'Martial Arts', 'Samurai', 'Magic', 'School', 'Space', 'Super Power',
    'Mahou Shoujo', 'Shounen', 'Shoujo', 'Seinen', 'Josei', 'Isekai', 'Police', 'Crime', 'Detective',
    'Post Apocalypse', 'Cyberpunk', 'Parody', 'Kids'];
function fetchKitsu($query, $type) {
    if (upstreamDown('kitsu')) return ['error' => 'Kitsu cooling down'];
    $url = "https://kitsu.io/api/edge/$type?filter%5Btext%5D=" . urlencode($query)
         . '&page%5Blimit%5D=20&include=categories&fields%5Bcategories%5D=title';
    $response = fetchUrl($url, ['Accept: application/vnd.api+json'], null, 4);
    $d = json_decode($response, true);
    if (!is_array($d) || !isset($d['data']) || !is_array($d['data'])) {
        upstreamMark('kitsu', false, 30);
        return ['error' => 'Kitsu API Error'];
    }
    upstreamMark('kitsu', true);

    $catName = [];
    foreach ($d['included'] ?? [] as $inc) {
        if (($inc['type'] ?? '') === 'categories') $catName[$inc['id']] = $inc['attributes']['title'] ?? '';
    }
    $out = ['data' => []];
    foreach ($d['data'] as $item) {
        $a = $item['attributes'] ?? [];
        if (!empty($a['nsfw']) || ($a['ageRating'] ?? '') === 'R18') continue;
        $title = ($a['titles']['en'] ?? '') ?: (($a['canonicalTitle'] ?? '') ?: ($a['titles']['en_jp'] ?? 'Unknown Title'));
        // Kitsu "categories" mix genres with loose tags ("Earth", "Slavery"): keep real genres only
        $genres = [];
        foreach ($item['relationships']['categories']['data'] ?? [] as $c) {
            $name = $catName[$c['id'] ?? ''] ?? '';
            if ($name !== '' && in_array($name, KITSU_GENRES, true)) $genres[] = ['name' => $name];
            if (count($genres) >= 5) break;
        }
        $poster = $a['posterImage'] ?? [];
        $out['data'][] = [
            'mal_id' => (int)$item['id'],          // a Kitsu id — see id_source
            'id_source' => 'kitsu',
            'title' => $title,
            'title_english' => $a['titles']['en'] ?? '',
            'images' => ['jpg' => [
                'image_url' => $poster['small'] ?? ($poster['medium'] ?? ''),
                'small_image_url' => $poster['small'] ?? ($poster['medium'] ?? ''),
                'large_image_url' => $poster['large'] ?? ($poster['original'] ?? ''),
            ]],
            'synopsis' => strip_tags($a['synopsis'] ?? ''),
            'score' => isset($a['averageRating']) ? round((float)$a['averageRating'] / 10, 2) : 0,
            'episodes' => $a['episodeCount'] ?? 0,
            'chapters' => $a['chapterCount'] ?? 0,
            'volumes' => $a['volumeCount'] ?? 0,
            'genres' => $genres,
            'airing' => workAiring($a['status'] ?? null),
            'members' => $a['userCount'] ?? 0,   // popularity, for SmartSort
        ];
    }
    return $out;
}

if ($url === 'ANILIST_PRIMARY') {
    // --- REVERSED WATERFALL: ANILIST FIRST ---
    $data = fetchAniListFallback($query, $type);
    
    // If AniList fails, times out, or returns 0 results: Kitsu. (Jikan was the third backup until
    // its public API shut down on 2026-10-01.)
    if (!$data || isset($data['error']) || empty($data['data'])) {
        $kitsu = fetchKitsu($query, $type);
        if (!isset($kitsu['error']) && !empty($kitsu['data'])) {
            error_log("CCCC Warning: AniList failed or empty, answered by Kitsu for: $query");
            $data = $kitsu;
        } else {
            $data = ['data' => []];
        }
        $response = json_encode($data);
    } else {
        $response = json_encode($data);
    }
} else if ($url === 'BOOKS') {
    $outside = !rateLimited('books', 40, 600) && !rateLimited('booksday', 200, 86400);
    $found = bookSearch($query, $outside);
    $searchComplete = $found['complete'] && $outside;
    if ($found['source'] !== '') header('X-Book-Source: ' . $found['source']);
    $data = ['docs' => $found['docs']];
    $response = json_encode($data);
} else if ($url) {
    $response = fetchUrl($url);
    $data = json_decode($response, true);
    // Games: also search the number-swapped text ("6" <-> "VI") and merge, de-duplicated by id.
    // Skipped when the first search already has the exact title (tested: the second one then
    // only adds spin-offs). If it was needed but failed or was over budget, the answer is
    // cached 10 min instead of 24 h.
    $searchComplete = $searchComplete ?? true;
    $exactFirst = false;
    if ($type === 'game' && isset($gameQueries[1]) && is_array($data) && isset($data['results']) && is_array($data['results'])) {
        $want = normalizeSearchTitle($query);
        foreach ($data['results'] as $r) if (normalizeSearchTitle($r['name'] ?? '') === $want) { $exactFirst = true; break; }
    }
    if ($type === 'game' && isset($gameQueries[1]) && !$exactFirst && is_array($data) && isset($data['results']) && is_array($data['results'])) {
        $alt = rawgAllowed() ? json_decode(fetchUrl("https://api.rawg.io/api/games?key=$RAWG_KEY&search=" . urlencode($gameQueries[1]) . "&page_size=20", [], null, 5), true) : null;
        if (!is_array($alt) || !isset($alt['results']) || !is_array($alt['results'])) $searchComplete = false;
        if (is_array($alt) && isset($alt['results']) && is_array($alt['results'])) {
            $seen = array_flip(array_column($data['results'], 'id'));
            foreach ($alt['results'] as $r) {
                if (isset($r['id']) && !isset($seen[$r['id']])) { $data['results'][] = $r; $seen[$r['id']] = 1; }
            }
        }
    }
} else {
    echo json_encode(['error' => 'Unknown error']);
    exit;
}

if (isset($data) && $data && !isset($data['error'])) {
    // 1. Run safety & logic filters
    if ($type === 'tv' || $type === 'movie') {
        $data = filterAnimeFromTMDB($data);
    } else if ($type === 'game') {
        $data = filterNSFWFromRAWG($data);
        // RAWG pagination URLs embed our API key (?key=...) — never pass them to the client
        unset($data['next'], $data['previous']);
    }
    
    // 2. Apply Smart Sort (Applies to ALL 6 types)
    if (in_array($type, ['movie', 'tv', 'game', 'anime', 'manga', 'book'])) {
        $data = applySmartSort($data, $type, $query);
    }
    if ($type === 'game' && isset($data['results']) && is_array($data['results'])) {
        $data = ['results' => array_map('slimRawgGame', $data['results'])];
    }

    $response = json_encode($data);
}

if (in_array($type, SEARCH_TYPES, true) && isset($response)) searchCachePut($type, $query, $response, $searchComplete ?? true);
echo $response ?? json_encode(['error' => 'Unknown error']);
if ($type === 'book') bookWaitDaily('getDB');   // once a day, after the answer has gone out
