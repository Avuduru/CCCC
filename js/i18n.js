// Interface language. The page itself decides: the English pages (lang/en/*.html,
// served at /en) have <html lang="en">, the Arabic ones lang="ar". Every string the
// scripts put on screen comes from here, so both languages share one code path.
// Page text written in the HTML lives in the HTML files themselves.
export const LANG = document.documentElement.lang === 'en' ? 'en' : 'ar';
export const EN = LANG === 'en';

const STRINGS = {
    ar: {
        'card.default.title': 'عنوان العمل',
        'card.default.genre': 'نوع العمل',
        'card.loading': 'جاري التحميل...',
        'card.translating': 'جاري الترجمة...',
        'card.book_published': 'نُشر عام {year}',
        'manual.ph.title': 'اكتب العنوان هنا',
        'manual.ph.synopsis': 'اكتب نبذة قصيرة…',
        'manual.ph.stats': 'المدة',
        'manual.ph.genres': ['النوع 1', 'النوع 2', 'النوع 3'],
        'manual.image.upload': 'رفع صورة',
        'manual.image.change': 'تغيير الصورة',
        'ratings.title.manual': '<span class="label-white">المحتوى</span>',
        'ratings.title.type': '<span class="label-white">محتوى</span> <span class="label-green">{type}</span>',   // {type} comes with ال (js/ui.js)
        'ratings.level.group': 'درجة {category}',
        'level.3': 'عابر', 'level.2': 'متكرر', 'level.1': 'أساسي',
        'finish.q': 'هل أكملته؟',
        'finish.yes': 'نعم', 'finish.no': 'لا',
        'finish.note.no': 'سيظهر تصنيفك على أنه أولي.',
        'badges.locked': 'الشارات لمن أكمل العمل.',
        'finish.required': 'أجب عن هذا السؤال قبل التصدير.',
        'prelim.mark': 'تصنيف أولي',
        'finish.ongoing': 'العمل مستمر',
        'finish.hint': '«العمل مستمر»: لا يزال يصدر، ووصلت إلى آخر ما صدر منه.',
        'finish.q.airing': 'هل وصلت إلى آخر ما صدر؟',
        'finish.note.ongoing': 'سيظهر على البطاقة أن العمل مستمر.',
        'ongoing.mark': 'العمل مستمر',
        'check.empty.title': 'لم تحدد أي فئة',
        'check.empty.q': 'هل العمل خالٍ من كل الفئات؟',
        'check.empty.yes': 'نعم، خالٍ منها كلها',
        'check.empty.note': 'إن كان خاليا، فسيُحسب تصنيفك على أنه «خالٍ» في صفحة العمل.',
        'check.back': 'رجوع',
        'hint.kufr': 'آلهة وعبادة وسخرية من الدين', 'hint.sex': 'علاقة جنسية ظاهرة أو واضحة',
        'hint.nudity': 'ملابس كاشفة أو ضيقة', 'hint.vices': 'خمر ومراهنة وإغراء',
        'hint.magic': 'تعاويذ وطقوس وعلم الغيب', 'hint.lgbt': 'مثلية وتشبه بالجنس الآخر',
        'hint.gore': 'دماء وأشلاء وتعذيب', 'hint.addiction': 'يدفعك للعودة كل يوم',
        'hint.lootbox': 'سحب عشوائي بمال حقيقي', 'hint.p2w': 'مشتريات بمال حقيقي',
        'search.no_results': 'لا توجد نتائج',
        'comic.manga': 'مانجا', 'comic.manhwa': 'مانهوا', 'comic.manhua': 'مانهوا صينية', 'comic.novel': 'رواية خفيفة', 'comic.comic': 'كوميكس',
        'credit.game': 'بيانات الألعاب: RAWG', 'credit.manga': 'بيانات الكوميكس: Comic Vine',
        'search.busy': 'البحث مشغول، حاول بعد دقيقة',
        'search.failed': 'تعذّر البحث، حاول مرة أخرى',
        'search.offline': 'لا يوجد اتصال بالإنترنت',
        'preview.ready': '{ratio} · جاهزة للتصدير',
        'preview.title': 'معاينة البطاقة',
        'preview.close': 'إغلاق المعاينة',
        'actions.export': 'تصدير',
        'actions.copy': 'نسخ',
        'actions.exporting': 'جاري التصدير...',
        'actions.error': 'تعذر التصدير',
        'actions.copying': 'جاري النسخ...',
        'actions.copied': 'تم النسخ ✓',
        'actions.copy_failed': 'فشل النسخ',
        'export_popup.done': 'تم',
        'export_popup.title': 'بطاقتك جاهزة للمشاركة',
        'export_popup.share': 'مشاركة',
        'export_popup.hold_to_save': 'لحفظ الصورة، اضغط عليها باستمرار',
        'export_popup.or_hold_to_save': 'أو احفظ الصورة بالضغط عليها باستمرار',
        // Caption offered after Copy / Export, for the post that goes with the card
        // \u2068…\u2069 isolate the title, so an English title can't scramble the Arabic order
        'share.caption': 'تصنيفي لـ«\u2068{title}\u2069» \u200e#CCCC',   // \u200e keeps "#CCCC" from showing as "CCCC#"
        'share.caption_untitled': '#CCCC',
        // With a score: title alone on line 1, then "تقييمي: 9/10 #CCCC" (\u2066…\u2069 keep "9/10" from turning into "10/9")
        'share.caption_title': 'تصنيفي لـ«\u2068{title}\u2069»',
        'share.caption_score': 'تقييمي: \u2066{score}/10\u2069 \u200e#CCCC',
        'share.copied_hint': 'الصورة منسوخة، الصقها في منشورك',
        'share.post_x': 'نشر على X',
        'share.copy_text': 'نسخ النص',
        'share.text_copied': 'تم نسخ النص ✓',
        'share.close': 'إغلاق',
        'guide.section_fallback': 'القسم {n}',
        'list.sep': '، ',
        // Start panel: the card before a work is picked
        'intro.title': 'ابدأ بعمل تعرفه',
        'intro.tagline': 'صنّف الأعمال بحسب ما تحتويه<br>لا بحسب رقم عمري',
        'intro.steps': [
            ['اختر النوع وابحث عن العمل', 'أنمي · مصوّرة · فيلم · مسلسل · لعبة · كتاب'],
            ['أضف ما يحتويه وحدّد درجته', 'وأشِر إلى ما يخلو منه'],
            ['صدّر البطاقة وشاركها', 'بالعرض أو بالطول، باسمك وتقييمك'],
        ],
        'intro.levels': 'الدرجات:',
        // My filter (js/fit.js, js/myfilter.js): does a work suit what this visitor avoids
        'fit.yes': 'يناسبك',
        'fit.no': 'فيه {cats}',
        'fit.maybe': 'غير مؤكد: {cats}',
        'fit.join': ' و',
        'fit.yes_detail': 'لا شيء مما تتجنبه، حسب تقييم الزوار.',
        'fit.maybe_detail': 'لم يتفق الزوار عليه بعد.',
        'fit.by': 'حسب فلترك: بلا {cats}',
        'fit.by_none': 'فلترك فارغ: لا تتجنب شيئًا',
        'fit.edit': 'تعديل',
        'fit.set': 'اختر ما تتجنبه، فنقول لك في كل عمل إن كان يناسبك',
        'fit.set_work': 'هل يناسبك؟ اختر ما تتجنبه لنقول لك',
        'fit.mine': 'ما يناسبني فقط',
        'fit.save': 'احفظ فلتري ({n})',
        'fit.save_none': 'لا أتجنب شيئًا، احفظ',
        'fit.save_failed': 'تعذّر الحفظ: المتصفح يمنع التخزين في هذه الصفحة.',
        'fit.none': 'لا شيء هنا يناسب فلترك.',
        'fit.show_all': 'اعرض الكل',
        // After a rating is saved (js/export.js savedNote)
        'saved.title': 'حُفظ تقييمك ✓',
        'saved.match': 'تقييمك يوافق الزوار في {k} من {n} فئات',
        'saved.first': 'تظهر نتيجة الزوار بعد 3 تقييمات',
        'saved.link': 'صفحة العمل وتقييم الزوار',
    },
    en: {
        'card.default.title': 'Title',
        'card.default.genre': 'Genre',
        'card.loading': 'Loading…',
        'card.translating': 'Translating…',
        'card.book_published': 'Published {year}',
        'manual.ph.title': 'Type the title',
        'manual.ph.synopsis': 'Write a short synopsis…',
        'manual.ph.stats': 'Length',
        'manual.ph.genres': ['Genre 1', 'Genre 2', 'Genre 3'],
        'manual.image.upload': 'Upload image',
        'manual.image.change': 'Change image',
        'ratings.title.manual': '<span class="label-white">Content</span>',
        'ratings.title.type': '<span class="label-green">{type}</span> <span class="label-white">content</span>',
        'ratings.level.group': '{category} level',
        'level.3': 'Passing', 'level.2': 'Recurring', 'level.1': 'Core',
        'finish.q': 'Did you finish it?',
        'finish.yes': 'Yes', 'finish.no': 'No',
        'finish.note.no': 'Your rating will show as preliminary.',
        'badges.locked': 'Badges are for raters who finished the work.',
        'finish.required': 'Answer this before exporting.',
        'prelim.mark': 'Preliminary rating',
        'finish.ongoing': 'Ongoing',
        'finish.hint': '"Ongoing": still coming out, and you\'re up to its latest release.',
        'finish.q.airing': 'Are you up to its latest release?',
        'finish.note.ongoing': 'The card will show that the work is ongoing.',
        'ongoing.mark': 'Ongoing',
        'check.empty.title': 'No category marked',
        'check.empty.q': 'Is the work free of every category?',
        'check.empty.yes': 'Yes, it has none of them',
        'check.empty.note': 'If so, your rating counts as "clean" on the work\'s page.',
        'check.back': 'Go back',
        'hint.kufr': 'Gods, worship, mocking religion', 'hint.sex': 'Sex shown or made clear',
        'hint.nudity': 'Revealing or skin-tight clothes', 'hint.vices': 'Alcohol, betting, seduction',
        'hint.magic': 'Spells, rituals, fortune-telling', 'hint.lgbt': 'Same-sex romance, cross-dressing',
        'hint.gore': 'Blood, gore, torture', 'hint.addiction': 'Pulls you back every day',
        'hint.lootbox': 'Random pulls for real money', 'hint.p2w': 'Purchases with real money',
        'search.no_results': 'No results',
        'comic.manga': 'Manga', 'comic.manhwa': 'Manhwa', 'comic.manhua': 'Manhua', 'comic.novel': 'Light novel', 'comic.comic': 'Comic',
        'credit.game': 'Game data: RAWG', 'credit.manga': 'Comics data: Comic Vine',
        'search.busy': 'Search is busy, try again in a minute',
        'search.failed': "Search didn't work, try again",
        'search.offline': 'No internet connection',
        'preview.ready': '{ratio} · ready to export',
        'preview.title': 'Card preview',
        'preview.close': 'Close preview',
        'actions.export': 'Export',
        'actions.copy': 'Copy',
        'actions.exporting': 'Exporting…',
        'actions.error': 'Export failed',
        'actions.copying': 'Copying…',
        'actions.copied': 'Copied ✓',
        'actions.copy_failed': 'Copy failed',
        'export_popup.done': 'Done',
        'export_popup.title': 'Your card is ready to share',
        'export_popup.share': 'Share',
        'export_popup.hold_to_save': 'Press and hold the image to save it',
        'export_popup.or_hold_to_save': 'Or press and hold the image to save it',
        'share.caption': 'My rating of "\u2068{title}\u2069" #CCCC',
        'share.caption_untitled': '#CCCC',
        'share.caption_title': 'My rating of "\u2068{title}\u2069"',
        'share.caption_score': 'My score: {score}/10 #CCCC',
        'share.copied_hint': 'Image copied, paste it into your post',
        'share.post_x': 'Post on X',
        'share.copy_text': 'Copy text',
        'share.text_copied': 'Text copied ✓',
        'share.close': 'Close',
        'guide.section_fallback': 'Section {n}',
        'list.sep': ', ',
        'intro.title': 'Start with a work you know',
        'intro.tagline': 'Rate works by what they contain,<br>not by age',
        'intro.steps': [
            ['Pick a type and search for a title', 'Anime · Comics · Movie · TV · Game · Book'],
            ['Add what it contains and set each level', "And mark what it's free of"],
            ['Export the card and share it', 'Landscape or portrait, with your name and score'],
        ],
        'intro.levels': 'Levels:',
        'fit.yes': 'Suits you',
        'fit.no': 'Contains {cats}',
        'fit.maybe': 'Unsure: {cats}',
        'fit.join': ', ',
        'fit.yes_detail': "None of what you avoid, by visitors' ratings.",
        'fit.maybe_detail': 'Visitors haven\'t agreed on it yet.',
        'fit.by': 'By your filter: no {cats}',
        'fit.by_none': 'Your filter is empty: you avoid nothing',
        'fit.edit': 'Edit',
        'fit.set': "Pick what you avoid, and every work will say whether it suits you",
        'fit.set_work': 'Does it suit you? Pick what you avoid and we\'ll tell you',
        'fit.mine': 'Only what suits me',
        'fit.save': 'Save my filter ({n})',
        'fit.save_none': 'I avoid nothing, save',
        'fit.save_failed': "Couldn't save: this browser blocks storage on this page.",
        'fit.none': 'Nothing here suits your filter.',
        'fit.show_all': 'Show all',
        'saved.title': 'Your rating is saved ✓',
        'saved.match': 'You agree with visitors on {k} of {n} categories',
        'saved.first': "Visitors' result shows after 3 ratings",
        'saved.link': "Work page and visitors' ratings",
    },
};

