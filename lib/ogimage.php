<?php
// Link previews for the work pages: /og/<work id>-<ar|en>.jpg, a 1200×630 image that WhatsApp, X,
// Telegram… show when a work page is shared. Title and coloured pills (type · year · studio/author ·
// count) on the dark side, the categories as tiles (in colour what the result found, grey what it
// didn't; earned badges last), the cover on the right, the logo and address at the top left.
// The bottom is kept clear: X lays the page's title over the image's bottom-left corner.
//
// The rating shown is the one the page shows: the visitors' result, or the starter AI rating until
// they have one (lib/ai.php, when present). No result → no preview image (the page keeps its cover).
//
// Drawn with GD. GD can't join Arabic letters or order mixed text, so arShape() does both: Handjet
// carries the joined letter forms (U+FE80–FEFC; its isolated forms are the plain letters).
// Text is drawn without anti-aliasing at 4× and scaled down: Handjet builds letters from small
// squares, and anti-aliasing each square leaves dark seams between them.
//
// The image is cached in the temp dir (wiped by each deploy) under a hash of everything drawn, and
// the page links it with ?h=<hash>, so a new rating or cover gives a new URL. The cover is fetched
// from the same hosts as proxy.php's image_proxy, under the same rules (keep the two in step).

require_once __DIR__ . '/community.php';
require_once __DIR__ . '/details.php';
if (is_file(__DIR__ . '/ai.php')) require_once __DIR__ . '/ai.php';

const OG_VERSION = 4;                 // bump when the drawing changes: every preview gets a new URL
const OG_W = 1200, OG_H = 630, OG_COVER_W = 440, OG_HEAD = 76, OG_FOOT = 60, OG_PAD = 48;   // logo row on top; bottom kept clear (X's title label)
const OG_FONT = __DIR__ . '/../assets/fonts/Handjet-Bold.ttf';
const OG_PILL_COLORS = [[0xf5, 0xc8, 0x27], [0x6f, 0xb4, 0xff], [0xc8, 0xff, 0x5e], [0xff, 0x9e, 0xcb]];
const OG_ORDER = ['kufr', 'sex', 'nudity', 'vices', 'magic', 'lgbt', 'gore', 'addiction', 'lootbox', 'p2w'];
const OG_ICON_AR = ['kufr' => 'كفريات', 'sex' => 'جنس', 'nudity' => 'تعري', 'vices' => 'مفاسد', 'magic' => 'سحر', 'lgbt' => 'شذوذ',
                    'gore' => 'صادم', 'addiction' => 'إدمانيّات', 'lootbox' => 'قمار', 'p2w' => 'تبذير'];
const OG_BADGE_AR = ['nomusic' => 'موسيقى0', 'noprofanity' => 'ألفاظ نابية0', 'noaffairs' => 'علاقات حب0'];
const OG_IMAGE_HOSTS = ['image.tmdb.org', 'media.rawg.io', 'cdn2.steamgriddb.com', 'cdn.steamgriddb.com', 's4.anilist.co',
                        'comicvine.gamespot.com', 'media.kitsu.app', 'covers.openlibrary.org', 'books.google.com',
                        'books.googleusercontent.com', 'assets.hardcover.app'];

/** Can this server draw previews? (GD with FreeType and JPEG; else the pages keep their cover.) */
function ogAvailable()
{
    return function_exists('imagettftext') && function_exists('imagejpeg') && is_file(OG_FONT);
}

/** The rating a work's page shows: the visitors' result, with the AI's under 'ai' while they have none. */
function ogResult(PDO $pdo, $id, $isGame)
{
    // Same shape as the page's result (lib/workpage.php): the AI rating rides along under 'ai', so
    // ogSpec() sees it's the AI's and the image (and its hash) match the page's og:image
    $r = communityResult($pdo, $id, $isGame, GUIDE_VERSION);
    if ($r['version'] === null && function_exists('aiResult')) $r['ai'] = aiResult($pdo, $id, $isGame);
    return $r;
}

/**
 * Everything the image shows, as plain data (its hash names the image), or null for no image.
 * $w: works row (content_type, title); $r: the result the page shows; $d: details or null.
 */
