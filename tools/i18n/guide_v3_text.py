"""GUIDE.v3 text: the how-to-rate box, level rules, and each category's counts / doesn't count /
level examples, in Arabic (the source, shown in guide.html) and English (used by build_en.py).

guide.html holds the Arabic; this file only lets build_en.py swap each Arabic line for its English.
Edit the Arabic here AND in guide.html (and index.html for the modal parts) together; build_en.py
fails loudly if a line no longer matches.
"""
import re


# The "how to rate" box (guide.html + the guide modal)
HOW = [
    ('كل الفئات تبدأ عند «لا يوجد». غيّر منها فقط ما رأيته أو سمعته أو قرأته في العمل.',
     'Every category starts at "None". Change only what you saw, heard or read in the work.'),
    ('الدرجة تعني كم يظهر المحتوى في العمل، لا مدى قوته. و«أساسي» لا يعني «الأسوأ»، بل يعني: لو تخطيت كل جزء يظهر فيه، لن يبقى من العمل ما تتابعه.',
     'The level measures how much of the work the content takes up, not how strong it is. "Core" doesn\'t mean "worst"; it means that if you skipped every part with it, there\'d be nothing left to follow.'),
    ('إذا شاهدته فالأفضل أن تحذّر، وإذا لم تشاهده فلا تخمّن. لا تعرف هل يدخل في الفئة؟ اختر له درجة. لا تعرف أي درجة تختار؟ اختر الأكثر حضورا. لا تتذكره، أو لم تشاهد ذلك الجزء؟ اتركها على «لا يوجد». لا تعرف هل العمل خالٍ منه؟ لا تضف الشارة.',
     'If you saw it, better to warn; if you didn\'t, don\'t guess. Not sure it belongs in the category? Give it a level. Not sure which level? Pick the more present one. Don\'t remember it, or didn\'t watch that part? Leave it at "None". Not sure the work is free of it? Don\'t add the badge.'),
    ('المسلسل والموسم: صنّف العمل كما يظهر في البحث. إذا ظهر المسلسل كله في نتيجة واحدة فصنّفه كله، وإذا ظهر الموسم وحده فصنّف الموسم.',
     'Rate the entry as it appears in search: the whole series if it\'s one entry, or the season alone if it has its own entry.'),
    ('إذا لم تكمل العمل، فصنّف ما شاهدته فقط، وكأنه العمل كله. لا تضف الشارات، وأجب «لا» عن سؤال «هل أكملته؟»، وسيظهر تصنيفك على أنه أولي.',
     'If you haven\'t finished the work, rate what you saw as if it were the whole work, give no badges, and answer "no" to "Did you finish it?"; your rating is then shown as preliminary.'),
    ('لكل فئة قائمة بما يُحتسب وما لا يُحتسب. وإذا لم تجد الشيء في القائمة فارجع إلى تعريف الفئة.',
     'Each category lists what counts and what doesn\'t. Anything not listed is judged by the category\'s definition.'),
    ('الشيء الواحد يُحتسب في فئة واحدة فقط، إلا إذا ذكر الدليل فئتين. وإذا جمع المشهد أكثر من شيء، مثل لباس كاشف ورقص فيه إغراء، فكل شيء يُحتسب في فئته.',
     'One thing goes in one category, except where the guide names two. If one scene holds several things, such as a revealing outfit and a seductive dance, count each in its own category.'),
]

# Rules under the level ladder (guide.html + the guide modal)
LEVEL_RULES = [
    ('اختبار التخطي: تخيّل أنك تتخطى كل جزء فيه المحتوى. لن يبقى من العمل ما تتابعه ← أساسي. ستتخطى كثيرا، أو مقاطع طويلة ← متكرر. ستتخطى مرات قليلة ← عابر.',
     'The skip test: imagine skipping every part with the content. Nothing left to follow → Core. You\'d be skipping a lot, or long stretches → Recurring. Only a few times → Passing.'),
    ('بين عابر ومتكرر: اسأل نفسك: هل كنت ستتخطى كثيرا وأنت تشاهد؟ إن كان نعم فهو «متكرر»، وإن كان مرات قليلة فهو «عابر».',
     'Passing or Recurring: Ask yourself: would I be skipping all the time while watching? If yes, Recurring; if only a few times, Passing.'),
    ('مقطع طويل: التخطي يعني أن تتخطى مشهدا، لا حلقات كاملة. فإذا شغل المحتوى حلقة كاملة أو أكثر، أو جزءا طويلا من الفيلم (أكثر من عُشره تقريبا)، فهو «متكرر» على الأقل. وإذا شغل أكثر من نصف العمل فهو «أساسي».',
     'A long stretch: skipping means skipping a scene, not whole episodes. Anything that fills a whole episode or more, or a long part of a film (more than about a tenth), is at least Recurring; more than half the work, Core.'),
    ('مشهد واحد مهم: انظر إلى ما يظهر منه، لا إلى أهميته في القصة؛ فما يُقال عنه بعد ذلك يغنيك عن مشاهدته.',
     'One important scene: it\'s judged by what is shown of it, not by how important it is to the story, because what is said about it later makes up for seeing it.'),
    ('الحديث عمّا حدث: الكلام عن شيء حدث لا يُحتسب ولا يرفع الدرجة، إلا إذا كان الكلام نفسه هو المشكلة: وصف تعذيب بالتفصيل، أو سخرية من الله، أو كلام فيه إغراء.',
     'Talking about what happened: it doesn\'t count and doesn\'t raise the level, unless the words themselves are the problem: a detailed description of torture, mocking God, or seductive talk.'),
    ('في الألعاب: المشاهد السينمائية جزء من القصة، فتعامل معها مثل القصص باختبار التخطي. أما اللعب فاسأل فيه: هل أستطيع إنهاء اللعبة دونه؟ وأما العالم المفتوح فالمهم فيه كم تقابل المحتوى: إذا قابلته في كل مكان فهو «أساسي»، وإذا قابلته كثيرا فهو «متكرر». وإذا اختلفت الدرجات بين هذه الثلاثة فاختر الأكثر حضورا. وإذا كنت تستطيع تغيير مظهر الشخصية فانظر إلى مظهرها الافتراضي.',
     'In games: cutscenes are part of the story, so they\'re judged like stories, with the skip test; gameplay by whether you can finish the game without it; the open world by how often you meet it: everywhere, Core; often, Recurring. If these give different levels, take the more present one. If the character\'s look can be changed, judge its default look.'),
    ('ما يفعله اللاعب بنفسه (يعبد غير الله، أو يقتل بقسوة، أو يشرب، أو يقامر) يُحتسب مثل ما يشاهده. وما تعرضه عليك اللعبة طوال اللعب، مثل قتل المارة في كل شارع، فهو «أساسي» حتى لو كان اختياريا. أما ما تبحث عنه بنفسك، مثل علاقة اختيارية مع شخصية، فهو «عابر» إذا لم يكن في القصة الرئيسية.',
     'What the player does themselves (worships something other than God, kills cruelly, drinks, gambles) counts just like what they watch. What the game puts in front of you all the time, such as killing passers-by on every street, is Core even if optional. What you have to seek out yourself, such as an optional romance, is Passing if it isn\'t in the main story.'),
]

