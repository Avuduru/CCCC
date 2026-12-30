<?php
// Books: search, one book by id, its description and cover, and pasted links.
// Sources, best first (measured 12-10 on 46 Arabic + English books, Docs/book_sources_test.md):
//   1. Hardcover (GraphQL, HARDCOVER_TOKEN): right book, covers (Arabic too), recent books, fastest
//   2. Google Books (GOOGLE_BOOKS_KEY): finds Arabic books, often with an Arabic description; fewer covers
//   3. Open Library (no key): the old source; weakest for Arabic and new books
// A search asks the next source only when the one before failed or found nothing that matches the
// title. Goodreads is never searched: it's read for a link someone pastes, and once per rated book to
// fill a missing description or cover (lib/details.php), with a browser User-Agent, at most
// BOOK_GR_DAY pages a day, and a day's pause if it ever refuses.
// Ids, as the site stores them (content_id): hc:<n>, gb:<volume id>, /works/OL<n>W, gr:<n>.
// Included by proxy.php and lib/details.php; never served (Caddyfile blocks /lib).

require_once __DIR__ . '/works.php';   // normTitle

const BOOK_ID_RE = '#^(hc:\d{1,10}|gb:[A-Za-z0-9_-]{6,20}|/works/OL\d{1,12}W|gr:\d{1,12})$#';
const BOOK_RESULTS = 10;
// Site-wide budgets (every visitor together), kept under each source's own limits:
// Hardcover allows 60 a minute and 5,000 a day per key; Google Books 1,000 a day on the free quota.
const BOOK_HC_MIN = 50, BOOK_HC_DAY = 4500, BOOK_GB_DAY = 900, BOOK_GR_DAY = 200;
const BOOK_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

/** hardcover, google, goodreads or openlibrary (work_sources.source, credits). */
function bookSourceName($cid)
{
    $p = ['hc:' => 'hardcover', 'gb:' => 'google', 'gr:' => 'goodreads'];
    return $p[substr((string)$cid, 0, 3)] ?? 'openlibrary';
}

/** [HTTP status, body]; status 0 when the request failed outright. */
function bookHttp($url, $headers = [], $post = null, $timeout = 8, $connect = 4)
{
    $ch = curl_init($url);
    $verify = getenv('APP_ENV') !== 'local';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => $connect,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_ENCODING => '',
        CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        CURLOPT_USERAGENT => BOOK_UA, CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $post); }
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$body === false ? 0 : (int)$code, $body === false ? '' : $body];
}

/**
 * Site-wide counter in fixed windows (data/ratelimit/site-<bucket>). Counts this call and returns
 * true when the bucket is already full. Never blocks because the counter itself failed.
 */
function bookSiteLimited($bucket, $limit, $window)
{
    $dir = __DIR__ . '/../data/ratelimit';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $fh = @fopen("$dir/site-$bucket", 'c+');
    if (!$fh) return false;
    flock($fh, LOCK_EX);
    $start = intdiv(time(), $window) * $window;
    $c = json_decode(stream_get_contents($fh), true);
    $n = (is_array($c) && ($c['w'] ?? 0) === $start) ? (int)$c['n'] : 0;
    $full = $n >= $limit;
    if (!$full) {
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode(['w' => $start, 'n' => $n + 1]));
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $full;
}

function bookYear($s)
{
    return preg_match('/\b(1\d{3}|20\d{2})\b/', (string)$s, $m) ? (int)$m[1] : null;
}

/** Plain text from a source description (HTML, markdown links, footnote sections removed). */
function bookCleanText($s)
{
    $s = preg_split('/\n-{3,}/', (string)$s)[0];
    $s = preg_replace('#<br\s*/?>|</p>\s*<p[^>]*>#i', "\n", $s);
    $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = preg_replace('/\[([^\]]+)\]\((?:[^)]+)\)/', '$1', $s);
    $s = preg_replace('/\[([^\]]+)\]\[\d+\]/', '$1', $s);
    $s = preg_replace('/^\s*\[\d+\]:.*$/m', '', $s);
    $s = str_replace("\r", '', $s);
    return trim(preg_replace("/\n{3,}/", "\n\n", $s));
}

/** One normalized book (the shape every source is turned into; the tool and the details read it). */
function bookDoc(array $f)
{
    $d = array_merge(['key' => '', 'title' => '', 'author_name' => [], 'first_publish_year' => null,
        'number_of_pages_median' => null, 'ratings_average' => null, 'ratings_count' => 0, 'readinglog_count' => 0,
        'cover_url' => null, 'thumb_url' => null, 'cover_small' => false, 'isbn' => [], 'description' => null, 'categories' => [],
        'publisher' => null, 'lang' => null, 'source' => bookSourceName($f['key'] ?? ''), 'url' => null], $f);
    $d['author_name'] = array_values(array_slice(array_unique(array_filter(array_map('trim', $d['author_name']), 'strlen')), 0, 4));
    $d['isbn'] = array_values(array_slice(array_unique(array_filter($d['isbn'])), 0, 6));
    if (!$d['thumb_url']) $d['thumb_url'] = $d['cover_url'];
    return $d;
}

