# Project: API (Laravel)

## CRITICAL: Production Safety
- **This project runs directly on production (bigcats). There is no staging environment.**
- **NEVER run commands on bigcats via SSH without explicit user approval.** Before executing any remote command, explain what it does and wait for confirmation. This includes `artisan tinker`, `queue:retry`, DB queries, cache clears, and any write operations.
- **Destructive queue/DB operations are FORBIDDEN without user approval** — `queue:retry all`, `DELETE FROM jobs`, `queue:flush`, table truncation, etc. Always show the command and its impact first.
- **NEVER use `git checkout <file>`, `git restore`, `git reset --hard`, or `git stash`** to revert changes — these destroy ALL uncommitted changes in the file/repo. To revert a specific change, use surgical edits. Only use destructive git commands if the user explicitly requests them by name.
- **`scp` to bigcats IS a deployment action** — requires the same explicit user approval as any SSH command. Never deploy speculatively.
- **`queue:restart` kills workers mid-job** — running jobs (especially long AnalyzeNewsJob with batch polling) are terminated when `queue:restart` is issued. Only run after confirming no critical jobs are in progress, or wait for natural worker rotation (~1 min).
- **Never reset article status via tinker without approval** — `News::find(X)->update(['status' => ...])` is a production write operation. Always show the command and wait for confirmation.

## Overview
Pet project that supports other projects. Laravel 10 API application.
- **Target language**: Ukrainian (`uk`) — all foreign-language news articles are translated INTO Ukrainian. Articles already in Ukrainian skip translation. This is core domain logic, not a bug.

## Tech Stack
- **Framework**: Laravel 10.48.28
- **Language**: PHP
- **PHP version**: 8.4 (both local `p` alias and production bigcats — web and CLI)

## Deployment
- **Production server**: SSH host `bigcats` (connect via `ssh bigcats`)
- **Server path**: `~/api`
- **Deployment method**: Automatic on file save from IDE (SFTP/sync)
- **New files** created outside the IDE (e.g. by Claude) do NOT auto-sync — manually `scp` them to bigcats
- **Modified files** edited by Claude (not via IDE save) also may not auto-sync — verify with `md5sum` comparison between local and remote
- **No local or staging environment** — bigcats is the only runtime environment
- **Server-side deploy from GitHub** (`php artisan deploy`, MCP tool `deploy`, `App\Services\Deploy\Deployer`, config `config/deploy.php`): bigcats fetches `master` from the public repo itself (the host firewall bans clients that call it often, so no GitHub Action pushes), fast-forwards `~/api`, runs `composer install --no-dev` only when composer.json/lock changed, `migrate --force` only with `--migrate`, then `config:cache`. It never touches untracked/ignored files (.env, storage/, vendor/). A tracked file that differs from master on the server (IDE upload of unmerged work, hand edit) blocks the deploy; one that already holds master's content is fine. `--status` / `--dry-run` change nothing. Log: `storage/app/deploy/deploy.log`, last result `storage/app/deploy/last.json`, MCP run logs `storage/app/deploy/runs/`. No schedule in code.
- **`~/api` on bigcats is a git checkout of `master`** (since 2026-12-14; `origin` is the public HTTPS URL, `core.fileMode false`; it reuses the repository left there in 2024, whose branches `backup-master` and `delete` are still in it). Code gets there through master and a deploy: an scp or IDE upload of something that is not on master blocks the next deploy until it is merged or removed.
  - `public/.htaccess` is tracked, and cPanel rewrites its PHP handler and ini blocks when PHP settings change. The deploy then refuses until master has the server's copy: commit that copy, **never restore the file from git** (the repo's stale copy once pointed at PHP 8.2).
  - Filament's published assets (`public/css/filament`, `public/js/filament`) are not tracked: `composer install` regenerates them on the server (`filament:upgrade`), so a tracked copy would differ after every install and block deploys.
  - A file uploaded with CRLF line endings shows as a local change. The deploy goes through while the content is master's; it refuses once master changes that file.
  - The deploy's git commands never start git's background `gc` (it could be killed half-way on this host): run `git gc` there by hand if `.git` grows.
  - The MCP tool starts the deploy as a background child of the web server's PHP. A deploy that changes composer.lock has not been run that way yet: until one has finished through MCP, run those with `ssh bigcats "cd ~/api && php artisan deploy"`.
- **After deploying code changes** to bigcats, queue workers pick up new code within ~1 minute. `QueueWorkDynamic` workers are one-shot (process one job then exit) with `--max-time=55`, and the scheduler seeds a new worker every minute. No manual restart needed. `queue:restart` is unnecessary for code deploys.
- **Verifying deployed code is running**: After `scp`, new workers (spawned every ~1 min) use updated code immediately. A worker mid-job on `AnalyzeNewsJob` won't pick up changes until it finishes and a new worker starts. Verify with `grep 'expected_new_log_message' storage/logs/laravel-$(date -u +%F).log`.
- **After changing `.env` or config**, run `ssh bigcats "cd ~/api && php artisan config:cache"` — workers will load the new cached config on their next natural restart (~1 min)
- **NEVER run `queue:retry all` as a "deployment step"** — it does NOT restart workers. It re-queues failed jobs and can flood the queue. Deploying code requires NO queue commands.

## Database
- **Engine**: MySQL
- **Connection config**: `~/api/.env` on bigcats (contains `DB_*` variables)
- **Access via CLI**: `ssh bigcats "cd ~/api && php artisan tinker"` or read credentials from `.env` and use `mysql` client
- **Never expose credentials** in CLAUDE.md, commits, or logs — always read them from `.env` at runtime

## CLI Aliases (local terminal only)
- Use `p` instead of `php` (e.g. `p artisan migrate`, `p artisan tinker`)
- Use `c` instead of `composer` (e.g. `c require package/name`, `c dump-autoload`)
- **These aliases are only available in the local shell.** When running commands via `ssh bigcats "..."`, use `php` (not `p`)

## Running commands on bigcats via SSH
- **PHP**: `ssh bigcats "cd ~/api && php artisan <command>"`
- **Composer**: `ssh bigcats "cd ~/api && php ~/bin/composer.phar <command>"`
- `composer` is not in PATH on bigcats — always use the full `php ~/bin/composer.phar` path