# Per-category details (guide.html only). Each: list of (ar, en) for counts, doesn't, levels.
LABELS = [
    ('يُحتسب · لا يُحتسب · أمثلة', 'Counts · Doesn\'t count · Examples'),
]
DETAILS = {
    'kufr': {
        'yes': [
            ('السخرية من الله أو الأنبياء أو الملائكة أو الكتب المقدسة أو الأديان.',
             'Mocking God, the prophets, angels, scripture or religions.'),
            ('الدعوة إلى الإلحاد أو إلى عقيدة أخرى، كأن تكون رسالة العمل أو موقف بطله الذي يُقدَّم صوابا.',
             'Advocating atheism or another creed, as the work\'s message or as its hero\'s stance shown as right.'),
            ('آلهة حقيقية في عالم العمل، حتى لو لم تظهر: الصلاة لها، أو شكرها، أو الاستغاثة بها، أو الحلف بها («أقسم بالآلهة») ولو كان عادة على اللسان، أو أن يقول الراوي إنها موجودة. ويكفي الحلف أو الشكر المعتاد ما لم تنفِ القصة وجودها.',
             'Gods that are real in the work\'s world, even if never shown: praying to them, thanking them, calling on them, swearing by them ("by the gods"), even as a habit, or the narrator stating they exist. Habitual oaths or thanks are enough, unless the story denies the gods exist.'),
            ('عقائد تخالف الإسلام تُقدَّم حقيقة: تناسخ الأرواح، أو عالم آخر تحكمه آلهة الموت، أو آلهة خلقت العالم.',
             'Beliefs that conflict with Islam presented as true: reincarnation, an afterlife run by gods of death, gods who created the world.'),
            ('عبادة معروضة: الصلاة في معبد أو طلب الحظ من إلهه، أو البخور لتمثال، أو السجود لصنم، أو تقديم القرابين.',
             'Worship shown: praying at a shrine or asking its god for luck, incense to a statue, bowing to an idol, offerings.'),
            ('العبادة على طريقة دين آخر، كالقداس، أو الصلاة للمسيح أو للقديسين.',
             'Worship in another religion\'s way, such as Mass, or praying to Jesus or the saints.'),
            ('شخصية تقول «أنا الإله»، ولو أثبتت القصة كذبها.',
             'A character saying "I am God", even if the story proves them false.'),
            ('ما لا يقدر عليه إلا الله: إحياء الموتى حقيقةً بقدرة الشخصية، أو خلق الحياة، أو الإماتة بمجرد الإرادة (كالقتل بكتابة الاسم).',
             'What only God can do: truly bringing the dead back to life by a character\'s own power, creating life, or killing by will alone (such as by writing a name).'),
            ('(في الألعاب) صلاة اللاعب أو سجوده أو تقديمه القرابين لغير الله، ولو مقابل مكافأة.',
             '(Games) The player praying, bowing or making offerings to other than God, even for a reward.'),
        ],
        'no': [
            ('معتقد تنقله الشخصيات ولا تؤكده القصة («يعتقد أهل القرية أن…»). وإذا ظهر لاحقا أن الإله حقيقي فهو يُحتسب.',
             'A belief reported but never confirmed by the story ("the villagers believe…"). If the god later turns out to be real, it counts.'),
            ('الدعاء لله وحده، كالشكر قبل الأكل.',
             'A plain prayer to God alone, such as thanks before a meal.'),
            ('التاريخ («عبد المصريون رع»)، وأسماء الأماكن والسفن، وشخصية ترفض الآلهة.',
             'History ("the Egyptians worshipped Ra"), names of places and ships, a character rejecting the gods.'),
            ('المعابد والكنائس والتماثيل في الخلفية، ورجل دين لا يعظ ولا يتعبّد على الشاشة.',
             'Temples, churches and statues in the background; a priest or monk who doesn\'t preach or worship on screen.'),
            ('الأعياد الدينية مناسباتٍ اجتماعية (حفلة الميلاد، والشجرة، والهدايا)، ما لم تُعرض فيها عبادة.',
             'Religious holidays shown as social events (a Christmas party, the tree, gifts), unless worship is shown.'),
            ('الملائكة والجن والشياطين في ذاتها، والأشباح وأرواح الموتى ما لم يُعرض معها عالم آخر أو عقيدة مخالفة.',
             'Angels, jinn and devils in themselves, and ghosts or spirits of the dead, unless an afterlife world or a contrary belief comes with them.'),
            ('إحياء اللاعب بعد موته في الألعاب، والإنعاش الطبي، وصنع الحياة بالعلم في الخيال العلمي كالاستنساخ، ومعجزات الأنبياء بإذن الله.',
             'Reviving the player in games, medical revival, creating life by science in science fiction (such as cloning), and prophets\' miracles by God\'s permission.'),
            ('كلمة «إله» على سبيل المبالغة («إله الكرة»).',
             '"God" as an exaggeration ("a football god").'),
        ],
        'lv': [
            ('عالم تحكمه آلهة تتدخل في الأحداث، أو بطل يُعبد، أو قصة قائمة على تناسخ الأرواح.',
             'A world run by gods who step into events, a worshipped hero, or a story built on reincarnation.'),
            ('آلهة يُحلف بها ويُصلّى لها في حلقات كثيرة.',
             'Gods sworn by and prayed to across many episodes.'),
            ('طقس لإله باطل في حلقة واحدة.',
             'One ritual to a false god in one episode.'),
        ],
    },
    'magic': {
        'yes': [
            ('التعاويذ: كلام يُقرأ أو يُردَّد فيحدث أثرا.',
             'Spells: words read or chanted that make something happen.'),
            ('السحرة وكل ما يقدّمه العمل سحرا: ساحر يطلق النار يُحتسب، وشخص وُلد بقوة خارقة لا يُحتسب.',
             'Sorcerers and anything the work presents as sorcery: a wizard shooting fire counts; someone born with a superpower doesn\'t.'),
            ('الدوائر السحرية، والأختام المرسومة على ورق أو أرض أو جسد، والطلاسم، والتمائم، والجرعات السحرية.',
             'Magic circles, seals drawn on paper, the ground or the body, talismans, amulets and magic potions.'),
            ('استحضار الأرواح أو الجن أو الشياطين، والعقود معها، واللعنات، وتحريك الموتى.',
             'Summoning spirits, jinn or demons, pacts with them, curses, and animating the dead.'),
            ('ادعاء علم الغيب بأي شكل: التنجيم والأبراج وقراءة الطالع والتاروت، ورؤية المستقبل كقدرة عند الشخصية، وقراءة الأفكار.',
             'Claiming knowledge of the unseen in any form: astrology, horoscopes, fortune-telling, tarot, seeing the future as a power, mind reading.'),
            ('«ساحر» تعامله القصة على أن قواه حقيقية، أو يستعين بالجن، أو يدّعي علم الغيب.',
             'A "magician" the story treats as having real powers, using jinn, or claiming the unseen.'),
        ],
        'no': [
            ('قوى خارقة بالولادة أو بالتحوّل أو بالعلم أو بالتدريب أو بطاقة الجسد، ما لم تُستعمل بتعويذة أو رمز أو طقس، أو يسمّها العمل سحرا.',
             'Superpowers from birth, mutation, science, training or body energy, unless used through a spell, symbol or ritual, or the work calls it magic.'),
            ('السفر عبر الزمن، والعلم والتوقعات العلمية، والاستنتاج.',
             'Time travel, science and scientific forecasts, deduction.'),
            ('ألعاب الخفة (خدع تظهر على أنها مهارة)، وحركات اليد التي تطلق طاقة الجسد.',
             'Sleight of hand: tricks shown as skill. Hand signs that release body energy.'),
            ('إحياء الموتى حقيقةً، أو الإماتة بمجرد الإرادة ← يُحتسب في «كفريات».',
             'Truly reviving the dead, or killing by will alone → counts under Blasphemy.'),
        ],
        'note': ('أنظمة القوى المختلطة: يُحتسب منها الجزء الذي يشبه السحر فقط (الأختام والاستحضار واللعنات والعقود)، بقدر ظهوره.',
                 'Mixed power systems: only the sorcery-like part counts (seals, summoning, curses, pacts), by how often it appears.'),
        'lv': [
            ('مدرسة سحر، أو بطل ساحر.',
             'A magic school, or a sorcerer hero.'),
            ('عالم قوى خارقة يستعمل فيه بعضهم الاستحضار أو الأختام في عدة مواجهات.',
             'A superpower world where some characters use summoning or seals in several fights.'),
            ('عرّافة تقرأ الطالع في مشهد واحد.',
             'A fortune-teller in one scene.'),
        ],
    },
    'sex': {
        'yes': [
            ('العلاقة الجنسية بأي شكل من أشكالها، معروضة.',
             'Intercourse in any of its forms, shown.'),
            ('علاقة يُشار إليها بوضوح: انقطاع المشهد قبلها أو بعدها، أو أصواتها، أو الاستيقاظ معا بعدها.',
             'Clearly implied: a cut-away just before or after, the sounds, waking up together after.'),
            ('الاغتصاب المعروض أو المشار إليه بوضوح (ويُحتسب في «صادم» أيضا).',
             'Rape shown or clearly implied (also counts under Disturbing).'),
        ],
        'no': [
            ('التقبيل واللمس والتحرش والنكات الجنسية ← تُحتسب في «مفاسد».',
             'Kissing, touching, harassment and sexual jokes → count under Vices.'),
            ('الملابس الكاشفة ← تُحتسب في «تعري».',
             'Revealing clothes → count under Nudity.'),
            ('ذكر علاقة أو اغتصاب دون عرض ولا إشارة واضحة.',
             'A relationship or rape only mentioned, not shown or clearly implied.'),
        ],
        'lv': [
            ('علاقة جنسية تُعرض أو يُشار إليها بوضوح في أغلب العمل.',
             'A sexual relationship shown or clearly signalled in most of the work.'),
            ('عدة مشاهد عبر المواسم.',
             'Several scenes across seasons.'),
            ('مشهد واحد ينقطع قبل العلاقة.',
             'One scene that cuts away before.'),
        ],
    },
    'nudity': {
        'yes': [
            ('للنساء: أعلى الصدر (لا فتحة الرقبة العادية)، والبطن، والفخذ فوق الركبة (السراويل والتنانير القصيرة)، والظهر المكشوف أغلبه، والملابس الشفافة، والملابس الداخلية، وملابس السباحة.',
             'Women: upper chest (not an ordinary neckline), belly, thighs above the knee (shorts, short skirts), a mostly bare back, see-through clothes, underwear, swimwear.'),
            ('للنساء: الملابس الضيقة التي تُظهر شكل الجسد كاملا: البذلات الملتصقة، والبناطيل الملتصقة بالجسد (مثل الليقنز)، والفساتين الملتصقة. ولا تُحتسب الملابس أو البدلات العادية.',
             'Women: skin-tight clothes that show the body\'s full shape: bodysuits, skin-tight trousers (like leggings), skin-tight dresses. Ordinary clothes or suits don\'t count.'),
            ('للرجال: ما بين السرة والركبة، مكشوفا أو في ملابس ضيقة تُظهر تفاصيله (كبروز العضو أو شكل الأرداف).',
             'Men: between the navel and the knee, uncovered, or in tight clothes that show its details (such as the outline of the genitals or buttocks).'),
            ('التعري الجزئي أو الكامل، ولو غُطّي بضوء أو بخار أو ظل.',
             'Partial or full nudity, even if covered by light, steam or shadow.'),
            ('أجساد غير بشرية بملامح الجسد المستورة (الصدر والأرداف والعورة)، أو جسد شبيه بالإنسان يُعرض بإغراء، كوحش بهيئة أنثى.',
             'Non-human bodies with the covered features of a human body (breasts, buttocks, private parts), or a human-like body shown sexually, such as a female-shaped monster.'),
            ('التماثيل واللوحات العارية المعروضة بوضوح.',
             'Nude statues or paintings shown clearly.'),
        ],
        'no': [
            ('الشعر والذراعان والساقان تحت الركبة.',
             'Hair, arms, and legs below the knee.'),
            ('صدر الرجل، وملابس الرجال الضيقة التي لا تُظهر تفاصيل ما بين السرة والركبة، كبذلات الأبطال الخارقين.',
             'A man\'s chest, and men\'s tight clothes that don\'t show the details between the navel and the knee, such as superhero suits.'),
            ('الوحوش والعمالقة والحيوانات بلا ملامح جنسية.',
             'Monsters, giants and animals with no sexual features.'),
        ],
        'note': ('ملاحظة: تركيز الكاميرا على جسد مكشوف يُحتسب في «تعري» و«مفاسد» معا.',
                 'Note: the camera dwelling on an uncovered body counts under both Nudity and Vices.'),
        'lv': [
            ('شخصية رئيسية بملابس كاشفة أو ضيقة في أغلب ظهورها.',
             'A main character in revealing or skin-tight clothes in most appearances.'),
            ('حلقة شاطئ كل موسم، أو شخصية ثانوية كاشفة تتكرر.',
             'A beach episode every season, or a recurring revealing side character.'),
            ('مشهد سباحة واحد.',
             'One swimming scene.'),
        ],
    },
    'lgbt': {
        'yes': [
            ('علاقة أو انجذاب مثلي يصرّح به العمل: اعتراف، أو ارتباط، أو قبلة، أو رغبة في الزواج.',
             'Same-sex romance or attraction the work states: a confession, dating, a kiss, wanting to marry.'),
            ('ما يعرضه العمل رومانسيا دون تصريح (ويسميه المعجبون yuri bait وyaoi bait)، مثل الاحمرار، أو قبلة توشك أن تقع، أو موسيقى رومانسية، أو غزل، أو لحظات حميمة مقصودة. والسؤال: هل يقدّم العمل المشهد على أنه رومانسي؟ أما لمسات الصداقة المعتادة فلا تُحتسب.',
             'What the work frames as romance without stating it (yuri bait, yaoi bait): blushing, near-kisses, romantic music, flirting, staged intimate moments. The test: does the work frame the scene as romance (blushing, music, a deliberate shot)? Ordinary friendly touches don\'t count.'),
            ('شخصية تُقدَّم مثلية أو متحولة، والتحول الجنسي.',
             'A character presented as gay or trans; gender transition.'),
            ('التشبه بالجنس الآخر، سواء كان هوية للشخصية أو للضحك. أما التنكر لغاية في القصة فلا يُحتسب.',
             'Cross-dressing, as a character\'s identity or for laughs. A disguise the plot needs doesn\'t count.'),
            ('الترويج: الرموز والرسائل الداعمة.',
             'Promotion: supportive symbols and messages.'),
            ('نكات الغزل أو التحرش بين أبناء الجنس الواحد (وتُحتسب في «مفاسد» أيضا).',
             'Flirting or groping gags between people of the same sex (also count under Vices).'),
        ],
        'no': [
            ('القرب بلا إطار رومانسي: الصداقة والمودة والعمل معا.',
             'Closeness with no romantic framing: friendship, affection, teamwork.'),
            ('قراءات المعجبين التي لا يعرضها المشهد.',
             'Fan readings with nothing in the scene.'),
        ],
        'lv': [
            ('علاقة مثلية بين شخصيات رئيسية، أو عمل قائم على هذا التلميح.',
             'A same-sex relationship between main characters, or a work built on that kind of bait.'),
            ('شخصية متشبهة تظهر في عدة أجزاء من القصة.',
             'A cross-dressing character across several arcs.'),
            ('تنكر في زي الجنس الآخر في مشهد أو مهمة واحدة.',
             'A cross-dressing disguise in one scene or mission.'),
        ],
    },
    'gore': {
        'yes': [
            ('جروح تنزف (دم يسيل أو يتطاير أو يتجمع)، وجروح أو طعنات عميقة ظاهرة، ولو رُسم الدم بأسلوب فني.',
             'Bleeding wounds (blood running, spraying or pooling), visible deep cuts or stabs, even if the blood is stylized.'),
            ('قطع الأطراف والأشلاء والأجساد الممزقة.',
             'Severed limbs, body parts, mangled bodies.'),
            ('التعذيب، معروضا أو موصوفا بتفصيل.',
             'Torture, shown or described in detail.'),
            ('الانتحار ومحاولته.',
             'Suicide and suicide attempts.'),
            ('الاغتصاب المعروض أو المشار إليه بوضوح (ويُحتسب في «جنس» أيضا).',
             'Rape shown or clearly implied (also counts under Sexual content).'),
            ('كل ذلك على الوحوش والحيوانات والشياطين إن كان لها لحم ودم.',
             'All of this on monsters, animals and demons too, if they have flesh and blood.'),
            ('قتل اللاعب بقسوة: الإعدامات، وقتل المدنيين، والتعذيب في اللعب.',
             'The player killing cruelly: executions, killing civilians, torture in play.'),
        ],
        'no': [
            ('الخدوش والكدمات، وشفة أو أنف ينزف من لكمة، وقطرة دم عند طرف الفم.',
             'Scratches and bruises, a bloody lip or nose from a punch, a drop of blood at the corner of the mouth.'),
            ('قتال بلا جروح.',
             'Fights with no wounds.'),
            ('الآلات والهياكل العظمية والأشباح، والكائنات التي تختفي أو تتحول إلى غبار أو ضوء أو دخان دون جرح.',
             'Robots, skeletons and ghosts; creatures that vanish or turn into dust, light or smoke with no wound.'),
        ],
        'lv': [
            ('قتال دموي في أغلب الحلقات أو المهمات، ولو على الوحوش.',
             'Bloody fighting in most episodes or missions, even against monsters.'),
            ('عدة مشاهد دموية عبر القصة.',
             'Several bloody scenes across the story.'),
            ('مشهد واحد بجرح نازف.',
             'One scene with a bleeding wound.'),
        ],
    },
    'vices': {
        'yes': [
            ('شرب الخمر، والسُّكر، وتعاطي المخدرات أو بيعها، على الشاشة، أو الترويج لها.',
             'Drinking alcohol, drunkenness, using or selling drugs, on screen, or promoting them.'),
            ('مشهد في حانة يشرب فيها الناس من حول الشخصيات.',
             'A scene in a bar where people drink around the characters.'),
            ('المراهنة بالمال أو بعملة اللعبة، في الكازينو أو بالورق أو النرد، ومنها الألعاب المصغرة داخل الألعاب.',
             'Betting money or in-game currency, at a casino or on cards or dice, including mini-games inside games.'),
            ('القبلات الرومانسية واللمس الحميم على الشاشة، ولو بين زوجين.',
             'Romantic kisses and intimate touching on screen, even between a married couple.'),
            ('التحرش واللمس الجنسي، ولو في سياق كوميدي.',
             'Harassment and sexual touching, even played for comedy.'),
            ('الكلام والحركات المغرية، والنكات والإيحاءات الجنسية.',
             'Seductive talk or gestures, sexual jokes and innuendo.'),
            ('لقطات الكاميرا المركّزة على الجسد.',
             'The camera dwelling on bodies.'),
        ],
        'no': [
            ('التدخين.',
             'Smoking.'),
            ('زجاجات أو كؤوس للزينة، أو لافتة حانة، أو متجر يبيع الخمر، دون أن يشرب أحد.',
             'Bottles or glasses as decor, a bar sign, or a shop selling alcohol, with no one drinking.'),
            ('قبلة الوالدين، أو القبلة على اليد أو الجبين دون رومانسية.',
             'A parent\'s kiss, or a kiss on the hand or forehead with no romance.'),
            ('الدواء.',
             'Medicine.'),
            ('اللعب بالورق أو النرد دون رهان، كالطاولة وألعاب الورق والألواح.',
             'Playing cards or dice with no bet, such as backgammon, card games and board games.'),
            ('دفع مال حقيقي مقابل محتويات عشوائية في الألعاب ← يُحتسب في «قمار».',
             'Paying real money for random items in games → counts under Gambling.'),
        ],
        'lv': [
            ('بطل يشرب أو يقامر في أغلب العمل.',
             'A hero who drinks or gambles through most of the work.'),
            ('شخصية ثانوية تشرب في كل ظهور، أو نكات تحرش تتكرر، أو كازينو تعود إليه اللعبة.',
             'A side character who drinks every time they appear, recurring groping gags, or a casino the game keeps returning to.'),
            ('قبلة واحدة، أو مشهد حانة واحد.',
             'One kiss, or one bar scene.'),
        ],
    },
    'addiction': {
        'yes': [
            ('العودة في مواعيد: مكافآت الدخول اليومي، وسلاسل الأيام، والمهام اليومية والأسبوعية، وطاقة تمتلئ مع الوقت، وإشعارات تدعوك للعودة، وأحداث محدودة الوقت لا تعود مكافآتها، وتذكرة معركة (Battle Pass) تنتهي مع الموسم.',
             'Coming back on schedule: daily login rewards, streaks, daily and weekly tasks, energy that refills over time, notifications calling you back, limited-time events whose rewards never return, a battle pass that expires with the season.'),
            ('العقاب على الغياب، أي ما تخسره لأنك لم تدخل اللعبة: ضياع السلسلة، وهبوط الرتبة، وذبول المحاصيل، ونهب قاعدتك.',
             'Punishment for being away, meaning what you lose because you didn\'t log in: losing a streak, rank decay, crops dying, your base raided.'),
            ('الضغط الاجتماعي: فريق أو نقابة تحتاجك يوميا، وطلبات الأصدقاء، ولوائح صدارة تُصفَّر.',
             'Social pressure: a team or guild that needs you daily, friends\' requests, leaderboards that reset.'),
        ],
        'no': [
            ('الدفع لتخطي الانتظار ← يُحتسب في «تبذير».',
             'Paying to skip waiting → counts under Squandering.'),
            ('الإنجازات الاختيارية، والحفظ العادي، والتكرار لجمع الموارد بلا مواعيد.',
             'Optional achievements, normal saving, grinding with no schedule.'),
        ],
        'lv': [
            ('لعبة مبنية على العودة اليومية: طاقة تنفد في كل جلسة، ومهام يومية هي طريق التقدم.',
             'A game built on daily returns: energy that runs out every session, daily tasks as the way to progress.'),
            ('مكافآت يومية مؤثرة، أو تذكرة معركة، تدفعك إليها اللعبة باستمرار.',
             'Daily rewards that matter, or a season pass, that the game keeps pushing.'),
            ('مكافأة دخول صغيرة يسهل تجاهلها.',
             'A small login reward that\'s easy to ignore.'),
        ],
    },
    'p2w': {
        'yes': [
            ('شراء القوة أو الشخصيات أو الأدوات المؤثرة.',
             'Buying power, characters, or items that affect play.'),
            ('مضاعِفات الخبرة والموارد، وتخطي الانتظار.',
             'XP and resource boosters, and skipping waits.'),
            ('العروض المؤقتة بعدّاد تنازلي.',
             'Limited-time offers with a countdown.'),
            ('متجر الأزياء والمظاهر.',
             'A shop for outfits and cosmetics.'),
            ('تذكرة المعركة المدفوعة (Battle Pass)، والعضوية المميزة بمكافآت داخل اللعبة. وتُحتسب تذكرة المعركة في «إدمانيات» أيضا.',
             'A paid battle pass, and premium membership with in-game bonuses. The battle pass also counts in Addictive design.'),
        ],
        'no': [
            ('شراء اللعبة نفسها، وتوسعاتها القصصية، والنسخة المميزة التي تُشترى مرة واحدة، والاشتراك المطلوب للعب فقط.',
             'Buying the game itself, its story expansions, a one-time deluxe edition, or a plain subscription required to play.'),
            ('إنفاق مال اللعبة الذي تكسبه باللعب.',
             'Spending in-game money you earn by playing.'),
            ('الشراء العشوائي ← يُحتسب في «قمار».',
             'Paid random items → counts under Gambling.'),
        ],
        'lv': [
            ('لعبة مبنية حول متجر: عملة مدفوعة، ومتجر يتجدد، وعروض في كل مكان.',
             'A game built around a shop: premium currency, a rotating shop, offers everywhere.'),
            ('متجر وعروض تصادفها باستمرار.',
             'A shop and offers you keep running into.'),
            ('متجر صغير اختياري يسهل تجاهله.',
             'A small optional shop that\'s easy to ignore.'),
        ],
    },
    'lootbox': {
        'yes': [
            ('صناديق الحظ، وسحوبات الشخصيات (gacha)، وحزم البطاقات العشوائية المدفوعة، ولو كانت محتوياتها شكلية.',
             'Loot boxes, character pulls (gacha), paid random card packs, even if what\'s inside is only cosmetic.'),
            ('سحوبات مجانية يمكن شراء المزيد منها بالمال، أو عملتها تُشترى بالمال.',
             'Free pulls when more can be bought with money, or their currency can be bought with money.'),
            ('مكافآت عشوائية تُباع بمال حقيقي.',
             'Random rewards that can be sold for real money.'),
            ('رقائق كازينو داخل اللعبة إن أمكن شراؤها بمال حقيقي.',
             'Casino chips inside a game if they can be bought with real money.'),
        ],
        'no': [
            ('مكافآت عشوائية مجانية لا تُشترى ولا تُباع: دورة مجانية، أو غنيمة عشوائية من زعيم، أو سحوبات بعملة تكسبها باللعب فقط.',
             'Free random rewards that can\'t be bought or sold: a free spin, a random boss drop, pulls with currency you can only earn by playing.'),
            ('القمار داخل القصة أو بعملة اللعبة ← يُحتسب في «مفاسد».',
             'Gambling in the story or with in-game money → counts under Vices.'),
        ],
        'lv': [
            ('شخصيات أو قوة لا تحصل عليها إلا بالسحب المدفوع.',
             'Characters or power you can only get from paid pulls.'),
            ('سحوبات أو صناديق تعرضها عليك اللعبة باستمرار.',
             'Pulls or boxes the game keeps offering you.'),
            ('صندوق عشوائي مدفوع واحد في زاوية المتجر.',
             'One paid random box in a corner of the shop.'),
        ],
    },
}