function ogSpec(array $w, $r, $d, $en)
{
    // The page's result carries the AI rating under 'ai' (lib/workpage.php): shown when visitors have none yet
    $ai = is_array($r) && ($r['version'] ?? null) === null && !empty($r['ai']);
    if ($ai) $r = $r['ai'];
    if (!$r || ($r['version'] ?? null) === null || !ogAvailable()) return null;
    $type = $w['content_type'];
    $d = is_array($d) ? $d : emptyDetails();
    $f = $d['facts'] ?? [];
    $t = wpText($en);

    // Pills: type · year · studio/author/network/director/developer · a count
    $first = fn($k) => !empty($f[$k]) && is_array($f[$k]) ? (string)$f[$k][0] : null;
    $n = fn($k) => !empty($f[$k]) && (int)$f[$k] > 0 ? (int)$f[$k] : null;
    $who = ['anime' => $first('studios'), 'manga' => $first('authors'), 'movie' => $first('directors'),
            'tv' => $first('networks'), 'game' => $first('developers'), 'book' => $first('authors')][$type] ?? null;
    if ($type === 'anime' && $who !== null && $who === strtoupper($who)) $who = ucwords(strtolower($who));   // AniList: "MADHOUSE"
    $count = null;
    switch ($type) {
        case 'anime': if ($n('episodes') && ($f['format'] ?? '') !== 'MOVIE') $count = wpCount($n('episodes'), 'episodes', $t); break;
        case 'manga': $count = $n('volumes') ? wpCount($n('volumes'), 'volumes', $t) : ($n('chapters') ? wpCount($n('chapters'), 'chapters', $t) : null); break;
        case 'tv':    if ($n('seasons')) $count = wpCount($n('seasons'), 'seasons', $t); break;
        case 'movie': if ($n('runtime')) $count = ogUnit($n('runtime'), $en ? ['min', 'min'] : ['دقيقة', 'دقائق']); break;
        case 'game':  if ($n('playtime')) $count = ogUnit($n('playtime'), $en ? ['hour', 'hours'] : ['ساعة', 'ساعات']); break;
        case 'book':  if ($n('pages')) $count = wpCount($n('pages'), 'pages', $t); break;
    }
    $pills = array_values(array_filter([$t['types'][$type] ?? null, !empty($d['year']) ? (string)(int)$d['year'] : null, $who, $count],
        fn($p) => $p !== null && $p !== ''));
    $pills = array_map(fn($p) => mb_strlen($p) > 26 ? rtrim(mb_substr($p, 0, 25)) . '…' : $p, $pills);

    // Tiles: what the result found (Core first), then grey what it didn't, then the earned badges.
    // A preliminary result covers only what two raters saw, so it gets no grey tiles (or badges).
    $isGame = $type === 'game';
    $tiles = [];
    $absent = [];
    foreach (OG_ORDER as $c) {
        if (!$isGame && in_array($c, COMMUNITY_GAME_FLAGS, true)) continue;
        $res = $r['flags'][$c] ?? null;
        $level = 0;
        if ($res && $res['state'] === 'agreed') $level = (int)$res['level'];
        elseif ($res && $res['state'] === 'disputed') {
            if (isset($res['mid'])) {   // the middle vote (lib/community.php): as the page shows it
                if (!$res['mid']) continue;   // in it or not: the page leaves it out of the summary too
                $level = (int)$res['level'];
            } else {                    // split between two levels: show the more present one
                $ls = array_filter([(int)$res['top'][0]['level'], (int)$res['top'][1]['level']]);
                $level = $ls ? min($ls) : 0;
            }
        }
        if ($level >= 1 && $level <= 3) $tiles[] = [$c, $level];
        elseif (empty($r['prelim'])) $absent[] = [$c, 0];
    }
    usort($tiles, fn($a, $b) => $a[1] <=> $b[1] ?: array_search($a[0], OG_ORDER) <=> array_search($b[0], OG_ORDER));
    $badges = [];
    foreach (COMMUNITY_BADGES as $b) {
        if (!empty($r['badges'][$b]['given']) && !($b === 'nomusic' && in_array($type, ['book', 'manga'], true))) $badges[] = [$b, -1];
    }

    $title = ogTitleText($w['title'], $d['alt'] ?? []);
    if ($title === null) return null;
    return ['v' => OG_VERSION, 'lang' => $en ? 'en' : 'ar', 'title' => $title, 'pills' => $pills, 'ai' => $ai,
            'tiles' => array_merge($tiles, $absent, $badges), 'cover' => wpImage($d['cover'] ?? null)];
}

/** A number and one word: "43 ساعة", "5 دقائق", "43 hours" ([singular, plural]; Arabic plural for 3–10). */
function ogUnit($n, array $w)
{
    $n = (int)$n;
    if ($w[0] === 'hour' || $w[0] === 'min') return $n . ' ' . ($n === 1 ? $w[0] : $w[1]);
    $m = $n % 100;
    return $n . ' ' . ($m >= 3 && $m <= 10 ? $w[1] : $w[0]);
}

function ogHash(array $spec)
{
    return substr(sha1(json_encode($spec, JSON_UNESCAPED_UNICODE)), 0, 12);
}

/** The page's og:image URL, or null. */
function ogImageUrl($id, $spec)
{
    return $spec ? SITE_URL . '/og/' . (int)$id . '-' . $spec['lang'] . '.jpg?h=' . ogHash($spec) : null;
}