## Testing
- **Framework**: PHPUnit 10, Mockery
- **Run unit tests locally**: `p vendor/bin/phpunit --testsuite=Unit --no-coverage`
- **Run unit tests on bigcats**: `ssh bigcats "cd ~/api && php vendor/bin/phpunit --testsuite=Unit --no-coverage"`
- **Run live API integration tests** (hits real Google News RSS + GDELT API, no DB needed):
  ```
  SKIP_LIVE_API_TESTS=false p vendor/bin/phpunit tests/Feature/Services/News/LiveApiTest.php --no-coverage
  ```
- Live API tests are **skipped by default** — set `SKIP_LIVE_API_TESTS=false` env var to enable
- Live tests verify external APIs still return data in the expected format (article structure, date format, required keys)
- GDELT tests gracefully skip if the API returns no results (transient availability)
- Unit tests do NOT require DB — they mock HTTP via `Http::fake()` and dependencies via Mockery
- `phpunit.xml` sets `TELEGRAM_API_TOKEN=""` to prevent TelegramServiceProvider from connecting to DB during tests

## AI Client Patterns
- **OpenAI GPT models** (`gpt-5.6-terra`, `gpt-5.6-luna`, `gpt-5-mini`, `gpt-6-astra`, `o3`, `o4-mini`): Use `OpenAI::chat()->create($params)` facade. Import: `use OpenAI\Laravel\Facades\OpenAI;`. Config: `config/openai.php` → `OPENAI_API_KEY`
- **Via OpenRouter** (alternating with OpenAI): `AI::client('openrouter')->chat()->create($params)` with `openai/` model prefix. Config: `services.openrouter.*` → `OPENROUTER_API_KEY`
- **Via Nebius** (non-OpenAI models only, e.g. `Qwen/Qwen3-30B-A3B-Instruct-2507`): `AI::client('nebius')->chat()->create($params)`. Config: `services.nebius.*` → `NEBIUS_API_KEY`
- **Via Gemini** (translation/analysis): Raw `Http::asJson()->withToken(config('services.gemini.api_key'))->post('https://' . config('services.gemini.api_endpoint') . '/chat/completions', $params)`. Model: `gemini-3.1-pro-preview`. Config: `services.gemini.*` → `GEMINI_API_KEY`
- **Via Anthropic direct** (deep analysis batches): Raw HTTP to Messages Batches API with `x-api-key` header. Model: `claude-opus-5-5` (adaptive thinking, effort `max`). Config: `services.anthropic.*` → `ANTHROPIC_API_KEY`
- **`AI::client($name)`** (in `app/AI.php`): Factory that creates OpenAI SDK clients using `config("services.$name.api_key")` and `config("services.$name.api_endpoint")`. Used for openrouter, nebius, anthropic.
- **NEVER** use raw HTTP for OpenAI GPT models — always use the `OpenAI` facade. NEVER use Nebius credentials for GPT models.
- **GPT-5 family does NOT support `temperature`** — `gpt-5`, `gpt-5-mini`, `gpt-5-nano`, `gpt-5.6-terra`, `gpt-5.6-luna` all reject any temperature value other than the default (1), both via OpenAI directly and via OpenRouter. Use `reasoning_effort` instead for output control. Only non-GPT-5 models (Qwen, Gemini) accept custom temperature.
- **`reasoning_effort` levels**: `gpt-5-mini` and `gpt-5-nano` support only up to `high`. `gpt-5.6-terra` and `gpt-5.6-luna` take `none` to `max` (default `medium`). `xhigh` is only available on larger models (`gpt-5.5`, `o3`, `gpt-6-astra`; Astra also takes `max` but not `none`/`minimal`). Using unsupported levels causes API errors.

## AI Cost Management
- **OpenAI free token program**: Data-sharing program gives 1M tokens/day for larger models (`gpt-6-astra`, `gpt-5.5`, `o3`, etc.; also `gpt-6-luna` despite the name) and 10M tokens/day for smaller models (`gpt-5-mini`, `gpt-5-nano`, `gpt-5.6-terra`, `gpt-5.6-luna`, `o4-mini`, etc.). Each limit is shared by its group, a request that would cross it is billed in full, and calls through OpenRouter count too (OpenRouter uses our OpenAI key). Check eligible models at OpenAI dashboard before switching to a new model
- **Daily token tracking**: `AiUsage` model tracks daily OpenAI token consumption. `AnalyzeNewsJob` checks `AiUsage.total_tokens` against the 1M daily limit before using large OpenAI models (`gpt-6-astra`); only the analyzer and the deep image captions (`FileHelper::generateImageCaption(..., true)`) add to that counter. When limit is reached, `$isOA` is set to `false` and the job falls back to **Gemini** (`gemini-3.1-pro-preview`) instead — this is the cost-control mechanism to stay within the free tier
- **Gemini free tier**: Only Flash models (`gemini-3-flash-preview`, `gemini-3.1-flash-lite-preview`) have free tier. Pro models (`gemini-3.1-pro-preview`) require paid billing — used as fallback when OpenAI free quota is exhausted because it's still cheaper than paid OpenAI

