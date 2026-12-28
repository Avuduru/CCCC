"""Build the English pages (lang/en/*.html, served at /en) from the Arabic ones.

    python tools/i18n/build_en.py          # writes lang/en/index.html, about.html, guide.html
    python tools/i18n/build_en.py --check  # exits 1 if the English pages are out of date

The Arabic pages are the source. Each English page is the Arabic page with:
  - <html lang="en" dir="ltr">, ltr.css and the English fonts added,
  - local paths made absolute (/style.v3.css, /assets/...), because /en/about is one level down,
  - links pointing at the English pages (/en, /en/about, /en/guide),
  - every Arabic text replaced by its English wording (Docs/i18n/strings.final.json, en_final).

Every replacement must match exactly as many times as stated, and no Arabic may be left
over except where listed (ALLOWED_ARABIC). So after an edit to an Arabic page this script
stops with the text it could not find, instead of quietly publishing a half-translated page.
"""
import re
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import seo  # noqa: E402  (titles, descriptions, canonical/hreflang, Open Graph, JSON-LD)
import guide_v3_text as V3  # noqa: E402  (GUIDE.v3 how-to, level rules, per-category details, badges)

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / 'lang' / 'en'
ARABIC = re.compile(r'[؀-ۿ]')

# Arabic that belongs on the English pages: the Arabic name in the header, the link back
# to the Arabic site, and icon file names (the guide's plain icons have no text).
ALLOWED_ARABIC = [
    'التصنيف المحافظ للمحتوى الإبداعي',
    'العربية',
    'محافظ',   # the site's Arabic name, listed as an alternate name in the JSON-LD
]
ALLOWED_ARABIC_ATTR = re.compile(r'(src|href)="/assets/icons/[^"]*"')

# Shared by all three pages ----------------------------------------------------------
NAME_AR = 'التصنيف المحافظ للمحتوى الإبداعي'
NAME_EN = 'Conservative Classification of Creative Content'
FONTS_EN = ('<link href="https://fonts.googleapis.com/css2?family=Silkscreen:wght@400;700'
            '&family=JetBrains+Mono:wght@400;500;700&family=IBM+Plex+Sans:wght@400;500;600&display=fallback" rel="stylesheet">')

HEADER_BRAND = [
    # The small line becomes the Arabic name, the large line the English one
    (f'<div class="brand-ar">{NAME_AR}</div>', f'<div class="brand-ar">{NAME_EN}</div>'),
    ('<div class="brand-en">CONSERVATIVE CLASSIFICATION OF CREATIVE CONTENT</div>',
     f'<div class="brand-en" lang="ar" dir="rtl">{NAME_AR}</div>'),
]

GUIDE_TEXT = {
    'l1.stories': ('العمل مبني عليه: لو تخطيت كل جزء يظهر فيه، لن يبقى من العمل ما تتابعه، مثل ملابس البطلة الكاشفة، أو عالم تحكمه آلهة، أو قصة تدور حول القتل الدموي.',
                   "The work is built on it: skip every part with it and there's nothing left to follow, such as the heroine's revealing outfit, a world ruled by gods, or a story built around bloody killing."),
    'l1.games': ('لا تستطيع إنهاء اللعبة دونه: يتكرر في المهمات الرئيسية، أو هو جزء من أسلوب اللعب الأساسي، أو من مظهر الشخصية التي تلعب بها، أو تقابله في كل مكان في العالم المفتوح.',
                 "You can't finish the game without it: in the main missions again and again, in the core gameplay, in the look of the character you play, or everywhere in the open world."),
    'l1.mech': ('اللعبة مبنية عليها: الشخصيات أو التقدم أو القوة أو المظاهر تأتي منها في الأساس، أو لا تتقدم دونها إلا بمشقة كبيرة.',
                'The game is built on it: characters, progress, power or cosmetics come mainly from it, or you can only progress without it with great trouble.'),
    'l2.stories': ('يعود مرة بعد مرة في أنحاء العمل، ولو في أغلب حلقاته أو فصوله، أو يشغل مقاطع طويلة، لكنك تستطيع متابعة العمل وأنت تتخطاه.',
                   "It keeps coming back across the work, even in most episodes or chapters, or takes up long stretches, but you can follow the work while skipping it."),
    'l2.games': ('تستطيع إنهاء اللعبة وأنت تتجنبه، لكن تجنبه يجعلها أصعب أو يغيّر التجربة، أو تقابله كثيرا في المهمات الجانبية والعالم المفتوح.',
                 'You can finish the game while avoiding it, but avoiding it makes the game harder or changes the experience; or you keep running into it in side content and the open world.'),
    'l2.mech': ('موجودة، واللعبة تدفعك إليها باستمرار، لكنك تستطيع التقدم دونها بلا مشقة كبيرة.',
                'Present, and the game keeps pushing it, but you can progress without it without much trouble.'),
    'l3.stories': ('يظهر قليلا هنا وهناك، أو في مشهد واحد مهما كانت أهميته في القصة، وتتخطاه وتتابع العمل.',
                   'It shows up a little here and there, or in one scene even if the story turns on it, and you can skip it and keep following the work.'),
    'l3.games': ('في محتوى اختياري تستطيع تركه بسهولة، أو في مشاهد قليلة تتخطاها، أو في مهمة واحدة ولو كانت إجبارية.',
                 "In optional content that's easy to leave, or in a few scenes you can skip, or in one mission even if it's required."),
    'l3.mech': ('موجودة، لكنها على الهامش وتستطيع تجاهلها بسهولة.',
                'Present but marginal and easy to ignore.'),
    'kufr': ('محتوى يسخر من الله أو الأنبياء أو الأديان، أو يدعو إلى الكفر أو الإلحاد أو إلى عقائد تخالف الإسلام، أو يقدّم آلهة أو عقائد تخالف الإسلام على أنها حقيقة في عالم العمل، أو (في الألعاب) يجعل اللاعب يعبد غير الله، كالصلاة أو السجود أو تقديم القرابين.',
             "Content that mocks God, the prophets or religion; advocates disbelief, atheism or beliefs that conflict with Islam; presents gods or beliefs that conflict with Islam as real in the work's world; or (in games) has the player worship anything other than God, such as praying, bowing or making offerings."),
    'magic': ('كل ما يُنسب إلى السحر أو يحدث به: التعاويذ والطقوس والرموز والطلاسم واستحضار الأرواح والعقود واللعنات، وادعاء علم الغيب كالتنجيم وقراءة الطالع.',
              'Anything credited to or gained through sorcery: spells, rituals, symbols, talismans, summoning spirits, pacts and curses; and claiming knowledge of the unseen, such as astrology and fortune-telling.'),
    'sex': ('العلاقة الجنسية وأشكالها الأخرى، سواء ظهرت صراحة أو أُشير إليها بوضوح، مثل مشهد ينقطع قبل العلاقة أو بعدها مباشرة. ولا يشمل التقبيل ولا اللمس ولا النكات الجنسية، فهذه في «مفاسد».',
            'Intercourse and its other forms, shown or clearly implied, such as a scene that cuts away just before or after. Kissing, touching and sexual jokes are not included (they count under Vices).'),
    'nudity': ('كشف ما يُستر من الجسد، من الملابس الكاشفة كملابس السباحة والملابس الداخلية وإظهار الصدر، والملابس الضيقة التي تُظهر شكل الجسد، إلى التعري الجزئي أو الكامل. وللرجال: كشف ما بين السرة والركبة.',
               "Showing parts of the body that are normally covered: from revealing clothes such as swimwear, underwear or visible cleavage, and skin-tight clothes that show the body's shape, to partial or full nudity. For men: anything between the navel and the knee."),
    'lgbt': ('عرض أو تمجيد الشذوذ، بما يشمل العلاقات المثلية والتحول الجنسي والموضوعات المرتبطة بهما.',
             'Depictions or positive portrayals of LGBTQ+ themes, including same-sex relationships and transgender identities.'),
    'gore': ('العنف الدموي والأشلاء والتعذيب والانتحار والاغتصاب، على البشر أو غيرهم من الكائنات الحية، والقسوة التي يمارسها اللاعب بنفسه.',
             'Graphic violence, gore, torture, suicide and rape, on humans or any other living creature, and cruelty the player carries out themselves.'),
    'vices': ('تناول الخمر أو المخدرات، أو المراهنة على الشاشة، أو الترويج لها، إضافة إلى الإغراء: التقبيل واللمس الحميم، والتحرش، والكلام أو الحركات المغرية، والنكات الجنسية، واللقطات التي تركّز على مفاتن الجسد. ولا يشمل التدخين، لأنه موجود في أغلب الأعمال.',
              'Drinking, drug use, or betting on screen, or promoting them, plus seduction: kissing and intimate touching, harassment, seductive talk or gestures, sexual jokes, and shots that dwell on the body. Smoking is not included, as it appears in most works.'),
    'addiction': ('(خاص بالألعاب) آليات تدفعك إلى العودة في مواعيد، أو تعاقبك على الغياب، أو تضغط عليك اجتماعيا لتحضر.',
                  '(Games only) Mechanics that push you to come back on a schedule, punish you for being away, or pressure you socially to show up.'),
    'p2w': ('(خاص بالألعاب) آليات تدفعك إلى إنفاق مال حقيقي داخل اللعبة: لشراء القوة أو التقدم أو المظهر.',
            '(Games only) Mechanics that push you to spend real money inside the game: on power, progress or looks.'),
    'lootbox': ('(خاص بالألعاب) دفع مال حقيقي، أو عملة تُشترى به، مقابل محتويات عشوائية: صناديق الحظ والسحوبات.',
                '(Games only) Paying real money, or a currency bought with it, for random items: loot boxes and gacha pulls.'),
    'exceptions': ('نفترض أن في كل عمل موسيقى وألفاظا نابية وعلاقات حب خارج الزواج، إلا إذا حمل الشارة التي تنفي ذلك. لذلك لا تضف الشارة إلا إذا كان العمل خاليا تماما مما تشير إليه.',
                   'We assume every work has music, profanity and romance outside marriage, unless it carries the badge that rules it out. So only give a badge if the work is completely free of what it names.'),
    'intro': ('التصنيف المحافظ للمحتوى الإبداعي (CCCC) أداة تتيح تصنيف الأعمال الإبداعية بحسب ما تحتويه، لا بحسب رقم عمري.',
              'CCCC is a tool for rating creative works by what they contain, not by age.'),
}
FLAG_NAMES = [  # (Arabic name, English name, Arabic icon file, description key)
    ('كفريات', 'Blasphemy', 'كفريات', 'kufr'),
    ('سحر', 'Magic', 'سحر', 'magic'),
    ('جنس', 'Sexual content', 'جنس', 'sex'),
    ('تعري', 'Nudity', 'تعري', 'nudity'),
    ('شذوذ', 'LGBTQ+ themes', 'شذوذ', 'lgbt'),
    ('صادم', 'Disturbing', 'صادم', 'gore'),
    ('مفاسد', 'Vices', 'مفاسد', 'vices'),
    ('إدمانيات', 'Addictive design', 'إدمانيّات', 'addiction'),
    ('تبذير', 'Squandering', 'تبذير', 'p2w'),
    ('قمار', 'Gambling', 'قمار', 'lootbox'),
]
EXCEPTION_ICONS = [
    ('<img src="assets/icons/موسيقى0.png" alt="لا يحتوي على موسيقى">', '<img src="/assets/icons/en/nomusic.png" alt="No music">'),
    ('<img src="assets/icons/ألفاظ نابية0.png" alt="لا يحتوي على ألفاظ نابية">', '<img src="/assets/icons/en/noprofanity.png" alt="No profanity">'),
    ('<img src="assets/icons/علاقات حب0.png" alt="لا يحتوي على علاقات عاطفية خارج الزواج">', '<img src="/assets/icons/en/noaffairs.png" alt="No romantic relationships outside marriage">'),
]
LEVELS = [('الدرجة الأولى', 'Level 1'), ('الدرجة الثانية', 'Level 2'), ('الدرجة الثالثة', 'Level 3')]
LEVEL_KEYS = [f'l{n}.{k}' for n in (1, 2, 3) for k in ('stories', 'games', 'mech')]


