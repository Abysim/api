# photo-filter criteria

The rules the skill applies to Flickr photos in review (status 3). They were built on 2026-12-12 only from the user's
logged decisions over 180 days: bot buttons and edit messages (`bot_callback_query`, `bot_message`), declined and
published photos, `excluded_tags`, and 30 days of Laravel log. The full evidence is in `~/bigcat-criteria.md` on the
user's computer, and the raw export is in `~/bigcat-decisions.zip`. Change this file only after the user agrees, and record the case that
prompted the change under the matching rule.

Statuses: 3 PENDING_REVIEW, 4 REJECTED_MANUALLY, 5 APPROVED, 6 PUBLISHED, 7 REMOVED_BY_AUTHOR. Photos the user
approved (5) are picked: leave them. The skill never approves; the publisher takes photos from review itself
(approved first), so a photo kept in review is a photo that may be published.

## 1. Gone from Flickr → 7 (step `gone`)

The `gone` endpoint reports code 1 (deleted) or code 2 (made private). Mechanical, no judgement. The user chose to
handle this in the skill on 2026-12-12 ("maybe AI skill will be sufficient", then "Build photo-filter skill") after
the admin page's similar-photos line linked to deleted photos. Such photos stay in review until their publish
turn, when the licence check would mark them 7 anyway. In the cases found that day the author had re-uploaded the
same picture: #55687457451 "Kane eating meat" and #55455551889 "Cub walking in the grass" (Tambako) each had a live
twin in review, and #55455513915 "DSCF2003" had a re-upload already published. An "unknown" line means the API call
failed, not the photo: leave it.

## 2. Not a living cat → 4 (step `not-animal`)