## Gotchas
- **NEVER redeclare properties defined by Laravel traits** — `Queueable` defines `public $connection`, `public $queue`, etc. Redeclaring with a different type OR a different default value causes a **fatal error** ("definition differs and is considered incompatible"). To override: set the value in the constructor (`$this->connection = 'some_connection'`), never as a class property.
- **PHP-only stack** — no Python/Node dependencies; everything must run in pure PHP on shared hosting
- **Verify vendor packages on bigcats** after deploy — `composer install --no-dev` may skip packages
- **Single cron entry on bigcats**: `* * * * * php artisan schedule:run` — ALL scheduling is inside Laravel `Kernel.php`, no external cron entries
- **`NewsStatus` is an int-backed enum** (`app/Enums/NewsStatus.php`) — use integer values (not strings) in tinker/raw queries: CREATED=0, PENDING_REVIEW=3, REJECTED_MANUALLY=4, APPROVED=5, BEING_PROCESSED=10
- **`DailyStat::flushCache()` runs after each species in `loadNews()`** — fetch counters (raw_http, jina, diffbot, scraperapi) accumulate via `Cache::increment()` during extraction but only persist to DB on flush. If flush calls are removed or the process dies before them, the dashboard "Content Fetching Today" shows 0.
- **`gc_collect_cycles()` after each species fetch** — the HTML5 parser (masterminds/html5) used by Readability creates circular references that PHP's refcount GC doesn't reclaim. Without explicit GC, memory accumulates across species iterations and can exceed the 128MB limit, killing the process.
- **`FlickrPhotoController::process()` chains into `NewsController::process()`** — the `flickr-photo` hourly scheduler command is the trigger for automated news loading, not a separate cron. Trace: `Kernel.php` → `flickr-photo` (hourly) → `FlickrPhotoController::process()` → `app(NewsController::class)->process()`
- **When `.env` changes on bigcats**, always run `php artisan config:cache` (not just `config:clear`) — Laravel may serve cached config otherwise
- **NEVER run `queue:retry all`** — this re-queues ALL failed jobs at once and can flood the queue with hundreds of stale jobs, blocking the entire pipeline. Always inspect failed jobs first with `DB::table('failed_jobs')->get()` and retry specific jobs by UUID: `php artisan queue:retry <uuid>`. There is no valid reason to blindly retry all failed jobs.
- **Queue workers use `runInBackground()`** in Kernel.php — this is critical to prevent `schedule:run` parent processes from piling up (~89MB each). Without it, each `schedule:run` waits 180s for foreground workers, stacking 6+ schedulers consuming ~534MB. NEVER remove `runInBackground()` and NEVER add additional queue worker lines — a previous attempt to add separate `long_running` workers doubled process count, pushed memory from ~400MB to ~700MB, and caused cPanel to kill the `flickr-photo` news fetching process.
- **Single queue with `retry_after=1800`** (`config/queue.php`) — all jobs including `AnalyzeNewsJob` and `ApplyNewsAnalysisJob` use the default `database` connection. PID guards handle retry_after collisions (alive → release, dead → resume from cached state). No separate `long_running` queue.
- **cPanel process killer** — shared hosting (1GB RAM, 128MB PHP memory_limit) kills processes exceeding memory/CPU thresholds. The `flickr-photo` command runs 20-50 minutes; reducing memory pressure (fewer workers, GC between species, blocking junk domains) is essential for run completion. On 2026-03-22, 6/16 hourly runs were killed before completing.
- **Multiple PHP binaries on bigcats** — `/usr/local/bin/php` and `/opt/alt/php84/usr/bin/php` coexist. The scheduler/cron uses the alt path. When spawning PHP subprocesses from artisan commands, always use `PHP_BINARY` constant (not bare `php`) to ensure the child uses the same binary, config, and extensions as the parent.
- **`QueueWorkDynamic` is one-shot** — each worker processes ONE job (`queue:work --once`) then exits. Before taking a job, it spawns a replacement via `exec()` if under `--max-workers` cap. The scheduler (`everyMinute()`) seeds one worker per minute; spawn cascade fills remaining slots. Idle workers exit within 55s (`--max-time`).
- **MariaDB `XOR` is LOGICAL, not bitwise** — `XOR` returns 0 or 1 (boolean), `^` is the bitwise XOR operator. Always use `^` for bit operations: `BIT_COUNT(col ^ ?)`, never `BIT_COUNT(col XOR ?)`
- **`composer install` on bigcats runs `filament:upgrade`** which clears config cache — always run `php artisan config:cache` after
- **Flickr can list a photo size and answer 403 for its file** (every `_o.jpg` original since Dec 2026) — `FlickrPhotoController::loadPhotoFile()` tries the 3 largest sizes under 2000 px, then logs `Photo file not loaded` and leaves the photo for the next run. A new photo (status 0) without a file for 48 runs (counted in the cache) becomes status 7 (`No file after 48 runs, given up`, and a Telegram note with the links). Only runs that got more photo files than they missed count, and each counted run renews the counter's 30 days: `run not counted` in the log with many photos means the file host, the folder or the PHP settings, not the photos (with one or two it is just a quiet hour). Only `https://*.staticflickr.com` jpg/png/gif addresses are downloaded, and a file that isn't an image is dropped. Errors are caught per photo (`Photo processing failed`), around the publishing step (`Flickr photo publishing error`: nothing is published that hour, news and photos go on) and around the search (`Flickr photo search error`: no new photos that hour, the queue goes on); photos piling up in status 0 mean these errors, not an empty Flickr.
- **Flickr error codes** (`FlickrPhotoController::requestPhoto()`): 1 (deleted) and 2 (private) say that the photo is gone; any other code is about the API or the key and must never change a photo's status (a `getLicenseHistory` error once could mark the whole queue as status 7).
- **`FlickrPhotoStatus` is an int-backed enum** — CREATED=0, REJECTED_BY_TAG=1, REJECTED_BY_CLASSIFICATION=2, PENDING_REVIEW=3, REJECTED_MANUALLY=4, APPROVED=5, PUBLISHED=6, REMOVED_BY_AUTHOR=7, REJECTED_BY_DUPLICATION=8
- **ApplyNewsAnalysisJob system prompt** is constructed by slicing `analyzer.md` via `Str::before('1.')` + `Str::afterLast("\n")` — this extracts ONLY the 3-line preamble + date, stripping all 26 numbered rules. This is intentional (the applier applies corrections, doesn't need analyzer rules), but the slicing is fragile and breaks if `analyzer.md` structure changes.

- **Translation prompts are shared with the translation-qa skill** — `resources/prompts/{translate,analyzer,editor}.md` drive `TranslateNewsJob` / `AnalyzeNewsJob` / `ApplyNewsAnalysisJob` and are copied into `.claude/agents/translation-*.md`. After editing one, run `node .claude/skills/translation-qa/generate-agents.mjs` and commit the agents; `tests/Unit/Prompts/TranslationPromptsTest.php` fails on a stale copy, on a changed preamble/date line, and when the five blocks that translate.md and analyzer.md share (glossary, calque-marker words, direct speech, removals, typography) differ: change those blocks in both files. Don't renumber analyzer rules (workflow.mjs names rule 26, the date line). Since 2026-12-19 the analyzer counts the signs of translation its rules describe as errors («у» before a vowel, English word order, officialese, marker words, connectors over the limit, literal or long headline, unadapted local details, mixed terms/names/typography) and may delete service details (phones, photo captions, datelines, bylines). Since 2026-12-26 quotes nobody would say aloud (the translator builds them as living speech; the analyzer, which never sees the original, touches only the plainly broken ones), overused replacements («не обійтися», «осередок», «охорона»), restatements without a new fact, the source outlet's notes that an author or expert could not be reached and press-release pathos count too (the silence or refusal of authorities, companies and anyone criticised stays); a sentence that matches none of the descriptions is still left alone. Percent is written without a space (`40%`), habitat is «оселище».

- **Google News URLs bypass pre-fetch filters** — `$article['link']` from Google News is `news.google.com/...` (a redirect), not the real URL. Domain/path filters in the `getNews()` loop only catch GDELT articles (direct URLs). For Google News articles, filtering must also happen inside `extractContent()` after `urlDecoder->decode()` resolves the real URL (line ~444).

- **API routes have NO `/api` prefix** — `RouteServiceProvider::boot()` loads `routes/api.php` with `Route::middleware('api')->group(...)` but **without** `->prefix('api')`. So api.php routes live at the **subdomain root**: `https://api.abysim.com/news`, `/bluesky`, `/flickr-photo`, etc. — `https://api.abysim.com/api/...` 404s. (`api` is the subdomain, not a path segment; `php artisan route:list` shows the real, prefix-free URIs.) The app also can't `route:cache` (the `/user` route is a closure), so new routes go live the instant files land on bigcats — only `config:cache` matters after a deploy. `GET /flickr-photo` and `GET /news` start the processing by hand and need the MCP token (`api.token:mcp`); the hourly run is the scheduler's artisan command and doesn't use them.
- **Connecting accounts** (`/fediverse/login?url=…&cat=…`, `/twitter/login` and their callbacks) needs the `/admin` login: `RouteServiceProvider` puts both route files behind the panel's own checks (`panel:admin`, Filament's `Authenticate` and `AuthenticateSession`). Without the login the browser goes to `/admin/login` and from there on to the address. A failure shows a fixed text; the reason is in the log (`Fediverse login error`, `Twitter login error`). `/bluesky` needs the connection's exact secret (letter case included); the handle ignores letter case.
- **Bot commands belong to the update's sender**: `AppServiceProvider` sets the library's update filter, which gives every update an empty command list (`commands_objects`, a protected property of longman/telegram-bot), so the library picks the commands for that sender. There is only one filter: another `setUpdateFilter()` call would replace this one. The review buttons (`CallbackqueryCommand`) act only for `TELEGRAM_ADMINS`. Run `BotUpdateAccessTest` after updating the library.
- **translation-QA internal endpoints** (`GET`/`POST /news/{id}/translation`, `NewsTranslationController`, added 2026-06-02) — called by the `translation-qa` skill's haiku agents (`fetch-api.mjs`/`post-api.mjs`). Bearer-auth via `TQA_API_TOKEN` (`.env` + `VerifyApiToken` middleware, alias `api.token`); callers **must send `Accept: application/json`** or a validation failure returns a `302` redirect instead of `422` JSON. POST uses `$model->save()` (observer fires → Telegram caption refresh) and does ALL verification server-side (optimistic md5 lock → 409; UTF-8 + C0-strip; **64 KB BYTE cap via `strlen`**, not char `max:`; sets `is_translated/is_deep/is_deepest=1, is_auto=0` + optional `cycles`→`analysis_count`). Two options: without `publish` it only saves (the skill's «Перекласти», `--translate-only`); with `publish: true` (the skill's «Перекласти та підтвердити», `--approve`, sent only after a converged run; MCP `news_translation_save` takes the same flag), a successful save then presses the review keyboard's ✅Approve or 📤Publish button through `NewsReviewKeyboard::press()` (`NewsTranslationService::publish()`, only from status 3: in status 10 a running job would later set it back to 3 and drop the approval; never for `outcome: capped`), and the reply's `published` says what happened (`ok:false` + `error` when nothing was pressed); a failed press doesn't undo the save. So `TQA_API_TOKEN` (and `MCP_API_TOKEN`) can now approve/publish news as well as save translations.

- **photo-filter endpoints** (`/flickr-photo/filter/{queue,gone,apply,undo,followup}`, `PhotoFilterController` + `PhotoFilterService`, added 2026-12-12) — used by the photo-filter skill from Claude Code and claude.ai (`.claude/skills/photo-filter/pf.sh`). Bearer token `PHOTO_FILTER_API_TOKEN` (`.env` on bigcats and locally) via `api.token:photo_filter`; the middleware's parameter picks `services.<name>.token` (default `tqa`). `apply` is a dry run unless the body has `"apply": true`, changes only status-3 photos, and records each change in `storage/app/photo-filter/<run>.json` first.

- **MCP server** (`/mcp`, added 2026-12-12; `routes/ai.php`, `App\Mcp\Servers\BigCatsServer`, tools in `App\Mcp\Tools`) — laravel/mcp 0.4 (the last line for Laravel 10) behind `throttle:120,1` and `api.token:mcp` (bearer `MCP_API_TOKEN`). Claude can't connect here directly: the bigcats host firewall drops claude.ai's OAuth requests. So the connector is `https://bot.abysim.com/mcp`, a gateway in the bot repo on the VPS (`mcp-gateway/`) that does the claude.ai OAuth (the owner taps the consent page's bot link and types the code the bot gives only them) and logs every call and forwards each JSON-RPC call here with the token. Tools cover the API, the skills' SSH steps, the bot's buttons and commands and the admin pages; button/admin tools call the same controller method as the original (`news_action`, `photo_action`) and only where the button exists for the item's state; `queue_jobs`, `logs` and `artisan` (background, output in `storage/app/mcp-artisan/`, `stop` ends a run, one live run per command; it refuses the global `--env` in any spelling, also after `--`, because Laravel reads it from the raw argv and would load another `.env`) cover the hand-run SSH jobs. Log lines, job errors and artisan output go through `App\Mcp\Secrets::scrub()` (every config value under a key/token/secret/password key, also URL-encoded and `\/`-escaped, plus Telegram, `?api_key=` and Bearer shapes → `<secret>`) and come back in `untrusted_*` fields: anyone can write a log line. `news_action image` and `news_edit media` refuse values containing the placeholder. Skill tools wrap `PhotoFilterService`, `NewsTranslationService`, and `NewsFilterService` (a port of the news-filter SSH scripts and `sheet.mjs`, sharing their run files; `NewsFilterSheetTest` holds both sheets equal, so change them together). Writes are dry runs unless `apply: true`, which also sends a Telegram note. `composer require/update` needs `--no-security-blocking` (two laravel/mcp advisories that don't apply). A tool without arguments lists `inputSchema` as `{"type":"object"}` with no `properties` (`BigCatsTool::toArray()`): the gateway decodes tools/list into PHP arrays, so an empty `{}` reached claude.ai as `[]`, which drops the tool (admin_stats was missing from 2026-12-20 until this fix, PR #20); `McpServerAuthTest` checks every schema after that round trip. Revoke access: change `MCP_API_TOKEN` here and in the gateway's `~/web/bot.abysim.com/private/mcp_config.php`, then `config:cache`.

- **News review page** (`/admin/news-review`, `App\Filament\Pages\NewsReview`, view `filament/pages/news-review.blade.php`, added 2026-12-17): the Telegram review messages as cards (image, title, opening text, source link) with the bot's own buttons. Tabs: **Відфільтровані** (default) = items in review/being processed that the news-filter skill kept (the `kept` lists of all run files in `storage/app/news-filter/*.json`, `NewsReview::keptIds()`) or that the user already took up (cleaned, translated, `is_auto`, status 10); **Не відфільтровані** = the other items in review (an old `?tab=review` link opens it); **Схвалені**. The buttons come from `News::getInlineKeyboard()` through `App\Services\News\NewsReviewKeyboard` (also used by the MCP `news_action` tool), so a button shows only where the bot shows it and a press calls the same `NewsController` method with the review message, as `CallbackqueryCommand` does. 🛠️Title/Image/Tags set the field like the bot's text commands; 🛠️Image also takes a file from the device (JPG/PNG/WebP up to 5 MB, `NewsReview::storeUpload()`): it is saved as `storage/app/public/news/uploads/{id}-{md5}.{ext}` (`News::UPLOAD_DIR`) and `media` becomes its public URL, as the bot sets a photo sent to it. That file is the item's source, like an outside address: `News::loadMediaFile()` and `NewsController::restore()` read it (`News::uploadedMediaPath()`, only the item's own upload) into the usual working file instead of fetching our own address, so the decline/publish cleanups that delete the working file don't lose it; the `News::updated` observer deletes it when `media` changes to anything else. PHP's upload limit is 8M (post 10M) in `public/.htaccess`, also to set in cPanel's MultiPHP INI Editor so cPanel doesn't write 2M back. The save reports `нічого не змінено` when the value is the stored one (also what a submit with a file that never uploaded looks like), and a warning instead of `збережено` when Telegram refused the new photo (the observer leaves the refusal in the cache under `News::MEDIA_ERROR_CACHE`); the upload field's validation messages are Ukrainian (`NewsReview::UPLOAD_MESSAGES`); 🔍Analysis opens the text in a window instead of sending it to Telegram. The Approved tab has the bot's ❌Cancel Approval. Every href/src on the page goes through `NewsReview::safeUrl()` (http/https only), and Filament's button `href` is passed through `e()` because `generate_href_html()` writes it unescaped. `media` can be a Telegram file URL with the bot token: the page shows it, and any media URL that `Secrets::scrub()` would mask (a `?token=`/`key=` in the query), through `filament.admin.news-review.image` (`NewsReviewImageController`, behind the panel login: https only, no redirects, public hosts only, raster images only, errors as empty responses so the debug page never shows the record, the file kept in `storage/app/news-review-images/` (written to a `.tmp` name and renamed) and dropped after 14 days or when the item's media changes); the 🛠️Image field and the news edit form's `media` show it masked by `Secrets::scrub()`, the form keeps the stored URL while its masked value is unchanged and refuses any other masked value (`NewsResource::unmaskMedia()`). Button labels go through `NewsReview::label()` (non-breaking hyphen, trailing emoji joined) so a phone breaks them only between words. Layout lives in the view's `<style>` block (`news-review-*` classes): rows wrap only where they can't fit (320 px), and from 768 px the image sits in a column beside the text. `News` and `FileHelper::getUrl()` log media URLs and fetch errors through `Secrets::scrub()`, and `getUrl()` never falls back to ScraperAPI for a URL that `Secrets::scrub()` would change (Telegram file URL with the bot token, `?token=`/`key=`): it throws the scrubbed error instead. A press reports failure when the item's state didn't change as the button should (e.g. publishArticle that BigCats refused).

## Resetting Articles for Re-processing
- **Full re-translation reset** requires clearing ALL of: `publish_title`, `publish_content`, `is_translated` (set to false), `status` (set to 10), `analysis`, `previous_analysis`, `content_hashes`, `analysis_count` (set to 0), `is_deep`/`is_deepest` (set to false), `is_auto` (set to true)
- **TranslateNewsJob skips** if `is_translated=true` (line 58) — MUST clear this flag or translation won't run
- **TranslateNewsJob reads from `publish_content`** (line 77), not `content` — if `publish_content` has corrupted text, translation will re-translate the corruption. Reset `publish_content = content` and `publish_title = title` to restore original English
- **Always check queue first**: `DB::table('jobs')->where('payload', 'like', '%{article_id}%')->get()` — delete stale jobs BEFORE dispatching new ones, or old jobs will run concurrently and corrupt content
- **Job constructors take `int $id`**, not model instances: `TranslateNewsJob::dispatch($id)`, `AnalyzeNewsJob::dispatch($id, $isAuto)`

## News Search Architecture
- **Species query routing** (NewsController lines ~358-414): species with `exclude` terms in `resources/json/news/species/{lang}.json` get **separate queries** (one per species with their exclusions). Species with empty `exclude` arrays get **batched into one combined query** (grouped by query length limit).
- **Species config**: `resources/json/news/species/en.json` — each species has `words` (positive search terms), `exclude` (title-filter exclusion terms), `excludeCase` (case-sensitive excludes for proper nouns)
- **Query pipeline**: `GeneratesSearchQuery::generateSearchQuery()` builds `(word1 OR word2) !exclude1 !exclude2`, then `FreeNewsService::getNews()` converts `!` to `-` before passing to Google News / GDELT APIs
- **Adding exclusion terms to a species** moves it from batch to separate query — this is intentional and correct

## External API Quirks (News Sources)
- **GDELT API** has aggressive rate limits (HTTP 429 or plain-text "limit requests" on 200). When testing, minimize live calls, add delays between requests, and if you get 0 results — check logs for 429 before concluding the code is broken. Suggest waiting 60s and retrying rather than assuming the query is wrong.
- **GDELT rate-limit strategy**: Never run more than 2-3 GDELT queries in a single test session. If you need to test query syntax, test with Google News first (more tolerant), then confirm with one GDELT call. If GDELT returns 0 results after previous calls in the same session, assume rate limiting — do NOT retry repeatedly.
- **Google News RSS** does NOT support wildcards (`*`) in positive search terms inside `(... OR ...)` groups — the query silently returns 0 or stale results. Exclusion wildcards (`-horoscop*`) are harmless but don't actually do prefix matching; the PHP-side title filter handles real wildcard exclusion.
- When debugging news search issues, **always check `storage/logs/laravel-*.log`** for rate-limit warnings and raw article counts before drawing conclusions about code correctness.

## Content Fetching Fallback Chain
- **4-step chain** in `FreeNewsService::extractContent()`: Raw HTTP (4s) → Jina Reader (10s) → Scrape.do (15s) → ScraperAPI (30s, paid)
- **Jina Reader** returns clean markdown — skips Readability extraction, extracts image from markdown, sleeps 2s for rate limiting (20 RPM free tier)
- **Scrape.do and ScraperAPI** return raw HTML — goes through Readability extraction as before
- **Config**: `config/scraper.php` — `JINA_URL`, `SCRAPEDO_URL`/`SCRAPEDO_KEY`, `SCRAPER_URL`/`SCRAPER_KEY`
- **Empty API keys** cause the step to be silently skipped
- **`blocked_domains.json`** (`resources/json/news/blocked_domains.json`): domains skipped entirely during content extraction. E-commerce/fashion sites (eBay, Amazon, etc.) pass Google News keyword filters but waste 30-60s + memory on the 4-step extraction chain for zero useful content. Add new junk domains here when they appear in logs.
- `FileHelper::getUrl()` is NOT used by `extractContent()` — it has its own inline chain. `FileHelper::getUrl()` is still used by other callers (e.g. GoogleNewsUrlDecoder)
- **`FileHelper::getUrl()` chain**: direct request (4s) → for binary fetches only (`$isBinary`, the news media and Bluesky image uploads), the VPS scraper in raw mode (`scraper.vps_url`/`vps_key`, 15s, skipped when either is empty) → ScraperAPI (30s). The VPS doesn't pass on the source's status (a 403/404 page arrives as 200 HTML), so its reply counts only when the body is non-empty and `getMimeType()` says jpeg, png, gif or webp (no SVG); a 503 (busy, one request at a time) or any failure goes on to ScraperAPI. A third argument `$useVps=false` skips the VPS (Bluesky's `uploadImage()` passes it on its retries, so each of its 5 tries doesn't add 15s). ScraperAPI errors and timeouts come back scrubbed (a timeout's message holds the key). A URL that `Secrets::scrub()` would change (Telegram file URL with the bot token, `?token=`/`key=`) goes to neither.
- **`news:clear-url-cache`** artisan command clears cached news URLs without flushing other cache entries

## Related Projects (local sibling directories)
- **VPS Scraper**: `/DATA/xampp/htdocs/scrap/` — self-hosted scraping API at `scrap.abysim.com`. Has its own `CLAUDE.md` with SSH alias (`vps-web`), architecture, and log commands. **Always read the sibling CLAUDE.md before SSH-ing to the VPS.**

## Running artisan tinker locally (no DB)
- Local MySQL is not running — use env overrides to bypass DB: `TELEGRAM_API_TOKEN="" DB_CONNECTION=sqlite DB_DATABASE=":memory:" p artisan tinker`

## News Processing Pipeline (Jobs)
- **Pipeline order**: `CleanNewsContentJob` → `TranslateNewsJob` → `AnalyzeNewsJob` ↔ `ApplyNewsAnalysisJob` (cycle)
- **`CleanNewsContentJob`**: Content cleanup via `gpt-5.6-terra`, `reasoning_effort: medium` (OpenAI facade). Prompt loaded from `resources/prompts/cleaner.md`. Model and prompt changed together on 2026-10-04: the old prompt on terra cut article text in tests, so never change one without re-testing the other. Two modes: `'auto'` (pipeline cleaning for FreeNews, chains to TranslateNewsJob) and `'manual'` (Telegram button, handles retranslation). No inner retry loop, `$tries=2`, `$timeout=120`. An empty reply throws so the queue retries; a reply of 100 chars or less keeps the original. On exhausted retries, marks cleaned with original content and proceeds
- **`TranslateNewsJob`**: Translates via Gemini (`gemini-3.1-pro-preview`). 4-iteration inner retry loop, `$tries=2`, `$timeout=3600`. On success dispatches `AnalyzeNewsJob` if `is_auto`
- **`AnalyzeNewsJob`**: Quality analysis. 4-iteration inner retry loop with model alternation. `$tries=2`, `$timeout=7200`
- **`ApplyNewsAnalysisJob`**: Applies analysis edits to the article. 4-iteration inner loop: `gpt-5.6-terra` (OpenAI) for `$i<=1`, `openai/gpt-5.6-terra` (OpenRouter) for `$i>1`, both with `reasoning_effort: high`; the sentence-count verifier and the flip-flop variant selector use `gpt-5.6-terra` too. `$tries=2`, `$timeout=360`

### Analyze ↔ Apply auto-cycle (when `is_auto=true`)
1. `AnalyzeNewsJob` produces analysis. If "Так" (Yes) → dispatches `ApplyNewsAnalysisJob`
2. `ApplyNewsAnalysisJob` applies edits, clears `analysis` → dispatches `AnalyzeNewsJob` (which increments `analysis_count` at line 280 when it saves the result)
3. Steps 1-2 repeat. Cycle limit checked in `ApplyNewsAnalysisJob`: **32** for `platform=='article'`, **16** for others
4. **Known gap — orphaned articles**: Articles can get stuck at `status=10` (BEING_PROCESSED) with no pending job. Two causes: (a) all 4 inner-loop iterations throw caught exceptions and the for-loop exits silently, (b) **`retry_after=1800` collision** — the database queue re-releases a reserved job after 1800s while the original worker is still running. A second worker picks it up, the guard clause (`status != PENDING_REVIEW`) returns early, Laravel treats it as "success" and **deletes the job row**. The original worker continues but the job is gone. This affects jobs running >1800s (AnalyzeNewsJob with deep analysis). Check for orphans: `News::where('status', 10)->where('updated_at', '<', now()->subMinutes(30))->where('is_auto', true)->get(['id','analysis_count'])`
5. **Escalation to deep**: two paths trigger `is_deep=true` + `analysis_count=0` + re-dispatch:
   - `AnalyzeNewsJob`: analysis says "Ні" (No) → escalates to deep immediately
   - `ApplyNewsAnalysisJob`: cycle limit exceeded → escalates to deep
6. **Deep cycle** runs the same loop but with Claude Opus 5.5 instead of GPT-6 Astra/Gemini. If deep also hits "Ні" → sets `is_deepest=true`, `is_auto=false`, notifies admin
7. If deep cycle limit also exceeded → sets `is_auto=false`, notifies admin ("Deepest analysis limit reached")

### Oscillation detection (content_hashes + previous_analysis)
- **`content_hashes`** (JSON): Per-sentence hashing via `SentenceHasher`. Structure: `{cycles: [{hashes: [sentence1_md5, sentence2_md5, ...]}, ...]}`. Each cycle entry = one Apply iteration's snapshot of all sentence hashes. Title is hashed with `title:` prefix to distinguish from content sentences
- **Flip-flop detection** (`SentenceHasher::detectFlipFlops`): Level 1 (full reversion) compares sorted hash set against older cycles; Level 2 (partial) checks if any new sentence hash appeared in an older cycle. Needs **2+ prior cycles** minimum for set comparison. When flip-flop detected: AI selects best variant per oscillating sentence via `gpt-5.6-terra`, saves resolved content, then **hands back to analyzer** (never escalates directly). The analyzer gets the final say on escalation via the existing "Ні" two-strike logic.
- **`SentenceHasher`** (`app/Helpers/SentenceHasher.php`): Pure helper — `splitSentences()`, `hashSentences()`, `detectFlipFlops()`, `hash()`, `stripTitlePrefix()`, `isOldFormat()`, `buildVariantSelectionPrompt()`. Ukrainian abbreviation protection via `ABBREV_PATTERN` constant.
- **`previous_analysis`** (TEXT): Previous round's corrections injected into analyzer's user message so it can choose the better variant instead of flip-flopping
- Both fields reset on tier escalation (each tier starts fresh)
- Reset handlers: `translation()`, `counter()`, `deepest()` clear both; `deep()` clears both; `reset()` clears only `previous_analysis`
- Sentence hash: `md5(mb_strtolower(preg_replace('/\s+/', ' ', trim($sentence))))` — per-sentence, not whole-article

### AnalyzeNewsJob model routing
- `$isOA` = `platform == 'article'` OR `config('app.is_news_by_openai')`
- `is_deep` + `$i<=1`: `claude-opus-5-5` via Anthropic Batches API (polls for result with 30s sleep loop)
- `is_deep` + `$i>1`: `anthropic/claude-opus-5.5` via OpenRouter, `reasoning.effort: max`
- `!is_deep` + `$isOA` + `$i<=1`: `gpt-6-astra` via OpenAI facade
- `!is_deep` + `$isOA` + `$i>1`: `openai/gpt-6-astra` via OpenRouter
- Anthropic replies are read by block type (`anthropicText()`), not by position: Opus 5.5 can start with several thinking blocks, and a refusal comes back as `stop_reason: "refusal"` with empty `content`
- `!is_deep` + `!$isOA` (all `$i`): `gemini-3.1-pro-preview` via direct Gemini HTTP

### Job inner retry pattern
- Most AI jobs use `for ($i = 0; $i < 4; $i++)` with provider alternation: direct API for `$i<=1`, OpenRouter fallback for `$i>1` (or odd/even alternation in ApplyNewsAnalysisJob)
- This is separate from Laravel's `$tries` (queue-level retries on job failure). Both layers provide resilience
- When changing AI models: update BOTH the direct API model name AND the OpenRouter-prefixed variant in the same ternary
- **"Ні" two-strike confirmation is essential**: when `i=0` returns "Ні", the code retries at `i=1` before escalating. Both i=0 and i=1 use direct OpenAI (OpenRouter only at i>=2). ~36% of "Ні" results flip to "Так" on retry — do NOT suggest removing this as an optimization

### AnalyzeNewsJob kill recovery
- **PID guard**: On `retry_after` re-release (1800s), guard checks `posix_kill($pid, 0)` from cached state. Alive → `release()`. Dead → resume from cached `$i`/`$j` + Telegram notification.
- **Cache state**: `Cache::get('analyze_job_state_{id}')` stores `{pid, i, j, batch_id, poll_start_time}`. Updated every polling iteration (30s). TTL = `TIMEOUT` (7200s).
- **Scheduler safety net**: `news:resume-orphaned` runs every 5 min, catches articles stuck at `BEING_PROCESSED` longer than `TIMEOUT` with no live worker PID.

### Other jobs (no AI models)
- **`NewsJob`**: Wrapper calling `NewsController::process()`. `$tries=1`, `$timeout=3500`. Constructor: `__construct($load=false, $force=false, $lang=null, $publish=true)`. To manually dispatch for a specific language: `NewsJob::dispatch(true, true, 'uk', false)` — `$load` must be `true` to load news, `$force=true` bypasses the hourly schedule check (otherwise `shouldLoadNews()` may skip if already ran this hour), `$publish=false` to skip auto-publishing
- **`ProcessTelegramChannelPost`**: Media group coordination via Cache. Photo download retry (5 attempts), media group wait loop (4 iterations with sleep)
- **`PostToSocial`**: Posts to social platforms. No loops. `$timeout=180`

## Telegram Album Publishing Pipeline

Telegram channel albums (media groups with N photos) fan out into N separate `channel_post` webhooks from the Telegram Bot API, one per photo. Each maps to its own `ProcessTelegramChannelPost` job. The pipeline coordinates these N jobs through a Cache-based rendezvous before a single "head" worker publishes the complete album as a chain to X, Bluesky, Fediverse, etc.

### 4-Stage Flow
1. **Webhook fan-out**: Telegram delivers N `channel_post` messages (one per photo) sharing `media_group_id`. The Telegram custom-fetch scheduler dispatches N `ProcessTelegramChannelPost` jobs.
2. **Cache rendezvous**: Each job reads `Cache::get($mediaGroupId)`. The first arrival elects itself "head" (`isHead=true`), creates the cache entry with a 60s TTL. Subsequent arrivals append their own `{isHead=false, text, url, path}` slot. See `app/Jobs/ProcessTelegramChannelPost.php:83-92`.
3. **Head wait loop**: Head worker sleeps `8s × up to 4 iterations` (max ~32s), polling the cache each iteration for all slots to have `path` populated. Non-head workers sleep `1s × 4` and return after their own slot is filled. See `app/Jobs/ProcessTelegramChannelPost.php:148-207`.
4. **Chain publish**: Head dispatches `PostToSocial` with the full assembled `$media` array. `Social::splitPost` (`app/Social.php:163-173`) chunks media into groups of `MAX_MEDIA_COUNT` (4 for Bluesky+Twitter), producing a chain of posts: first post carries the caption, subsequent posts carry 4 more photos each.

### Invariants — DO NOT BREAK
Future changes to the queue worker pool, `ProcessTelegramChannelPost`, or `PostToSocial` must preserve:

1. **Spawn-on-exit in `QueueWorkDynamic::handle()` `finally` block** — when the pool was at `--max-workers` AND jobs are still pending at exit time, the exiting worker MUST spawn a replacement. Without this, N-photo albums with N > max-workers drop the tail photos (the head's 32s cache wait expires before workers arrive to populate slots 7, 8, …). The spawn check (`count($pids) >= $maxWorkers && availableJobCount() > 0`) AND the self-removal from the PID list MUST run inside a single `withPidLock()` scope so concurrent exits can't each see count-at-cap independently and produce a burst of `spawnWorker()` forks — on 1GB bigcats a 6-wide spawn burst would peak process memory past the cPanel killer threshold. Startup-rejected workers (the `!registerWorker(...)` `return 0` at the top of `handle()`) correctly skip spawn-on-exit because they exit BEFORE the `try` block, so `finally` never runs.
2. **Head wait ≥ 32s** (4 iterations × 8s sleep). Shorter = misses late photos under load. Longer is fine but adds webhook-to-post latency.
3. **`--max-workers` ≥ 4** in `Kernel.php` schedule. With fewer workers, even a 4-photo album saturates the pool and the head cannot advance.
4. **`MAX_MEDIA_COUNT = 4`** in both `app/Bluesky.php` and `app/Twitter.php` matches the platform API limits — do not raise above platform caps.
5. **Cache TTL 60s on `$mediaGroupId`** in `ProcessTelegramChannelPost` — must exceed the head's 32s wait plus network/download slack.

### Symptom → Root-Cause Table
| Symptom in X/Bluesky | Likely root cause | Where to look |
|----------------------|------------------|---------------|
| `N of M` photos posted, `M > N` | Worker pool exited at cap without spawning replacements | `QueueWorkDynamic::handle()` `finally` block — confirm `$shouldSpawnOnExit` + `spawnWorker()` still present |
| All photos posted but as one non-chained long post | `splitPost` not chunking | `app/Social.php:163-173`; verify `MAX_MEDIA_COUNT` constant on subclass |
| Caption appears on every post instead of the first only | Head's caption-hoisting loop broken | `ProcessTelegramChannelPost.php:186-203` |
| Album posted twice (two heads) | `isHead` collision not resolved | `ProcessTelegramChannelPost.php:166-178` collision handler |
| Entire album dropped silently | `$mediaGroupId` cache TTL expired before head finished waiting | Cache TTL at `ProcessTelegramChannelPost.php:86,90,144,160,169` |
| Posts have empty/missing images | Photo download retry (5 attempts) exhausted OR `PHP_BINARY` regression in spawn `exec()` | `ProcessTelegramChannelPost.php:112-123`; `QueueWorkDynamic::spawnWorker()` |

## FlickrPhoto Deduplication
- **Perceptual hashing** via `jenssegers/imagehash` (pHash algorithm) — 64-bit hash stored as signed `BIGINT` in `perceptual_hash` column on `flickr_photos`
- **Pipeline**: after classification in `processPhotos()`, `checkDuplicate()` computes hash, compares via `BIT_COUNT(perceptual_hash ^ ?) <= threshold`
- **Threshold**: configurable via `FLICKR_PHOTO_HASH_THRESHOLD` env (default: 10 Hamming distance out of 64 bits)
- **vs PUBLISHED**: new photo auto-rejected with `REJECTED_BY_DUPLICATION` (status 8)
- **vs queued (PENDING_REVIEW/APPROVED)**: largest file wins (sharpness proxy); loser gets PENDING_REVIEW; Telegram replies with Delete button sent to both
- **Hash permanence**: hashes persist in DB even after file deletion or manual approval override
- **Backfill command**: `php artisan flickr-photo:hash-backfill --detect [--dry-run] [--reject] [--threshold=N]`
- **Admin highlight**: the Title cell in `/admin/flickr-photos` shows a "Схожі фото (pHash ≤ N)" line under the input, listing the nearest published/approved/in-review photos (Flickr link, distance, status, hover-to-enlarge thumbnail). Declined photos and queued ones whose file was deleted (e.g. by the Telegram "Delete" button on a duplicate reply, which keeps the status) are left out: they are the already-dismissed twin. `FlickrPhotoDuplicateFinder::findForIds()` resolves the whole visible page in one self-join query (MySQL-only: `BIT_COUNT`, `^`); the column is `App\Filament\Tables\Columns\FlickrTextInputColumn`, which also writes the Ukrainian title/tags into an `sr-only` span because the inputs' values are set by Alpine and are missing from the HTML. Filament's prebuilt CSS has no custom theme, so utilities like `-mt-2`/`pb-3`/`text-warning-600` don't exist: use inline styles or `text-custom-*` with `--c-*` vars.

## Logs
- **Laravel log**: daily files `~/api/storage/logs/laravel-YYYY-MM-DD.log` on bigcats (UTC dates), kept `LOG_DAILY_DAYS=30` days in `.env`; older files are deleted automatically. Switched from the single `laravel.log` on 2026-10-03 17:17 UTC; the old `laravel.log` is no longer written. On the same day its 2026-09-03…2026-10-02 entries were split into daily files and everything older was deleted, so it holds only the 2026-10-03 entries from before the switch and can be deleted after about 2026-11-02. `laravel.log.zip` (105 MB) is an archive from July 2025.
- **PHP error log**: `~/api/error_log` on bigcats
- View recent logs: `ssh bigcats 'tail -100 ~/api/storage/logs/laravel-$(date -u +%F).log'`
- **Monitoring analysis pipeline**: filter out verbose JSON with `grep -v 'result:' | grep -v 'Updating'` — result lines contain full AI response payloads (100KB+)
- **Log timestamps are UTC**, but bigcats system clock is CET (UTC+1) — a log entry at `02:30` corresponds to server time `03:30`
- **Keep log entries single-line** — use `json_encode($data, JSON_UNESCAPED_UNICODE)` without `JSON_PRETTY_PRINT` in `Log::info()` calls, so entries remain greppable via `grep 'article_id' laravel-*.log`