def v3_rules(details):
    """GUIDE.v3 lines (tools/i18n/guide_v3_text.py). n=None: at least once (the modal and the page
    share most of them). Longest first, so a line that sits inside a longer one is never cut out of it."""
    pairs = list(V3.HOW) + list(V3.LEVEL_RULES) + [(ar, en) for _n, _e, ar, en in V3.BADGES]
    if details:
        pairs = V3.pairs()
    r = [(f'<b>{n}</b>', f'<b>{e}</b>', 1) for n, e, _a, _b in V3.BADGES]
    r += [('<span class="more-label">حالات خاصة</span>', '<span class="more-label">Special cases</span>', 1)]
    if details:
        r += [('<span class="more-label">يُحتسب</span>', '<span class="more-label">Counts</span>', 10),
              ('<span class="more-label">لا يُحتسب</span>', '<span class="more-label">Doesn\'t count</span>', 10),
              ('<span class="more-label">أمثلة الدرجات</span>', '<span class="more-label">Level examples</span>', 10)]
        r += [(f'<b class="lv lv{i}">{a}</b>', f'<b class="lv lv{i}">{e}</b>', 10) for i, (a, e) in enumerate(V3.LEVEL_NAMES, 1)]
    r += [(a, b, None) for a, b in sorted(set(pairs), key=lambda x: -len(x[0]))]
    return r


def common_head():
    """lang/dir and ltr.css last in <head> (the SEO block is swapped in build())."""
    return [
        ('<html lang="ar" dir="rtl">', '<html lang="en" dir="ltr">', 1),
        ('</head>', '    <link rel="stylesheet" href="/ltr.css">\n</head>', 1),
    ]


