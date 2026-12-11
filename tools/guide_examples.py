#!/usr/bin/env python3
"""Write the "well-known works" level ladders into guide.html's category panels.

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
    """A level ladder: one column per level (Core, Recurring, Passing), each work under its level."""
    e = html.escape
    cols = []
    for lv in (1, 2, 3):
        mine = [w for w in works if w[2] == lv]
        items = [
            f'                        <div class="g-wk"><div class="g-wk-top"><img src="{e(poster)}" alt="" loading="lazy" decoding="async" '
            f'referrerpolicy="no-referrer"><div><strong><bdi>{e(title)}</bdi></strong><small>{V3.CAT_EX_TYPES[typ][0]}</small></div></div>'
            f'<p>{e(ar)}</p></div>'
            for title, typ, _lv, poster, ar, _en in mine]
        if not items:
            items = [f'                        <p class="g-wk-none">{V3.CAT_EX_NONE[0]}</p>']
        cols.append(f'                    <section class="lv{lv}{"" if mine else " none"}"><h5>{LEVELS[lv]}</h5>\n'
                    + '\n'.join(items) + '\n                    </section>')
    return (f'                {OPEN}\n'
            f'                <div class="g-works">\n'
            f'                    <h4>{V3.CAT_EX_HEAD[0].format(name=name)}</h4>\n'
            f'                    <p class="g-works-sub">{V3.CAT_EX_SUB[0]}</p>\n'
            f'                    <div class="g-ladder">\n' + '\n'.join(cols) + '\n'
            f'                    </div>\n'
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
