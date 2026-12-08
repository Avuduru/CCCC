<?php
// The community result for one work: what visitors' ratings agree on, per category.
// Each rating says whether its rater finished the work (classifications.finished, from the tool's
// "did you finish it?": yes / ongoing = caught up with a work still coming out / no). Older ratings
// have no answer and count as finished. Rules:
//  - a rating counts when it marks at least one category, or when a rater who finished it confirmed
//    the work is free of every category (clean_confirmed). An empty rating from someone who didn't
//    finish says nothing (they can't know the rest is clean), and empty ratings made without the
//    confirmation are mostly cards made without rating anything (seen live).
//  - "is it in it?": everyone who marked the category says yes, even after one episode (they saw it);
//    only raters who finished can say "not in it". "Not in it" needs at least twice as many as yes
//    (a scene is easy to miss and hard to invent); closer than that is disputed.
//  - "how much?": the raters who finished and marked it decide (the level most of them picked: at
//    least half and more than the runner-up, else disputed). If more raters who didn't finish picked
//    another level than there are finishers who marked it, the two are shown as disputed. When only
//    raters who didn't finish marked it, their level is shown, flagged "partial" (a dashed outline).
//  - a full result needs COMMUNITY_MIN_VOTES raters who finished. With fewer, but that many counted
//    ratings, a preliminary result shows only what at least two raters saw: no "not in it", no badges.
//  - badges (no music...) come from finishers only, given when more than half of them gave them;
//  - only ratings made under one guide version are counted together: the current one once it has a
//    full result, else the newest older version that has one, else the current one's preliminary
//    result (the page says which).
//  - a rating made before a new season came out still counts in full. Instead the page says so when
//    most ratings predate new content (lib/workpage.php wpSince), and the tool offers «أكملته» only for
//    works that aren't still coming out (owner, 12-08). A stricter rule (those ratings' "not in it" and
//    badges stop counting) was designed and tested but not built: handoff.md "NEW-SEASON RULE".
// The raw answers are stored, so these rules can change without losing anything.
// Counts only: no names, no single ratings leave this file.

const COMMUNITY_MIN_VOTES = 5;
const COMMUNITY_FLAGS = ['kufr', 'sex', 'nudity', 'vices', 'magic', 'lgbt', 'gore'];
const COMMUNITY_GAME_FLAGS = ['addiction', 'lootbox', 'p2w'];
const COMMUNITY_BADGES = ['nomusic', 'noprofanity', 'noaffairs'];

/** The columns summarizeVotes reads, for a query on classifications (aliased $a, e.g. "c.").
 *  $old: without the columns of migration 006 (every rating then counts as finished). */
function communityColumns($a = '', $old = false)
{
    return implode(', ', array_merge(
        array_map(fn($c) => "$a$c", array_merge(COMMUNITY_FLAGS, COMMUNITY_GAME_FLAGS)),
        array_map(fn($b) => "{$a}badge_$b AS $b", COMMUNITY_BADGES),
        ["COALESCE({$a}guide_version, 1) AS gv"],
        $old ? ['NULL AS finished', '0 AS clean_confirmed'] : ["{$a}finished", "{$a}clean_confirmed"]));
}

/**
 * Run a query built around communityColumns ($sql gets the column list). If migration 006 hasn't run
 * (it failed, or another request is running it right after a deploy), the pages still show, as before.
 */
function communityQuery(PDO $pdo, callable $sql, array $args = [])
{
    try {
        $s = $pdo->prepare($sql(communityColumns('c.')));
        $s->execute($args);
    } catch (PDOException $e) {
        error_log('CCCC community query without migration 006: ' . $e->getMessage());
        $s = $pdo->prepare($sql(communityColumns('c.', true)));
        $s->execute($args);
    }
    return $s;
}

/** Load a work's ratings and summarize them (see summarizeVotes). */
function communityResult(PDO $pdo, $workId, $isGame, $currentVersion)
{
    $s = communityQuery($pdo, fn($cols) => "SELECT $cols FROM classifications c WHERE c.work_id = ?", [$workId]);
    return summarizeVotes($s->fetchAll(PDO::FETCH_ASSOC), $isGame, $currentVersion);
}

/** The level most of $levels picked (at least half, and more than the runner-up): [level, null],
 *  or [null, [a, b]] when none did (its top two; the milder first on equal counts). */
function communityPick(array $levels)
{
    $c = array_count_values($levels);
    $order = array_keys($c);
    $mild = [3 => 0, 2 => 1, 1 => 2];
    usort($order, fn($a, $b) => $c[$b] <=> $c[$a] ?: $mild[$a] <=> $mild[$b]);
    if (count($order) === 1 || ($c[$order[0]] * 2 >= count($levels) && $c[$order[0]] > $c[$order[1]])) return [$order[0], null];
    return [null, [$order[0], $order[1]]];
}