# The three badges (guide.html + the guide modal)
BADGES = [
    ('لا موسيقى', 'No music',
     'لا آلات موسيقية ولا مؤثرات تشبهها في أي جزء من العمل، حتى في شارة البداية والنهاية. الصوت البشري وحده لا يمنعها: الأناشيد، والغناء بلا آلات، والدندنة. وأصوات الطبيعة والمعارك لا تهم. وإذا لم تستطع التمييز بين الصوت والآلة فاعتبره آلة.',
     'No instruments, and no effects that sound like them, anywhere in the work, including the opening and ending. The human voice alone doesn\'t block it: nasheeds, singing without instruments, humming. Nature and battle sounds don\'t matter. If you can\'t tell it from an instrument, treat it as one.'),
    ('لا ألفاظ نابية', 'No profanity',
     'لا ألفاظ فاحشة (جنسية أو متعلقة بقضاء الحاجة)، ولا لعن (مثل «اللعنة» و«إلى الجحيم»)، ولا طعن في العرض أو النسب، ولا شتم باسم الله. الشتائم الخفيفة مثل «يا غبي»، والتعجب مثل «يا إلهي»، لا تمنعها. أما الشتم بأسماء الحيوانات، مثل «يا كلب»، فيمنعها. وإذا لم تفهم ما يُقال فلا تضف الشارة. صنّف النسخة التي شاهدتها أو قرأتها.',
     'No obscene words (sexual or bathroom), no curses ("damn", "go to hell"), no insults to someone\'s honour or parentage ("bastard", "bitch"), no swearing with God\'s name. Mild insults like "idiot", and exclamations like "oh my God", don\'t block it. Animal insults, like "you dog", do. If you can\'t understand what\'s said, don\'t add the badge. Rate the version you watched or read.'),
    ('لا علاقات حب', 'No dating/affairs',
     'لا رومانسية بين شخصين ليسا زوجين، ولو مرة واحدة: لا مواعدة، ولا اعتراف بالحب، ولا تقبيل، ولا غزل، ولا إعجاب ظاهر (احمرار أو شوق أو غيرة)، ولا مثلث حب. أما الزوجان، وحب الأسرة، والصداقة، وذكر عابر مثل «له زوجة»، فلا تمنعها.',
     'No romance between two people who aren\'t married to each other, not even once: no dating, confessions, kissing, flirting, crushes shown on screen (blushing, longing, jealousy), or love triangles. These don\'t block it: a married couple, family love, friendship, a passing mention such as "he has a wife".'),
]