/** A title the font can draw: as is, or a Latin alternative name, or null (CJK titles with no Latin name). */
function ogTitleText($title, array $alts)
{
    foreach (array_merge([$title], $alts) as $s) {
        $s = ogDrawable((string)$s);
        if ($s !== null) return $s;
    }
    return null;
}

/** $s with letters the font lacks transliterated (ō → o), or null if that leaves gaps. */
function ogDrawable($s)
{
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    if ($s === '') return null;
    $out = '';
    foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
        $c = mb_ord($ch);
        if ($c <= 0xFF) { $out .= $ch; continue; }   // ASCII + Latin-1
        if (($c >= 0x0621 && $c <= 0x064A) || ($c >= 0x0660 && $c <= 0x0669) || in_array($c, [0x060C, 0x061F, 0x0640], true)) { $out .= $ch; continue; }
        if ($c >= 0x064B && $c <= 0x0652) continue;   // harakat: dropped (GD can't place marks)
        if (in_array($c, [0x2013, 0x2014, 0x2019, 0x2018, 0x201C, 0x201D, 0x2026], true)) { $out .= $ch; continue; }
        $tr = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $ch);
        if ($tr === false || $tr === '' || strpbrk($tr, '?') !== false) return null;
        $out .= $tr;
    }
    return $out;
}

/** Answer /og/<id>-<ar|en>.jpg. False when the path isn't one. */
function serveOgImage($path)
{
    if (!preg_match('#^og/(\d{1,10})-(ar|en)\.jpg$#', $path, $m)) return false;
    $id = (int)$m[1];
    $en = $m[2] === 'en';
    $fail = function ($code) {
        http_response_code($code);
        header('Cache-Control: no-store');
        header('Content-Type: text/plain; charset=UTF-8');
        echo $code === 404 ? 'Not found.' : 'Temporarily unavailable.';
        return true;
    };
    if (!ogAvailable()) return $fail(404);
    loadEnv(__DIR__ . '/../.env');
    $pdo = getDB();
    if (!$pdo) return $fail(503);
    $s = $pdo->prepare("SELECT id, content_type, content_id, title, rater_count FROM works WHERE id = ?");
    $s->execute([$id]);
    $w = $s->fetch(PDO::FETCH_ASSOC);
    if (!$w || !in_array($w['content_type'], WORK_PAGE_TYPES, true)) return $fail(404);
    $spec = ogSpec($w, ogResult($pdo, $id, $w['content_type'] === 'game'), workDetails($pdo, $w), $en);
    if (!$spec) return $fail(404);

    $dir = sys_get_temp_dir() . '/cccc-og';
    $file = "$dir/$id-{$spec['lang']}-" . ogHash($spec) . '.jpg';
    $ok = is_file($file);
    if (!$ok && (is_dir($dir) || @mkdir($dir, 0700, true))) {
        $lock = @fopen("$file.lock", 'c');
        if ($lock) flock($lock, LOCK_EX);   // one drawing per image, however many crawlers ask at once
        clearstatcache(true, $file);
        if (!is_file($file)) {
            [$jpg, $complete] = ogRender($spec);
            if ($jpg !== null) {
                $tmp = "$file." . getmypid() . '.tmp';
                // a preview whose cover couldn't be fetched isn't kept: the next request tries again
                if ($complete && @file_put_contents($tmp, $jpg) !== false) {
                    @rename($tmp, $file) || @unlink($tmp);
                    foreach (glob("$dir/$id-{$spec['lang']}-*.jpg") ?: [] as $old) if ($old !== $file) @unlink($old);   // older ratings' images
                }
                if (!$complete) {
                    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
                    ogSend($jpg, 300);
                    return true;
                }
            }
        }
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); @unlink("$file.lock"); }
        $ok = is_file($file);
    }
    if (!$ok) return $fail(503);
    ogSend((string)file_get_contents($file), 604800);
    return true;
}

function ogSend($jpg, $maxAge)
{
    http_response_code(200);
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . strlen($jpg));
    header("Cache-Control: public, max-age=$maxAge");
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    echo $jpg;
}