/**
 * $rows: one array per rating (gv, finished, clean_confirmed, each flag 0–3, each badge 0/1). Returns
 *   total     all ratings of the work
 *   empty     of those, how many aren't counted (see the rules above)
 *   counted   total - empty
 *   current_n raters who finished it, under the current guide (the "needs more ratings: n of 3" line)
 *   version   the guide version counted (null: no result yet)
 *   prelim    true for a preliminary result (fewer than COMMUNITY_MIN_VOTES finished)
 *   votes     ratings counted (of that version)
 *   current   true when that version is the current guide
 *   ids       the categories that apply to the work
 *   flags     id => ['state' => 'agreed', 'level' => L, 'pct' => P, 'counts' => […], 'of' => n, 'partial' => bool]
 *                 | ['state' => 'disputed', 'top' => [['level' => L, 'pct' => P], [...]], 'counts' => […], 'of' => n, 'partial' => bool]
 *             counts = how many picked each level (0 = finishers who said not in it); of = their sum.
 *             A preliminary result only has the categories at least two raters saw.
 *   badges    id => ['given' => bool, 'pct' => P, 'k' => finishers who gave it, 'of' => finishers] (empty for a preliminary result)
 */
function summarizeVotes(array $rows, $isGame, $currentVersion)
{
    $flags = array_merge(COMMUNITY_FLAGS, $isGame ? COMMUNITY_GAME_FLAGS : []);
    $full = fn($r) => ($r['finished'] ?? null) !== 'no';
    $byVersion = [];
    $empty = 0;
    foreach ($rows as $r) {
        $said = false;
        foreach ($flags as $f) if ((int)$r[$f] > 0) { $said = true; break; }
        if (!$said && !($full($r) && !empty($r['clean_confirmed']))) { $empty++; continue; }
        $byVersion[(int)$r['gv']][] = $r;
    }
    krsort($byVersion);
    $finishers = fn($v) => count(array_filter($byVersion[$v] ?? [], $full));

    // The current guide once it has a full result; else the newest older one that has one; else the
    // current guide's preliminary result
    $version = null;
    $prelim = false;
    foreach ($byVersion as $v => $vr) {
        if ($v <= $currentVersion && $finishers($v) >= COMMUNITY_MIN_VOTES) { $version = $v; break; }
    }
    if ($version === null && count($byVersion[$currentVersion] ?? []) >= COMMUNITY_MIN_VOTES) {
        $version = $currentVersion;
        $prelim = true;
    }
    $out = ['total' => count($rows), 'empty' => $empty, 'counted' => count($rows) - $empty,
            'current_n' => $finishers($currentVersion), 'version' => $version, 'prelim' => $prelim, 'votes' => 0,
            'current' => $version === $currentVersion, 'ids' => $flags, 'flags' => [], 'badges' => []];
    if ($version === null) return $out;

    $use = $byVersion[$version];
    $out['votes'] = count($use);
    $fin = array_values(array_filter($use, $full));

    foreach ($flags as $f) {
        $fm = $dm = [];   // the levels marked by raters who finished / didn't
        foreach ($use as $r) {
            $l = (int)$r[$f];
            if ($l >= 1 && $l <= 3) { if ($full($r)) $fm[] = $l; else $dm[] = $l; }
        }
        $yes = count($fm) + count($dm);
        $no = count($fin) - count($fm);
        $of = $yes + $no;
        if ($prelim && $yes < 2) continue;
        $counts = [0 => $no, 1 => 0, 2 => 0, 3 => 0];
        foreach (array_merge($fm, $dm) as $l) $counts[$l]++;
        $pct = fn($c) => $of ? (int)round($c * 100 / $of) : 0;
        $res = ['counts' => $counts, 'of' => $of, 'partial' => !$fm && $dm];

        if ($no >= 2 * $yes) {   // not in it (also: nobody marked it)
            if ($prelim) continue;
            $out['flags'][$f] = ['state' => 'agreed', 'level' => 0, 'pct' => $pct($no), 'partial' => false] + $res;
            continue;
        }
        // How much: the finishers who marked it, unless more who didn't finish picked something else
        [$level, $tie] = communityPick($fm ?: $dm);
        if ($level !== null && $fm) {
            $other = array_values(array_filter($dm, fn($l) => $l !== $level));
            if (count($other) > count($fm)) {
                $oc = array_count_values($other);
                uksort($oc, fn($a, $b) => $oc[$b] <=> $oc[$a] ?: abs($a - $level) <=> abs($b - $level) ?: $b <=> $a);
                $tie = [$level, array_key_first($oc)];
                $level = null;
            }
        }
        if ($no >= $yes) {   // in it or not: disputed (shown with the level it would have)
            if ($prelim) continue;
            $top = [['level' => $level ?? $tie[0], 'pct' => $pct($yes)], ['level' => 0, 'pct' => $pct($no)]];
            if ($no > $yes) $top = array_reverse($top);
            $out['flags'][$f] = ['state' => 'disputed', 'top' => $top] + $res;
        } elseif ($level !== null) {
            $out['flags'][$f] = ['state' => 'agreed', 'level' => $level, 'pct' => $pct($counts[$level])] + $res;
        } else {
            $out['flags'][$f] = ['state' => 'disputed', 'top' => [
                ['level' => $tie[0], 'pct' => $pct($counts[$tie[0]])], ['level' => $tie[1], 'pct' => $pct($counts[$tie[1]])]]] + $res;
        }
    }
    if (!$prelim) {
        $n = count($fin);
        foreach (COMMUNITY_BADGES as $b) {
            $given = 0;
            foreach ($fin as $r) $given += !empty($r[$b]) ? 1 : 0;
            $out['badges'][$b] = ['given' => $given * 2 > $n, 'pct' => (int)round($given * 100 / $n), 'k' => $given, 'of' => $n];
        }
    }
    return $out;
}
