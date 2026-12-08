<?php
// Works: our own work ids, the source ids that point at them, and search-friendly titles.
// Included by proxy.php; never served (Caddyfile blocks /lib). See Docs/platform_plan.md step 2.

/**
 * A title made comparable for search: "إدمانيّات" and "ادمانيات" give the same text, so do
 * "Shingeki no Kyōjin" and "shingeki no kyojin".
 *  - lower case; Arabic-Indic digits -> 0-9
 *  - Arabic diacritics (tashkeel, Quranic marks, superscript alef) and tatweel removed
 *  - أ إ آ ٱ -> ا · ة -> ه · ى -> ي · ؤ -> و · ئ -> ي · Persian ک ی -> ك ي
 *  - common Latin accents removed (é -> e, ō -> o, ß -> ss)
 *  - apostrophes dropped; anything else that isn't a letter or digit becomes one space
 * Stored in works.title_norm. Changing this function means refilling that column (see 003).
 * Deliberately doesn't use PHP's intl Normalizer: the result must not depend on which
 * extensions the server has.
 */
function normTitle($s)
{
    $s = mb_strtolower((string)$s, 'UTF-8');
    $s = preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}]/u', '', $s);
    static $map = null;
    $map ??= [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي',
        'ک' => 'ك', 'ی' => 'ي',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a', 'æ' => 'ae',
        'ç' => 'c', 'ć' => 'c', 'č' => 'c', 'ď' => 'd', 'đ' => 'd',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ė' => 'e', 'ę' => 'e', 'ě' => 'e',
        'ğ' => 'g', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ī' => 'i', 'ı' => 'i', 'ł' => 'l',
        'ñ' => 'n', 'ń' => 'n', 'ň' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ō' => 'o', 'ő' => 'o', 'œ' => 'oe',
        'ř' => 'r', 'ś' => 's', 'š' => 's', 'ş' => 's', 'ß' => 'ss', 'ť' => 't', 'ţ' => 't',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ū' => 'u', 'ů' => 'u', 'ű' => 'u',
        'ý' => 'y', 'ÿ' => 'y', 'ź' => 'z', 'ż' => 'z', 'ž' => 'z',
    ];
    $s = strtr($s, $map);
    $s = str_replace(["'", '’', 'ʼ', '`'], '', $s);   // "Journey's" -> "journeys", not "journey s"
    $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
    return mb_substr(trim($s), 0, 500, 'UTF-8');
}

/** Whose id this is: anilist, kitsu, mal, cv (Comic Vine), tmdb, rawg, openlibrary or manual (002's CASE predates cv). */
function workSourceName($type, $cid)
{
    if ($type === 'anime' || $type === 'manga') {
        return preg_match('/^(anilist|kitsu|mal|cv):/', $cid, $m) ? $m[1] : 'mal';
    }
    return ['movie' => 'tmdb', 'tv' => 'tmdb', 'game' => 'rawg', 'book' => 'openlibrary'][$type] ?? 'manual';
}

/**
 * Our work id for a source id (as the site sends it), or null if nobody has rated it yet.
 * work_sources knows every id of a work (merged duplicates, a second source); works itself is
 * the fallback, so a save still finds its work if work_sources is missing a row or the table
 * isn't there yet (migration not run).
 */
function findWorkId(PDO $pdo, $type, $cid)
{
    try {
        $s = $pdo->prepare("SELECT work_id FROM work_sources WHERE content_type = ? AND content_id = ?");
        $s->execute([$type, $cid]);
        if ($id = $s->fetchColumn()) return (int)$id;
    } catch (PDOException $e) {
        error_log('CCCC work_sources lookup: ' . $e->getMessage());
    }
    $s = $pdo->prepare("SELECT id FROM works WHERE content_id = ? AND content_type = ?");
    $s->execute([$cid, $type]);
    $id = $s->fetchColumn();
    return $id ? (int)$id : null;
}

/**
 * Record that this source id belongs to this work (once; an id already mapped is left alone).
 * Never fails a rating save.
 */
function linkWorkSource(PDO $pdo, $workId, $type, $cid)
{
    try {
        $pdo->prepare("INSERT IGNORE INTO work_sources (content_type, content_id, source, work_id) VALUES (?, ?, ?, ?)")
            ->execute([$type, $cid, workSourceName($type, $cid), $workId]);
    } catch (PDOException $e) {
        error_log('CCCC work_sources not saved: ' . $e->getMessage());
    }
}

/** Store a work's search-friendly title. Never fails a rating save. */
function saveTitleNorm(PDO $pdo, $workId, $title)
{
    try {
        $pdo->prepare("UPDATE works SET title_norm = ? WHERE id = ?")->execute([normTitle($title), $workId]);
    } catch (PDOException $e) {
        error_log('CCCC title_norm not saved: ' . $e->getMessage());
    }
}

/**
 * A Comic Vine volume's synopsis, for the card and the work page. Its "deck" is often a filing
 * note ("Volume 1.", "Mexican publication.") and its description often publishing history, so:
 * the deck if it reads like a sentence (60+ chars), else the first description paragraph that
 * isn't a run note ("Followed by…", "Collects…"), cut at 700 chars. Empty when nothing fits.
 */
function cvSynopsis($deck, $description)
{
    $deck = trim((string)$deck);
    if (mb_strlen($deck, 'UTF-8') >= 60) return $deck;
    foreach (preg_split('#</(?:p|h[1-6]|li|div|blockquote)>|<br\s*/?>|\n{2,}#i', (string)$description) as $p) {
        $p = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($p), ENT_QUOTES, 'UTF-8')));
        if (mb_strlen($p, 'UTF-8') < 60) continue;
        if (preg_match('/^(followed|preceded|continued|continues|collect|reprint|volume|vol\.|published|this (volume|series|title) (is|was) (a )?(collect|reprint|publish)|note)/i', $p)) continue;
        return mb_strlen($p, 'UTF-8') > 700 ? rtrim(mb_substr($p, 0, 700, 'UTF-8')) . '…' : $p;
    }
    return '';
}