# Page: the tool (index.html) ---------------------------------------------------------
def index_rules():
    r = [
        ('<link\n        href="https://fonts.googleapis.com/css2?family=Silkscreen:wght@400;700&family=JetBrains+Mono:wght@400;500;700&family=IBM+Plex+Sans+Arabic:wght@400;500;600&display=fallback"\n        rel="stylesheet">', FONTS_EN, 1),
        (f'<h1 class="brand-ar">{NAME_AR}</h1>', f'<h1 class="brand-ar">{NAME_EN}</h1>', 1),   # the tool page's main heading
        HEADER_BRAND[1] + (1,),
        ('<a class="status-about" href="/en" lang="en" hreflang="en">English</a>', '<a class="status-about" href="/" lang="ar" hreflang="ar">العربية</a>', 1),
        ('<a class="status-about" href="about">عن المشروع</a>', '<a class="status-about" href="/en/about">About</a>', 1),
        ('<a class="status-about" href="library" data-platform hidden>المكتبة</a>', '<a class="status-about" href="/en/library" data-platform hidden>Library</a>', 1),
        ('<span class="status-text">الإصدار 1.0</span>', '<span class="status-text">Version 1.0</span>', 1),
        ('<!-- Phones: the guide comes first (phone.css); desktop keeps the تنبيه box below -->', '<!-- Phones: the guide comes first (phone.css); desktop keeps the Note box below -->', 1),
        ('<span class="guide-panel-text">دليل التصنيف المحافظ</span>', '<span class="guide-panel-text">Rating guide</span>', 1),
        ('<path d="M10 3 5 8l5 5"/>', '<path d="M6 3l5 5-5 5"/>', 1),   # chevron points forward (right)
        ('<span class="kicker-dot"></span>القالب</span>', '<span class="kicker-dot"></span>Template</span>', 1),
        ('<span class="control-label">قالب البطاقة</span>', '<span class="control-label">Card layout</span>', 1),
        ('<span>بالعرض</span>', '<span>Landscape</span>', 1),
        ('<span>بالطول</span>', '<span>Portrait</span>', 1),
        ('<span class="control-label">نوع المحتوى</span>', '<span class="control-label">Content type</span>', 1),
        ('aria-label="نوع المحتوى"', 'aria-label="Content type"', 1),
        ('<span>أنمي</span>', '<span>Anime</span>', 1),
        ('data-value="anime"><span class="dd-name">أنمي</span><small class="dd-sub">ياباني · دونهوا صيني · كوري</small></div>', 'data-value="anime"><span class="dd-name">Anime</span><small class="dd-sub">Japanese · Chinese donghua · Korean</small></div>', 1),
        ('data-value="manga"><span class="dd-name">مصوّرة</span><small class="dd-sub">مانجا · مانهوا · كوميكس · روايات خفيفة</small></div>', 'data-value="manga"><span class="dd-name">Comics</span><small class="dd-sub">Manga · manhwa · Western comics · light novels</small></div>', 1),
        ('data-value="movie"><span class="dd-name">فيلم</span><small class="dd-sub">تمثيل حي · كرتون غربي</small></div>', 'data-value="movie"><span class="dd-name">Movie</span><small class="dd-sub">Live action · Western animation</small></div>', 1),
        ('data-value="tv"><span class="dd-name">مسلسل</span><small class="dd-sub">تمثيل حي · كرتون غربي</small></div>', 'data-value="tv"><span class="dd-name">TV series</span><small class="dd-sub">Live action · Western animation</small></div>', 1),
        ('data-value="game"><span class="dd-name">لعبة</span><small class="dd-sub">حاسب · منصات · جوال</small></div>', 'data-value="game"><span class="dd-name">Game</span><small class="dd-sub">PC · console · mobile</small></div>', 1),
        ('data-value="book"><span class="dd-name">كتاب</span><small class="dd-sub">روايات وكتب</small></div>', 'data-value="book"><span class="dd-name">Book</span><small class="dd-sub">Novels and other books</small></div>', 1),
        ('data-value="manual"><span class="dd-name">يدوي</span><small class="dd-sub">أي عمل لا يجده البحث</small></div>', 'data-value="manual"><span class="dd-name">Manual</span><small class="dd-sub">Anything search can\'t find</small></div>', 1),
        ('<span class="kicker-dot"></span>العمل</span>', '<span class="kicker-dot"></span>Work</span>', 1),
        ('placeholder="ابحث عن عمل…"', 'placeholder="Search for a title…"', 1),
        ('<a id="data-credit" class="data-credit" href="https://rawg.io" target="_blank" rel="noopener" hidden>بيانات الألعاب: RAWG</a>', '<a id="data-credit" class="data-credit" href="https://rawg.io" target="_blank" rel="noopener" hidden>Game data: RAWG</a>', 1),
        ('<span class="search-hint">إدخال</span>', '<span class="search-hint">Enter</span>', 1),
        ('<!-- Each box has its label above it ("your name", "your score"), so no\n                             separate heading is needed; the card itself still says "المُصنّف:" -->',
         '<!-- Each box has its label above it ("your name", "your score"), so no\n                             separate heading is needed; the card itself still says "Rated by:" -->', 1),
        ('<span class="cl-label">اسمك <em>اختياري</em></span>', '<span class="cl-label">Your name <em>optional</em></span>', 1),
        ('placeholder="اسمك…"', 'placeholder="Name or @handle"', 1),
        ('<span class="cl-label">تقييمك <em>اختياري</em></span>', '<span class="cl-label">Your score <em>optional</em></span>', 1),
        ('title="تقييمك من 10 (اختياري)"', 'title="Your score out of 10 (optional)"', 1),
        ('aria-label="تقييمك من 10"', 'aria-label="Your score out of 10"', 1),
        ('<!-- Manual mode: the card\'s fields as a form (shown only for "يدوي") -->', '<!-- Manual mode: the card\'s fields as a form (shown only for "Manual") -->', 1),
        ('<span class="kicker-dot"></span>بيانات العمل</span>', '<span class="kicker-dot"></span>Work details</span>', 1),
        ('<span class="mf-label">العنوان</span>', '<span class="mf-label">Title</span>', 1),
        ('placeholder="اكتب العنوان هنا"', 'placeholder="Type the title"', 1),
        ('<span class="mf-label">الأنواع <em>افصل بينها بفواصل</em></span>', '<span class="mf-label">Genres <em>separate with commas</em></span>', 1),
        ('placeholder="دراما، فانتازيا، مغامرة"', 'placeholder="Drama, Fantasy, Adventure"', 1),
        ('<span class="mf-label">المدة <em>حلقات، دقائق، صفحات أو ساعات</em></span>', '<span class="mf-label">Length <em>episodes, minutes, pages or hours</em></span>', 1),
        ('placeholder="مثال: 24 حلقة · 120 دقيقة · 300 صفحة · 40 ساعة"', 'placeholder="e.g. 24 episodes · 120 min · 300 pages · 40 hours"', 1),
        ('<span class="mf-label">النبذة</span>', '<span class="mf-label">Synopsis</span>', 1),
        ('placeholder="اكتب نبذة قصيرة…"', 'placeholder="Write a short synopsis…"', 1),
        ('<span class="mf-label">الصورة</span>', '<span class="mf-label">Image</span>', 1),
        ('class="mf-btn">رفع صورة</button>', 'class="mf-btn">Upload image</button>', 1),
        ('hidden">إزالة</button>', 'hidden">Remove</button>', 1),
        ('aria-label="موضع الصورة"', 'aria-label="Image position"', 1),
        ('data-pos="top">أعلى<', 'data-pos="top">Top<', 1),
        ('class="active">وسط<', 'class="active">Center<', 1),
        ('data-pos="bottom">أسفل<', 'data-pos="bottom">Bottom<', 1),
        ('<h2 class="ratings-title">محتوى الأنمي</h2>', '<h2 class="ratings-title"><span class="label-green">Anime</span> <span class="label-white">content</span></h2>', 1),
        ('<span class="kicker-dot kicker-dot-warn"></span>التصنيف</span>', '<span class="kicker-dot kicker-dot-warn"></span>Rating</span>', 1),
        ('<span class="warn-prefix">تنبيه!</span>', '<span class="warn-prefix">Note</span>', 1),
        ('قبل تصنيف أي عمل، اقرأ:', 'Before you rate a work, read:', 1),
        ('<a href="#" id="open-info-modal">دليل التصنيف المحافظ</a>', '<a href="#" id="open-info-modal">Rating guide</a>', 1),
        ('<a class="phone-about-link" href="about">عن المشروع</a>', '<a class="phone-about-link" href="/en/about">About</a>', 1),
        ('<a class="phone-about-link" href="library" data-platform hidden>المكتبة</a>', '<a class="phone-about-link" href="/en/library" data-platform hidden>Library</a>', 1),
        ('<a class="phone-about-link" href="/en" lang="en" hreflang="en">English</a>', '<a class="phone-about-link" href="/" lang="ar" hreflang="ar">العربية</a>', 1),
        ('<span class="kicker-dot"></span>معاينة البطاقة</span>', '<span class="kicker-dot"></span>Card preview</span>', 1),
        ('id="ratio-meta">16:9 · جاهزة للتصدير</span>', 'id="ratio-meta">16:9 · ready to export</span>', 1),
        ('id="preview-canvas" dir="rtl"', 'id="preview-canvas" dir="ltr"', 1),
        ('<span>اضغط لرفع صورة</span>', '<span>Select an image to upload</span>', 2),
        ('<span class="cd-cl-label">المُصنّف:</span>', '<span class="cd-cl-label">Rated by:</span>', 2),
        (f'<span class="cd-brand-label">{NAME_AR}</span>', f'<span class="cd-brand-label">{NAME_EN}</span>', 1),
        ('<h2 id="title-text" class="cd-title">عنوان العمل</h2>', '<h2 id="title-text" class="cd-title">Title</h2>', 1),
        ('<span class="cd-group-label">يحتوي على</span>', '<span class="cd-group-label">Contains</span>', 1),
        ('<span class="cd-group-label">يخلو من</span>', '<span class="cd-group-label">Free of</span>', 1),
        ('<span>تكبير المعاينة</span>', '<span>Enlarge preview</span>', 1),
        ('<span class="footer-tag">المخرجات</span>', '<span class="footer-tag">Output</span>', 1),
        ('<span class="btn-icon">⧉</span><span>نسخ</span>', '<span class="btn-icon">⧉</span><span>Copy</span>', 1),
        ('<span class="btn-icon">↓</span><span>تصدير</span>', '<span class="btn-icon">↓</span><span>Export</span>', 1),
        # Guide modal
        ('<span class="kicker-dot"></span>الدليل</span>', '<span class="kicker-dot"></span>Guide</span>', 1),
        ('<h2>دليل التصنيف المحافظ</h2>', '<h2>Rating guide</h2>', 1),
        ('title="فتح في صفحة كاملة" aria-label="فتح في صفحة كاملة"', 'title="Open full page" aria-label="Open full page"', 1),
        ('aria-label="إغلاق">×</button>', 'aria-label="Close">×</button>', 1),
        ('aria-label="أقسام الدليل"', 'aria-label="Guide sections"', 1),
        (f'{GUIDE_TEXT["intro"][0]} <a href="about">المزيد عن المشروع</a>', f'{GUIDE_TEXT["intro"][1]} <a href="/en/about">About the project</a>', 1),
        ('<span class="section-num">01</span>كيف تصنّف</h3>', '<span class="section-num">01</span>How to rate</h3>', 1),
        ('<span class="section-num">02</span>الدرجات</h3>', '<span class="section-num">02</span>Levels</h3>', 1),
        ('<div class="grade-meta">أساسي</div>', '<div class="grade-meta">Core</div>', 1),
        ('<div class="grade-meta">متكرر</div>', '<div class="grade-meta">Recurring</div>', 1),
        ('<div class="grade-meta">عابر</div>', '<div class="grade-meta">Passing</div>', 1),
        ('<div class="grade-desc-label">// في الأعمال القصصية</div>', '<div class="grade-desc-label">// In story-based media</div>', 3),
        ('<div class="grade-desc-label">// في الألعاب</div>', '<div class="grade-desc-label">// In games</div>', 3),
        ('<div class="grade-desc-label">// في آليات الألعاب</div>', '<div class="grade-desc-label">// In game mechanics</div>', 3),
        ('<span class="section-num">03</span>الموجودات</h3>', '<span class="section-num">03</span>Content flags</h3>', 1),
        ('<span class="legend-dot"></span>محاذير عقدية</span>', '<span class="legend-dot"></span>Belief</span>', 1),
        ('<span class="legend-dot"></span>محاذير أخلاقية</span>', '<span class="legend-dot"></span>Moral</span>', 1),
        ('<span class="legend-dot"></span>آليات الألعاب</span>', '<span class="legend-dot"></span>Game mechanics</span>', 1),
        ('<span class="section-num">04</span>المستثنيات</h3>', '<span class="section-num">04</span>Exceptions</h3>', 1),
    ]
    for ar, en in LEVELS:
        r.append((f'<div class="grade-title">{ar}</div>', f'<div class="grade-title">{en}</div>', 1))
    for k in LEVEL_KEYS + ['exceptions']:
        r.append(GUIDE_TEXT[k] + (1,))
    for ar, en, icon, key in FLAG_NAMES:
        r.append((f'alt="{ar}">', f'alt="{en}">', 1))
        r.append((f'<strong>{ar}</strong>', f'<strong>{en}</strong>', 1))
        r.append(GUIDE_TEXT[key] + (1,))
    r += [(a, b, 1) for a, b in EXCEPTION_ICONS]
    r += v3_rules(details=True)
    return r


