# news-filter criteria

The rules the skill applies. Decide per item by reading its head and tail in the sheet. The sheet's hints point
at candidates; they never decide on their own. Change this file only after the user agrees, and record the case
that prompted the change under the matching rule.

Statuses: 3 PENDING_REVIEW, 4 REJECTED_MANUALLY, 9 REJECTED_AS_OFF_TOPIC. An item that is off-topic and also fails
another check goes to 9.

## 1. Older than 7 days → 4

"I did not have time to publish news, let's clear all pending that one week later and older", then "mark rejected
manually" (user). Age counts from when the item was fetched (`created_at`), not from the article's date.
Mechanical, no judgement. The skill leaves alone items the user picked (cleaned, translated, auto-translating, or
with a queued job): a safeguard of the skill, not the user's words.

## 2. Off-topic → 9

"news that clearly not about big cats" (user). The news search covers lion, tiger, leopard, jaguar, cheetah,
panther, puma/cougar, lynx, ocelot, caracal and serval (`resources/json/news/species/en.json`). Other wild cats
(bobcat, margay, Pallas's cat and the like) count as on-topic too. That is the skill's reading, not the user's
words, so lean keep.

- Off-topic: house cats and domestic breeds (Highland Lynx is a cat breed), artwork, prints, posters,
  drawings and paintings, 3D models, product pages (clothes, toys, plants or cars named after a cat),
  games and puzzles, word lists, taxidermy for sale, AI-generated images, sports teams named after cats.
- Only clear cases. Mentions a wild cat in passing but is about something else: doubtful, ask.

## 3. Duplicates and pages without a usable article → 4

Duplicates ("decline manually of course duplicates", user):
- One item per story, across pending items and the sheet's recent news (approved, published or being translated,
  last 21 days). If the story is among the recent news, decline every pending copy.
- If the user picked one copy (cleaned, translated, auto-translating or queued), that copy stays; decline the
  others.
- Otherwise keep the older item, since it is the source. Prefer a later copy only when the older one is clearly
  less informative: a video page, a teaser, a stub. A later copy can be longer and still be AI slop.
- Same story in Ukrainian and another language: keep the Ukrainian item, since it needs no translation
  (2026-10-03: ua.news Prague cheetah cubs kept and later approved by the user; its English version declined).
