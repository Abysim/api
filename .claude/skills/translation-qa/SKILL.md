---
name: translation-qa
description: >-
  QA the Ukrainian translation of one news article by id: optionally translate to Ukrainian, then loop an
  Opus analyzer + Sonnet editor until two consecutive «Ні», then autonomously write the corrected text back
  to prod via the API. Two modes: «Перекласти» (save only) and «Перекласти та підтвердити» (save, then the server
  sends it to publication: the bot's ✅Approve / 📤Publish). Trigger on "translation-qa <id>", "run translation QA
  on news <id>", "clean up the translation of article <id>", "переклади <id>", "переклади та підтверди <id>".
---

# translation-qa

Execute the steps below for `<id>`. Do ONLY these steps — do not read the article body, audit its state, or
explore the codebase (`language=en` + `is_translated=false` is a normal input). Design rationale lives in the
executed files' comments (start with `workflow.mjs`); it is intentionally NOT repeated here.

## Two modes
- **Перекласти** (translate only) — `--translate-only` (also `--no-publish`), or the user says "просто переклади",
  "тільки переклади", "без публікації", "translate only". The translation is saved; the article stays in review
  for the user's own ✅Approve / 📤Publish.
- **Перекласти та підтвердити** (translate and approve) — `--approve`, or the user says "переклади та підтверди",
  "переклади й опублікуй", "translate and approve". After a converged run and a successful save the server presses
  the review bot's ✅Approve (📤Publish for articles) itself, in the same call.
- The user's words or flag pick the mode, for every id of the run. With neither, use «Перекласти та підтвердити».
  Name the mode in the report.

## Args
- `<id>` (required) — News article id.
- `--translate-only` / `--approve` — the mode, above.
- `--no-write` — run the loop + report, skip the POST (and so the publication).
- `--dry-run` / `--text <file>` — use local text instead of the prod read; never POSTs.
- `--max-cycles N` (default 16, 32 for articles) · `--editor-model opus|sonnet` (default sonnet) ·
  `--translate true|false` (default auto) · `--translator-model opus|sonnet` (default opus).

## Steps
1. **Fetch** — `Agent(subagent_type:"translation-fetcher", prompt:"node .claude/skills/translation-qa/fetch-api.mjs --id <id> — return its JSON line verbatim")`. If it returns `ok:false`, report it and stop.
2. **Bake + run** — `node .claude/skills/translation-qa/bake-workflow.mjs --source /tmp/tqa-<id>-source.json --out /tmp/tqa-<id>-run.mjs [--max-cycles N] [--editor-model M] [--translator-model M] [--translate B]`, then `Workflow({ scriptPath:"/tmp/tqa-<id>-run.mjs" })`. Record the task-output path.
3. **Post** (skip on `--no-write`/`--dry-run`/`--text`) — `Agent(subagent_type:"translation-poster", prompt:"node .claude/skills/translation-qa/post-api.mjs --id <id> --result <TASK_OUTPUT_PATH> --source /tmp/tqa-<id>-source.json --apply --publish — return its JSON line verbatim")` (`--publish` only in «Перекласти та підтвердити»). With `--publish`, the server itself presses the review bot's ✅Approve (📤Publish for articles) button right after a successful save, as the bot does; the poster never sends it for a capped result. Nothing to confirm or press here: the publication is part of the save.
4. **Report** the mode, the poster verdict + the loop `outcome`/`cyclesRun` + the reply's `published` (`action`,
   `status`, `ok`, `error`) in «Перекласти та підтвердити». Stop.

## Over the Big Cats connector
When the session has the Big Cats MCP connector and no `TQA_API_TOKEN`, use its tools for steps 1 and 3; steps 2
and 4 stay the same. Without an id, `news_translation_queue` lists the cleaned news waiting for translation or its
QA, oldest first: run the skill on each id, one at a time. `news_clean` (the 🧹Clean button, dry run unless
`apply: true`) is only for news the user asks to clean. Step 1: `news_translation_get` with `id`, and write its JSON reply unchanged to
`/tmp/tqa-<id>-source.json`. Step 3: apply the same stop-conditions as the poster (outcome `capped` → don't save
unless the user says so), then `news_translation_save` with `id`, `title` and `content` from the workflow result,
`lock` from the source file, `cycles` (the loop's `cyclesRun`), `outcome`, and `publish: true` only in «Перекласти та
підтвердити» (leave it out in «Перекласти», and when the user approved saving a capped result): the server then sends the article to publication
itself, in the same call, so don't call `news_action` for it. The article text then passes
through the session, so check that the reply's `content_md5` is the md5 of the content you meant to send.

## Stop-conditions (report; never improvise a write)
- fetch `ok:false` → stop.
- poster `http:409` → optimistic lock failed (article changed since the read); nothing saved or published; tell the user to re-run.
- `published.ok:false` → saved but not sent to publication (the `error` says why); report it, don't retry the button.
- poster `reason:"not-converged"` → loop capped without converging; re-run with a higher `--max-cycles`, or re-run the poster with `--force` ONLY on explicit user approval.

## Setup (once; and after editing resources/prompts/{translate,analyzer,editor}.md)
`node .claude/skills/translation-qa/generate-agents.mjs`, then restart Claude Code (agents register only at session start).