# Page: about -------------------------------------------------------------------------
def about_rules():
    return [
        ('<!-- Arabic uses the site\'s own Handjet files (style.v3.css); Google\'s copy broke letter joins on iOS -->',
         '<!-- Headings use the site\'s own Handjet files (style.v3.css); paragraphs use IBM Plex Sans (ltr.css) -->', 1),
        ('<link href="https://fonts.googleapis.com/css2?family=Silkscreen:wght@400;700&family=JetBrains+Mono:wght@400;500;700&family=IBM+Plex+Sans+Arabic:wght@400;500;600&display=fallback" rel="stylesheet">', FONTS_EN, 1),
        *[(a, b, 1) for a, b in HEADER_BRAND],
        ('<a class="about-lang" href="/en/about" lang="en" hreflang="en">English</a>', '<a class="about-lang" href="/about" lang="ar" hreflang="ar">العربية</a>', 1),
        ('<a class="about-back" href="./">→ العودة إلى الأداة</a>', '<a class="about-back" href="/en">← Back to the tool</a>', 1),
        ('<h1>عن المشروع</h1>', '<h1>About</h1>', 1),
        ('<p class="lead">التصنيف المحافظ للمحتوى الإبداعي (CCCC) أداة تتيح للمتابعين والمراجعين وصناع المحتوى، ولأي جهة أخرى، تصنيف الأعمال الإبداعية بحسب ما تحتويه، لا بحسب رقم عمري.</p>',
         '<p class="lead">CCCC (Conservative Classification of Creative Content) lets viewers, reviewers, creators and anyone else rate creative works by what they contain, not by age.</p>', 1),
        ('<h2>لماذا أنشأناه</h2>', '<h2>Why we built it</h2>', 1),
        ('<p>تخبرك التصنيفات العمرية بالسنّ المناسبة للعمل، لكنها لا تخبرك بما يحتويه. والمجتمعات المحافظة لا تسأل "هل يناسب هذا العمل من هم فوق الثالثة عشرة؟"، بل تسأل "هل يخلو من الكفريات والسحر والتعرّي؟". ولأن أنظمة التصنيف الحالية لا تجيب عن هذا السؤال، خصوصًا في الأنمي والمانجا والألعاب، رأينا أن من واجبنا تصميم أداة تجيب عنه.</p>',
         '<p>Age ratings tell you which age a work suits, not what\'s in it. Conservative audiences don\'t ask "is this fine for 13 and up?" — they ask "is it free of blasphemy, magic and nudity?" Existing rating systems don\'t answer that, especially for anime, manga and games, so we built a tool that does.</p>', 1),
        ('<h2>كيف يعمل</h2>', '<h2>How it works</h2>', 1),
        ('<p>لكل عنصر من الموجودات درجة من ثلاث درجات، بحسب حضوره في العمل وإمكانية تجنبه:</p>',
         '<p>Each content flag has one of three levels, based on how prominent it is and how easily it can be avoided:</p>', 1),
        ('الدرجة الأولى · أساسي</li>', 'Level 1 · Core</li>', 1),
        ('الدرجة الثانية · متكرر</li>', 'Level 2 · Recurring</li>', 1),
        ('الدرجة الثالثة · عابر</li>', 'Level 3 · Passing</li>', 1),
        ('<p>أما الموسيقى والألفاظ النابية والعلاقات العاطفية خارج الزواج، فلا درجات لها. استخدم رموز المستثنيات للإشارة إلى ما يخلو منه العمل.</p>',
         '<p>Music, profanity and romantic relationships outside marriage have no levels. Use an exception badge to show that a work is free of one of them.</p>', 1),
        ('<p>التفاصيل في <a href="guide">دليل التصنيف المحافظ</a>.</p>', '<p>See the <a href="/en/guide">rating guide</a> for details.</p>', 1),
        ('<h2>حدود دورنا</h2>', '<h2>What we\'re not</h2>', 1),
        ('<p>لسنا جهة رقابية ولا نصدر أحكاما ملزمة. نوفر النظام والأداة، ويتولى المستخدم تصنيف الأعمال التي شاهدها أو قرأها أو لعبها، ونشر تصنيفه باسمه وعلى مسؤوليته.</p>',
         '<p>We are not a censorship body and do not issue binding rulings. We provide the system and the tool. Users rate works they have watched, read or played, publish ratings in their own name, and take responsibility for them.</p>', 1),
        ('<h2>مفتوح للجميع</h2>', '<h2>Open to everyone</h2>', 1),
        ('<p>المشروع <a href="https://github.com/Avuduru/CCCC" target="_blank" rel="noopener">مفتوح المصدر</a>، ويمكن لأي شخص استخدامه ومشاركة تصنيفاته.</p>',
         '<p>The project is <a href="https://github.com/Avuduru/CCCC" target="_blank" rel="noopener">open source</a>, and anyone can use it and share their ratings.</p>', 1),
        ('<h2>مصادر البيانات</h2>', '<h2>Data sources</h2>', 1),
        ('<h2>الخصوصية</h2>', '<h2>Privacy</h2>', 1),
        ('<p>نعدّ الزيارات بشكل مجهول عبر <a href="https://www.goatcounter.com" target="_blank" rel="noopener">GoatCounter</a>، بلا كوكيز ولا بيانات شخصية، لنعرف عدد الزوار فقط.</p>',
         '<p>We count visits anonymously with <a href="https://www.goatcounter.com" target="_blank" rel="noopener">GoatCounter</a>: no cookies, no personal data, just how many people visit.</p>', 1),
        ('<p>بيانات الأعمال وصورها من: <a href="https://www.themoviedb.org" target="_blank" rel="noopener">TMDB</a> (الأفلام والمسلسلات)، و<a href="https://rawg.io" target="_blank" rel="noopener">RAWG</a> و<a href="https://www.steamgriddb.com" target="_blank" rel="noopener">SteamGridDB</a> و<a href="https://howlongtobeat.com" target="_blank" rel="noopener">HowLongToBeat</a> (الألعاب)، و<a href="https://anilist.co" target="_blank" rel="noopener">AniList</a> و<a href="https://kitsu.io" target="_blank" rel="noopener">Kitsu</a> (الأنمي والمانجا)، و<a href="https://comicvine.gamespot.com" target="_blank" rel="noopener">Comic Vine</a> (الكوميكس)، و<a href="https://openlibrary.org" target="_blank" rel="noopener">Open Library</a> (الكتب). يستخدم الموقع بيانات TMDB، دون أن يكون معتمدًا منها.</p>',
         '<p>Titles, details and images come from <a href="https://www.themoviedb.org" target="_blank" rel="noopener">TMDB</a> (movies and TV), <a href="https://rawg.io" target="_blank" rel="noopener">RAWG</a>, <a href="https://www.steamgriddb.com" target="_blank" rel="noopener">SteamGridDB</a> and <a href="https://howlongtobeat.com" target="_blank" rel="noopener">HowLongToBeat</a> (games), <a href="https://anilist.co" target="_blank" rel="noopener">AniList</a> and <a href="https://kitsu.io" target="_blank" rel="noopener">Kitsu</a> (anime and manga), <a href="https://comicvine.gamespot.com" target="_blank" rel="noopener">Comic Vine</a> (Western comics), and <a href="https://openlibrary.org" target="_blank" rel="noopener">Open Library</a> (books). This product uses the TMDB API but is not endorsed or certified by TMDB.</p>', 1),
        # Changelog: add each new entry's English here, matching the Arabic in about.html
        ('<li class="g-levels"><span class="cl-tag">ملاحظة</span><span class="cl-txt">التصنيفات المحفوظة من 2026-12-06 إلى يوم هذا الإصدار صُنّفت بمسودة أولى منه، وتحمل الرقم نفسه.</span></li>',
         '<li class="g-levels"><span class="cl-tag">Note</span><span class="cl-txt">Ratings saved from 2026-12-06 until this release were made with an earlier draft of it, and carry the same number.</span></li>', 1),
        ('<h2>سجل التغييرات</h2>', '<h2>Changelog</h2>', 1),
        # ('<span class="cl-upd">حُدِّث في ', '<span class="cl-upd">updated ', 1),  # unused since 12-17 (one dated v3 entry)
        # Folded versions (12-17): each summary row says how many changes it holds; update these with the Arabic
                ('<span class="cl-n">15 تغييرا</span>', '<span class="cl-n">15 changes</span>', 1),
        ('<span class="cl-n">6 تغييرات</span>', '<span class="cl-n">6 changes</span>', 1),
        ('<span class="cl-n">الإصدار الأول</span>', '<span class="cl-n">First release</span>', 1),
        ('<p>نسجّل هنا كل تغيير في دليل التصنيف يغيّر معنى التصنيف. ويُحفظ مع كل تصنيف رقم إصدار الدليل الذي صُنِّف وفقه، فلا تختلط التصنيفات القديمة بالجديدة.</p>',
         '<p>Every change to the rating guide that changes what a rating means is listed here. Each rating is saved with the version of the guide it was made under, so older and newer ratings never get mixed up.</p>', 1),
        ('<span class="g-levels"><i></i>الدرجات</span>',
         '<span class="g-levels"><i></i>Levels</span>', 1),
        ('<span class="g-belief"><i></i>محاذير عقدية</span>',
         '<span class="g-belief"><i></i>Belief</span>', 1),
        ('<span class="g-moral"><i></i>محاذير أخلاقية</span>',
         '<span class="g-moral"><i></i>Moral</span>', 1),
        ('<span class="g-games"><i></i>آليات الألعاب</span>',
         '<span class="g-games"><i></i>Game mechanics</span>', 1),
        ('<span class="g-exc"><i></i>المستثنيات</span>',
         '<span class="g-exc"><i></i>Exceptions</span>', 1),
        ('<span class="cl-tag">الدرجات</span>',
         '<span class="cl-tag">Levels</span>', 3),
        ('<span class="cl-tag">كفريات</span>',
         '<span class="cl-tag">Blasphemy</span>', 2),
        ('<span class="cl-tag">جنس</span>',
         '<span class="cl-tag">Sexual content</span>', 2),
        ('<span class="cl-tag">تعري</span>',
         '<span class="cl-tag">Nudity</span>', 2),
        ('<span class="cl-tag">مفاسد</span>',
         '<span class="cl-tag">Vices</span>', 2),
        ('<span class="cl-tag">صادم</span>',
         '<span class="cl-tag">Disturbing</span>', 2),
        ('<span class="cl-tag">محاذير عقدية</span>',
         '<span class="cl-tag">Belief</span>', 1),
        ('<span class="cl-tag">محاذير أخلاقية</span>',
         '<span class="cl-tag">Moral</span>', 1),
        ('<span class="cl-tag">خاص بالألعاب</span>',
         '<span class="cl-tag">Games only</span>', 1),
        ('<span class="cl-tag">المستثنيات</span>',
         '<span class="cl-tag">Exceptions</span>', 2),
        ('<span class="cl-tag">كيف تصنّف</span>',
         '<span class="cl-tag">How to rate</span>', 1),
        ('<span class="cl-tag">سحر</span>',
         '<span class="cl-tag">Magic</span>', 1),
        ('<span class="cl-tag">شذوذ</span>',
         '<span class="cl-tag">LGBTQ+ themes</span>', 2),
        ('<span class="cl-tag">إدمانيات</span>',
         '<span class="cl-tag">Addictive design</span>', 1),
        ('<span class="cl-tag">تبذير</span>',
         '<span class="cl-tag">Squandering</span>', 1),
        ('<span class="cl-tag">قمار</span>',
         '<span class="cl-tag">Gambling</span>', 1),
        ('<span class="cl-tag">صياغة</span>',
         '<span class="cl-tag">Wording</span>', 1),
        ('<span class="cl-txt">مثال «عابر» كان تنكرا في زي الجنس الآخر، وهذا يناقض قاعدة أن التنكر لغاية في القصة لا يُحتسب. صار المثال: شخصية تتشبه بالجنس الآخر للضحك في مشهد واحد.</span>',
         "<span class=\"cl-txt\">The Passing example was a cross-dressing disguise, which contradicted the rule that a disguise the plot needs doesn't count. It's now a character cross-dressing for laughs in one scene.</span>", 1),
        ("<span class=\"cl-txt\">ما يُذكر في «لا يُحتسب» لأنه في فئة أخرى صار يقول ذلك صراحة («← تُحتسب في «مفاسد»»)، واسم الفئة يفتحها.</span>",
         "<span class=\"cl-txt\">Items under \"Doesn't count\" that belong to another category now say so (\"→ count under Vices\"), and the category name opens it.</span>", 1),
        ("<span class=\"cl-txt\">قسم جديد في أول الدليل: كيف تُعلَّم الفئات، والترجيح عند التردد («شاهدته؟ الأفضل أن تحذّر. لم تشاهده؟ لا تخمّن.»)، وتصنيف ما لم تُكمله. وأُضيف اختبار لكل فئة، واختبار شامل في آخر الدليل.</span>",
         "<span class=\"cl-txt\">A new section at the top of the guide: how to mark categories, what to do when unsure (\"saw it? better to warn. didn't see it? don't guess\"), and how to rate a work you haven't finished. Added a test for each category and a full test at the end of the guide.</span>", 1),
        ("<span class=\"cl-txt\">صارت تُقاس باختبار التخطي: لو تخطيته لن يبقى ما تتابعه (أساسي)، أو صار جزءا معتادا تتوقع عودته (متكرر)، أو بقي مواقف متفرقة (عابر). وأُضيف مقياس لآليات الألعاب، وقواعد للمقطع الطويل والمشهد الواحد وذكر ما حدث، وقاعدة «المحتوى لا الشخصية». والظهور في أغلب الحلقات وحده لا يكفي لـ«أساسي»، والمشهد الواحد «عابر» مهما كانت أهميته في القصة. وفي الألعاب، ما تراه في كل مكان دون أن تختاره «أساسي»، وما تفعله باختيارك «متكرر».</span>",
         "<span class=\"cl-txt\">Now measured with the skip test: skip it and there's nothing left to follow (Core), it has become a usual part of the work you expect to come back (Recurring), or it stays a few scattered moments (Passing). Added a scale for game mechanics, rules for one long stretch, a single scene and mentions, and \"the content, not the character\". Being in most episodes isn't enough for Core on its own, and one scene is Passing even if the story turns on it. In games, what you see everywhere without choosing it is Core, and what you do by choice is Recurring.</span>", 1),
        ("<span class=\"cl-txt\">صار يشمل الآلهة والعقائد المخالفة حين تُقدَّم حقيقة في عالم العمل، والعبادة المعروضة، ودعوى الألوهية، وما لا يقدر عليه إلا الله. ويُحتسب تطور الإنسان من الحيوان مقدَّما حقيقة، ورسم الصليب، وتجسيد الله أو الأنبياء شخصيةً في العمل. ولا يُحتسب زفاف في كنيسة دون عبادة، ولا الإيسيكاي.</span>",
         "<span class=\"cl-txt\">Now includes gods and beliefs that conflict with Islam when presented as real in the work's world, worship shown on screen, claims of godhood, and what only God can do. Human evolution from animals presented as fact counts, and so do the sign of the cross and God or a prophet played as a character; a church wedding with no worship, and isekai, don't.</span>", 1),
        ("<span class=\"cl-txt\">يُعرَّف بمصدره وشكله: التعويذة والطقس والرمز والاستحضار والعقد واللعنة وادعاء علم الغيب. ولا تدخل فيه القوى الخارقة وحدها، ومنها قراءة الأفكار، ولا ألعاب الخفة.</span>",
         "<span class=\"cl-txt\">Defined by its source and form: spells, rituals, symbols, summoning, pacts, curses and claiming the unseen. Superpowers alone, mind reading among them, and sleight of hand don't count.</span>", 1),
        ("<span class=\"cl-txt\">يقتصر على العلاقة الجنسية وأشكالها. وانتقل اللمس والتحرش والنكات الجنسية إلى «مفاسد».</span>",
         "<span class=\"cl-txt\">Now only intercourse and its forms. Touching, harassment and sexual jokes moved to Vices.</span>", 1),
        ("<span class=\"cl-txt\">حُدِّد ما يُحتسب للنساء، وأُضيفت الملابس الضيقة التي تُظهر شكل الجسد، والأجساد غير البشرية بملامح الجسد المستورة. ويُحتسب ما يُخفيه الماء أو البخار. ولا تُحتسب الملابس العادية، ولا التنورة قرب الركبة، ولا الجوارب السميكة، ولا ملابس الطفل الصغير.</span>",
         "<span class=\"cl-txt\">What counts for women is now spelled out; added skin-tight clothes that show the body's shape, and non-human bodies with covered human features. Nudity hidden by water or steam counts; ordinary clothes, a skirt near the knee, thick tights and a young child's clothes don't.</span>", 1),
        ("<span class=\"cl-txt\">صار يشمل التشبه بالجنس الآخر، هوية أو للضحك، وما يعرضه العمل رومانسيا دون تصريح.</span>",
         "<span class=\"cl-txt\">Now includes cross-dressing as identity or for laughs, and romance the work frames on screen without stating it.</span>", 1),
        ("<span class=\"cl-txt\">صار يشمل الوحوش والحيوانات، مع حدٍّ واضح للدماء. ولا تُحتسب القسوة العابرة بلا جرح ظاهر، أما التعذيب فيُحتسب ولو بلا جرح. والأنمي القتالي الذي يسيل فيه الدم في أغلب معاركه «متكرر».</span>",
         "<span class=\"cl-txt\">Now includes monsters and animals, with a clear line for blood. Brief cruelty with no visible wound doesn't count; torture does, even with no wound. A battle anime where most fights draw blood is Recurring.</span>", 1),
        ("<span class=\"cl-txt\">صار يشمل اللمس والتحرش والنكات الجنسية، والقبلات ولو بين زوجين، والمراهنة على الشاشة، ومشاهد الحانات التي يُشرب فيها.</span>",
         "<span class=\"cl-txt\">Now includes touching, harassment and sexual jokes; kisses, even between a married couple; betting on screen; and bar scenes where people drink.</span>", 1),
        ("<span class=\"cl-txt\">صار يشمل كل ما يدفعك إلى العودة في مواعيد، أو يعاقبك على الغياب، أو يضغط عليك اجتماعيا.</span>",
         "<span class=\"cl-txt\">Now covers anything that pushes you to come back on a schedule, punishes you for being away, or pressures you socially.</span>", 1),
        ("<span class=\"cl-txt\">صار يشمل كل دفع إلى إنفاق مال حقيقي داخل اللعبة، ومنه المظاهر وتذكرة المعركة. واسمه بالإنجليزية صار Squandering.</span>",
         "<span class=\"cl-txt\">Now covers any push to spend real money inside the game, including cosmetics and battle passes. Renamed from Pay-to-win.</span>", 1),
        ("<span class=\"cl-txt\">يقتصر على المحتويات العشوائية التي تُنال بمال حقيقي. والقمار داخل القصة صار في «مفاسد».</span>",
         "<span class=\"cl-txt\">Now only random items you get with real money. Gambling inside the story moved to Vices.</span>", 1),
        ("<span class=\"cl-txt\">الشارة تعني الخلو التام، ولكل شارة حدّ واضح: الصوت البشري وحده لا يمنع «لا موسيقى»، واللعن يمنع «لا ألفاظ نابية»، والإعجاب المعروض، أو علاقة سابقة ولو ذُكرت فقط، يمنعان «لا علاقات حب». ولا تُعطى «لا موسيقى» للكتب والمانغا، فلا يُسمع فيها شيء.</span>",
         "<span class=\"cl-txt\">A badge means none at all, and each badge now has a clear line: the human voice alone doesn't block \"No music\", curses block \"No profanity\", and a crush shown on screen, or a past relationship even if only mentioned, blocks \"No dating/affairs\". \"No music\" isn't given to books and manga: nothing in them is heard.</span>", 1),
        ('<span class="cl-txt">صارت أسماؤها تصف حضور المحتوى لا شدته: أساسي ومتكرر وعابر، بدلًا من شديد ومتوسط وخفيف. وتشمل الدرجة الأولى ما يلازم العمل طوال عرضه.</span>',
         '<span class="cl-txt">Renamed to describe how present the content is, not how strong: Core, Recurring and Passing (formerly Severe, Moderate and Mild). Level 1 now also covers content that is present throughout a work.</span>', 1),
        ('<span class="cl-txt">صار يشمل السخرية من الأنبياء، والدعوة إلى عقائد تخالف الإسلام، وتعبّد اللاعب لغير الله في الألعاب.</span>',
         '<span class="cl-txt">Now includes mocking the prophets, advocating beliefs that conflict with Islam, and (in games) the player worshipping anything other than God.</span>', 1),
        ('<span class="cl-txt">يقتصر على مشاهد العلاقة الجنسية، الصريحة أو المُشار إليها بوضوح. وانتقل التقبيل إلى «مفاسد».</span>',
         '<span class="cl-txt">Now only sexual acts, shown or clearly implied. Kissing moved to Vices.</span>', 1),
        ('<span class="cl-txt">صار يشمل الملابس الكاشفة، وحُدِّد للرجال بما بين السرة والركبة.</span>',
         '<span class="cl-txt">Now includes revealing clothing; for men, it covers anything between the navel and the knee.</span>', 1),
        ('<span class="cl-txt">أُضيف الخمر، وصار يشمل التقبيل والإغراء، ولا يشمل التدخين.</span>',
         '<span class="cl-txt">Alcohol added; now includes kissing and seduction; smoking is excluded.</span>', 1),
        ('<span class="cl-txt">حُدِّد بالعنف الدموي والأشلاء والتعذيب والانتحار والاغتصاب وقسوة اللاعب، دون «المشاهد المثيرة للاشمئزاز».</span>',
         '<span class="cl-txt">Narrowed to graphic violence, gore, torture, suicide, rape and cruelty the player commits; "disgusting scenes" removed.</span>', 1),
        ('<span class="cl-txt">الإصدار الأول عند الإطلاق، بثلاث درجات: شديد ومتوسط وخفيف.</span>',
         '<span class="cl-txt">First version, at launch, with three levels: Severe, Moderate and Mild.</span>', 1),
        ('<span class="cl-txt">كفريات وسحر.</span>',
         '<span class="cl-txt">Blasphemy and Magic.</span>', 1),
        ('<span class="cl-txt">جنس وتعري وشذوذ وصادم ومفاسد.</span>',
         '<span class="cl-txt">Sexual content, Nudity, LGBTQ+ themes, Disturbing and Vices.</span>', 1),
        ('<span class="cl-txt">إدمانيات وتبذير وقمار.</span>',
         '<span class="cl-txt">Addictive design, Pay-to-win and Gambling.</span>', 1),
        ('<span class="cl-txt">الموسيقى والألفاظ النابية والعلاقات العاطفية خارج الزواج.</span>',
         '<span class="cl-txt">Music, profanity, and romantic relationships outside marriage.</span>', 1),
        ('<a class="btn-primary" href="./">ابدأ التصنيف</a>', '<a class="btn-primary" href="/en">Start rating</a>', 1),
        ('<a class="btn-quiet" href="guide">دليل التصنيف المحافظ</a>', '<a class="btn-quiet" href="/en/guide">Rating guide</a>', 1),
    ]