// ---------------------------------------------------------------- Hardcover

function hcToken()
{
    return preg_replace('/^bearer\s+/i', '', trim((string)getenv('HARDCOVER_TOKEN')));
}

/** A GraphQL call; null on any failure (no token, budget spent, error, timeout). */
function hcQuery($gql, array $vars, $timeout = 6)
{
    $token = hcToken();
    if ($token === '' || bookSiteLimited('hc-min', BOOK_HC_MIN, 60) || bookSiteLimited('hc-day', BOOK_HC_DAY, 86400)) return null;
    [$code, $body] = bookHttp('https://api.hardcover.app/v1/graphql',
        ['Content-Type: application/json', "Authorization: Bearer $token"], json_encode(['query' => $gql, 'variables' => $vars]), $timeout, 3);
    $d = json_decode($body, true);
    if ($code !== 200 || !is_array($d) || !empty($d['errors']) || !isset($d['data'])) {
        if ($code !== 200 || !empty($d['errors'])) error_log("CCCC Hardcover: status $code" . (!empty($d['errors']) ? ' ' . json_encode($d['errors'][0]['message'] ?? '') : ''));
        return null;
    }
    return $d['data'];
}

const HC_BOOK_FIELDS = 'id title slug description pages release_date release_year rating ratings_count users_count
    image { url width } cached_contributors cached_tags
    default_physical_edition { isbn_13 isbn_10 language { language } publisher { name } }';

/** A search hit (Typesense document) -> doc. */
function hcHit(array $h)
{
    $img = $h['image']['url'] ?? null;
    return bookDoc([
        'key' => 'hc:' . (int)$h['id'], 'title' => (string)($h['title'] ?? ''),
        'author_name' => $h['author_names'] ?? [], 'first_publish_year' => $h['release_year'] ?? bookYear($h['release_date'] ?? ''),
        'number_of_pages_median' => $h['pages'] ?? null,
        'ratings_average' => !empty($h['rating']) ? round((float)$h['rating'], 2) : null,
        'ratings_count' => (int)($h['ratings_count'] ?? 0), 'readinglog_count' => (int)($h['users_count'] ?? 0),
        'cover_url' => $img, 'cover_small' => $img && (int)($h['image']['width'] ?? 0) > 0 && (int)$h['image']['width'] < 250,
        'isbn' => $h['isbns'] ?? [],
        'categories' => array_slice($h['genres'] ?? [], 0, 5),
        'url' => !empty($h['slug']) ? 'https://hardcover.app/books/' . rawurlencode($h['slug']) : null,
    ]);
}

/** books_by_pk / books row -> doc (with description, publisher, language). */
function hcBook(array $b)
{
    $authors = [];
    foreach ($b['cached_contributors'] ?? [] as $c) {
        $role = $c['contribution'] ?? null;
        if (($role === null || $role === 'Author') && !empty($c['author']['name'])) $authors[] = $c['author']['name'];
    }
    $genres = [];
    foreach ($b['cached_tags']['Genre'] ?? [] as $g) if (!empty($g['tag'])) $genres[] = $g['tag'];
    $ed = $b['default_physical_edition'] ?? [];
    return bookDoc([
        'key' => 'hc:' . (int)$b['id'], 'title' => (string)($b['title'] ?? ''), 'author_name' => $authors,
        'first_publish_year' => $b['release_year'] ?? bookYear($b['release_date'] ?? ''),
        'number_of_pages_median' => $b['pages'] ?? null,
        'ratings_average' => !empty($b['rating']) ? round((float)$b['rating'], 2) : null,
        'ratings_count' => (int)($b['ratings_count'] ?? 0), 'readinglog_count' => (int)($b['users_count'] ?? 0),
        'cover_url' => $b['image']['url'] ?? null,
        'cover_small' => !empty($b['image']['url']) && (int)($b['image']['width'] ?? 0) > 0 && (int)$b['image']['width'] < 250,
        'isbn' => [$ed['isbn_13'] ?? null, $ed['isbn_10'] ?? null],
        'description' => bookCleanText($b['description'] ?? '') ?: null, 'categories' => array_slice($genres, 0, 6),
        'publisher' => $ed['publisher']['name'] ?? null, 'lang' => $ed['language']['language'] ?? null,
        'url' => !empty($b['slug']) ? 'https://hardcover.app/books/' . rawurlencode($b['slug']) : null,
    ]);
}

/** Search; [] when nothing matched, null when Hardcover couldn't be asked. */
function hcSearch($q)
{
    $d = hcQuery('query($q: String!, $n: Int!) { search(query: $q, query_type: "Book", per_page: $n, page: 1) { results } }',
        ['q' => $q, 'n' => BOOK_RESULTS]);
    if ($d === null) return null;
    $out = [];
    foreach ($d['search']['results']['hits'] ?? [] as $hit) {
        if (!empty($hit['document']['id']) && !empty($hit['document']['title'])) $out[] = hcHit($hit['document']);
    }
    return $out;
}

