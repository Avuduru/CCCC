<?php
// Short links for sharing: muhafid.com/<code> → the work's page (301), e.g. muhafid.com/7kq.
//
// Every work page (each work in Arabic and in English) gets a number n = (id − 1)·2 + (English ? 1 : 0).
// The first 12,960 numbers get 3-character codes, the next 466,560 get 4, then 16,796,160 get 5
// (work ids up to 8,637,840). Within each length the number is scrambled, (A·n + B) mod M, so
// neighbouring works don't get neighbouring codes, and written as one digit + base-36 letters/digits.
// Nothing is stored: every code is worked out from the id and back.
//
// A code always starts with a digit, so it can't clash with a page name (/faq, /guide, /library…).
// Codes are lowercase; a code typed in capitals still works (index.php lowercases it).
//
// NEVER change SHORT_TIERS once live: every link anyone has shared depends on these numbers.
// (To go past 8.6 million works, add a 6-character tier at the end; don't touch the others.)

/** [length, M = 10·36^(length−1), A (no factor 2, 3 or 5), A⁻¹ mod M, B] */
const SHORT_TIERS = [
    [3, 12960, 6791, 1271, 9708],
    [4, 466560, 204871, 401911, 308366],
    [5, 16796160, 11117497, 4200073, 5381771],
];
const SHORT_RE = '#^[0-9][0-9a-z]{2,4}$#';

/** The short code of a work's page, or null if the id is out of range. */
function shortCode($workId, $en = false)
{
    $workId = (int)$workId;
    if ($workId < 1) return null;
    $n = ($workId - 1) * 2 + ($en ? 1 : 0);
    foreach (SHORT_TIERS as [$len, $m, $a, , $b]) {
        if ($n < $m) {
            $q = ($a * $n + $b) % $m;
            $div = intdiv($m, 10);   // 36^(len−1): the digit, then len−1 base-36 characters
            return intdiv($q, $div) . str_pad(base_convert((string)($q % $div), 10, 36), $len - 1, '0', STR_PAD_LEFT);
        }
        $n -= $m;
    }
    return null;
}

/** [work id, English?] from a code, or null when it isn't one. */
function shortDecode($code)
{
    if (!is_string($code) || !preg_match(SHORT_RE, $code)) return null;
    $offset = 0;
    foreach (SHORT_TIERS as [$len, $m, , $inv, $b]) {
        if (strlen($code) === $len) {
            $q = (int)$code[0] * intdiv($m, 10) + (int)base_convert(substr($code, 1), 36, 10);
            $n = $offset + (($q - $b) % $m + $m) % $m * $inv % $m;
            return [intdiv($n, 2) + 1, $n % 2 === 1];
        }
        $offset += $m;
    }
    return null;
}