# Page: guide -------------------------------------------------------------------------
def guide_rules():
    """The guide page (GUIDE.v3 layout). Short strings are swapped only as a whole text node
    (>…<) or a whole attribute value ("…"), so a short word like «لا» never hits a longer one;
    long lines are swapped as they are, longest first."""
    src = (ROOT / 'guide.html').read_text(encoding='utf-8')
    r = [
        ('<link href="https://fonts.googleapis.com/css2?family=Silkscreen:wght@400;700&family=JetBrains+Mono:wght@400;500;700&family=IBM+Plex+Sans+Arabic:wght@400;500;600&display=fallback" rel="stylesheet">', FONTS_EN, 1),
        ('href="style.v3.css?v=5"', 'href="/style.v3.css"', 1),
        *[(a, b, 1) for a, b in HEADER_BRAND],
        ('<a class="guide-back guide-lang" href="/en/guide" lang="en" hreflang="en">English</a>', '<a class="guide-back guide-lang" href="/guide" lang="ar" hreflang="ar">العربية</a>', 1),
        ('<span>دليل التصنيف</span>', '<span>Rating guide</span>', 1),
        ('<span>→ العودة إلى الأداة</span>', '<span>← Back to the tool</span>', 1),
        ('<span class="kicker-dot"></span>الدليل</span>', '<span class="kicker-dot"></span>Guide</span>', 1),
        ('<h1>دليل التصنيف المحافظ</h1>', '<h1>Rating guide</h1>', 1),
        (GUIDE_TEXT['intro'][0] + ' <a href="about">المزيد عن المشروع</a>', GUIDE_TEXT['intro'][1] + ' <a href="/en/about">About the project</a>', 1),
        # version-agnostic, so a new GUIDE.v<N> label needs no change here
        ('<a href="about#changelog" title="سجل التغييرات">', '<a href="/en/about#changelog" title="Changelog">', 1),
        ('<!-- ── SECTION 00: كيف تصنّف ── -->', '<!-- ── SECTION 00: How to rate ── -->', 1),
        ('<!-- ── SECTION 03: الدرجات ── -->', '<!-- ── SECTION 03: Levels ── -->', 1),
        ('<!-- ── SECTION 01: الموجودات ── -->', '<!-- ── SECTION 01: Content flags ── -->', 1),
        ('<!-- ── SECTION 02: المستثنيات ── -->', '<!-- ── SECTION 02: Exceptions ── -->', 1),
        ('<!-- ── SECTION 04: اختبر نفسك ── -->', '<!-- ── SECTION 04: Test yourself ── -->', 1),
    ]
    r += [(a, b, 1) for a, b in EXCEPTION_ICONS]
    for ar, en, icon, key in FLAG_NAMES:
        r.append((f'alt="{ar}">', f'alt="{en}">', 1))
    lv = dict(V3.LEVEL_NAMES)
    r += [(f'<b class="lv lv{i}">{a}</b>', f'<b class="lv lv{i}">{lv[a]}</b>', 10) for i, a in enumerate(lv, 1)]
    labels = {'0': ('لا يوجد', 'None'), '1': ('أساسي', 'Core'), '2': ('متكرر', 'Recurring'), '3': ('عابر', 'Passing'),
              'yes': ('نعم', 'Yes'), 'no': ('لا', 'No')}
    for ans in sorted({q[2] for q in V3.QUIZ} | {q[2] for qs in V3.CAT_QUIZ.values() for q in qs}):
        a, e = labels[ans]
        r.append((f'<b>{V3.ANSWER[0]} {a}.</b>', f'<b>{V3.ANSWER[1]} {e}.</b>', None))

    pairs = [GUIDE_TEXT[k] for k in LEVEL_KEYS + ['exceptions']]
    pairs += [GUIDE_TEXT[key] for _a, _e, _i, key in FLAG_NAMES]
    pairs += V3.pairs() + V3.page_pairs() + V3.jump_pairs(V3.pairs())
    pairs += V3.cat_quiz_pairs()
    pairs += V3.cat_ex_pairs()   # the well-known works under each category's rules (tools/guide_examples.py)
    # their headings, matched whole (some are under 25 letters)
    r += [(f'<h4>{V3.CAT_EX_HEAD[0].format(name=ar)}</h4>', f'<h4>{V3.CAT_EX_HEAD[1].format(name=en)}</h4>', 1)
          for ar, en, _i, key in FLAG_NAMES if key in V3.CAT_EX]
    pairs += [(V3.CAT_QUIZ_HEAD[0].format(name=ar), V3.CAT_QUIZ_HEAD[1].format(name=en)) for ar, en, _i, _k in FLAG_NAMES]
    pairs += [(a.format(name=ar), e.format(name=en)) for a, e in V3.CAT_QUIZ_END for ar, en, _i, _k in FLAG_NAMES]
    pairs += [(ar, en) for ar, en, _i, _k in FLAG_NAMES]
    pairs += [(n, e) for n, e, _a, _b in V3.BADGES]
    long_, short = [], []
    for ar, en in sorted(set(pairs), key=lambda x: -len(x[0])):
        (short if len(ar) < 25 else long_).append((ar, en))
    # Lines this page doesn't use (the modal's wording) are skipped; any Arabic left over still fails the build
    r += [(a, b, None) for a, b in long_ if a in src]
    for ar, en in short:
        forms = [(f'>{ar}<', f'>{en}<'), (f'="{ar}"', f'="{en}"'), (f'</b> {ar}<', f'</b> {en}<')]
        # an alt="…" on a flag icon is swapped above, so it doesn't count here
        found = [(a, b) for a, b in forms if src.count(a) > src.count(f'alt{a}>')]
        r += [(a, b, None) for a, b in found]
    return r