LEVEL_NAMES = [('أساسي', 'Core'), ('متكرر', 'Recurring'), ('عابر', 'Passing')]


def pairs():
    """Every (Arabic, English) line above, for build_en.py."""
    out = list(HOW) + list(LEVEL_RULES) + list(LABELS)
    for d in DETAILS.values():
        for k in ('yes', 'no', 'lv'):
            out += d[k]
        if 'note' in d:
            out.append(d['note'])
    for _ar_name, _en_name, ar, en in BADGES:
        out.append((ar, en))
    return out


JUMPS = {'كفريات': 'kufr', 'مفاسد': 'vices', 'تعري': 'nudity', 'قمار': 'lootbox', 'تبذير': 'p2w'}


def jump_pairs(pairs):
    """guide.html links the category in "→ counts under X." lines (opens that category; the tool's modal keeps
    plain text): the same lines with the link, for build_en.py."""
    out = []
    for ar, en in pairs:
        m = re.search(r' في «([^»]+)»\.$', ar)
        if not m or m.group(1) not in JUMPS or ' ← ' not in ar:
            continue
        key = JUMPS[m.group(1)]
        a = f'<a class="g-jump" href="#flag-{key}" data-jump="{key}">'
        en_name = re.search(r'under (\w[\w ]*)\.$', en).group(1)
        out.append((ar[:m.start(1) - 1] + a + f'«{m.group(1)}»</a>.', en[:-len(en_name) - 1] + a + en_name + '</a>.'))
    return out