function hcById($id)
{
    $d = hcQuery('query($id: Int!) { books_by_pk(id: $id) { ' . HC_BOOK_FIELDS . ' } }', ['id' => (int)$id]);
    return !empty($d['books_by_pk']['id']) ? hcBook($d['books_by_pk']) : null;
}

function hcBySlug($slug)
{
    $d = hcQuery('query($s: String!) { books(where: {slug: {_eq: $s}}, limit: 1) { ' . HC_BOOK_FIELDS . ' } }', ['s' => $slug]);
    return !empty($d['books'][0]['id']) ? hcBook($d['books'][0]) : null;
}

function hcByIsbn($isbn)
{
    $col = strlen($isbn) === 13 ? 'isbn_13' : 'isbn_10';
    $d = hcQuery("query(\$i: String!) { editions(where: {{$col}: {_eq: \$i}}, limit: 1) { book { " . HC_BOOK_FIELDS . ' } } }', ['i' => $isbn]);
    return !empty($d['editions'][0]['book']['id']) ? hcBook($d['editions'][0]['book']) : null;
}

// ---------------------------------------------------------------- Google Books

const GB_FIELDS = 'id,volumeInfo(title,subtitle,authors,publisher,publishedDate,description,industryIdentifiers,pageCount,categories,imageLinks,language,averageRating,ratingsCount)';

/** A Books API call; null on any failure (no key, budget spent, error). */
function gbGet($path, array $params = [])
{
    $key = trim((string)getenv('GOOGLE_BOOKS_KEY'));
    if ($key === '' || bookSiteLimited('gb-day', BOOK_GB_DAY, 86400)) return null;
    [$code, $body] = bookHttp('https://www.googleapis.com/books/v1/' . $path . '?' . http_build_query($params + ['key' => $key]), [], null, 7, 3);
    $d = json_decode($body, true);
    if ($code !== 200 || !is_array($d)) {
        error_log("CCCC Google Books: status $code");
        return null;
    }
    return $d;
}

function gbDoc(array $v)
{
    $i = $v['volumeInfo'] ?? [];
    $id = (string)($v['id'] ?? '');
    $isbn = [];
    foreach ($i['industryIdentifiers'] ?? [] as $x) if (in_array($x['type'] ?? '', ['ISBN_13', 'ISBN_10'], true)) $isbn[] = $x['identifier'];
    // Google sometimes lists the publisher among the authors («دار الشروق»)
    $authors = array_values(array_filter($i['authors'] ?? [], fn($a) => $a !== ($i['publisher'] ?? null)));
    // Google's own sizes: zoom=1 is 128 px wide; fife=w600-h900 asks the image server for up to 600×900
    $img = !empty($i['imageLinks']) && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $id)
        ? "https://books.google.com/books/content?id=$id&printsec=frontcover&img=1&zoom=1" : null;
    $lang = ['ar' => 'Arabic', 'en' => 'English'][$i['language'] ?? ''] ?? ($i['language'] ?? null);
    return bookDoc([
        'key' => "gb:$id", 'title' => (string)($i['title'] ?? ''), 'author_name' => $authors,
        'first_publish_year' => bookYear($i['publishedDate'] ?? ''), 'number_of_pages_median' => $i['pageCount'] ?? null,
        'ratings_average' => $i['averageRating'] ?? null, 'ratings_count' => (int)($i['ratingsCount'] ?? 0),
        'cover_url' => $img ? "$img&fife=w600-h900" : null, 'thumb_url' => $img, 'isbn' => $isbn,
        'description' => bookCleanText($i['description'] ?? '') ?: null,
        'categories' => array_slice(array_values(array_unique(array_map(fn($c) => trim(explode('/', $c)[0]), $i['categories'] ?? []))), 0, 4),
        'publisher' => $i['publisher'] ?? null, 'lang' => $lang,
        'url' => "https://books.google.com/books?id=$id",
    ]);
}

function gbSearch($q)
{
    $d = gbGet('volumes', ['q' => $q, 'maxResults' => BOOK_RESULTS, 'printType' => 'books', 'fields' => 'items(' . GB_FIELDS . ')']);
    if ($d === null) return null;
    return array_values(array_map('gbDoc', array_filter($d['items'] ?? [], fn($v) => !empty($v['id']) && !empty($v['volumeInfo']['title']))));
}

function gbById($id)
{
    $d = gbGet('volumes/' . rawurlencode($id), ['fields' => GB_FIELDS]);
    return !empty($d['id']) ? gbDoc($d) : null;
}

function gbByIsbn($isbn)
{
    $d = gbGet('volumes', ['q' => "isbn:$isbn", 'maxResults' => 1, 'fields' => 'items(' . GB_FIELDS . ')']);
    return !empty($d['items'][0]['id']) ? gbDoc($d['items'][0]) : null;
}