- Follow-ups of a story that is already kept or picked (reactions, later sightings of the same kind) are not
  duplicates by this rule, but the user declined them when asked (2026-10-23: #426236 Trump video reaction and
  #427495 Skyrim tabloid claim after the Yorkshire tiger death #426652; #427454 a second Cheyenne cougar sighting
  after #426716). List such follow-ups in the step-5 message.
- Items that mostly repeat recent approved or published news with little new: decline ("they were too similar
  to past news and being little new", user, 2026-11-04, on #429018 Kuno nearing a self-sustaining cheetah
  population and #429208 China's snow leopards at 5,000, both kept by the skill on 10-27). Also at the user's word,
  11-05: #431901, study notes on KNG22's satellite collars after the shooting was published.
- Population counts: "the counting usually is the same with period of couple of weeks so we need to be sure that
  counting brings comething new" (user, 2026-12-05, after rejecting #437603 and #438561, Asian snow leopard
  items). Keep a count only if it is new, such as a new survey or a changed number; decline a count that repeats
  one from recent news.
- Same story means the same event. Reworded headlines are common. The loader's own de-duplication only
  compares headlines (similar_text 80% before fetching, 70% after saving), so these reach review.

No usable article ("if there no full text, decline manually too", user):
- Paywall teaser, sign-in or bot-check wall, cookie or newsletter wall with no story.
- Page with only footer or navigation links. Stock-photo, licensing or print-shop page. Video player with no
  text. OCR garbage.
- Text cut off mid-story. `kAm…k^Am` blocks are ROT47-scrambled paywall text (TownNews sites): readable after
  decoding, but the stored copy was incomplete; declined at the user's instruction.

## 4. Ads that are not news → 4

"advertisment articles that are not news are not needed too" (user). Declined so far, with the user's OK:
- tour or safari itinerary pages, safari company listicles with booking pitches
- event promos (zoo Halloween event marked "Sponsored Content"), event listings (a library film screening)
- podcast episode pages
- brand-partnership features (perfume brand × WWF)

Zoos: "if therre some event in zoo, keep it, but if it only add for zoo, we not need it" (user). Decline a page
that only advertises the zoo or one of its events (tickets, dates, sponsored content). Routine zoo news (births,
debuts, deaths) now goes to rule 6. A news report about a zoo's plans or an upcoming change: doubtful, ask.

Not news and not an ad either: decline, step `no-text`. Covers fact sheets, encyclopedia-style pages, explainers,
listicles, travel features and readers' letters. The user declined every such page asked about: 9 on 10-23, 8 on
11-04, and on 11-05 #432332 (serval fact sheet), then answered "Decline + add rule" (2026-11-05). Same day, at the
user's word: #432293, letters to the Oregonian on cougar culling.

## 5. Routine attack stories → 4

"remove stories about attack that happens regularly", then "both, story about zoo attack might be interesting"
(user, 2026-10-23, asked whether the rule covers only leopards in India or any cat anywhere). Decline reports of
the kind of attack that happens all the time: a wild cat attacking or killing people, pets or livestock, and the
follow-ups on that attack (the animal caught, residents afraid). Any species and country: Indian leopards, US
cougars and the like. Keep attacks in zoos and other captivity. Not covered: sightings and trappings without an
attack, and features on the wider conflict (2026-10-23: #426778 leopard trapped after sightings stayed; #426869
Indian Express feature on Bijnor's leopard numbers was kept too, but the user declined it later that day). Cases: kept by the skill, then rejected by the user:
#422647, #422854 (and #422908, a leopard sighting with no attack, so the rule doesn't cover it); declined at the user's word: #426852, #427930, #428006, #427289 (cougar attacks a
photographer's dog in Wyoming).

## 6-8. Routine zoo news, US mountain lion reports, viral footage → 4

On 2026-10-23 the user picked 24 of 58 kept items to decline, then answered "yes, add to rules" when asked whether
routine zoo news, US mountain lion sightings and viral wildlife videos should be declined without asking. These
match the 2026-10-03 signals below.

6. Routine zoo news: births, cub debuts, arrivals, illness and deaths of zoo or sanctuary animals, in any
   language other than Ukrainian. Declined: #426972 Whipsnade cheetah cubs, #427118 Central Florida Zoo cougar
   cubs, #427608 Tama Zoo cheetah death, #427618 cougar kittens at the Wildlife Science Center, #427861 Hyderabad
   zoo cub deaths, #427953 Edinburgh lion cubs, #428088 Franklin Park lion death, #428097 Mesker Park jaguar
   death, #428189 SCBI cheetah cubs, #427603 death of Saigon Zoo's last white lion (kept at first, declined by
   the user later on 10-23); on 11-05 at the user's word, though each had an inquiry or negligence angle: #432219
   Tama Zoo heatstroke inquiry into 3 lion deaths, #432199 leopard cubs dead at Nagpur's rescue centre after release
   letters were ignored. Kept by the user, so not covered: Ukrainian-language zoo items (#427323 Ostrava
   leopard cubs; 10-03 Prague cheetah cubs). Still kept: escapes, attacks in zoos (rule 5), rescues,
   welfare and abuse cases.
   Zoo events for an animal day (Jaguar Day, Cheetah Day and the like): "zoo awerness might be ok if there no
   other news about that animal day, if there already news about animal fay, then zoo awarness should be kept
   only in Ukrainian" (user, 2026-12-05, after rejecting #437824 and #438515, a Mykolaiv zoo Jaguar Day item).
   Keep one zoo item only if no other news covers that day; otherwise decline it unless it is in Ukrainian.
7. North American mountain lion / cougar / Florida panther reports: sightings, public warnings, an animal put
   down or relocated, capture plans, mortality updates. Declined: #426716 and #427454 Laramie County, #427149
   Lincoln police, #427455 Nevada trailhead, #427617 Michigan capture plans, #427782 FWC panther mortality,
   #427825 Casper Mountain trail camera, #427969 Nebraska hunting permits (kept at first, declined by the user
   later on 10-23). Not covered, kept by the user: #428072 UCF research on Florida panthers and deer. Research and policy items stay.
8. Viral footage: a page built around a wildlife video or photo moment (a hunt, an odd encounter), including
   Yahoo and A-Z Animals copies. Declined: #426328 cheetah chases a wildebeest, #427257 lioness and elephants,
   #427306 cheetah naps against a photographer, #427797 zebra runs through a lion pride, #427073 Mongabay's
   short video on Iberian lynxes soaking prey.

The user also declined, with no rule asked: #426778 leopard trapped (Kerala), #427764 serval dies in a
trafficker's custody (Tamil Nadu), #428203 ice-age lion tracks (The Conversation). Not a pattern yet.