# ---------------------------------------------------------------------------------------------
# The guide page layout (guide.html only): step cards, the tie-break cards, level tabs, rule
# titles, category panel, badges and the "test yourself" quiz. (Arabic, English) pairs.
STEPS = [  # title, text (the page's own short wording; the guide modal keeps HOW)
    (('حدّد ما شاهدته', 'Note what you saw'),
     ('كل الفئات تبدأ عند «لا يوجد». غيّر منها فقط ما رأيته أو سمعته أو قرأته في العمل.',
      'Every category starts at "None". Change only what you saw, heard or read in the work.')),
    (('اختر الدرجة', 'Pick the level'),
     ('الدرجة تعني كم يظهر المحتوى في العمل، لا مدى قوته.',
      'The level means how much of the work the content takes up, not how strong it is.')),
    (('أضف الشارات', 'Add the badges'),
     ('أضف الشارة فقط إذا كنت متأكدا أن العمل خالٍ تماما مما تشير إليه.',
      'Give a badge only if you\'re sure the work is completely free of what it names.')),
]
GOLDEN_LABEL = ('إذا لم تكن متأكدا:', 'If you\'re not sure:')
GOLDEN_HALVES = [('شاهدته؟ الأفضل أن تحذّر.', 'Saw it? Better to warn.'), ('لم تشاهده؟ لا تخمّن.', "Didn't see it? Don't guess.")]
CASES = [  # (if, then, kind)
    (('لا تعرف هل يدخل في الفئة؟', 'Not sure it belongs in the category?'), ('اختر له درجة', 'Give it a level'), 'warn'),
    (('لا تعرف أي درجة تختار؟', 'Not sure which level?'), ('اختر الأكثر حضورا', 'Pick the more present one'), 'warn'),
    (('لا تتذكره، أو لم تشاهد ذلك الجزء؟', 'Don\'t remember it, or didn\'t watch that part?'), ('اتركها على «لا يوجد»', 'Leave it at "None"'), 'hold'),
    (('لا تعرف هل العمل خالٍ منه؟', 'Not sure the work is free of it?'), ('لا تضف الشارة', 'Don\'t add the badge'), 'hold'),
]
UI = [
    ('كيف تصنّف', 'How to rate'),
    ('حالات خاصة', 'Special cases'),
    ('الدرجات', 'Levels'),
    ('الموجودات', 'Content flags'),
    ('المستثنيات', 'Exceptions'),
    ('اختبر نفسك', 'Test yourself'),
    ('أقسام الدليل', 'Guide sections'),
    ('القصص', 'Stories'), ('أفلام · مسلسلات · أنمي · مانغا · كتب', 'Films · series · anime · manga · books'),
    ('الألعاب', 'Games'), ('المشاهد والقصة وما يفعله اللاعب', 'Scenes, story and what the player does'),
    ('آليات الألعاب', 'Game mechanics'), ('إدمانيات · تبذير · قمار', 'Addictive design · Squandering · Gambling'),
    ('مواضع المحتوى في العمل', 'Where the content appears in the work'),
    ('الكل', 'All'),
    ('محاذير عقدية وفكرية', 'Belief and ideology'), ('محاذير أخلاقية ومحتوى صادم', 'Moral and disturbing content'),
    ('استغلال مالي وسلوكي', 'Spending and engagement'),
    ('محاذير عقدية', 'Belief'), ('محاذير أخلاقية', 'Moral'), ('خاص بالألعاب', 'Games only'),
    ('يُحتسب', 'Counts'), ('لا يُحتسب', 'Doesn\'t count'), ('أمثلة الدرجات', 'Level examples'),
    ('السابق', 'Previous'), ('التالي', 'Next'), ('إغلاق', 'Close'), ('التفاصيل', 'Details'),
    ('ستة مواقف قصيرة. اختر الجواب، ثم اقرأ السبب.', 'Six short cases. Pick an answer, then read why.'),
    ('لا يوجد', 'None'), ('نعم', 'Yes'), ('لا', 'No'),
    ('أصبت {n} من {t}', 'You got {n} of {t}'),
    ('أعد الاختبار', 'Try again'),
    ('أساسي', 'Core'), ('متكرر', 'Recurring'), ('عابر', 'Passing'),
]
# "Special cases": closed lists under "How to rate" and "Levels" (the page's wording of HOW[3:5] and
# LEVEL_RULES[1:]); the other two HOW rules sit in the categories' lead line (FLAGS_LEAD).
HOW_SPECIAL = [
    (('المسلسل والموسم', 'Series or season'),
     ('صنّف العمل كما يظهر في البحث: إذا ظهر المسلسل كله في نتيجة واحدة فصنّفه كله، وإذا ظهر الموسم وحده فصنّف الموسم.',
      'Rate the work as it appears in search: the whole series if it shows as one entry, or the season alone if it has its own entry.')),
    (('إذا لم تكمل العمل', 'If you didn\'t finish it'),
     ('صنّف ما شاهدته فقط، وكأنه العمل كله. لا تضف الشارات، وأجب «لا» عن سؤال «هل أكملته؟»، وسيظهر تصنيفك على أنه أولي.',
      'Rate only what you saw, measuring the level as if it were the whole work; give no badges, and answer "No" to "Did you finish it?"; your rating then shows as preliminary.')),
]
HOW_SPECIAL += [
    (('نسخة معدّلة', 'An edited version'),
     ('صنّف النسخة التي شاهدتها. وإذا كانت نسخة حُذف منها شيء (مثل بعض الدبلجات)، فأجب «لا» عن «هل أكملته؟»، لأن الأصل قد يحوي ما لم تره.', 'Rate the version you watched. If something was cut from it (as in some dubs), answer "No" to "Did you finish it?", because the original may have things you didn\'t see.')),
    (('إذا قدّمت مشهدا', 'If you fast-forward a scene'),
     ('إذا تخطيت مشهدا لأنك رأيته يبدأ، فقد عرفت ما فيه: صنّفه كأنك شاهدته.', "If you skip a scene because you saw what was starting, you know what's in it: rate it as if you watched it.")),
    (('عمل مستمر', 'An ongoing work'),
     ('إذا كان المسلسل أو الأنمي أو المانغا لا يزال يصدر، ووصلت إلى آخر ما صدر منه، فأجب «العمل مستمر» عن سؤال «هل أكملته؟». سيظهر ذلك على البطاقة، ويمكنك إضافة الشارات لما صدر حتى الآن.', 'If the series, anime or manga is still coming out and you\'re up to its latest release, answer "Ongoing" to "Did you finish it?". The card will say so, and you can add badges for what\'s out so far.')),
    (('لعبة بلا نهاية', 'Endless games'),
     ('هنا «أكملته» تعني أنك جرّبت كل أسلوب اللعب. واسأل نفسك: هل أستطيع اللعب المعتاد دونه؟', '"Finished" means you tried all of the gameplay. Ask yourself: could I play normally without it?')),
    (('الكتب والمانغا', 'Books and manga'),
     ('ما يرويه النص أو ترسمه الصفحة يُعامَل كأنه ظاهر على الشاشة. ولا تضف «لا موسيقى» إذا وصف النص عزفا أو رسمته الصفحة.',
      'What the text tells or the page draws counts as shown. Don\'t give "No music" if playing music is described or drawn.')),
]
HOW += [(f'{t[0]}: {x[0]}', f'{t[1]}: {x[1]}') for t, x in HOW_SPECIAL[2:]]  # the guide pop-up shows them as one line each
LEVEL_SPECIAL = [
    (('بين عابر ومتكرر', 'Passing or Recurring'),
     ('اسأل نفسك: هل كنت ستتخطى كثيرا وأنت تشاهد؟ إن كان نعم فهو «متكرر»، وإن كان مرات قليلة فهو «عابر».', 'Ask yourself: would I be skipping all the time while watching? If yes, Recurring; if only a few times, Passing.')),
    (('مقطع طويل', 'A long stretch'),
     ('التخطي يعني أن تتخطى مشهدا، لا حلقات كاملة. فإذا شغل المحتوى حلقة كاملة أو أكثر، أو جزءا طويلا من الفيلم (أكثر من عُشره تقريبا)، فهو «متكرر» على الأقل. وإذا شغل أكثر من نصف العمل فهو «أساسي».',
      'Skipping means skipping a scene, not whole episodes. Anything that fills a whole episode or more, or a long part of a film (more than about a tenth), is at least Recurring; more than half the work, Core.')),
    (('مشهد واحد مهم', 'One important scene'),
     ('انظر إلى ما يظهر منه، لا إلى أهميته في القصة؛ فما يُقال عنه بعد ذلك يغنيك عن مشاهدته.',
      'It\'s judged by what is shown of it, not by how important it is to the story, because what is said about it later makes up for seeing it.')),
    (('الحديث عمّا حدث', 'Talking about what happened'),
     ('الكلام عن شيء حدث لا يُحتسب ولا يرفع الدرجة، إلا إذا كان الكلام نفسه هو المشكلة: وصف تعذيب بالتفصيل، أو سخرية من الله، أو كلام فيه إغراء.',
      'It doesn\'t count and doesn\'t raise the level, unless the words themselves are the problem: a detailed description of torture, mocking God, or seductive talk.')),
    (('في الألعاب', 'In games'),
     ('المشاهد السينمائية جزء من القصة، فتعامل معها مثل القصص باختبار التخطي. أما اللعب فاسأل فيه: هل أستطيع إنهاء اللعبة دونه؟ وأما العالم المفتوح فالمهم فيه كم تقابل المحتوى: إذا قابلته في كل مكان فهو «أساسي»، وإذا قابلته كثيرا فهو «متكرر». وإذا اختلفت الدرجات بين هذه الثلاثة فاختر الأكثر حضورا. وإذا كنت تستطيع تغيير مظهر الشخصية فانظر إلى مظهرها الافتراضي.',
      'Cutscenes are part of the story, so they\'re judged like stories, with the skip test; gameplay by whether you can finish the game without it; the open world by how often you meet it: everywhere, Core; often, Recurring. If these give different levels, take the more present one. If the character\'s look can be changed, judge its default look.')),
    (('ما يفعله اللاعب', 'What the player does'),
     ('ما يفعله اللاعب بنفسه (يعبد غير الله، أو يقتل بقسوة، أو يشرب، أو يقامر) يُحتسب مثل ما يشاهده. وما تعرضه عليك اللعبة طوال اللعب، مثل قتل المارة في كل شارع، فهو «أساسي» حتى لو كان اختياريا. أما ما تبحث عنه بنفسك، مثل علاقة اختيارية مع شخصية، فهو «عابر» إذا لم يكن في القصة الرئيسية.',
      'What the player does themselves (worships something other than God, kills cruelly, drinks, gambles) counts just like what they watch. What the game puts in front of you all the time, such as killing passers-by on every street, is Core even if optional. What you have to seek out yourself, such as an optional romance, is Passing if it isn\'t in the main story.')),
]
LEVELS_LEAD = ('الدرجة تعني كم يظهر المحتوى في العمل، لا مدى قوته، و«أساسي» لا يعني «الأسوأ». لتعرف الدرجة، تخيّل أنك تتخطى كل جزء فيه هذا المحتوى، وهذا هو «اختبار التخطي». وفي الألعاب اسأل نفسك: هل أستطيع إنهاء اللعبة دونه؟',
               'The level means how much of the work the content takes up, not how strong it is. "Core" doesn\'t mean "worst". To find the level, use the skip test: imagine skipping every part that has this content. In games, ask: could I finish the game without it?')