// ---------------------------------------------------------------- Open Library

const OL_FIELDS = 'key,title,author_name,cover_i,first_publish_year,ratings_average,ratings_count,readinglog_count,number_of_pages_median,first_sentence';

function olDoc(array $o)
{
    $cover = !empty($o['cover_i']) ? 'https://covers.openlibrary.org/b/id/' . (int)$o['cover_i'] : null;
    $first = $o['first_sentence'] ?? null;
    return bookDoc([
        'key' => (string)$o['key'], 'title' => (string)($o['title'] ?? ''), 'author_name' => $o['author_name'] ?? [],
        'first_publish_year' => $o['first_publish_year'] ?? null, 'number_of_pages_median' => $o['number_of_pages_median'] ?? null,
        'ratings_average' => isset($o['ratings_average']) ? round((float)$o['ratings_average'], 2) : null,
        'ratings_count' => (int)($o['ratings_count'] ?? 0), 'readinglog_count' => (int)($o['readinglog_count'] ?? 0),
        'cover_url' => $cover ? "$cover-L.jpg" : null, 'thumb_url' => $cover ? "$cover-S.jpg" : null,
        'description' => is_array($first) ? (implode(' ', $first) ?: null) : null,
        'url' => 'https://openlibrary.org' . $o['key'],
    ]);
}

/** Open Library's general search refuses queries under 3 letters ("It", "Up"): search by title then. */
function olSearch($q)
{
    // Often slow to accept a connection from CranL: up to 6 s to connect, 10 s in all
    [$code, $body] = bookHttp('https://openlibrary.org/search.json?' . (mb_strlen($q, 'UTF-8') < 3 ? 'title=' : 'q=') . urlencode($q)
        . '&limit=' . BOOK_RESULTS . '&fields=' . OL_FIELDS, [], null, 10, 6);
    $d = json_decode($body, true);
    if ($code !== 200 || !is_array($d)) return null;
    return array_values(array_map('olDoc', array_filter($d['docs'] ?? [], fn($o) => !empty($o['key']) && preg_match(BOOK_ID_RE, $o['key']))));
}

function olById($key, $hops = 0)
{
    [$c1, $b1] = bookHttp("https://openlibrary.org$key.json", [], null, 10, 6);
    $w = $c1 === 200 ? json_decode($b1, true) : null;
    // A merged work answers with a pointer to the one it was merged into
    if (($w['type']['key'] ?? '') === '/type/redirect' && $hops < 2 && preg_match(BOOK_ID_RE, (string)($w['location'] ?? ''))) {
        return olById($w['location'], $hops + 1);
    }
    [$c2, $b2] = bookHttp('https://openlibrary.org/search.json?q=' . rawurlencode("key:$key") . '&limit=1&fields=' . OL_FIELDS, [], null, 10, 6);
    $o = $c2 === 200 ? (json_decode($b2, true)['docs'][0] ?? null) : null;
    if (!$o && empty($w['title'])) return null;
    $doc = olDoc($o ?: ['key' => $key, 'title' => $w['title']]);
    $desc = $w['description'] ?? '';
    if (is_array($desc)) $desc = $desc['value'] ?? '';
    if (is_string($desc) && trim($desc) !== '') $doc['description'] = bookCleanText($desc);
    if (!$doc['cover_url'] && !empty($w['covers'][0]) && (int)$w['covers'][0] > 0) {
        $doc['cover_url'] = 'https://covers.openlibrary.org/b/id/' . (int)$w['covers'][0] . '-L.jpg';
        $doc['thumb_url'] = 'https://covers.openlibrary.org/b/id/' . (int)$w['covers'][0] . '-S.jpg';
    }
    // (Open Library's subjects are long free-form tags; the card shows the year instead, as before)
    return $doc;
}

function olByIsbn($isbn)
{
    [$code, $body] = bookHttp("https://openlibrary.org/isbn/$isbn.json", [], null, 10, 6);
    $e = $code === 200 ? json_decode($body, true) : null;
    $key = $e['works'][0]['key'] ?? null;
    return is_string($key) && preg_match(BOOK_ID_RE, $key) ? olById($key) : null;
}

// ---------------------------------------------------------------- Goodreads (links + filling gaps only)

/** True while Goodreads is resting: it refused us within the last day, or today's pages are used up. */
function grResting()
{
    $f = __DIR__ . '/../data/ratelimit/site-gr-refused';
    return (@filemtime($f) ?: 0) > time() - 86400;
}

/**
 * One Goodreads book page (/book/show/<n> or /book/isbn/<isbn>) -> doc with key gr:<n>, or null.
 * Reads the page's own structured data (JSON-LD) and its description.
 */