/** Draw the preview: [jpeg bytes, complete (the cover was drawn, if it has one)]. */
function ogRender(array $spec)
{
    $W = OG_W; $H = OG_H; $CW = OG_COVER_W; $L = OG_PAD;
    $dark = $W - $CW; $cx = intdiv($dark, 2);
    $im = imagecreatetruecolor($W, $H);
    imagealphablending($im, true);
    imagefilledrectangle($im, 0, 0, $W, $H, ogColor($im, [0x0e, 0x10, 0x14]));

    // The cover
    $complete = true;
    $cover = $spec['cover'] ? ogFetchImage($spec['cover']) : null;
    if ($spec['cover'] && !$cover) $complete = false;
    if ($cover) {
        ogCopyFit($im, $cover, $dark, 0, $CW, $H, 0.5, 0.3);
        imagedestroy($cover);
    } else {
        imagefilledrectangle($im, $dark, 0, $W, $H, ogColor($im, [0x16, 0x1a, 0x21]));
        ogPasteIcon($im, __DIR__ . '/../assets/LOGO.png', $dark + intdiv($CW - 200, 2), intdiv($H, 2) - 35, 200, 70);
    }

    // Title: shrink to fit the dark side, then two lines
    $maxW = $dark - 2 * $L;
    $title = $spec['title'];
    $size = 62;
    while (ogTextWidth($title, $size) > $maxW && $size > 46) $size -= 2;
    $lines = [$title];
    if (ogTextWidth($title, $size) > $maxW) {
        $words = preg_split('/ /u', $title);
        $best = null;
        for ($i = 1; $i < count($words); $i++) {
            $a = implode(' ', array_slice($words, 0, $i)); $b = implode(' ', array_slice($words, $i));
            $wmax = max(ogTextWidth($a, $size), ogTextWidth($b, $size));
            if ($best === null || $wmax < $best[0]) $best = [$wmax, [$a, $b]];
        }
        if ($best) $lines = $best[1];
        while (max(array_map(fn($x) => ogTextWidth($x, $size), $lines)) > $maxW && $size > 34) $size -= 2;
    }
    // Logo and address at the top left: no app covers that corner
    $lw = ogPasteIcon($im, __DIR__ . '/../assets/LOGO.png', $L - 14, 24, 96, 32);
    ogText($im, 'MUHAFID.COM', 28, $L - 14 + $lw + 12, 40, [0xc8, 0xff, 0x5e], 'middle-left');

    $y = OG_HEAD;
    foreach ($lines as $ln) {
        ogText($im, $ln, $size, $cx, $y, [255, 255, 255], 'top-center', $maxW);
        $y += (int)round($size * 1.02);
    }

    // Pills
    $y += 12;
    $ps = 34; $ph = 54; $gap = 12;
    $rtl = $spec['lang'] === 'ar';   // Arabic reads from the right: the pills and tiles run right to left
    $widths = array_map(fn($p) => ogTextWidth($p, $ps) + 36, $spec['pills']);
    $x = $cx - (array_sum($widths) + $gap * (count($widths) - 1)) / 2;
    $pills = $spec['pills'];
    if ($rtl) { $pills = array_reverse($pills, true); $widths = array_reverse($widths, true); }   // keys keep each pill's colour
    foreach ($pills as $i => $p) {
        $pw = $widths[$i];
        ogRoundRect($im, (int)round($x), $y, (int)round($x + $pw), $y + $ph, 12, OG_PILL_COLORS[$i % 4]);
        ogText($im, $p, $ps, (int)round($x + $pw / 2), $y + intdiv($ph, 2), [0x0e, 0x10, 0x14], 'middle-center');
        $x += $pw + $gap;
    }

    // Only the AI rating so far (no visitors' result yet): say so under the pills, as the page does
    $y += $ph;
    if (!empty($spec['ai'])) {
        $label = $spec['lang'] === 'en' ? 'Starter AI rating' : 'تصنيف AI مبدئي';
        $ls = 28; $lh = 40; $lw = (int)round(ogTextWidth($label, $ls)) + 32; $y += 14;
        ogRoundRect($im, $cx - intdiv($lw, 2), $y, $cx + intdiv($lw, 2), $y + $lh, 10, [0xe6, 0xe8, 0xec]);
        ogRoundRect($im, $cx - intdiv($lw, 2) + 2, $y + 2, $cx + intdiv($lw, 2) - 2, $y + $lh - 2, 8, [0x0e, 0x10, 0x14]);
        ogText($im, $label, $ls, $cx, $y + intdiv($lh, 2), [0xe6, 0xe8, 0xec], 'middle-center');
        $y += $lh;
    }

    // Tiles: what it has (and its badges) big, up to 3 in a row, else two rows with the bigger half on
    // top; what it doesn't have in grey at half size, in a row underneath. Centred on the dark side.
    $top = $y + 26; $bottom = $H - OG_FOOT;
    $big = array_values(array_filter($spec['tiles'], fn($t) => $t[1] !== 0));
    $small = array_values(array_filter($spec['tiles'], fn($t) => $t[1] === 0));
    $G = 16; $g = 10; $avail = $dark - 2 * $L;
    // one row or two (the bigger half on top): whichever gives the bigger tiles
    $fit = function ($nr, $per) use ($small, $G, $g, $avail, $top, $bottom) {
        for ($sz = 170; $sz > 40; $sz -= 2) {
            $sm = intdiv($sz, 2);
            $h = $nr * $sz + max(0, $nr - 1) * $G + ($small ? ($nr ? $G : 0) + $sm : 0);
            if ($h <= $bottom - $top && $per * $sz + ($per - 1) * $G <= $avail
                && count($small) * $sm + (count($small) - 1) * $g <= $avail) return $sz;
        }
        return 40;
    };
    $nb = count($big);
    $per = max(1, $nb);
    $sz = $fit($nb ? 1 : 0, $per);
    if ($nb >= 4 && ($two = $fit(2, intdiv($nb + 1, 2))) > $sz) { $sz = $two; $per = intdiv($nb + 1, 2); }
    $rows = $big ? array_chunk($big, $per) : [];
    $nr = count($rows);
    $sm = intdiv($sz, 2);
    $h = $nr * $sz + max(0, $nr - 1) * $G + ($small ? ($nr ? $G : 0) + $sm : 0);
    $yy = $top + intdiv(($bottom - $top) - $h, 2);
    foreach ($rows as $row) {
        if ($rtl) $row = array_reverse($row);
        $x = $cx - intdiv(count($row) * $sz + (count($row) - 1) * $G, 2);
        foreach ($row as [$c, $level]) { ogTile($im, $c, $level, $spec['lang'] === 'en', $x, $yy, $sz); $x += $sz + $G; }
        $yy += $sz + $G;
    }
    if ($small) {
        if (!$nr) $yy = $top + intdiv(($bottom - $top) - $sm, 2);
        $x = $cx - intdiv(count($small) * $sm + (count($small) - 1) * $g, 2);
        if ($rtl) $small = array_reverse($small);
        foreach ($small as [$c, $level]) { ogTile($im, $c, 0, $spec['lang'] === 'en', $x, $yy, $sm); $x += $sm + $g; }
    }

    ob_start();
    imagejpeg($im, null, 88);
    imagedestroy($im);
    return [ob_get_clean(), $complete];
}