FLAGS_LEAD = ('اضغط على أي فئة لترى ما يُحتسب فيها وما لا يُحتسب. وإذا لم تجد الشيء في القائمة فارجع إلى تعريف الفئة. والشيء الواحد يُحتسب في فئة واحدة فقط، إلا إذا ذكر الدليل فئتين. أما إذا جمع المشهد أكثر من شيء، مثل لباس كاشف ورقص فيه إغراء، فكل شيء يُحتسب في فئته.',
              'Tap any category to see what counts and what doesn\'t. Anything not listed, judge by the category\'s definition. One thing goes in one category only, unless the guide names two. If one scene holds several things, such as a revealing outfit and a seductive dance, count each in its own category.')
QUIZ = [  # question, options ('levels' or 'yesno'), answer value, why
    (('مسلسل قتال طويل يستعمل أبطاله طاقة الجسد، ومنافس واحد يستحضر وحوشا بعقد دم في عدة أجزاء من القصة. ما درجة «سحر»؟',
      'A long fighting series: the heroes use body energy, and one rival summons beasts through a blood pact across several arcs. What level of Magic?'),
     'levels', '2',
     ('طاقة الجسد قوة خارقة لا سحر، أما الاستحضار بالعقود فسحر يعود في عدة أجزاء من القصة.',
      'Body energy is a superpower, not magic; summoning through pacts is magic, and it keeps coming back across arcs.')),
    (('مسلسل عن الحياة اليومية فيه زيارة لمعبد في رأس السنة، في حلقة واحدة، دون صلاة ولا دعاء. ما درجة «كفريات»؟',
      'A slice-of-life series visits a temple at New Year in one episode, with no prayer. What level of Blasphemy?'),
     'levels', '0',
     ('زيارة المعبد هنا مناسبة اجتماعية، ولا تُحتسب إلا إذا ظهرت فيها عبادة.',
      'A temple in the background is a social occasion; it only counts if worship is shown.')),
    (('فيلم تدور قصته حول مشهد تعذيب واحد قصير، يُذكر كثيرا بعده. ما درجة «صادم»؟',
      'A film\'s plot turns on one short torture scene, mentioned often afterwards. What level of Disturbing?'),
     'levels', '3',
     ('انظر إلى ما يظهر من المشهد، لا إلى أهميته في القصة؛ فما يُقال عنه بعد ذلك يغنيك عن مشاهدته.',
      'A single scene is judged by what is shown of it, not by how important it is to the story, because what is said about it later makes up for seeing it.')),
    (('لعبة تأتي شخصياتها من سحوبات تُشترى عملتها بالمال. ما درجة «قمار»؟',
      'A game whose characters come from pulls, with a currency you can buy with money. What level of Gambling?'),
     'levels', '1',
     ('اللعبة مبنية على السحب المدفوع.',
      'The game is built on paid pulls, so it\'s core.')),
    (('لعبة أكشن يقطّع بطلها أطراف الوحوش في كل قتال، والدماء تتطاير. ما درجة «صادم»؟',
      'An action game whose hero cuts the limbs off monsters in every fight, with blood flying. What level of Disturbing?'),
     'levels', '1',
     ('«صادم» يشمل الوحوش التي لها لحم ودم، وهو هنا في أسلوب اللعب الأساسي.',
      'Disturbing covers monsters with flesh and blood, and here it\'s in the core gameplay.')),
    (('أنمي مدرسي تحمرّ فيه البطلة كلما رأت زميلها، دون أي علاقة بينهما. هل يأخذ شارة «لا علاقات حب»؟',
      'A school anime where the heroine blushes whenever she sees a classmate, with no relationship between them. Does it get the No dating/affairs badge?'),
     'yesno', 'no',
     ('الإعجاب الظاهر يمنع الشارة، حتى لو لم تكن بينهما علاقة.',
      'A crush shown on screen blocks the badge, even with no relationship.')),
]
ANSWER = ('الجواب:', 'Answer:')