## 10. Accidental deaths of wild cats and seizures of their parts in India → 4 (step `death`)

Falls into wells, train and road kills and the like. "Yes, add to rules" (user, 2026-11-05), asked after declining
#429720 (leopard falls into a well, Banda) and #429908 (lioness found dead in a well, Amreli), both of which the user
had kept on 11-04, and #428048 (lion hit by a train, Gujarat) on 10-23. Poaching and shooting cases stay (the KNG22
shooting, #429885 and #431464). Approved before the rule: #431652, a lion that drowned in the sea after a territorial
fight; a death after a fight is not covered.

Seizures of wild-cat skins or body parts in India go here too, step `death` (user, 2026-12-05, after rejecting
#438307, a cheetah skin seizure kept on 11-30). Declined at the user's word the same day: #439328 (follow-up: the
skin was fake), and #438990 and #439306, BSF patrols to protect Jaisalmer's caracals, after #438458.

## 9. AI-written and rewrite sites → 4

"i do not,like bioengineer.org, it ao generated website withnall pictures ai and it is nit real news, it rewritten
stories about old news frommprevious year" (user, 2026-10-23). Decline every bioengineer.org page: AI-written
rewrites of old studies with AI pictures. Declined: #427436, #427471, #427854; the user had already declined
#427260, #427281, #427293 in the bot (02:25–02:26 UTC). Its tag pages are rule 3 (#427892). Since 2026-10-23
02:41 UTC it is also in `resources/json/news/blocked_domains.json` ("block bioengineer.org at fetch", user), so
new pages should not reach review; one that does means the block failed.

futura-sciences.com, the same way since 2026-11-04 ("ok, ban that website in same way", user, after being told that
#429863 and #431740 retold a December 2025 and a 2019 study as new). Its English pages retell older studies: the
penguin-eating pumas study twice (#427190 on 10-20, #429863 on 10-28) and Uganda's three-legged lion twice
(#387932, #431765). Declined: #431765; the user had already declined #429863 and #431740 in the bot. In
`blocked_domains.json` since 2026-11-04 02:48 UTC.

## Doubtful

Ask the user only about doubtful items, all in one message: id, title, one line on why it is doubtful.
Apply nothing for them until the user answers.

## Known gaps

- Duplicates: rewritten copies of one story overlap little in text (3-word shingle Jaccard ~0–0.008, against
  0.04–0.27 for near-verbatim press-release copies), so the sheet also pairs items that share proper names
  (Bronx, Sarka). On the 2026-10-03 batch of 74 items it listed all 13 duplicate pairs found by hand, within the
  top 28 of 72 pairs.
- Text and names cannot pair copies in different languages or scripts (Ukrainian vs English). Only a pending
  title is compared with the Ukrainian publish title of recent news. Check cross-language copies by reading.

## Open questions (signals, not rules)

Not confirmed with the user; ask before turning any of these into a rule.

- Press releases: the user declined National Geographic's "Pride of Samburu" documentary release (421916), which
  the skill had kept. Is a release that announces a film, show, product or campaign an ad? A conservation result
  announced by the organisation reads as news. 2026-11-30: the user also declined #436909, a Ukrainian item on
  Netflix's jaguar documentary release date.
- Wrong-language page: 421957 (a jaguar study) was fetched in Danish because its saved link has an escaped `=`.
  The text was complete, so the skill kept it; the user declined it, reason unknown.
- On 2026-10-03, 43 items survived steps 1-4. The user kept 11 and rejected 32. 18 of the 32 went in one
  instruction after the user picked 8 to keep ("reject all other peding that are not in this list and not being
  translated"), so the patterns below partly reflect that cut, not item-by-item judgements (the zoo, mountain
  lion and video patterns became rules 6-8 on 2026-10-23):
  - all 6 Yahoo pages (video blurbs and syndicated stories)
  - all 10 North American mountain lion / cougar items: sightings, attacks on pets or livestock, safety
    reminders, research and road-crossing projects
  - 8 of 9 routine zoo items: arrivals, births, birthdays, illness, deaths (kept: Prague cheetah cubs)
  - also a leopard attack in India via a US TV site, a leopard electrocuted in Nepal, caracal patrols by a
    ratepayers' association, Costa Rica camera traps, a court ruling on jaguar habitat roads

  Kept: rescues and rehabilitation, poaching and poisoning, conservation programmes and park management, new
  research, rare camera-trap records, an escape inspection report, captive-lion welfare findings.