function grPage($path)
{
    if (grResting() || bookSiteLimited('gr-day', BOOK_GR_DAY, 86400)) return null;
    $ch = curl_init('https://www.goodreads.com' . $path);
    $verify = getenv('APP_ENV') !== 'local';
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => BOOK_UA,
        CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        CURLOPT_HTTPHEADER => ['Accept: text/html', 'Accept-Language: en-US,en;q=0.9']]);
    $html = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $final = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    curl_close($ch);
    if (in_array($code, [403, 429, 503], true)) {
        @touch(__DIR__ . '/../data/ratelimit/site-gr-refused');
        error_log("CCCC Goodreads refused ($code): resting a day");
        return null;
    }
    if ($code !== 200 || !is_string($html) || !preg_match('#/book/show/(\d+)#', $final . ' ' . $path, $idm)) return null;
    if (!preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m)) return null;
    $ld = json_decode($m[1], true);
    if (!is_array($ld) || empty($ld['name'])) return null;
    $authors = [];
    foreach ((array)($ld['author'] ?? []) as $a) if (!empty($a['name'])) $authors[] = $a['name'];
    $desc = null;
    if (preg_match('/"description\(\{\\\\"stripped\\\\":true\}\)":"((?:[^"\\\\]|\\\\.)*)"/', $html, $dm)) {
        $desc = json_decode('"' . $dm[1] . '"');
    }
    $img = $ld['image'] ?? null;
    return bookDoc([
        'key' => 'gr:' . $idm[1], 'title' => html_entity_decode((string)$ld['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'author_name' => $authors, 'number_of_pages_median' => $ld['numberOfPages'] ?? null,
        'ratings_average' => isset($ld['aggregateRating']['ratingValue']) ? round((float)$ld['aggregateRating']['ratingValue'], 2) : null,
        'ratings_count' => (int)($ld['aggregateRating']['ratingCount'] ?? 0),
        'cover_url' => is_string($img) && bookGrImageOk($img) ? $img : null,
        'isbn' => [$ld['isbn'] ?? null], 'description' => is_string($desc) ? (bookCleanText($desc) ?: null) : null,
        'lang' => $ld['inLanguage'] ?? null, 'url' => 'https://www.goodreads.com/book/show/' . $idm[1],
    ]);
}

/** Goodreads covers live on Amazon's image server; only that folder is accepted (and proxied). */
function bookGrImageOk($url)
{
    return !str_contains($url, '..')
        && (bool)preg_match('#^https://m\.media-amazon\.com/images/S/compressed\.photo\.goodreads\.com/books/[\w./-]+\.(jpg|jpeg|png)$#i', $url);
}

// ---------------------------------------------------------------- what the site calls

function bookIsbn($s)
{
    $d = preg_replace('/[\s-]/', '', (string)$s);
    return preg_match('/^(97[89]\d{10}|\d{9}[\dXx])$/', $d) ? strtoupper($d) : null;
}

function bookByIsbn($isbn)
{
    return hcByIsbn($isbn) ?? gbByIsbn($isbn) ?? olByIsbn($isbn);
}

/** One book by the id the site stores, or null. */
function bookById($id)
{
    if (!preg_match(BOOK_ID_RE, (string)$id)) return null;
    if (str_starts_with($id, 'hc:')) return hcById(substr($id, 3));
    if (str_starts_with($id, 'gb:')) return gbById(substr($id, 3));
    if (str_starts_with($id, 'gr:')) return grPage('/book/show/' . substr($id, 3));
    return olById($id);
}

/**
 * A link someone pasted (or an ISBN) -> the book, or null if it isn't a book link we read.
 * Goodreads links are looked up by their ISBN at Hardcover / Google / Open Library first, so the
 * book gets a normal id; only a book none of them has keeps its Goodreads id.
 */
function bookFromLink($text)
{
    $text = trim((string)$text);
    if ($isbn = bookIsbn($text)) return bookByIsbn($isbn);
    $u = parse_url($text);
    if (!$u || empty($u['host'])) return null;
    $host = preg_replace('/^(www\.|m\.)/', '', strtolower($u['host']));
    $path = $u['path'] ?? '';
    parse_str($u['query'] ?? '', $qs);
    if ($host === 'hardcover.app' && preg_match('#^/books/([a-z0-9-]{1,200})#i', $path, $m)) return hcBySlug($m[1]);
    if (preg_match('/^books\.google\.[a-z.]+$/', $host) || $host === 'play.google.com') {
        $id = $qs['id'] ?? (preg_match('#/books/edition/[^/]*/([A-Za-z0-9_-]{6,20})#', $path, $m) ? $m[1] : null);
        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{6,20}$/', $id) ? gbById($id) : null;
    }
    if ($host === 'openlibrary.org') {
        if (preg_match('#^/works/(OL\d{1,12}W)#', $path, $m)) return olById("/works/{$m[1]}");
        if (preg_match('#^/books/(OL\d{1,12}M)#', $path, $m)) {
            [$code, $body] = bookHttp("https://openlibrary.org/books/{$m[1]}.json", [], null, 10, 6);
            $key = $code === 200 ? (json_decode($body, true)['works'][0]['key'] ?? null) : null;
            return is_string($key) && preg_match(BOOK_ID_RE, $key) ? olById($key) : null;
        }
        return null;
    }
    if ($host === 'goodreads.com' && preg_match('#^/(?:en/)?book/show/(\d{1,12})#', $path, $m)) {
        $gr = grPage("/book/show/{$m[1]}");
        if (!$gr) return null;
        foreach ($gr['isbn'] as $isbn) {
            if ($b = bookByIsbn($isbn)) return bookFill($b, $gr);
        }
        return $gr;
    }
    return null;
}

/** Fill a book's missing description / cover / pages from another copy of it. */
function bookFill(array $b, array $from)
{
    foreach (['description', 'cover_url', 'number_of_pages_median', 'first_publish_year'] as $k) {
        if (empty($b[$k]) && !empty($from[$k])) $b[$k] = $from[$k];
    }
    if (!empty($b['cover_small']) && !empty($from['cover_url']) && empty($from['cover_small'])) {
        $b['cover_url'] = $from['cover_url'];
        $b['cover_small'] = false;
    }
    if (empty($b['thumb_url'])) $b['thumb_url'] = $b['cover_url'];
    return $b;
}

/** Does any result's title contain the query (or the query contain the title)? */
function bookTitleMatch(array $docs, $q)
{
    $nq = normTitle($q);
    if ($nq === '') return true;
    foreach ($docs as $d) {
        $nt = normTitle($d['title']);
        if ($nt !== '' && (str_contains($nt, $nq) || str_contains($nq, $nt))) return true;
    }
    return false;
}

/** Same book listed twice (two sources, two editions): same title and first author. */
function bookDedupe(array $docs)
{
    $seen = [];
    $out = [];
    foreach ($docs as $d) {
        $k = normTitle($d['title']) . '|' . normTitle($d['author_name'][0] ?? '');
        if (isset($seen[$k])) continue;
        $seen[$k] = true;
        $out[] = $d;
    }
    return $out;
}

/**
 * The book search: ['docs' => [...], 'source' => 'hardcover+google', 'complete' => bool].
 * complete is false when a source we'd have asked couldn't be (cached briefly, then retried).
 * $outside false (this visitor's budget is spent): Open Library only.
 */
function bookSearch($q, $outside = true)
{
    $q = trim((string)$q);
    if ($isbn = bookIsbn($q)) {
        $b = $outside ? bookByIsbn($isbn) : olByIsbn($isbn);
        return ['docs' => $b ? [$b] : [], 'source' => $b['source'] ?? '', 'complete' => true];
    }
    $docs = [];
    $used = [];
    $complete = true;
    if ($outside) {
        $hc = hcSearch($q);
        if ($hc === null) $complete = false;
        if ($hc) { $docs = $hc; $used[] = 'hardcover'; }
        if (!$docs || !bookTitleMatch($docs, $q)) {
            $gb = gbSearch($q);
            if ($gb === null) $complete = false;
            if ($gb) { $docs = array_merge($docs, $gb); $used[] = 'google'; }
        }
    }
    if (!$docs || !bookTitleMatch($docs, $q)) {
        $ol = olSearch($q);
        if ($ol === null) $complete = false;
        if ($ol) { $docs = array_merge($docs, $ol); $used[] = 'openlibrary'; }
    }
    return ['docs' => array_slice(bookDedupe($docs), 0, BOOK_RESULTS * 2), 'source' => implode('+', $used), 'complete' => $complete];
}

/** Description for a book without one: the same book (by ISBN) at Google Books (often in Arabic for Arabic books). */
function bookFindDescription(array $b)
{
    if (!empty($b['description'])) return $b['description'];
    if (str_starts_with($b['key'], 'gb:')) return null;
    foreach (array_slice($b['isbn'], 0, 2) as $isbn) {
        if (($g = gbByIsbn($isbn)) && $g['description']) return $g['description'];
    }
    return null;
}

/**
 * Cover for a book without one (or with only a small one, under 250 px wide — some of Hardcover's are
 * 98 px): the same book (by ISBN) at Google, then Open Library; the small one if neither has it.
 */
function bookFindCover(array $b)
{
    if (!empty($b['cover_url']) && empty($b['cover_small'])) return $b['cover_url'];
    foreach (array_slice($b['isbn'], 0, 2) as $isbn) {
        if (!str_starts_with($b['key'], 'gb:') && ($g = gbByIsbn($isbn)) && $g['cover_url']) return $g['cover_url'];
        // ?default=false: a 404 instead of a blank image when Open Library has none
        [$code] = bookHttp("https://covers.openlibrary.org/b/isbn/$isbn-L.jpg?default=false", [], null, 6, 4);
        if ($code === 200) return "https://covers.openlibrary.org/b/isbn/$isbn-L.jpg";
    }
    return $b['cover_url'] ?: null;
}

const BOOK_ALT_RETRY = 30;      // days before a book with no cover anywhere is looked up by title again

/**
 * Is $b the same book as ours? Same title (or ours plus a subtitle: «ساق البامبو: رواية»), and when both
 * sides name authors, our author's family name among theirs. With no author on either side, only an exact title counts.
 */
function bookCoverMatch($title, array $authors, array $b)
{
    // A subtitle only after «:», «(» or a dash, and not a part number («الأبعاد المجهولة (2)», «Dune: Book 2»)
    $main = function ($t) {
        $p = preg_split('/\s*[:(\[\-–—|]\s*/u', (string)$t, 2);
        $rest = normTitle($p[1] ?? '');
        return $rest !== '' && preg_match('/^(\d|(ال)?جزء|part|vol|volume|book|كتاب)/u', $rest) ? normTitle($t) : normTitle($p[0]);
    };
    $ours = normTitle($title);
    $theirs = normTitle($b['title'] ?? '');
    if ($ours === '' || $theirs === '') return false;
    $sameTitle = $ours === $theirs;
    if (!$authors || empty($b['author_name'])) return $sameTitle;
    if (!$sameTitle && $main($b['title']) !== $ours && $main($title) !== $theirs) return false;
    // Words of a name, «ال» dropped («الرفاعي» = «رفاعي»); Google sometimes writes «رفاعي، عبد الوهاب السيد»
    $words = fn($n) => array_map(fn($w) => preg_replace('/^ال(?=\p{L}{3})/u', '', $w), preg_split('/\s+/u', normTitle($n), -1, PREG_SPLIT_NO_EMPTY));
    $theirWords = [];
    foreach ($b['author_name'] as $n) foreach ($words($n) as $w) $theirWords[$w] = true;
    foreach ($authors as $n) {
        // The family name: the last word, or the first part when written «رفاعي، عبد الوهاب السيد، مؤلف»
        $parts = preg_split('/\s*[,،]\s*/u', trim((string)$n), -1, PREG_SPLIT_NO_EMPTY);
        $w = $words(count($parts) > 1 ? $parts[0] : ($parts[0] ?? ''));
        $family = $w ? end($w) : '';
        if (mb_strlen($family) >= 3 && isset($theirWords[$family])) return true;
    }
    return false;
}

// ---------------------------------------------------------------- books entered by hand (book_waiting, migration 008)

const BOOK_WAIT_TRIES = 8;     // then 'gave_up' (about four months of tries, less often each time)
const BOOK_WAIT_BATCH = 5;     // books looked up per daily run

/** A book saved by hand from the book search: remember it so it's looked up again later. */
function bookWaitAdd(PDO $pdo, $workId, $title, $link = null)
{
    $link = is_string($link) && preg_match('#^https?://[^\s]{4,990}$#', trim($link)) ? trim($link) : null;
    try {
        $pdo->prepare("INSERT IGNORE INTO book_waiting (work_id, title, link) VALUES (?, ?, ?)")
            ->execute([$workId, mb_substr((string)$title, 0, 500), $link]);
    } catch (PDOException $e) {
        error_log('CCCC book_waiting not saved: ' . $e->getMessage());   // migration 008 not run yet
    }
}

/**
 * Turn the hand-entered work into the found book: its type and id become the book's, and the id is
 * recorded in work_sources. Returns false when that book already has its own work (someone rated it
 * under its real id): a duplicate for the owner (or a later merge), not something to force.
 */
function bookWaitLink(PDO $pdo, $workId, array $b)
{
    $other = findWorkId($pdo, 'book', $b['key']);
    if ($other && $other !== (int)$workId) return false;
    try {
        $pdo->beginTransaction();
        // The book's own title from now on (what was typed may be spelled differently)
        $pdo->prepare("UPDATE works SET content_type = 'book', content_id = ?, title = ?, title_norm = ? WHERE id = ? AND content_type = 'manual'")
            ->execute([$b['key'], mb_substr($b['title'], 0, 500), normTitle($b['title']), $workId]);
        $pdo->prepare("INSERT IGNORE INTO work_sources (content_type, content_id, source, work_id) VALUES ('book', ?, ?, ?)")
            ->execute([$b['key'], bookSourceName($b['key']), $workId]);
        $pdo->prepare("UPDATE book_waiting SET status = 'linked', candidate = ?, candidate_title = ?, candidate_author = ? WHERE work_id = ?")
            ->execute([$b['key'], mb_substr($b['title'], 0, 500), mb_substr($b['author_name'][0] ?? '', 0, 300), $workId]);
        $pdo->commit();
        return true;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('CCCC book_waiting link failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Look a few waiting books up again (and apply the owner's confirm/reject). Run at most once a day,
 * after a visitor's answer has been sent (bookWaitDaily). Returns what happened, for the logs/tests.
 */
function bookWaitRun(PDO $pdo, $max = BOOK_WAIT_BATCH)
{
    $done = [];
    try {
        $rows = $pdo->query("SELECT work_id, title, link, status, candidate, rejected, tries FROM book_waiting
                             WHERE status IN ('confirm', 'reject') OR (status = 'waiting' AND next_try <= NOW())
                             ORDER BY status = 'waiting', next_try LIMIT " . (int)$max)->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return $done;   // table not there yet
    }
    $set = fn($id, $sql, $args = []) => $pdo->prepare("UPDATE book_waiting SET $sql WHERE work_id = ?")->execute(array_merge($args, [$id]));
    foreach ($rows as $r) {
        $id = (int)$r['work_id'];
        try {
            bookWaitOne($pdo, $r, $set, $done);
        } catch (Throwable $e) {   // one bad row (or a source answering oddly) doesn't stop the rest
            error_log("CCCC book_waiting $id: " . $e->getMessage());
            $done[$id] = 'error';
        }
    }
    if ($done) error_log('CCCC book_waiting run: ' . json_encode($done));
    return $done;
}

/** One waiting book (bookWaitRun): confirm / reject from the owner, else its link, else its title. */
function bookWaitOne(PDO $pdo, array $r, callable $set, array &$done)
{
    $id = (int)$r['work_id'];
    if ($r['status'] === 'confirm') {
        // The owner says it's that book, but it already has its own work: the same book twice, kept for a
        // later merge (asking again would never end)
        $other = $r['candidate'] ? findWorkId($pdo, 'book', (string)$r['candidate']) : null;
        if ($other && $other !== $id) {
            $set($id, "status = 'duplicate'");
            $done[$id] = "duplicate of work $other";
            return;
        }
        $b = $r['candidate'] ? bookById($r['candidate']) : null;
        if ($b && bookWaitLink($pdo, $id, $b)) { $done[$id] = 'linked (owner)'; return; }
        $set($id, "status = 'unsure'");   // couldn't read it now / duplicate: stays with the owner
        $done[$id] = 'confirm failed';
        return;
    }
    if ($r['status'] === 'reject') {
        $set($id, "status = 'waiting', rejected = TRIM(CONCAT(COALESCE(rejected, ''), ' ', ?)), candidate = NULL,
                   candidate_title = NULL, candidate_author = NULL, next_try = NOW() + INTERVAL 7 DAY", [(string)$r['candidate']]);
        $done[$id] = 'rejected';
        return;
    }
    $rejected = array_filter(explode(' ', (string)$r['rejected']));
    // 1. The link they gave: that's the book
    if ($r['link'] && ($b = bookFromLink($r['link'])) && !in_array($b['key'], $rejected, true)) {
        if (bookWaitLink($pdo, $id, $b)) { $done[$id] = 'linked (link)'; return; }
        $set($id, "status = 'unsure', candidate = ?, candidate_title = ?, candidate_author = ?",
             [$b['key'], mb_substr($b['title'], 0, 500), mb_substr($b['author_name'][0] ?? '', 0, 300)]);
        $done[$id] = 'unsure (already rated under its own id)';
        return;
    }
    // 2. The title: one exact match, listed first, is the book; more than one is for the owner
    $want = normTitle($r['title']);
    $found = bookSearch($r['title']);
    $exact = array_values(array_filter($found['docs'], fn($d) => normTitle($d['title']) === $want && !in_array($d['key'], $rejected, true)));
    if (count($exact) === 1 && $found['docs'][0]['key'] === $exact[0]['key'] && bookWaitLink($pdo, $id, $exact[0])) {
        $done[$id] = 'linked (title)';
        return;
    }
    if ($exact) {
        $b = $exact[0];
        $set($id, "status = 'unsure', candidate = ?, candidate_title = ?, candidate_author = ?",
             [$b['key'], mb_substr($b['title'], 0, 500), mb_substr($b['author_name'][0] ?? '', 0, 300)]);
        $done[$id] = 'unsure';
        return;
    }
    // 3. Nothing yet: again in 1, 2, 4 … days (at most a month apart), then give up
    $tries = (int)$r['tries'] + 1;
    if ($tries >= BOOK_WAIT_TRIES) {
        $set($id, "status = 'gave_up', tries = ?", [$tries]);
        $done[$id] = 'gave up';
    } else {
        $set($id, 'tries = ?, next_try = NOW() + INTERVAL ? DAY', [$tries, min(30, 2 ** ($tries - 1))]);
        $done[$id] = 'not found yet';
    }
}

/** Once a day (per server), after the visitor's answer has gone out: bookWaitRun. */
function bookWaitDaily(callable $getDb)
{
    $f = __DIR__ . '/../data/ratelimit/site-bookwait-day';
    if ((@filemtime($f) ?: 0) > time() - 86400) return;
    $fh = @fopen($f, 'c');
    if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) return;   // another request is on it
    @touch($f);
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('frankenphp_finish_request')) frankenphp_finish_request();
    $pdo = $getDb();
    if ($pdo) bookWaitRun($pdo);
    flock($fh, LOCK_UN);
    fclose($fh);
}