function ogColor($im, array $rgb, $alpha = 0)
{
    return imagecolorallocatealpha($im, $rgb[0], $rgb[1], $rgb[2], $alpha);
}

/** A category tile ($level 1–3; 0 = not in it: grey) or a badge ($level -1). */
function ogTile($im, $c, $level, $en, $x, $y, $sz)
{
    $base = __DIR__ . '/../assets/icons/';
    if ($level === -1) $file = $en ? $base . "en/$c.png" : $base . OG_BADGE_AR[$c] . '.png';
    else $file = $en ? $base . 'en/' . $c . max(1, $level ?: 3) . '.png' : $base . OG_ICON_AR[$c] . ($level ?: 3) . '.png';
    if (!is_file($file)) return;
    $src = @imagecreatefrompng($file);
    if (!$src) return;
    $w = imagesx($src); $h = imagesy($src);
    $th = abs($w - $h) < 4 ? $sz : (int)round($sz * $h / $w);   // badges are a little taller than wide
    $tile = imagecreatetruecolor($sz, $th);
    imagealphablending($tile, false);
    imagesavealpha($tile, true);
    imagefill($tile, 0, 0, imagecolorallocatealpha($tile, 0, 0, 0, 127));
    imagecopyresampled($tile, $src, 0, 0, 0, 0, $sz, $th, $w, $h);
    imagedestroy($src);
    if ($level === 0) {   // not in it: grey and dark
        imagefilter($tile, IMG_FILTER_GRAYSCALE);
        imagealphablending($tile, true);
        imagefilledrectangle($tile, 0, 0, $sz, $th, imagecolorallocatealpha($tile, 0x0e, 0x10, 0x14, (int)round(127 * 0.22)));
    }
    imagecopy($im, $tile, $x, $y, 0, 0, $sz, $th);
    imagedestroy($tile);
}

/** Paste a PNG fitted into $maxW × $maxH at ($x, $y); returns the width used. */
function ogPasteIcon($im, $file, $x, $y, $maxW, $maxH)
{
    $src = @imagecreatefrompng($file);
    if (!$src) return 0;
    $w = imagesx($src); $h = imagesy($src);
    $k = min($maxW / $w, $maxH / $h);
    $nw = (int)round($w * $k); $nh = (int)round($h * $k);
    imagecopyresampled($im, $src, $x, $y + intdiv($maxH - $nh, 2), 0, 0, $nw, $nh, $w, $h);
    imagedestroy($src);
    return $nw;
}

/** Copy $src into the box, filling it (cropping the overflow around the focus point fx, fy). */
function ogCopyFit($im, $src, $x, $y, $bw, $bh, $fx, $fy)
{
    $w = imagesx($src); $h = imagesy($src);
    $k = max($bw / $w, $bh / $h);
    $cw = $bw / $k; $ch = $bh / $k;
    imagecopyresampled($im, $src, $x, $y, (int)round(($w - $cw) * $fx), (int)round(($h - $ch) * $fy), $bw, $bh, (int)round($cw), (int)round($ch));
}

