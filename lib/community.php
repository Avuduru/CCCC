<?php
// The community result for one work: what visitors' ratings agree on, per category.
// Each rating says whether its rater finished the work (classifications.finished, from the tool's
// "did you finish it?": yes / ongoing = caught up with a work still coming out / no). Older ratings
// have no answer and count as finished. Rules:
//  - a rating counts when it marks at least one category, or when a rater who finished it confirmed
//    the work is free of every category (clean_confirmed). An empty rating from someone who didn't
//    finish says nothing (they can't know the rest is clean), and empty ratings made without the
//    confirmation are mostly cards made without rating anything (seen live).
//  - every rater who finished gives one answer per category: not in it, passing, recurring or core.
//    Raters who didn't finish count only when they marked it (they can't know it isn't there).
//  - the level shown is the middle vote: line the answers up from "not in it" to core and take the
//    strongest level that at least half of them gave or went beyond (owner, 12-10: 2 core votes out of
//    5 had shown a full core). It is settled ("agreed") when more than half gave that very level;
//    otherwise it is shown as unsettled (state "disputed", mid = true: faded under the title).
//  - when the middle vote is "not in it": agreed when at least twice as many said not in it as saw it
//    (a scene is easy to miss and hard to invent); closer than that it is disputed (mid = false) —
//    listed with the split in the breakdown, not shown under the title.
//  - when only raters who didn't finish marked it, the level is flagged "partial" (dashed).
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
 *                 | ['state' => 'disputed', 'mid' => bool, 'top' => [['level' => L, 'pct' => P], [...]], 'counts' => […], 'of' => n, 'partial' => bool]
 *             mid = true: in it, the raters spread over levels; 'level' = the middle vote (= top[0]).
 *             mid = false: in it or not; top[0] is "not in it" (0).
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

    // Levels from weakest to strongest: none, passing, recurring, core (the stored values 0, 3, 2, 1)
    $byStrength = [0, 3, 2, 1];
    $strength = array_flip($byStrength);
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

        // The middle vote: the strongest level that at least half of the raters gave (or stronger)
        $mid = 0;
        for ($s = 3, $reached = 0; $yes && $s >= 1; $s--) {
            $reached += $counts[$byStrength[$s]];
            if ($reached * 2 >= $of) { $mid = $byStrength[$s]; break; }
        }
        // The other answer most raters gave (on equal counts, the one nearest the middle, then the milder)
        $runnerUp = function ($not) use ($counts, $strength, $mid) {
            $c = $counts;
            unset($c[$not]);
            uksort($c, fn($a, $b) => $c[$b] <=> $c[$a]
                ?: abs($strength[$a] - $strength[$mid]) <=> abs($strength[$b] - $strength[$mid]) ?: $strength[$a] <=> $strength[$b]);
            return array_key_first($c);
        };

        if ($mid === 0) {
            if ($prelim) continue;
            if ($no >= 2 * $yes) {   // not in it (also: nobody marked it)
                $out['flags'][$f] = ['state' => 'agreed', 'level' => 0, 'pct' => $pct($no), 'partial' => false] + $res;
            } else {                 // most say it isn't, but too many saw it: disputed (not shown under the title)
                $other = $runnerUp(0);
                $out['flags'][$f] = ['state' => 'disputed', 'mid' => false,
                    'top' => [['level' => 0, 'pct' => $pct($no)], ['level' => $other, 'pct' => $pct($counts[$other])]]] + $res;
            }
        } elseif ($counts[$mid] * 2 > $of) {   // most raters gave this very level
            $out['flags'][$f] = ['state' => 'agreed', 'level' => $mid, 'pct' => $pct($counts[$mid])] + $res;
        } else {                               // in it, but the raters are spread: the middle vote, unsettled
            $other = $runnerUp($mid);
            $out['flags'][$f] = ['state' => 'disputed', 'mid' => true, 'level' => $mid,
                'top' => [['level' => $mid, 'pct' => $pct($counts[$mid])], ['level' => $other, 'pct' => $pct($counts[$other])]]] + $res;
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
