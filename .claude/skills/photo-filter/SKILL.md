---
name: photo-filter
description: >-
  Filter the Flickr big-cat photo review queue on prod (api.abysim.com): mark photos deleted from Flickr as
  removed by author (7), review a batch of the rest against criteria.md (not a living cat, a cat name on an
  object, a repeat, a near-identical frame, gore, a fence across the animal → 4) and fix titles and tags of the
  photos that stay. Applies clear cases itself and asks the user only about doubtful ones, in one message. Never
  approves or publishes. Works over HTTPS, so it runs in Claude Code and on claude.ai. Trigger on "photo-filter",
  "filter the photos", "clean up the photo review queue", "next N photos".
---

# photo-filter

The decision rules are in `criteria.md` next to this file: read it at the start of every run. All data and writes
go through token-protected endpoints on prod (`https://api.abysim.com/flickr-photo/filter/…`); `pf.sh` next to
this file calls them with curl. The server does every check: only photos still in review (status 3) change, and
`apply` is a dry run unless the body says `"apply": true`.

The skill never approves or publishes: on 2026-12-12 the user put approval off until the skill has been tried on
at least 100 photos and the missing rules added ("let add automatic approval later").

Invoking the skill is the user's approval for the endpoint calls in steps 0–5 and for the writes on clear cases
(step 4), and for nothing else. The user asked for this skill on 2026-12-12 as one that "declines clear cases
(deleted ones → status 7) and asks you about doubtful ones", and the same day, about title and tag fixes:
"propose ony when you are not sure". Doubtful photos wait for the user's answer.

## Setup
- **Token**: `PHOTO_FILTER_API_TOKEN`. `pf.sh` reads it from the environment, else from `PHOTO_FILTER_API_TOKEN=`
  in `./.env` (in Claude Code, run from the project root `/DATA/xampp/htdocs/api`, whose `.env` has it). Where
  neither exists, get it the most secure way the environment offers. Never write it into files you produce,
  outputs, logs or messages.
- **Network**: the code sandbox must reach `api.abysim.com`, and `live.staticflickr.com` to see a similar photo
  that has left our server (step 3). On claude.ai, add them to the allowed domains under
  Settings → Capabilities → Code execution and file creation → Allow network egress, then start a new chat.
- **Calls**: `bash pf.sh GET '<path>'` and `bash pf.sh POST apply < <payload file>`, with the path to `pf.sh`
  where the skill is installed. It prints the response body and exits 1 on an HTTP error (the body says why),
  2 on bad usage or a missing token. Without bash and curl, make the same HTTPS requests with
  `Authorization: Bearer <token>` and `Accept: application/json`.
- Before step 1, take the UTC time once as `YYYY-MM-DD-HHMM` and use it as `<run>` in every step. `N` is the
  batch size the user gave (default 25, at most 200).

## Over the Big Cats connector
When the session has the Big Cats MCP connector (tools `photo_*`), use it instead of `pf.sh`; it needs no token.
The steps map one to one: `GET followup` → `photo_followup`; `GET queue?…` (JSON) → `photo_queue` with
`format: "json"`, `limit`, `fresh: true`; `GET gone?ids=…` → `photo_gone` with `ids` as a list; the text sheet →
`photo_queue` with `fresh: true` and `gone: "id:code,…"`; `POST apply` → `photo_apply` with the payload's fields
as arguments (a dry run unless `apply: true`); `POST undo` → `photo_undo`. Each call with `apply: true` sends the
user a Telegram note. Viewing images (step 3) still needs the network access above.

## Steps
0. **Follow-up**: `GET followup` (404 = no run yet). Only its groups "kept, user rejected", "declined by the
   skill, reversed by user" and "title/tags changed again by user" show where criteria.md and the user disagreed.
   For each pattern that covers two or more photos there, draft a concrete criteria.md edit for the step-5 message.