PAGES = [
    # source, output, page key (tools/i18n/seo.py), rules
    ('index.html', 'index.html', 'index', index_rules),
    ('about.html', 'about.html', 'about', about_rules),
    ('guide.html', 'guide.html', 'guide', guide_rules),
]

# Links between pages and local file paths ---------------------------------------------
PAGE_LINKS = [('href="./"', 'href="/en"'), ('href="about"', 'href="/en/about"'), ('href="guide"', 'href="/en/guide"')]
LOCAL_PATH = re.compile(r'\b(src|href)="(?!https?:|//|#|/|data:|mailto:)((?:assets|js)/[^"]*|[\w.-]+\.(?:css|js|png|ico))"')


def build(src_name, rules, page_key):
    html = (ROOT / src_name).read_text(encoding='utf-8')
    problems = []
    try:
        html = seo.replace_block(html, seo.block(page_key, 'en'))
    except AssertionError as err:
        problems.append(f'{src_name}: {err}')
    for a, b, n in common_head() + rules():
        found = html.count(a)
        if (found < 1) if n is None else (found != n):
            problems.append(f'{src_name}: expected {n or "1+"}× but found {found}×:\n    {a[:160]}')
            continue
        html = html.replace(a, b)
    for a, b in PAGE_LINKS:
        html = html.replace(a, b)
    html = LOCAL_PATH.sub(lambda m: f'{m.group(1)}="/{m.group(2)}"', html)
    # The note goes after <!DOCTYPE html>: anything before it would switch browsers to quirks mode
    doctype, rest_of_page = html.split('\n', 1)
    html = (doctype + '\n<!-- Generated from ../../' + src_name + ' by tools/i18n/build_en.py. Edit the Arabic page and the\n'
            '     wording in that script, then run it again; changes made here are overwritten. -->\n' + rest_of_page)

    # Nothing Arabic may be left over, apart from the allowed bits
    rest = ALLOWED_ARABIC_ATTR.sub('', html)
    for ok in ALLOWED_ARABIC:
        rest = rest.replace(ok, '')
    for i, line in enumerate(rest.splitlines(), 1):
        if ARABIC.search(line):
            problems.append(f'{src_name}: Arabic left on line {i}: {line.strip()[:120]}')
    return html, problems


def main():
    check = '--check' in sys.argv
    all_problems, stale = [], []
    OUT.mkdir(parents=True, exist_ok=True)
    for src, out, key, rules in PAGES:
        html, problems = build(src, rules, key)
        all_problems += problems
        target = OUT / out
        if problems:
            continue
        current = target.read_text(encoding='utf-8') if target.exists() else None
        if current != html:
            if check:
                stale.append(str(target.relative_to(ROOT)))
            else:
                target.write_text(html, encoding='utf-8', newline='\n')
                print('wrote', target.relative_to(ROOT))
    if all_problems:
        print('\n'.join(all_problems))
        sys.exit(1)
    if stale:
        print('Out of date (run python tools/i18n/build_en.py):', ', '.join(stale))
        sys.exit(1)
    print('English pages up to date.' if check else 'done')


if __name__ == '__main__':
    main()