function ogRoundRect($im, $x1, $y1, $x2, $y2, $r, array $rgb)
{
    // drawn at 4× and scaled down, for smooth corners
    $k = 4; $w = $x2 - $x1; $h = $y2 - $y1;
    $big = imagecreatetruecolor($w * $k, $h * $k);
    imagealphablending($big, false);
    imagesavealpha($big, true);
    $clear = imagecolorallocatealpha($big, 0, 0, 0, 127);
    imagefill($big, 0, 0, $clear);
    $col = imagecolorallocate($big, $rgb[0], $rgb[1], $rgb[2]);
    $R = $r * $k;
    imagefilledrectangle($big, $R, 0, $w * $k - $R - 1, $h * $k - 1, $col);
    imagefilledrectangle($big, 0, $R, $w * $k - 1, $h * $k - $R - 1, $col);
    foreach ([[$R, $R], [$w * $k - $R - 1, $R], [$R, $h * $k - $R - 1], [$w * $k - $R - 1, $h * $k - $R - 1]] as [$ex, $ey]) {
        imagefilledellipse($big, $ex, $ey, 2 * $R, 2 * $R, $col);
    }
    $small = imagecreatetruecolor($w, $h);
    imagealphablending($small, false);
    imagesavealpha($small, true);
    imagefill($small, 0, 0, imagecolorallocatealpha($small, 0, 0, 0, 127));
    imagecopyresampled($small, $big, 0, 0, 0, 0, $w, $h, $w * $k, $h * $k);
    imagecopy($im, $small, $x1, $y1, 0, 0, $w, $h);
    imagedestroy($big);
    imagedestroy($small);
}

/** Width in px of $s at $size (after Arabic shaping). */
function ogTextWidth($s, $size)
{
    $b = imagettfbbox($size * 4 * 0.75, 0, OG_FONT, arShape($s));
    return (max($b[2], $b[4]) - min($b[0], $b[6])) / 4;
}

/**
 * Draw $s at $size px. $align: top-center (y = top of the letters), middle-center, middle-left.
 * Drawn sharp at 4× into a mask, scaled down, then painted in $rgb.
 */
function ogText($im, $s, $size, $x, $y, array $rgb, $align, $maxW = null)
{
    static $metrics = [];
    $k = 4;
    $pt = $size * $k * 0.75;   // GD sizes are in points (96 dpi)
    $vis = arShape($s);
    if (!isset($metrics[$size])) {
        $b = imagettfbbox($pt, 0, OG_FONT, 'HÉgjأ');
        $metrics[$size] = [-$b[7], $b[1]];   // ascent, descent (px at 4×, from the baseline)
    }
    [$asc, $desc] = $metrics[$size];
    $b = imagettfbbox($pt, 0, OG_FONT, $vis);
    $left = min($b[0], $b[6]); $right = max($b[2], $b[4]);
    $pad = 8 * $k;
    $mw = $right - $left + 2 * $pad; $mh = $asc + $desc + 2 * $pad;
    $mask = imagecreatetruecolor($mw, $mh);
    imagefilledrectangle($mask, 0, 0, $mw, $mh, 0x000000);
    imagettftext($mask, $pt, 0, $pad - $left, $pad + $asc, -0xFFFFFF, OG_FONT, $vis);   // negative colour: no anti-aliasing
    $sw = (int)ceil($mw / $k); $sh = (int)ceil($mh / $k);
    $small = imagecreatetruecolor($sw, $sh);
    imagecopyresampled($small, $mask, 0, 0, 0, 0, $sw, $sh, $mw, $mh);
    imagedestroy($mask);
    $tw = ($right - $left) / $k; $th = ($asc + $desc) / $k; $p = $pad / $k;
    switch ($align) {
        case 'top-center':    $ox = $x - $tw / 2 - $p; $oy = $y - $p; break;
        case 'middle-center': $ox = $x - $tw / 2 - $p; $oy = $y - $th / 2 - $p; break;
        default:              $ox = $x - $p;           $oy = $y - $th / 2 - $p; break;   // middle-left
    }
    $ox = (int)round($ox); $oy = (int)round($oy);
    for ($j = 0; $j < $sh; $j++) {
        for ($i = 0; $i < $sw; $i++) {
            $v = imagecolorat($small, $i, $j) & 0xFF;
            if ($v === 0) continue;
            imagesetpixel($im, $ox + $i, $oy + $j, imagecolorallocatealpha($im, $rgb[0], $rgb[1], $rgb[2], 127 - (int)round($v * 127 / 255)));
        }
    }
    imagedestroy($small);
}

/**
 * Arabic for GD: each letter in its joined form (Unicode presentation forms), then the text put in
 * visual left-to-right order (right-to-left runs reversed; numbers and Latin words kept as they are).
 * Text with no Arabic comes back unchanged.
 */