The user declined or confirmed the auto-rejection of every such photo:
- painted or decorated art lions (Pride of Yorkshire, Pride in the Quarter, Emma Barnsley's lions), statues,
  monuments, door knockers, carvings and figurines (Trafalgar Square, St Petersburg, Lady Lever, Chinese lion knockers)
- taxidermy (#55342284364, a mountain lion specimen), porcelain (#55578369604, a lynx figurine)
- cartoons, digital art and AI images (#55378744072 cartoon cheetah, \*jarr\*'s digital art, #55585482236 "Ai/GEN",
  edenpictures' AI Nemean lion)

Clear when the title, tags or description say so. When they don't and the classifier's top label is not a cat,
look at the photo (`file_url`) before deciding; if it is still unclear, the photo is doubtful.

## 3. A cat name, not an animal → 4 (step `cat-name`)

- **Vehicles:** Jaguar and Sunbeam Tiger cars, F-5E Tiger II and Sepecat Jaguar jets, tanks, a Tiger-branded Airbus.
- **Brands and shops:** Puma shoes and kit, Onitsuka Tiger, Hanna Tiger Asian Mart, kawaii shop items.
- **Other:** Princeton Tigers merchandise and postcards, Morris dancers, fursuits and mascots, a tiger jacket, Mayan
  jaguar pottery.

The `excluded_tags` list (314 tags since 2024-07-23) covers the same groups, so such photos rarely reach review. One
that does is clear.

## 4. Repeat of the same picture → 4 (step `repeat`)

Same picture means pHash distance 0–2 (the sheet's `similar:` line), normally the same photographer re-uploading.
- **Twin already published (status 6):** decline the copy in review. The pipeline auto-rejects such repeats (status
  8) when the published one came first; these slipped through because the twin was published later.
- **Two copies in review, both on Flickr:** keep one and decline the other. Keep the larger file (the pipeline's
  own tie-break in `checkDuplicate()`), and the older id when the sizes are equal.
- **A copy gone from Flickr** goes to 7 by rule 1, which leaves its twin alone.

Cases from the user: "Tigress on the platform" (Tambako), where #55353592120 was approved and #55352236017 declined
37 seconds later; #55367833249, a fifth copy of "Pregnant lioness" after four were approved, whose duplicate notice
the user deleted.

## 5. Near-identical frames of one shoot → 4 (step `similar`)

The user declines only very similar, near-identical repeats; the same animal in clearly different photos is fine
(2026-12-12, given in the bigcat-photos channel: two very different photos of Phoenix were both kept). Cases where
the user trimmed such repeats:
- flowcomm's "Madikwe Conservancy, August 2026": 14 published, 17 declined
- djwudi's "Vacation Day 9: Berlin": 5 published, 5 declined
- four more photos of Bouba, the white lion, after 5 of yves.weinachter's Amnéville lions had been published

Whole series of clearly different frames went through (all 12 of tim ellis's "Cheetah" frames), so count doesn't
matter. Candidates are frames of one photographer at distance 3–10, or with one title repeated. Look at both photos:
- nearly the same shot (same pose, framing and moment): decline the later or smaller one, and keep the frame that is
  published, approved or the best
- clearly different: keep both
- unsure: the photo is doubtful

## 6. Gore → 4 (step `gore`)

Decline photos with lots of prey entrails or a torn-apart dead animal. A zoo feeding chunk of meat is fine, and so
is a big cat smeared with blood. Given in the bigcat-photos channel on 2026-12-12. Case: #55605984963 The Wasp
Factory "Successful Huntress", a lioness beside a torn-open wildebeest carcass with ribs and flesh showing.

## 7. Fence across the animal → 4 (step `fence`)

Decline when a fence, cage mesh or bars run across the animal in the foreground. Given in the bigcat-photos channel
on 2026-12-12. Case: #55512307125 WildVanilla, a 2010 tiger with green wire across its face.

## Keep

Everything else that shows a real, living wild cat: zoo, sanctuary and wild photos alike, in any licence the code
allows. These kinds are the ones the user approved by hand:
- named zoo animals (Zumba, Cosmo, Fiona, Blaze, Fushan), cubs, mothers with cubs, play and behaviour
- real cats in unusual settings: "Cosmo and his box" was rescued from auto-rejection with ✅Review three times

Licence is never a criterion; the code checks it. A photo that stays in review still gets its title and tags
checked (see "Titles and tags").

## Not rules

Declines the data doesn't explain stay out of the rules: #55324709973 (dezzouk "piercing eyes").

## Titles and tags

The automatic title is a DeepL translation of the Flickr title, or of the description when the title is a filename.
These rules come from 58 changes the user made between review and publishing (`~/bigcat-criteria.md`) and from
what the user gave or confirmed in the bigcat-photos channel on 2026-12-12.

Titles:
1. **Replace filenames, codes and dates with words:** "232_Lion_20260322_AMNEVILLE" → «Лев»; "Memphis Zoo 08-27-2025 -
   Lion 3" → «Зоопарк Мемфіса — Лев».
2. **A title that is only a place gets the species:** «Заповідник Мадікве — Гепард», «Кенія — Самбуру — Лев».
3. **Use the right names:**
   - "Siberian Tiger" → «Амурський тигр»
   - bobcat → «Рись»
   - a translated "snow leopard" → «Сніговий барс», never «Сніговий леопард»
   - «Ірбіс» is fine when the title is copied from the tags for variety
4. **Use the exact young-animal word, not «дитинча»:** «Гепарденя», «Левенята», «барсенята».
5. **Match the sex and number in the photo:** «Гепарди», «Азійська левиця», «П'ятничний кіт», «Красень Фенікс» (male).
6. **Write names without quotes:** «Знову Фенікс».
7. **Drop series numbers:** "Cosmo and his box V" → «Космо та його коробка».
8. **Keep it natural and short, starting with a capital letter:** «Серйозна тигриця зблизька», «Хлопаки», «Який же
   позер!».
9. **Fix DeepL mistranslations, using the species, zoo and description as context:** "Profile" → «Профіль», not
   «Опис програми»; "pipe" (a hose) → «шланг», not «люлька»; "Acinonyx" is a white lion's name here, not a cheetah:
   «Ацинонікс із прочиненою пащею».
10. **Tambako the Jaguar** is Swiss and thinks in Swiss German, so his English titles are often German calques. Keep
    his style and words, stay close to the original, and read each word as he'd mean it in German: fix only the
    calque and add no details. "scratching the wood of the platform" → «Точить кігті об дерево помосту», not
    «…платформу» and not «Потягується й точить кігті об дерев'яний поміст». Others fixed on 2026-12-12: «Знову
    вилизує лапу», «Гарненька Джеміні на кам'яному мурі».

Tags:
1. One species hashtag per animal shown: #лев #тигр #гепард #леопард #ягуар #пума #рись #ірбіс #сервал #каракал
   #оцелот #димчастапантера.
2. Add #білийлев for a white lion, and #пантера for a black leopard or jaguar.
3. Remove wrong extra species tags, such as #пума on a black leopard or #гепард on a serval. The user often misses
   these (#55557992778, a serval, was published with #гепард), so watch for them on every photo.

## Doubtful

Ask the user only about doubtful photos, all in one message: id, title, photographer, one line on why. Apply
nothing for them until the user answers.
