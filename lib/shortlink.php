<?php
// Short links for sharing: muhafid.com/<code> → the work's page (301), e.g. muhafid.com/38fvb.
//
// The code is the work id and the page's language, scrambled so neighbouring works don't get
// neighbouring codes: n = id·2 + (English ? 1 : 0), then (A·n + B) mod M, written as one digit
// and four base-36 letters/digits. Nothing is stored: every code is worked out from the id and
// back. Always 5 characters starting with a digit, so it can't clash with a page name (/guide,
// /about, /library…). M = 10·36⁴ = 16,796,160 codes: work ids up to 8,398,079.

const SHORT_M = 16796160;      // 10 · 36^4 = 2^9 · 3^8 · 5
const SHORT_A = 11117497;      // shares no factor with M (not even, not ÷3, not ÷5)
const SHORT_A_INV = 4200073;   // A · A_INV ≡ 1 (mod M)
const SHORT_B = 5381771;
const SHORT_RE = '#^[0-9][0-9a-z]{4}$#';

/** The short code of a work's page, or null if the id is out of range. */
function shortCode($workId, $en = false)
{
    $workId = (int)$workId;
    $n = $workId * 2 + ($en ? 1 : 0);
    if ($workId < 1 || $n >= SHORT_M) return null;
    $q = (SHORT_A * $n + SHORT_B) % SHORT_M;
    $tail = str_pad(base_convert((string)($q % 1679616), 10, 36), 4, '0', STR_PAD_LEFT);   // 36^4
    return intdiv($q, 1679616) . $tail;
}

/** [work id, English?] from a code, or null when it isn't one. */
function shortDecode($code)
{
    if (!is_string($code) || !preg_match(SHORT_RE, $code)) return null;
    $q = (int)$code[0] * 1679616 + (int)base_convert(substr($code, 1), 36, 10);
    $n = ((($q - SHORT_B) % SHORT_M + SHORT_M) % SHORT_M) * SHORT_A_INV % SHORT_M;
    $id = intdiv($n, 2);
    return $id >= 1 ? [$id, $n % 2 === 1] : null;
}