function arShape($s)
{
    if (!preg_match('/[\x{0600}-\x{06FF}]/u', $s)) return $s;
    // [isolated, final, initial, medial] presentation forms; 2 forms = joins only to the letter before
    static $forms = [
        0x0621 => [0xFE80], 0x0622 => [0xFE81, 0xFE82], 0x0623 => [0xFE83, 0xFE84], 0x0624 => [0xFE85, 0xFE86],
        0x0625 => [0xFE87, 0xFE88], 0x0626 => [0xFE89, 0xFE8A, 0xFE8B, 0xFE8C], 0x0627 => [0xFE8D, 0xFE8E],
        0x0628 => [0xFE8F, 0xFE90, 0xFE91, 0xFE92], 0x0629 => [0xFE93, 0xFE94], 0x062A => [0xFE95, 0xFE96, 0xFE97, 0xFE98],
        0x062B => [0xFE99, 0xFE9A, 0xFE9B, 0xFE9C], 0x062C => [0xFE9D, 0xFE9E, 0xFE9F, 0xFEA0], 0x062D => [0xFEA1, 0xFEA2, 0xFEA3, 0xFEA4],
        0x062E => [0xFEA5, 0xFEA6, 0xFEA7, 0xFEA8], 0x062F => [0xFEA9, 0xFEAA], 0x0630 => [0xFEAB, 0xFEAC], 0x0631 => [0xFEAD, 0xFEAE],
        0x0632 => [0xFEAF, 0xFEB0], 0x0633 => [0xFEB1, 0xFEB2, 0xFEB3, 0xFEB4], 0x0634 => [0xFEB5, 0xFEB6, 0xFEB7, 0xFEB8],
        0x0635 => [0xFEB9, 0xFEBA, 0xFEBB, 0xFEBC], 0x0636 => [0xFEBD, 0xFEBE, 0xFEBF, 0xFEC0], 0x0637 => [0xFEC1, 0xFEC2, 0xFEC3, 0xFEC4],
        0x0638 => [0xFEC5, 0xFEC6, 0xFEC7, 0xFEC8], 0x0639 => [0xFEC9, 0xFECA, 0xFECB, 0xFECC], 0x063A => [0xFECD, 0xFECE, 0xFECF, 0xFED0],
        0x0641 => [0xFED1, 0xFED2, 0xFED3, 0xFED4], 0x0642 => [0xFED5, 0xFED6, 0xFED7, 0xFED8], 0x0643 => [0xFED9, 0xFEDA, 0xFEDB, 0xFEDC],
        0x0644 => [0xFEDD, 0xFEDE, 0xFEDF, 0xFEE0], 0x0645 => [0xFEE1, 0xFEE2, 0xFEE3, 0xFEE4], 0x0646 => [0xFEE5, 0xFEE6, 0xFEE7, 0xFEE8],
        0x0647 => [0xFEE9, 0xFEEA, 0xFEEB, 0xFEEC], 0x0648 => [0xFEED, 0xFEEE], 0x0649 => [0xFEEF, 0xFEF0], 0x064A => [0xFEF1, 0xFEF2, 0xFEF3, 0xFEF4],
    ];
    // lam + alef → one ligature: [isolated, final]
    static $lamAlef = [0x0622 => [0xFEF5, 0xFEF6], 0x0623 => [0xFEF7, 0xFEF8], 0x0625 => [0xFEF9, 0xFEFA], 0x0627 => [0xFEFB, 0xFEFC]];
    $cps = array_values(array_filter(mb_str_split($s) ? array_map('mb_ord', mb_str_split($s)) : [], fn($c) => $c < 0x064B || $c > 0x0652));
    $joinsNext = fn($c) => isset($forms[$c]) && count($forms[$c]) === 4 || $c === 0x0640;
    $isArabic = fn($c) => isset($forms[$c]) || $c === 0x0640;
    $out = [];
    $n = count($cps);
    for ($i = 0; $i < $n; $i++) {
        $c = $cps[$i];
        if (!isset($forms[$c])) { $out[] = $c; continue; }
        $prevJoins = $i > 0 && $joinsNext($cps[$i - 1]);
        if ($c === 0x0644 && $i + 1 < $n && isset($lamAlef[$cps[$i + 1]])) {
            $out[] = $lamAlef[$cps[$i + 1]][$prevJoins ? 1 : 0];
            $i++;
            continue;
        }
        $nextJoins = $i + 1 < $n && $isArabic($cps[$i + 1]) && count($forms[$c]) === 4;
        $f = $forms[$c];
        if ($prevJoins && $nextJoins) $g = $f[3];
        elseif ($prevJoins) $g = $f[1];
        elseif ($nextJoins) $g = $f[2];
        else $g = $c;   // isolated: the font draws the plain letter in its isolated form
        $out[] = $g;
    }
    // Visual order for a right-to-left line: runs of strong left-to-right text (Latin, digits) stay
    // as they are; everything else is reversed, and the runs are laid out from the right.
    $runs = [];
    foreach ($out as $c) {
        $ltr = ($c >= 0x30 && $c <= 0x39) || ($c >= 0x41 && $c <= 0x5A) || ($c >= 0x61 && $c <= 0x7A) || ($c >= 0xC0 && $c <= 0x24F);
        $last = count($runs) - 1;
        // a space or punctuation between two left-to-right runs stays inside them ("Kiyohiko Azuma")
        if ($last >= 0 && ($runs[$last][0] === $ltr)) { $runs[$last][1][] = $c; continue; }
        $runs[] = [$ltr, [$c]];
    }
    // neutral characters that ended up between two LTR runs join them
    for ($i = 1; $i + 1 < count($runs); $i++) {
        if (!$runs[$i][0] && $runs[$i - 1][0] && $runs[$i + 1][0] && !array_filter($runs[$i][1], fn($c) => $c > 0x7F)) {
            $runs[$i - 1][1] = array_merge($runs[$i - 1][1], $runs[$i][1], $runs[$i + 1][1]);
            array_splice($runs, $i, 2);
            $i--;
        }
    }
    $vis = [];
    foreach (array_reverse($runs) as [$ltr, $cs]) $vis = array_merge($vis, $ltr ? $cs : array_reverse($cs));
    return implode('', array_map('mb_chr', $vis));
}

