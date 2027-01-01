<?php
// «تقدير آلي» import: puts AI ratings into ai_ratings (data/migrations/007_ai_ratings.sql).
// Command line only; never served (Caddyfile blocks /tools). Dry run unless --apply.
//
//   php tools/ai_ratings/import.php ratings.json            # show what would change
//   php tools/ai_ratings/import.php ratings.json --apply    # write it
//
// ratings.json: a list of
//   {"type": "anime", "content_id": "anilist:154587", "title": "Frieren",
//    "levels": {"kufr": 2, "magic": 1, ...},               // 0 none · 1 core · 2 recurring · 3 passing; missing = 0
//    "badges": {"nomusic": false, "noprofanity": false, "noaffairs": true},
//    "notes":  {"magic": {"ar": "…", "en": "…"}, ...},     // one short line per category in it
//    "guide_version": 3, "rated_at": "2026-12-10"}
// content_id is the id the site stores for that type: TMDB number (movie/tv), RAWG slug (game),
// "anilist:N" (anime/manga), "/works/OL…W" (book). A work not in `works` yet is added (no ratings).

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../../lib/db.php';
require_once __DIR__ . '/../../lib/works.php';

const AI_FLAGS = ['kufr', 'sex', 'nudity', 'vices', 'magic', 'lgbt', 'gore', 'addiction', 'lootbox', 'p2w'];
const AI_GAME_ONLY = ['addiction', 'lootbox', 'p2w'];
const AI_BADGES = ['nomusic', 'noprofanity', 'noaffairs'];
const AI_TYPES = ['anime', 'manga', 'movie', 'tv', 'game', 'book'];

$file = $argv[1] ?? '';
$apply = in_array('--apply', $argv, true);
if ($file === '' || !is_file($file)) { fwrite(STDERR, "usage: php tools/ai_ratings/import.php ratings.json [--apply]\n"); exit(2); }
$items = json_decode(file_get_contents($file), true);
if (!is_array($items) || !array_is_list($items)) { fwrite(STDERR, "not a JSON list\n"); exit(2); }

/** The item checked and in row form, or a list of what's wrong with it. */
function aiImportRow(array $it)
{
    $err = [];
    $type = $it['type'] ?? '';
    if (!in_array($type, AI_TYPES, true)) $err[] = "type '$type'";
    $cid = trim((string)($it['content_id'] ?? ''));
    if ($cid === '' || strlen($cid) > 255) $err[] = 'content_id';
    $title = trim((string)($it['title'] ?? ''));
    if ($title === '' || mb_strlen($title) > 500) $err[] = 'title';
    $row = [];
    foreach (AI_FLAGS as $f) {
        $l = $it['levels'][$f] ?? 0;
        if (!is_int($l) || $l < 0 || $l > 3) $err[] = "level $f";
        if ($type !== 'game' && in_array($f, AI_GAME_ONLY, true) && $l) $err[] = "$f on a non-game";
        $row[$f] = (int)$l;
    }
    foreach (array_keys($it['levels'] ?? []) as $f) if (!in_array($f, AI_FLAGS, true)) $err[] = "unknown category $f";
    foreach (AI_BADGES as $b) {
        $g = $it['badges'][$b] ?? false;
        if (!is_bool($g)) $err[] = "badge $b";
        $row["badge_$b"] = $g ? 1 : 0;
    }
    $notes = [];
    foreach ($it['notes'] ?? [] as $f => $n) {
        if (!in_array($f, AI_FLAGS, true)) { $err[] = "note for unknown $f"; continue; }
        if (!$row[$f]) $err[] = "note for $f, which is 0";
        foreach (['ar', 'en'] as $lang) {
            $s = trim((string)($n[$lang] ?? ''));
            if (mb_strlen($s) > 400) $err[] = "note $f.$lang too long";
            if ($s !== '') $notes[$f][$lang] = $s;
        }
    }
    $row['notes'] = $notes ? json_encode($notes, JSON_UNESCAPED_UNICODE) : null;
    $v = $it['guide_version'] ?? null;
    if (!is_int($v) || $v < 1) $err[] = 'guide_version';
    $row['guide_version'] = $v;
    $d = (string)($it['rated_at'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $err[] = 'rated_at';
    $row['rated_at'] = $d;
    return $err ? $err : ['type' => $type, 'cid' => $cid, 'title' => $title, 'row' => $row];
}

$checked = [];
$bad = 0;
foreach ($items as $i => $it) {
    $r = is_array($it) ? aiImportRow($it) : ['not an object'];
    if (array_is_list($r)) { $bad++; fwrite(STDERR, "#$i " . ($it['title'] ?? '?') . ': ' . implode(', ', $r) . "\n"); continue; }
    $checked[] = $r;
}
if ($bad) { fwrite(STDERR, "$bad item(s) wrong; nothing written\n"); exit(1); }

loadEnv(__DIR__ . '/../../.env');
$pdo = getDB();   // also applies migrations, so ai_ratings exists
if (!$pdo) { fwrite(STDERR, "no database (check .env)\n"); exit(1); }

$cols = array_keys($checked[0]['row'] ?? []);
$upsert = $pdo->prepare('INSERT INTO ai_ratings (work_id, ' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols)) . ')
    ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(fn($c) => "$c = VALUES($c)", $cols)));
$counts = ['new work' => 0, 'new rating' => 0, 'changed rating' => 0, 'same' => 0];

if ($apply) $pdo->beginTransaction();
try {
    foreach ($checked as $c) {
        $id = findWorkId($pdo, $c['type'], $c['cid']);
        $what = [];
        if (!$id) {
            $counts['new work']++;
            $what[] = 'new work';
            if ($apply) {
                $pdo->prepare('INSERT INTO works (content_id, content_type, title) VALUES (?, ?, ?)')->execute([$c['cid'], $c['type'], $c['title']]);
                $id = (int)$pdo->lastInsertId();
                linkWorkSource($pdo, $id, $c['type'], $c['cid']);
                saveTitleNorm($pdo, $id, $c['title']);
            }
        }
        $old = null;
        if ($id) {
            $s = $pdo->prepare('SELECT ' . implode(', ', $cols) . ' FROM ai_ratings WHERE work_id = ?');
            $s->execute([$id]);
            $old = $s->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$old) $k = 'new rating';
        else {
            $same = true;
            foreach ($cols as $col) if ((string)$old[$col] !== (string)$c['row'][$col]) $same = false;
            $k = $same ? 'same' : 'changed rating';
        }
        $counts[$k]++;
        $what[] = $k;
        echo str_pad($c['type'], 6) . ' ' . str_pad($c['cid'], 28) . ' ' . ($id ? "#$id" : '(new)') . '  ' . $c['title'] . '  — ' . implode(', ', $what) . "\n";
        if ($apply && $k !== 'same') $upsert->execute(array_merge([$id], array_values($c['row'])));
    }
    if ($apply) $pdo->commit();
} catch (Throwable $e) {
    if ($apply && $pdo->inTransaction()) $pdo->rollBack();
    fwrite(STDERR, 'stopped, nothing written: ' . $e->getMessage() . "\n");
    exit(1);
}
$sum = [];
foreach ($counts as $k => $n) if ($n) $sum[] = "$n $k";
echo ($apply ? 'Written: ' : 'Dry run (add --apply to write): ') . implode(', ', $sum) . "\n";