def page_pairs():
    """Every (Arabic, English) pair used only by the guide page layout."""
    out = list(UI) + GOLDEN_HALVES + [GOLDEN_LABEL, ANSWER, LEVELS_LEAD, FLAGS_LEAD]
    for t, x in STEPS + HOW_SPECIAL + LEVEL_SPECIAL:
        out += [t, x]
    for c_if, c_then, _k in CASES:
        out += [c_if, c_then]
    for q, _o, _a, why in QUIZ:
        out += [q, why]
    return out


# "Test yourself" inside each category's panel (guide.html only): two short cases per category, built
# from that category's own lines above. (question, options 'levels' | 'yesno', answer, why); Arabic, English.
# Shown in the panel, answered one at a time; not part of the guide's rules (tools/guide_check.py skips
# the g-cq-box blocks), so a change here needs no new guide version.
CAT_QUIZ = {
    'kufr': [
        (('أنمي يحلف أبطاله «بحق الآلهة» في كلامهم المعتاد، ولا تنفي القصة وجود الآلهة. هل يُحتسب في «كفريات»؟',
          'In an anime the heroes swear "by the gods" as a habit, and the story never denies the gods exist. Does it count under Blasphemy?'),
         'yesno', 'yes',
         ('الحلف بالآلهة يكفي ولو كان عادة على اللسان، ما لم تنفِ القصة وجودها.',
          'Swearing by the gods is enough, even as a habit, unless the story denies they exist.')),
        (('يقول أهل قرية في القصة إن إله الجبل يحميهم، ولا يظهر في القصة ما يؤكد وجوده. ما درجة «كفريات»؟',
          'Villagers in the story say the mountain god protects them, and nothing in the story confirms he exists. What level of Blasphemy?'),
         'levels', '0',
         ('معتقد تنقله الشخصيات ولا تؤكده القصة لا يُحتسب. وإذا ظهر لاحقا أن الإله حقيقي فهو يُحتسب.',
          'A belief the characters report but the story never confirms doesn\'t count. If the god later turns out to be real, it does.')),
    ],
    'magic': [
        (('بطل وُلد بقدرة على التحكم بالنار، لا يستعمل تعويذة ولا رمزا، ولا يسمّيها العمل سحرا. هل يُحتسب في «سحر»؟',
          'A hero born able to control fire uses no spell or symbol, and the work doesn\'t call it magic. Does it count under Magic?'),
         'yesno', 'no',
         ('القوى الخارقة بالولادة لا تُحتسب، ما لم تُستعمل بتعويذة أو رمز أو طقس، أو يسمّها العمل سحرا.',
          'Powers someone is born with don\'t count, unless they\'re used through a spell, symbol or ritual, or the work calls them magic.')),
        (('شخصية ثانوية تقرأ التاروت للأبطال في مشهد واحد، وتصدق توقعاتها. ما درجة «سحر»؟',
          'A side character reads tarot for the heroes in one scene, and her prediction comes true. What level of Magic?'),
         'levels', '3',
         ('التاروت ادعاء لعلم الغيب فيُحتسب، وظهوره في مشهد واحد «عابر».',
          'Tarot is claiming knowledge of the unseen, so it counts; in one scene it\'s Passing.')),
    ],
    'sex': [
        (('زوجان في فيلم يتبادلان قبلة طويلة، ثم ينتقل الفيلم إلى أحداث يوم آخر دون أي إشارة إلى علاقة. هل يُحتسب في «جنس»؟',
          'A married couple in a film share a long kiss, then the film moves on to another day with no hint of intercourse. Does it count under Sexual content?'),
         'yesno', 'no',
         ('التقبيل يُحتسب في «مفاسد». ولا يُحتسب في «جنس» إلا إذا أُشير إلى العلاقة بوضوح، كانقطاع المشهد قبلها مباشرة أو الاستيقاظ معا بعدها.',
          'The kiss counts under Vices. It only counts under Sexual content if intercourse is clearly implied, such as a cut-away just before it or waking up together after.')),
        (('مسلسل فيه مشهد واحد يدخل فيه شخصان غرفة النوم، ثم ينقطع المشهد قبل العلاقة. ما درجة «جنس»؟',
          'A series has one scene where two people go into the bedroom, then it cuts away before intercourse. What level of Sexual content?'),
         'levels', '3',
         ('انقطاع المشهد قبل العلاقة إشارة واضحة فيُحتسب، ومشهد واحد «عابر».',
          'Cutting away just before is a clear signal, so it counts; one scene is Passing.')),
    ],
    'nudity': [
        (('بطلة أنمي ترتدي في أغلب ظهورها تنورة قصيرة فوق الركبة. ما درجة «تعري»؟',
          'An anime\'s heroine wears a skirt above the knee in most of her appearances. What level of Nudity?'),
         'levels', '1',
         ('الفخذ فوق الركبة يُحتسب للنساء، وشخصية رئيسية بملابس كاشفة في أغلب ظهورها «أساسي».',
          'Thighs above the knee count for women, and a main character in revealing clothes in most appearances is Core.')),
        (('بطل خارق يرتدي بذلة ضيقة لا تُظهر تفاصيل ما بين السرة والركبة. هل يُحتسب في «تعري»؟',
          'A superhero wears a tight suit that doesn\'t show the details between the navel and the knee. Does it count under Nudity?'),
         'yesno', 'no',
         ('ملابس الرجال الضيقة لا تُحتسب ما لم تُظهر تفاصيل ما بين السرة والركبة، كبذلات الأبطال الخارقين.',
          'Men\'s tight clothes don\'t count unless they show the details between the navel and the knee, such as superhero suits.')),
    ],
    'lgbt': [
        (('فتاتان في أنمي مدرسي تحمرّان كلما اقتربتا، مع موسيقى رومانسية ولقطات مقصودة، دون أي تصريح. هل يُحتسب في «شذوذ»؟',
          'Two girls in a school anime blush whenever they get close, with romantic music and deliberate shots, but nothing is ever stated. Does it count under LGBTQ+ themes?'),
         'yesno', 'yes',
         ('ما يعرضه العمل رومانسيا دون تصريح يُحتسب. والسؤال: هل يقدّم العمل المشهد على أنه رومانسي؟',
          'What the work frames as romance without stating it counts. The test: does the work frame the scene as romance?')),
        (('صديقان يتعانقان فرحا بعد فوز فريقهما، دون احمرار ولا موسيقى رومانسية. هل يُحتسب في «شذوذ»؟',
          'Two friends hug in joy after their team wins, with no blushing and no romantic music. Does it count under LGBTQ+ themes?'),
         'yesno', 'no',
         ('القرب بلا إطار رومانسي لا يُحتسب: الصداقة والمودة والعمل معا.',
          'Closeness with no romantic framing doesn\'t count: friendship, affection, teamwork.')),
    ],
    'gore': [
        (('بطل يتلقى لكمة فينزف أنفه، في قتال واحد. هل يُحتسب في «صادم»؟',
          'A hero takes a punch and his nose bleeds, in one fight. Does it count under Disturbing?'),
         'yesno', 'no',
         ('الخدوش والكدمات، والأنف أو الشفة التي تنزف من لكمة، لا تُحتسب.',
          'Scratches, bruises, and a nose or lip bleeding from a punch don\'t count.')),
        (('مسلسل فيه مشهد واحد لمحاولة انتحار، دون دماء. ما درجة «صادم»؟',
          'A series has one scene of a suicide attempt, with no blood. What level of Disturbing?'),
         'levels', '3',
         ('الانتحار ومحاولته يُحتسبان ولو بلا دماء، ومشهد واحد «عابر».',
          'Suicide and suicide attempts count even with no blood; one scene is Passing.')),
    ],
    'vices': [
        (('فيلم فيه مشهد واحد في حانة يشرب فيها الناس حول الأبطال، والأبطال لا يشربون. ما درجة «مفاسد»؟',
          'A film has one scene in a bar where people drink around the heroes, who don\'t drink. What level of Vices?'),
         'levels', '3',
         ('مشهد الحانة الذي يُشرب فيه يُحتسب ولو لم يشرب الأبطال، ومشهد واحد «عابر».',
          'A bar scene where people drink counts even if the heroes don\'t; one scene is Passing.')),
        (('زوجان في مسلسل عائلي يتبادلان قبلة رومانسية في مشهد واحد. هل يُحتسب في «مفاسد»؟',
          'A married couple in a family series share a romantic kiss in one scene. Does it count under Vices?'),
         'yesno', 'yes',
         ('القبلات الرومانسية على الشاشة تُحتسب، ولو بين زوجين.',
          'Romantic kisses on screen count, even between a married couple.')),
    ],
    'addiction': [
        (('لعبة فيها إنجازات اختيارية وتكرار لجمع الموارد، دون مواعيد ولا مكافآت يومية. هل تُحتسب في «إدمانيات»؟',
          'A game has optional achievements and grinding for resources, with no schedules and no daily rewards. Does it count under Addictive design?'),
         'yesno', 'no',
         ('الإنجازات الاختيارية والتكرار بلا مواعيد لا تُحتسب. المهم: هل تدفعك اللعبة إلى العودة في مواعيد، أو تعاقبك على الغياب؟',
          'Optional achievements and grinding with no schedule don\'t count. What counts is whether the game pushes you to come back on schedule, or punishes you for being away.')),
        (('لعبة تتقدم فيها بالمهام اليومية، وطاقتك تنفد في كل جلسة فتنتظر حتى تمتلئ. ما درجة «إدمانيات»؟',
          'In a game you progress through daily tasks, and your energy runs out every session so you wait for it to refill. What level of Addictive design?'),
         'levels', '1',
         ('اللعبة مبنية على العودة اليومية: طاقة تنفد في كل جلسة، ومهام يومية هي طريق التقدم.',
          'The game is built on daily returns: energy that runs out every session, and daily tasks as the way to progress.')),
    ],
    'p2w': [
        (('لعبة متجرها يبيع أزياء ومظاهر فقط، لا تؤثر في اللعب. هل تُحتسب في «تبذير»؟',
          'A game\'s shop sells only outfits and cosmetics that don\'t affect play. Does it count under Squandering?'),
         'yesno', 'yes',
         ('متجر الأزياء والمظاهر يُحتسب، ولو لم يؤثر في اللعب.',
          'A shop for outfits and cosmetics counts, even if it doesn\'t affect play.')),
        (('لعبة تشتريها مرة واحدة، ثم تشتري لها توسعة قصصية، ولا متجر فيها. هل تُحتسب في «تبذير»؟',
          'A game you buy once, then buy a story expansion for, with no shop inside. Does it count under Squandering?'),
         'yesno', 'no',
         ('شراء اللعبة نفسها وتوسعاتها القصصية لا يُحتسب.',
          'Buying the game itself and its story expansions doesn\'t count.')),
    ],
    'lootbox': [
        (('لعبة تعطيك سحوبات للشخصيات بعملة تكسبها باللعب فقط، ولا يمكن شراؤها بالمال. هل تُحتسب في «قمار»؟',
          'A game gives you character pulls with a currency you can only earn by playing, never buy. Does it count under Gambling?'),
         'yesno', 'no',
         ('المكافآت العشوائية المجانية التي لا تُشترى ولا تُباع لا تُحتسب.',
          'Free random rewards that can\'t be bought or sold don\'t count.')),
        (('لعبة فيها صناديق حظ مدفوعة، محتوياتها أزياء فقط. هل تُحتسب في «قمار»؟',
          'A game has paid loot boxes that contain only outfits. Does it count under Gambling?'),
         'yesno', 'yes',
         ('صناديق الحظ المدفوعة تُحتسب، ولو كانت محتوياتها شكلية.',
          'Paid loot boxes count, even if what\'s inside is only cosmetic.')),
    ],
}
CAT_QUIZ_HEAD = ('اختبر نفسك في «{name}»', 'Test yourself: {name}')


def cat_quiz_pairs():
    """The category tests' text, for build_en.py (questions and reasons; options and "Answer:" come from QUIZ's)."""
    out = []
    for qs in CAT_QUIZ.values():
        for q, _o, _a, why in qs:
            out += [q, why]
    return out