/**
 * Fetch an image from one of the source hosts (OG_IMAGE_HOSTS; Open Library's covers via archive.org),
 * with image_proxy's rules: every hop re-checked, pinned to the checked public IP, 10 s, 5 MB, raster
 * images only. Returns a GD image or null.
 */
function ogFetchImage($url)
{
    if (!function_exists('curl_init')) return null;
    $startHost = '';
    $allowed = function ($host, $path, $hop) use (&$startHost) {
        $host = strtolower(rtrim((string)$host, '.'));
        if (in_array($host, OG_IMAGE_HOSTS, true)) return true;
        if ($host === 'm.media-amazon.com')   // Goodreads covers: only that folder (lib/books.php)
            return $hop === 0 && function_exists('bookGrImageOk') && bookGrImageOk('https://m.media-amazon.com' . $path);
        if ($hop === 0 || $startHost !== 'covers.openlibrary.org') return false;
        if ($host === 'archive.org') return (bool)preg_match('#^/download/(?:[sml]_covers_\d+|olcovers\d+)/#', (string)$path);
        return (bool)preg_match('/^ia\d+\.us\.archive\.org$/', $host);
    };
    $publicIp = function ($host) {
        $ips = [];
        foreach (@dns_get_record($host, DNS_A) ?: [] as $r) if (!empty($r['ip'])) $ips[] = $r['ip'];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
        if (!$ips) $ips = @gethostbynamel($host) ?: [];
        if (!$ips) return null;
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return null;
        }
        foreach ($ips as $ip) if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $ip;
        return $ips[0];
    };
    $max = 5 * 1024 * 1024;
    for ($hop = 0; $hop < 4; $hop++) {
        $p = parse_url($url);
        $scheme = strtolower($p['scheme'] ?? '');
        $host = $p['host'] ?? '';
        if ($scheme !== 'https' && !($hop > 0 && $scheme === 'http')) return null;
        if (!$host || isset($p['user']) || isset($p['pass']) || filter_var($host, FILTER_VALIDATE_IP)) return null;
        if ($hop === 0) $startHost = strtolower(rtrim($host, '.'));
        if (!$allowed($host, $p['path'] ?? '', $hop)) return null;
        $port = (int)($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($port, [80, 443], true)) return null;
        $ip = $publicIp($host);
        if (!$ip) return null;
        $body = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RESOLVE => ["$host:$port:" . (str_contains($ip, ':') ? "[$ip]" : $ip)],
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => false, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'muhafid.com link preview',
            CURLOPT_SSL_VERIFYPEER => getenv('APP_ENV') !== 'local',
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body, $max) {
                if (strlen($body) + strlen($chunk) > $max) return 0;   // too big: abort
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $next = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $type = strtolower((string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
        curl_close($ch);
        if ($code >= 300 && $code < 400 && $next) { $url = $next; continue; }
        if ($code !== 200 || $body === '' || !preg_match('#^image/(jpeg|png|webp|gif)#', $type)) return null;
        $info = @getimagesizefromstring($body);
        if (!$info || $info[0] > 6000 || $info[1] > 6000) return null;   // keep the decode small
        return @imagecreatefromstring($body) ?: null;
    }
    return null;
}
