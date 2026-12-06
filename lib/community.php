<?php
// The community result for one work: what visitors' ratings agree on, per category.
// Rules (Docs/platform_plan.md, step 3):
//  - per category, the level most visitors picked (0 = not present, 1 core, 2 recurring, 3 passing)
//    and the share that picked it;
//  - fewer than COMMUNITY_MIN_VOTES ratings: no result yet ("needs more votes");
//  - no level picked by at least half (or a tie for first): "disputed", with the top two;
//  - only ratings made under one guide version are counted together: the current one once it has
//    enough ratings, otherwise the newest older version that does (the page says which);
//  - badges (no music...) count as given when more than half of the ratings gave them;
//  - a rating that leaves every category at "none" isn't counted at all: the tool starts every
//    category at none, so most of these are cards made without rating anything (seen live: games
//    full of violence came out "all clear"). A work that truly has none of them simply needs a few
//    ratings that say something (a badge, for example, doesn't make an empty rating count).
// Counts only: no names, no single ratings leave this file.

const COMMUNITY_MIN_VOTES = 3;
const COMMUNITY_FLAGS = ['kufr', 'sex', 'nudity', 'vices', 'magic', 'lgbt', 'gore'];
const COMMUNITY_GAME_FLAGS = ['addiction', 'lootbox', 'p2w'];
const COMMUNITY_BADGES = ['nomusic', 'noprofanity', 'noaffairs'];

/** Load a work's ratings and summarize them (see summarizeVotes). */
function communityResult(PDO $pdo, $workId, $isGame, $currentVersion)
{
    $cols = implode(', ', array_merge(COMMUNITY_FLAGS, COMMUNITY_GAME_FLAGS,
        array_map(fn($b) => "badge_$b AS $b", COMMUNITY_BADGES)));
    $s = $pdo->prepare("SELECT COALESCE(guide_version, 1) AS gv, $cols FROM classifications WHERE work_id = ?");
    $s->execute([$workId]);
    return summarizeVotes($s->fetchAll(PDO::FETCH_ASSOC), $isGame, $currentVersion);
}

/**
 * $rows: one array per rating (gv + each flag 0–3 + each badge 0/1). Returns
 *   total     all ratings of the work
 *   empty     of those, how many left every category at none (not counted)
 *   counted   total - empty
 *   current_n counted ratings made under the current guide (the "needs more ratings: n of 3" line)
 *   version   the guide version counted (null: none has enough ratings yet)
 *   votes     ratings counted (of that version)
 *   current   true when that version is the current guide
 *   flags     id => ['state' => 'agreed', 'level' => L, 'pct' => P, 'counts' => [0 => n, 1 => n, 2 => n, 3 => n]]
 *                 | ['state' => 'disputed', 'top' => [['level' => L, 'pct' => P], [...]], 'counts' => […]]
 *             counts = how many ratings picked each level (the work page's vote bars)
 *   badges    id => ['given' => bool, 'pct' => P]
 * flags/badges are empty when version is null.
 */
function summarizeVotes(array $rows, $isGame, $currentVersion)
{
    $flags = array_merge(COMMUNITY_FLAGS, $isGame ? COMMUNITY_GAME_FLAGS : []);
    $byVersion = [];
    $empty = 0;
    foreach ($rows as $r) {
        $said = false;
        foreach ($flags as $f) if ((int)$r[$f] > 0) { $said = true; break; }
        if (!$said) { $empty++; continue; }
        $byVersion[(int)$r['gv']][] = $r;
    }
    krsort($byVersion);

    $version = null;
    if (count($byVersion[$currentVersion] ?? []) >= COMMUNITY_MIN_VOTES) {
        $version = $currentVersion;
    } else {
        foreach ($byVersion as $v => $vr) {
            if ($v < $currentVersion && count($vr) >= COMMUNITY_MIN_VOTES) { $version = $v; break; }
        }
    }
    $out = ['total' => count($rows), 'empty' => $empty, 'counted' => count($rows) - $empty,
            'current_n' => count($byVersion[$currentVersion] ?? []), 'version' => $version, 'votes' => 0,
            'current' => $version === $currentVersion, 'flags' => [], 'badges' => []];
    if ($version === null) return $out;

    $use = $byVersion[$version];
    $n = count($use);
    $out['votes'] = $n;
    $pct = fn($c) => (int)round($c * 100 / $n);

    foreach ($flags as $f) {
        $count = [0 => 0, 1 => 0, 2 => 0, 3 => 0];
        foreach ($use as $r) {
            $l = (int)$r[$f];
            $count[($l >= 0 && $l <= 3) ? $l : 0]++;
        }
        // Most picked first; on equal counts the milder level first (0, then 3, 2, 1), so the
        // order is stable. A tie for first is always "disputed", whatever the order.
        $order = [0, 3, 2, 1];
        usort($order, fn($a, $b) => $count[$b] <=> $count[$a] ?: array_search($a, [0, 3, 2, 1]) <=> array_search($b, [0, 3, 2, 1]));
        [$first, $second] = $order;
        if ($count[$first] * 2 >= $n && $count[$first] > $count[$second]) {
            $out['flags'][$f] = ['state' => 'agreed', 'level' => $first, 'pct' => $pct($count[$first]), 'counts' => $count];
        } else {
            $out['flags'][$f] = ['state' => 'disputed', 'top' => [
                ['level' => $first, 'pct' => $pct($count[$first])],
                ['level' => $second, 'pct' => $pct($count[$second])],
            ], 'counts' => $count];
        }
    }
    foreach (COMMUNITY_BADGES as $b) {
        $yes = 0;
        foreach ($use as $r) $yes += !empty($r[$b]) ? 1 : 0;
        $out['badges'][$b] = ['given' => $yes * 2 > $n, 'pct' => $pct($yes)];
    }
    return $out;
}
