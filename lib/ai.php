<?php
// «تقدير آلي»: a work's starter rating, written by an AI from published sources and checked by a
// second AI (table ai_ratings, migration 007; imported with tools/ai_ratings/import.php). It is
// shown only until visitors have a result of their own, and it never counts as a visitor's rating.
// aiResult() returns it in the same shape as communityResult() (lib/community.php), so the page,
// the library cards and "my filter" read it the same way; 'ai' => true tells them apart.

require_once __DIR__ . '/community.php';

/** The AI rating of one work, or null (none, or the table isn't there yet: migration 007). */
function aiResult(PDO $pdo, $workId, $isGame)
{
    $rows = aiRows($pdo, [(int)$workId]);
    return isset($rows[(int)$workId]) ? aiShape($rows[(int)$workId], $isGame) : null;
}

/** Raw ai_ratings rows by work id. */
function aiRows(PDO $pdo, ?array $ids = null)
{
    try {
        if ($ids === null) {
            $s = $pdo->query('SELECT * FROM ai_ratings');
        } else {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if (!$ids) return [];
            $s = $pdo->prepare('SELECT * FROM ai_ratings WHERE work_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            $s->execute($ids);
        }
    } catch (PDOException $e) {
        return [];   // migration 007 not applied yet: no AI ratings
    }
    $out = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['work_id']] = $r;
    return $out;
}

/** One ai_ratings row → the communityResult() shape (every category agreed, one "vote"). */
function aiShape(array $row, $isGame)
{
    $flags = $isGame ? array_merge(COMMUNITY_FLAGS, COMMUNITY_GAME_FLAGS) : COMMUNITY_FLAGS;
    $notes = json_decode((string)($row['notes'] ?? ''), true);
    $out = ['ai' => true, 'total' => 0, 'empty' => 0, 'counted' => 0, 'current_n' => 0,
            'version' => (int)$row['guide_version'], 'prelim' => false, 'votes' => 0,
            'current' => (int)$row['guide_version'] === GUIDE_VERSION, 'ids' => $flags,
            'flags' => [], 'badges' => [], 'notes' => is_array($notes) ? $notes : [], 'rated_at' => $row['rated_at']];
    foreach ($flags as $f) {
        $l = (int)$row[$f];
        if ($l < 0 || $l > 3) $l = 0;
        $out['flags'][$f] = ['state' => 'agreed', 'level' => $l, 'partial' => false,
                             'counts' => [0 => 0, 1 => 0, 2 => 0, 3 => 0], 'of' => 0];
    }
    foreach (COMMUNITY_BADGES as $b) {
        $out['badges'][$b] = ['given' => !empty($row["badge_$b"]), 'k' => 0, 'of' => 0];
    }
    return $out;
}

/** The AI's one-line reason for a category, in the page's language (falls back to the other one). */
function aiNote(array $ai, $f, $en)
{
    $n = $ai['notes'][$f] ?? null;
    if (!is_array($n)) return '';
    $want = $en ? 'en' : 'ar';
    $other = $en ? 'ar' : 'en';
    return trim((string)($n[$want] ?? '')) ?: trim((string)($n[$other] ?? ''));
}