1. **Batch**: `GET 'queue?limit=N&fresh=1'` returns the next N photos in review as JSON, skipping photos earlier
   runs kept. Save it; one photo in full is its entry in `queue`.
2. **Gone from Flickr**: `GET 'gone?ids=<comma-separated ids of the batch and of their matches>'` (at most 50
   ids per call, about 0.4 s each). Rows in `gone` (code 1 deleted, 2 private) are rule 1; rows in `unknown` are
   failed API calls, not gone photos.
3. **Sheet**: `GET 'queue?limit=N&fresh=1&format=text&gone=<id:code,id:code from step 2>'` and read all of it:
   photos grouped by photographer, with hints, `similar:` matches and GONE marks. Hints and matches only point at
   candidates; confirm each by reading. Look at a photo through its `file_url` (our own server; Flickr's image
   server rate-limits) when the text can't decide. To compare with a match, use the match's `file_url` when it is
   in this batch, else its `image` (JSON) or `#id image:` line under `similar:` (Flickr's copy, up to 640 px,
   on live.staticflickr.com; published photos have no file on our server). Download it with plain `curl -sS -O`,
   no token; on HTTP 429 wait a minute and try once more. If you can't view images, or a match has no image, a
   candidate that needs the picture is doubtful.
4. **Classify** every photo in the batch per criteria.md: gone (7, rule 1); not a living cat, cat name, repeat,
   near-identical frame, gore, fence (4, rules 2–7); keep; or doubtful. Rules 5–7 need the picture. For every
   photo that stays, check `publish_title` and `publish_tags` against "Titles and tags" in criteria.md: a clear
   fix goes in the payload, an unsure one in the step-5 message.
5. **Apply clear cases**: write the payload
   `{"run": "<run>", "decisions": {"<id>": {"to": 4|7, "step": "gone|not-animal|cat-name|repeat|similar|gore|fence", "reason": "<up to 200 chars>"}}, "titles": {"<id>": {"title": "<new publish_title>", "tags": "#лев #білийлев", "reason": "<rule>"}}, "kept": [<ids judged keep>]}`,
   with only the fields that change (tags: `#word` separated by single spaces). `POST apply` with it is a dry run:
   check its `lines`. Then post it again with `"apply": true` added. About 1 s per declined photo; keep a request
   to 50 decisions and split bigger ones on the same `<run>`. The review caption in the bot refreshes on its own.
6. **One message**, only if there is something to ask: the doubtful photos (id, title, photographer, one line on
   why), the title and tag fixes you are unsure of (current → proposed, and why) and the criteria.md edits from
   step 0. Wait for the answer, then apply it like step 5 on the same `<run>`. Declines the user confirmed get the
   matching `step` and a reason starting with `user:`; doubtful photos the user kept go in `kept`. Edit
   criteria.md as agreed (on claude.ai, give the user the edit to make in the project's copy).
7. **Report**: counts and ids per step, titles and tags changed, what was asked and answered, criteria.md changes,
   and `still_in_review` from the last apply.

## Gotchas
- The user works in the review bot and the admin page at the same time. `apply` re-checks each photo and skips
  anything no longer in review; its `lines` say which.
- Declining deletes the photo's file and its review message. Messages older than 48h can't be deleted, so old
  review messages may stay in the chat.
- A cut-off `apply` (timeout, network) is safe to post again as it is: every change is recorded in the run file
  before it is made, and photos already changed are skipped.
- **Undo** only when the user asks: `POST undo` with `{"run": "<run>", "ids": [<up to 10 ids>]}` is a dry run;
  add `"apply": true` to do it. A photo changed again after the run's decline (e.g. by the user) is left alone. A declined photo still at the status the run gave it goes back to review like the
  ✅Review button (reprocessed, new review message); a title or tags fix is set back while the photo is in review
  and still has the run's value. The run file `~/api/storage/app/photo-filter/<run>.json` on bigcats keeps every
  change and every undo.
