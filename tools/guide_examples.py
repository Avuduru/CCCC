#!/usr/bin/env python3
"""Write the "well-known works" poster rows into guide.html's category panels.

    python tools/guide_examples.py        # then: python tools/i18n/build_en.py

The works, levels, lines and poster addresses live in tools/i18n/guide_v3_text.py (CAT_EX). Each panel gets one
block, between <!-- ex: --> and <!-- /ex -->, right after its rules (before the category test). Running it again
replaces the blocks. tools/guide_check.py skips them: they illustrate the rules, they aren't rules.
"""
import html
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / 'tools' / 'i18n'))
import guide_v3_text as V3  # noqa: E402

LEVELS = dict(enumerate([a for a, _e in V3.LEVEL_NAMES], 1))
OPEN = '<!-- ex: well-known works (tools/guide_examples.py writes it; tools/guide_check.py skips it) -->'
QUIZ = '                <!-- cq: category test, not guide rules (tools/guide_check.py skips it) -->\n                <div class="g-cq-box"'


def block(name, works):
    e = html.escape
    items = []
    for title, typ, lv, poster, ar, _en in works:
        items.append(
            f'                    <li><img src="{e(poster)}" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer">'
            f'<div><span class="lv lv{lv}">{LEVELS[lv]}</span><strong><bdi>{e(title)}</bdi></strong>'
            f'<small>{V3.CAT_EX_TYPES[typ][0]}</small><p>{e(ar)}</p></div></li>')
    return (f'                {OPEN}\n'
            f'                <div class="g-works">\n'
            f'                    <h4>{V3.CAT_EX_HEAD[0].format(name=name)} <small>{V3.CAT_EX_SUB[0]}</small></h4>\n'
            f'                    <ul>\n' + '\n'.join(items) + '\n'
            f'                    </ul>\n'
            f'                </div>\n'
            f'                <!-- /ex -->\n')


def main():
    path = ROOT / 'guide.html'
    src = path.read_text(encoding='utf-8')
    src = re.sub(r'                <!-- ex:.*?<!-- /ex -->\n', '', src, flags=re.S)   # the old blocks
    for key, works in V3.CAT_EX.items():
        m = re.search(rf'<article class="g-detail[^"]*" id="flag-{key}"', src)
        if not m:
            sys.exit(f'no panel for {key}')
        end = src.index('</article>', m.end())
        name = re.search(r'<h3>(.*?)</h3>', src[m.end():end]).group(1)
        at = src.find(QUIZ, m.end(), end)
        if at < 0:
            sys.exit(f'no category test in the {key} panel to put the works before')
        src = src[:at] + block(name, works) + src[at:]
    path.write_text(src, encoding='utf-8')
    print(f'{sum(len(w) for w in V3.CAT_EX.values())} works in {len(V3.CAT_EX)} panels')


if __name__ == '__main__':
    main()