// t('key') or t('key', { name: value }) — fills {name} placeholders
export function t(key, vars) {
    let s = STRINGS[LANG][key];
    if (s === undefined) s = STRINGS.ar[key];
    if (typeof s !== 'string' || !vars) return s;
    return s.replace(/\{(\w+)\}/g, (m, k) => (k in vars ? vars[k] : m));
}

// Every value a placeholder can have in either language, e.g. both "Loading…"
// texts, so text saved under one language is still recognised.
export const allValues = (key) => [STRINGS.ar[key], STRINGS.en[key]];

// "24 episodes" / "24 حلقة" for the length pill on the card.
const UNITS = {
    ar: {
        episode: { s1: 'حلقة واحدة', s2: 'حلقتان', p3_10: 'حلقات', p11: 'حلقة' },
        chapter: { s1: 'فصل واحد', s2: 'فصلان', p3_10: 'فصول', p11: 'فصل' },
        issue:   { s1: 'عدد واحد', s2: 'عددان', p3_10: 'أعداد', p11: 'عدد' },
        volume:  { s1: 'مجلد واحد', s2: 'مجلدان', p3_10: 'مجلدات', p11: 'مجلد' },
        minute:  { s1: 'دقيقة واحدة', s2: 'دقيقتان', p3_10: 'دقائق', p11: 'دقيقة' },
        hour:    { s1: 'ساعة واحدة', s2: 'ساعتان', p3_10: 'ساعات', p11: 'ساعة' },
        page:    { s1: 'صفحة واحدة', s2: 'صفحتان', p3_10: 'صفحات', p11: 'صفحة' },
    },
    en: {
        episode: ['episode', 'episodes'],
        chapter: ['chapter', 'chapters'],
        issue:   ['issue', 'issues'],
        volume:  ['volume', 'volumes'],
        minute:  ['min', 'min'],
        hour:    ['hour', 'hours'],
        page:    ['page', 'pages'],
    },
};

export function formatCount(count, unit) {
    const num = parseFloat(count);
    if (!num || isNaN(num)) return '';
    if (EN) {
        const w = UNITS.en[unit];
        return w ? `${num} ${num === 1 ? w[0] : w[1]}` : `${num}`;
    }
    // Arabic: 1 and 2 have their own words, 3–10 take the plural, 11+ the singular
    const w = UNITS.ar[unit];
    if (!w) return `${num}`;
    if (num % 1 !== 0) return `${num} ${w.p11}`;
    if (num === 1) return w.s1;
    if (num === 2) return w.s2;
    const lastTwo = num % 100;
    if (lastTwo >= 3 && lastTwo <= 10) return `${num} ${w.p3_10}`;
    return `${num} ${w.p11}`;
}
