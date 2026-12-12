<?php

namespace App\Services\News;

use App\Enums\NewsStatus;
use App\Http\Controllers\NewsController;
use App\Jobs\CleanNewsContentJob;
use App\Models\News;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The news-filter skill's steps (.claude/skills/news-filter) for the MCP tools: the same logic as its SSH scripts
 * (dump-pending, sheet.mjs, clear-old, apply, followup) and its undo recipe. Run files are shared with those
 * scripts (storage/app/news-filter/<run>.json). Declines go through NewsController, as with the bot's buttons, and
 * only pending items the user hasn't picked (cleaned, translated, auto, queued job) change.
 */
class NewsFilterService
{
    private const STOP = 'a an the of in on at to for from by with and or but is are was were be been being has have had
        it its this that these those as into after over under new says said say more than about up out not no will can
        could would may might how why what when where who which his her their they them he she we our you your i
        і й та у в на з із зі до від для про що як це за по не чи але або вже ще його її їх він вона вони після під над';

    // Capitalised words that say nothing about which story an article tells.
    private const GENERIC = 'also there here some many most all one two three four five first last
        monday tuesday wednesday thursday friday saturday sunday january february march april may june july august
        september october november december jan feb mar apr jun jul aug sep sept oct nov dec
        photo photos image images credit getty reuters read share facebook twitter instagram copyright advertisement
        news video videos watch mr mrs ms dr whatsapp sms email print player play current time copy link linkedin
        reddit pinterest telegram messenger comments comment newsletter login sign menu search home cookie cookies
        privacy policy terms related trending popular latest stories story updated published posted sponsored close
        skip content click follow subscribe google apple android app youtube tiktok threads bluesky mastodon
        zoo zoos park national forest department wildlife service university conservation society trust reserve
        sanctuary fund foundation center centre institute ministry government state county city river lake mountain
        valley island north south east west northern southern eastern western central big cat cats game fish police
        authority council officials residents experts researchers scientists wild
        lion lions lioness tiger tigers leopard leopards snow cheetah cheetahs jaguar jaguars puma pumas cougar cougars
        lynx lynxes bobcat bobcats caracal serval ocelot panther panthers';

    // sheet.mjs runs in JS: \w, \b and \d are ASCII there, \s is this set. PHP's /u turns on Unicode classes, so
    // these patterns use the (*UTF) verb instead, which keeps \p{L} working without changing \w, \b and \d.
    private const WS = '\t\n\x{0B}\f\r \x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    private const PICKED = ['is_content_cleaned' => 'cleaned', 'is_translated' => 'translated', 'is_auto' => 'auto', 'queued' => 'queued'];

    private const HINTS = [
        'wall' => "/(*UTF)subscribers? only|subscribe to (?:continue|read)|continue reading|already a subscriber|(?:sign|log) in to (?:continue|read)|verify (?:that )?you(?:'re| are) (?:a )?human|enable javascript|are you a robot|access denied|captcha/i",
        'shop' => '/(*UTF)stock photo|licensable|royalty[- ]free|add to (?:cart|basket)|buy now|free shipping|\$\d+\.\d\d\b/i',
        'promo' => '/(*UTF)sponsored content|book now|itinerary|\btickets?\b|event details|date and time|join us|podcast|episode|\bregister\b|квитк|на правах реклами|партнерський матеріал/i',
    ];

    /**
     * Limits for one sheet under PHP's 128 MB: memory grows with the text, about 122 MB at 900 items of 7 KB
     * (measured), so both the item count and the content size are capped. Clear old items first.
     */
    public const MAX_SHEET_PENDING = 900;
    public const MAX_SHEET_BYTES = 5_000_000;

    private array $stop;
    private array $generic;

    public function __construct(private readonly NewsController $controller)
    {
        $this->stop = array_flip(preg_split('/\s+/', trim(self::STOP)));
        $this->generic = $this->stop + array_flip(preg_split('/\s+/', trim(self::GENERIC)));
    }

    /**
     * dump-pending.php: every pending item in full, plus the start of news approved, published or being processed
     * in the last 21 days, for duplicate checks.
     */
    public function dump(): array
    {
        $jobs = DB::table('jobs')->pluck('payload');

        $pending = News::select([
                'id', 'created_at', 'date', 'platform', 'language', 'species', 'source', 'link', 'title', 'publish_title',
                'content', 'is_translated', 'is_content_cleaned', 'is_auto', 'message_id',
            ])
            ->where('status', NewsStatus::PENDING_REVIEW->value)
            ->orderBy('id')
            ->get()
            ->map(fn (News $m) => [
                'id' => $m->id,
                'created_at' => (string) $m->created_at,
                'date' => (string) $m->date,
                'platform' => $m->platform,
                'language' => $m->language,
                'species' => $m->species,
                'source' => $m->source,
                'link' => $m->link,
                'title' => $m->title,
                'publish_title' => $m->publish_title,
                'content' => $m->content,
                'is_translated' => (bool) $m->is_translated,
                'is_content_cleaned' => (bool) $m->is_content_cleaned,
                'is_auto' => (bool) $m->is_auto,
                'queued' => $jobs->contains(fn ($payload) => str_contains($payload, "i:{$m->id};")),
                'message_id' => $m->message_id,
            ])->all();

        // BEING_PROCESSED counts only with a review message: new items hold that status while they are classified.
        $recent = News::select(['id', 'status', 'created_at', 'title', 'publish_title', 'link'])
            ->selectRaw('LEFT(content, 2000) AS lede')
            ->where(fn ($q) => $q
                ->whereIn('status', [NewsStatus::APPROVED->value, NewsStatus::PUBLISHED->value])
                ->orWhere(fn ($q) => $q->where('status', NewsStatus::BEING_PROCESSED->value)->whereNotNull('message_id')))
            ->where('updated_at', '>', now()->subDays(21))
            ->orderBy('id')
            ->get()
            ->map(fn (News $m) => [
                'id' => $m->id,
                'status' => $m->status->value,
                'created_at' => (string) $m->created_at,
                'title' => $m->title,
                'publish_title' => $m->publish_title,
                'host' => parse_url((string) $m->link, PHP_URL_HOST),
                'lede' => preg_replace('/\s+/u', ' ', strip_tags((string) $m->lede)),
            ])->all();

        return ['pending' => $pending, 'recent' => $recent];
    }

    /** [items, bytes of content] in review. */
    public function pendingSize(): array
    {
        $row = News::where('status', NewsStatus::PENDING_REVIEW->value)->toBase()
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(LENGTH(content)), 0) AS bytes')->first();

        return [(int) $row->n, (int) $row->bytes];
    }

    /** One news item with the dump's fields, its status and full content. */
    public function item(int $id): ?array
    {
        $m = News::find($id);
        if ($m === null) {
            return null;
        }

        return [
            'id' => $m->id,
            'status' => $m->status->value,
            'created_at' => (string) $m->created_at,
            'date' => (string) $m->date,
            'platform' => $m->platform,
            'language' => $m->language,
            'species' => $m->species,
            'source' => $m->source,
            'link' => $m->link,
            'title' => $m->title,
            'publish_title' => $m->publish_title,
            'content' => $m->content,
            'is_translated' => (bool) $m->is_translated,
            'is_content_cleaned' => (bool) $m->is_content_cleaned,
            'is_auto' => (bool) $m->is_auto,
            'queued' => DB::table('jobs')->where('payload', 'like', "%i:{$m->id};%")->exists(),
            'message_id' => $m->message_id,
        ];
    }

    /**
     * sheet.mjs: one block per pending item, then candidate duplicate pairs among pending items and against recent
     * approved news. Only the first $limit items with an id above $afterId get blocks, and only pairs that involve
     * them are listed; the comparisons still run against every pending item. An id cursor, not an offset, so items
     * declined between pages don't shift the next page.
     */
    public function sheet(array $dump, int $limit, int $afterId = 0): string
    {
        // Invalid UTF-8 (e.g. CESU-8 surrogates the DB accepts) breaks the (*UTF) patterns and json_encode.
        array_walk_recursive($dump, function (&$v) {
            if (is_string($v)) {
                $v = mb_scrub($v, 'UTF-8');
            }
        });
        $pendingTexts = array_map(fn ($p) => $this->plain($p['content']), $dump['pending']);
        $recentLedes = array_map(fn ($r) => $this->plain($r['lede']), $dump['recent']);

        // Words seen in lower case in two or more documents are ordinary words even when capitalised.
        $lowerDocs = [];
        foreach ([...$pendingTexts, ...$recentLedes] as $text) {
            preg_match_all('/(?<![\p{L}\p{N}])\p{Ll}\p{L}*/u', $text, $m);
            foreach (array_unique($m[0]) as $word) {
                $lowerDocs[$word] = ($lowerDocs[$word] ?? 0) + 1;
            }
        }

        $items = [];
        foreach ($dump['pending'] as $i => $p) {
            $text = $pendingTexts[$i];
            $w = $this->words($text);
            $hints = [];
            foreach (self::PICKED as $field => $flag) {
                if (!empty($p[$field])) {
                    $hints[] = $flag;
                }
            }
            $touched = $hints !== [];
            if (count($w) < 150) {
                $hints[] = 'thin';
            }
            // Same test as /kAm.*?k\^Am/s without its quadratic backtracking when PCRE JIT is off.
            if (($at = strpos($text, 'kAm')) !== false && str_contains(substr($text, $at + 3), 'k^Am')) {
                $hints[] = 'rot47';
            }
            foreach (self::HINTS as $name => $re) {
                if (preg_match($re, $text, $hit)) {
                    $hints[] = "$name(" . mb_strtolower($hit[0]) . ')';
                }
            }
            if (preg_match('/(*UTF)\bzoos?\b|zoological|safari park|wildlife park|зоопарк/i', ($p['title'] ?? '') . ' ' . $this->jsSlice($text, 0, 600))) {
                $hints[] = 'zoo';
            }
            $items[] = $p + [
                'text' => $text, 'count' => count($w), 'hints' => $hints, 'touched' => $touched,
                'titleSet' => $this->titleSet($p['title']), 'shingles' => $this->shingles($w),
                'names' => $this->names($text, $lowerDocs),
            ];
        }

        $recent = [];
        foreach ($dump['recent'] as $i => $r) {
            $recent[] = $r + [
                'titleSet' => $this->titleSet($r['title']),
                'publishTitleSet' => $this->titleSet($r['publish_title']),
                'shingles' => $this->shingles($this->words($recentLedes[$i])),
                'names' => $this->names($recentLedes[$i], $lowerDocs),
            ];
        }

        $df = [];
        foreach ([...$items, ...$recent] as $doc) {
            foreach (array_keys($doc['names']) as $n) {
                $df[$n] = ($df[$n] ?? 0) + 1;
            }
        }
        $rareMax = max(6, (int) ceil(count($items) / 10));
        $sharedRare = fn (array $a, array $b) => array_values(array_filter(array_keys(array_intersect_key($a, $b)), fn ($n) => $df[$n] <= $rareMax));

        $after = array_values(array_filter($items, fn ($p) => $p['id'] > $afterId));
        $page = array_slice($after, 0, $limit);
        $pageIds = array_flip(array_column($page, 'id'));

        $pairs = [];
        for ($i = 0, $n = count($items); $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                [$a, $b] = [$items[$i], $items[$j]];
                if (!isset($pageIds[$a['id']]) && !isset($pageIds[$b['id']])) {
                    continue;
                }
                $title = $this->jaccard($a['titleSet'], $b['titleSet']);
                $text = $this->jaccard($a['shingles'], $b['shingles']);
                $shared = $sharedRare($a['names'], $b['names']);
                $why = [];
                $title >= 0.3 && $why[] = 'title ' . $this->toFixed($title, 2);
                $text >= 0.03 && $why[] = 'text ' . $this->toFixed($text, 3);
                count($shared) >= 2 && $why[] = 'names ' . implode(', ', array_slice($shared, 0, 6));
                if ($why) {
                    $pairs[] = ['a' => $a, 'b' => $b, 'why' => $why, 'score' => count($why) + $title + $text * 5];
                }
            }
        }

        $repeats = [];
        foreach ($page as $p) {
            foreach ($recent as $r) {
                $title = max($this->jaccard($p['titleSet'], $r['titleSet']), $this->jaccard($p['titleSet'], $r['publishTitleSet']));
                $text = count($r['shingles']) >= 20 ? $this->containment($r['shingles'], $p['shingles']) : 0;
                $shared = $sharedRare($p['names'], $r['names']);
                $why = [];
                $title >= 0.3 && $why[] = 'title ' . $this->toFixed($title, 2);
                $text >= 0.15 && $why[] = 'lede in text ' . $this->toFixed($text, 2);
                count($shared) >= 2 && $why[] = 'names ' . implode(', ', array_slice($shared, 0, 6));
                if ($why) {
                    $repeats[] = ['p' => $p, 'r' => $r, 'why' => $why, 'score' => count($why) + $title + $text];
                }
            }
        }

        $next = count($after) > count($page) ? end($page)['id'] : null;
        $out = [sprintf('pending: %d | recent approved/published/processing: %d | shown: %d after id %d | next after_id: %s',
            count($items), count($recent), count($page), $afterId, $next ?? 'none')];
        $touched = array_filter($items, fn ($p) => $p['touched']);
        if ($touched) {
            $out[] = 'picked by the user (cleaned, translated, auto or queued), leave alone: '
                . implode(' ', array_map(fn ($p) => "#{$p['id']}", $touched));
        }

        foreach ($page as $p) {
            $species = implode(',', (array) ($p['species'] ?? []));
            $out[] = '';
            $out[] = "#{$p['id']} | pub {$this->day($p['date'])} | added {$this->day($p['created_at'])} | {$p['language']} | "
                . "{$this->host($p['link'])} | $species | {$p['count']}w" . ($p['hints'] ? ' | ' . implode(' ', $p['hints']) : '');
            // A line break in a title would print as a new sheet line.
            $out[] = '  title: ' . $this->oneLine($p['title']);
            if ($p['publish_title'] && $p['publish_title'] !== $p['title']) {
                $out[] = '  publish: ' . $this->oneLine($p['publish_title']);
            }
            $out[] = '  head: ' . $this->jsSlice($p['text'], 0, 300);
            if ($this->jsLength($p['text']) > 300) {
                $out[] = '  tail: …' . $this->jsSlice($p['text'], -160);
            }
        }

        $cap = max(100, count($page) * 2);
        usort($pairs, fn ($x, $y) => $y['score'] <=> $x['score']);
        $out[] = '';
        $out[] = 'possible duplicates among pending, strongest first (' . count($pairs) . '):';
        foreach (array_slice($pairs, 0, $cap) as $pair) {
            $out[] = "  #{$pair['a']['id']} ({$this->age($pair['a'])}) ~ #{$pair['b']['id']} ({$this->age($pair['b'])}): " . implode('; ', $pair['why']);
        }
        if (count($pairs) > $cap) {
            $out[] = '  … ' . (count($pairs) - $cap) . ' weaker pairs not shown';
        }

        usort($repeats, fn ($x, $y) => $y['score'] <=> $x['score']);
        $out[] = '';
        $out[] = 'possible repeats of recent approved/published news, strongest first (' . count($repeats) . '):';
        foreach (array_slice($repeats, 0, $cap) as $rep) {
            $out[] = "  #{$rep['p']['id']} ~ #{$rep['r']['id']} (status {$rep['r']['status']}, added {$this->day($rep['r']['created_at'])}): "
                . implode('; ', $rep['why']) . ' | ' . $this->oneLine($rep['r']['title']);
        }
        if (count($repeats) > $cap) {
            $out[] = '  … ' . (count($repeats) - $cap) . ' weaker pairs not shown';
        }

        return implode("\n", $out) . "\n";
    }

    /**
     * clear-old.php: pending news created more than $days ago go to 4, except items the user picked. Counts only
     * unless $apply. Builder update, so captions are not edited. The ids go into the run file first, for undo.
     */
    /**
     * The 🧹Clean button for each id: queues CleanNewsContentJob in manual mode, which also sends a translated
     * article back to translation. Only news in review that isn't cleaned and has no queued job.
     */
    public function clean(array $ids, bool $apply): array
    {
        $applied = false;
        $lines = [];
        foreach ($ids as $id) {
            $news = News::find($id);
            if ($news === null) {
                $lines[] = "#$id not found";
            } elseif ($news->status !== NewsStatus::PENDING_REVIEW) {
                $lines[] = "#$id skipped (status {$news->status->value}, not in review)";
            } elseif ($news->is_content_cleaned) {
                $lines[] = "#$id skipped (already cleaned)";
            } elseif (DB::table('jobs')->where('payload', 'like', "%i:$id;%")->exists()) {
                $lines[] = "#$id skipped (a job is queued)";
            } else {
                $again = $news->is_translated && $news->language !== 'uk' ? ', then translated again' : '';
                if ($apply) {
                    CleanNewsContentJob::dispatch($id, 'manual');
                    $applied = true;
                }
                $lines[] = "#$id " . ($apply ? 'cleaning queued' : 'would be cleaned') . "$again | " . $this->oneLine($news->publish_title ?: $news->title);
            }
        }

        return ['applied' => $applied, 'lines' => $lines];
    }

    public function clearOld(int $days, string $run, bool $apply): array
    {
        $pending = NewsStatus::PENDING_REVIEW->value;
        $cutoff = now()->subDays($days)->toDateTimeString();
        $old = News::where('status', $pending)->where('created_at', '<', $cutoff)->orderBy('id')->toBase()
            ->get(['id', 'is_content_cleaned', 'is_translated', 'is_auto']);
        $jobs = DB::table('jobs')->pluck('payload');
        $picked = $old->filter(fn ($m) => $m->is_content_cleaned || $m->is_translated || $m->is_auto
            || $jobs->contains(fn ($payload) => str_contains($payload, "i:{$m->id};")))->pluck('id');
        $ids = $old->pluck('id')->diff($picked)->values()->all();
        $lines = ["older than $days days (created before $cutoff): {$old->count()}, picked by the user and left: {$picked->count()}"
            . ($picked->isNotEmpty() ? ' (' . $picked->implode(',') . ')' : '')];

        if (!$apply || !$ids) {
            return ['applied' => false, 'lines' => $lines, 'ids' => $ids];
        }

        $this->record($run, function (array &$data) use ($cutoff, $pending, $ids) {
            $data['old'] = [
                'cutoff' => $cutoff,
                'from' => $pending,
                'to' => NewsStatus::REJECTED_MANUALLY->value,
                'ids' => array_values(array_unique(array_merge($data['old']['ids'] ?? [], $ids))),
            ];
        });
        $updated = News::whereIn('id', $ids)
            ->where('status', $pending)
            ->where('is_content_cleaned', false)
            ->where('is_translated', false)
            ->where('is_auto', false)
            ->update(['status' => NewsStatus::REJECTED_MANUALLY->value]);
        $lines[] = "updated: $updated";
        $lines[] = 'still pending: ' . News::where('status', $pending)->count();
        $moved = News::whereIn('id', $ids)->where('status', NewsStatus::REJECTED_MANUALLY->value)->orderBy('id')->pluck('id')->all();

        return ['applied' => true, 'lines' => $lines, 'ids' => $moved];
    }

    /**
     * apply.php: decisions go through NewsController::offtopic() (9) or decline() (4), so captions update and review
     * messages younger than 48h are deleted. Dry run unless $apply. Each row is recorded in the run file before it
     * changes. $payload: decisions {id: {to, step, reason}}, optional kept [ids].
     */
    public function apply(string $run, array $payload, bool $apply): array
    {
        $lines = [];
        foreach ($payload['decisions'] ?? [] as $id => $decision) {
            $to = (int) $decision['to'];
            $model = News::find((int) $id);
            if (!$model || $model->status !== NewsStatus::PENDING_REVIEW) {
                $lines[] = "#$id skipped (status " . ($model?->status?->value ?? 'missing') . ')';
                continue;
            }
            if ($model->is_content_cleaned || $model->is_translated || $model->is_auto
                || DB::table('jobs')->where('payload', 'like', "%i:$id;%")->exists()) {
                $lines[] = "#$id skipped (picked by the user: cleaned, translated or a job queued)";
                continue;
            }
            if (!$apply) {
                $lines[] = "#$id would go to $to: " . ($decision['reason'] ?? '');
                continue;
            }

            $this->record($run, function (array &$data) use ($id, $to, $decision) {
                $data['decisions'][$id] = ['to' => $to, 'step' => $decision['step'] ?? '', 'reason' => $decision['reason'] ?? ''];
            });
            try {
                $to === NewsStatus::REJECTED_AS_OFF_TOPIC->value ? $this->controller->offtopic($model) : $this->controller->decline($model);
            } catch (Throwable $e) {
                $lines[] = "#$id error: {$e->getMessage()}";
            }
            $model->refresh();
            if ($model->status === NewsStatus::PENDING_REVIEW) {
                $this->record($run, function (array &$data) use ($id) {
                    unset($data['decisions'][$id]);
                });
                $lines[] = "#$id unchanged, removed from the run file";
                continue;
            }
            $lines[] = "#$id -> status {$model->status->value}, review message " . ($model->message_id ? 'kept' : 'deleted');
            sleep(1);
        }

        if (array_key_exists('kept', $payload)) {
            $requested = array_values(array_unique(array_map('intval', $payload['kept'])));
            $existing = News::whereIn('id', $requested ?: [0])->pluck('id')->all();
            $merge = function (array $data) use ($existing, $apply, $payload): array {
                $decided = $data['decisions'] + ($apply ? [] : ($payload['decisions'] ?? []));

                return array_values(array_diff(array_unique(array_merge($data['kept'], $existing)), array_keys($decided)));
            };
            if ($apply) {
                $kept = [];
                $this->record($run, function (array &$data) use ($merge, &$kept) {
                    $data['kept'] = $kept = $merge($data);
                });
                $line = 'run file: ' . count($this->load($run)['decisions']) . ' decisions, ' . count($kept) . ' kept';
            } else {
                $kept = $merge($this->load($run));
                $line = 'would keep: ' . (implode(',', array_intersect($requested, $kept)) ?: 'none');
            }
            $missing = array_diff($requested, $kept);
            $lines[] = $line . ($missing ? '; not kept (missing or declined): ' . implode(',', $missing) : '');
        }

        $lines[] = 'still pending: ' . News::where('status', NewsStatus::PENDING_REVIEW->value)->count();

        return ['applied' => $apply, 'lines' => $lines];
    }

    /**
     * The skill's undo recipe for items of a run: a declined item goes back through
     * NewsController::restore(), which posts a new review message; an item the run cleared as old is set back to 3
     * (its review message was kept). Items changed since are skipped. Null when the run file doesn't exist.
     */
    public function undo(string $run, array $ids, bool $apply): ?array
    {
        if (!file_exists($this->file($run))) {
            return null;
        }
        $data = $this->load($run);
        $oldIds = array_flip($data['old']['ids'] ?? []);
        $lines = [];

        foreach ($ids as $id) {
            $decision = $data['decisions'][$id] ?? null;
            $model = News::find($id);
            if (!$decision && !isset($oldIds[$id])) {
                $lines[] = "#$id not in run $run";
                continue;
            }
            if (!$model) {
                $lines[] = "#$id missing";
                continue;
            }

            if ($decision) {
                if ($model->status->value !== (int) $decision['to']) {
                    $lines[] = "#$id decline not undone (status is now {$model->status->value})";
                } elseif (!$apply) {
                    $lines[] = "#$id would go back to review";
                } else {
                    // Recorded only once restore() succeeded, so a failed undo stays in decisions and can be retried.
                    try {
                        $result = $this->controller->restore($model);
                    } catch (Throwable $e) {
                        $result = false;
                        $lines[] = "#$id error: {$e->getMessage()}";
                    }
                    $status = $model->refresh()->status;
                    if ($result === true && $status === NewsStatus::PENDING_REVIEW) {
                        $this->record($run, function (array &$data) use ($id) {
                            $data['undone'][$id] = $data['decisions'][$id] + ['undone_at' => now()->toDateTimeString()];
                            unset($data['decisions'][$id]);
                            $data['old']['ids'] = array_values(array_diff($data['old']['ids'] ?? [], [$id]));
                        });
                        $lines[] = "#$id -> status 3";
                    } elseif ($result === 'queued') {
                        $lines[] = "#$id media reload queued; it returns to review when the job finishes (status {$status->value}). Kept in the run file: check it later and undo again if it fell back to {$decision['to']}";
                    } else {
                        $lines[] = "#$id not restored (status {$status->value}; the review message could not be sent), kept in the run file";
                    }
                    sleep(1);
                }
                continue;
            }

            if ($model->status !== NewsStatus::REJECTED_MANUALLY) {
                $lines[] = "#$id old-item clear not undone (status is now {$model->status->value})";
            } elseif (!$model->message_id) {
                $lines[] = "#$id old-item clear not undone (no review message; restore it from the bot)";
            } elseif (!$apply) {
                $lines[] = "#$id would go back to pending (cleared as old)";
            } elseif (News::whereKey($id)->where('status', NewsStatus::REJECTED_MANUALLY->value)->update(['status' => NewsStatus::PENDING_REVIEW->value])) {
                $this->record($run, function (array &$data) use ($id) {
                    $data['old']['ids'] = array_values(array_diff($data['old']['ids'] ?? [], [$id]));
                    $data['undone_old'][] = $id;
                });
                $lines[] = "#$id -> status 3";
            } else {
                $lines[] = "#$id old-item clear not undone (changed meanwhile)";
            }
        }

        return ['applied' => $apply, 'lines' => $lines];
    }

    /**
     * followup.php: how a run's kept items ended and which of its declines were reversed (default: the latest run
     * that got past step 1). Null when there is no such run file.
     */
    public function followup(?string $run): ?string
    {
        $files = glob(storage_path('app/news-filter') . '/*.json') ?: [];
        rsort($files);
        $data = null;
        $later = [];
        foreach ($files as $file) {
            $candidate = json_decode(file_get_contents($file), true);
            if (!is_array($candidate)) {
                throw new RuntimeException(basename($file) . ' is not valid JSON');
            }
            if ($run !== null ? basename($file, '.json') === $run : !empty($candidate['decisions']) || !empty($candidate['kept'])) {
                $data = $candidate;
                break;
            }
            $laterRun = basename($file, '.json');
            foreach ($candidate['old']['ids'] ?? [] as $id) {
                $later[$id] = "cleared as old by run $laterRun";
            }
            foreach (array_keys($candidate['decisions'] ?? []) as $id) {
                $later[$id] = "declined by run $laterRun";
            }
        }
        if ($data === null) {
            return null;
        }

        // Undone declines count as reversed, as when the SSH recipe left them in decisions.
        $decisions = ($data['decisions'] ?? []) + ($data['undone'] ?? []);
        $kept = $data['kept'] ?? [];
        $out = ['run ' . ($data['run'] ?? $run) . ': ' . count($decisions) . ' decisions, ' . count($kept) . ' kept'];
        if (!empty($data['old']['ids'])) {
            $moved = News::whereIn('id', $data['old']['ids'])->where('status', '!=', NewsStatus::REJECTED_MANUALLY->value)->count();
            $out[] = 'step 1: ' . count($data['old']['ids']) . " moved to 4, $moved of them no longer at 4";
        }

        $approved = [NewsStatus::APPROVED, NewsStatus::PUBLISHED, NewsStatus::BEING_PROCESSED];
        $userRejected = [NewsStatus::REJECTED_MANUALLY, NewsStatus::REJECTED_AS_OFF_TOPIC];
        $groups = [];
        foreach (News::whereIn('id', $kept ?: [0])->orderBy('id')->get(['id', 'status', 'title']) as $model) {
            $status = $model->status;
            $byLaterRun = in_array($status, $userRejected, true) ? ($later[$model->id] ?? null) : null;
            $group = match (true) {
                in_array($status, $approved, true) => 'kept, user approved or translating',
                $status === NewsStatus::PENDING_REVIEW => 'kept, still pending',
                $byLaterRun !== null => 'kept, then cleared or declined by a later run',
                in_array($status, $userRejected, true) => 'kept, user rejected',
                default => 'kept, then changed by the loader or pipeline',
            };
            $groups[$group][] = "#{$model->id} status {$status->value}" . ($byLaterRun ? " ($byLaterRun)" : '')
                . ' | ' . mb_substr($model->title, 0, 100);
        }
        foreach (News::whereIn('id', array_keys($decisions) ?: [0])->orderBy('id')->get(['id', 'status', 'title']) as $model) {
            $status = $model->status;
            if (in_array($status, $userRejected, true)) {
                continue;
            }
            $group = in_array($status, [NewsStatus::PENDING_REVIEW, ...$approved], true)
                ? 'declined by the skill, reversed by user'
                : 'declined by the skill, then changed by the loader or pipeline';
            $step = $decisions[$model->id]['step'] ?? '';
            $groups[$group][] = "#{$model->id} status {$status->value} ($step) | " . mb_substr($model->title, 0, 100);
        }
        foreach ($groups as $group => $lines) {
            $out[] = '';
            $out[] = "$group: " . count($lines);
            array_push($out, ...$lines);
        }

        return implode("\n", $out) . "\n";
    }

    private function plain(?string $s): string
    {
        $ws = self::WS;
        $s = (string) $s;
        foreach ([
            ['/(*UTF)<[^>]+>/', ' '],
            ['/(*UTF)!\[[^\]]*\]\([^)]*\)/', ' '],
            ['/(*UTF)\[([^\]]*)\]\([^)]*\)/', '$1'],
            ["/(*UTF)https?:\\/\\/[^$ws]+/", ' '],
            ['/(*UTF)&nbsp;|&#160;/', ' '],
            ['/(*UTF)&amp;/', '&'],
            ['/(*UTF)&quot;/', '"'],
            ['/(*UTF)&#0?39;|&apos;/', "'"],
            // Emails, handles, hashtags and bare domains spell names in lower case.
            ['/(*UTF)[\w.+-]{1,64}@[\w-]+(?:\.[\w-]+)+/', ' '],
            ['/(*UTF)(?<![\w&])[@#][\p{L}\p{N}_]+/', ' '],
            ['/(*UTF)\b(?:[a-z0-9-]{1,63}\.){1,8}(?:com|org|net|gov|edu|info|news|io|tv|ua|uk|au|za)\b/', ' '],
            ["/(*UTF)[$ws]+/", ' '],
        ] as [$re, $to]) {
            $s = preg_replace($re, $to, $s) ?? $s;
        }

        return preg_replace("/(*UTF)^[$ws]+|[$ws]+$/D", '', $s);
    }

    private function words(string $s): array
    {
        preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($s), $m);

        return $m[0];
    }

    private function titleSet(?string $s): array
    {
        return array_flip(array_filter($this->words((string) $s), fn ($w) => $this->jsLength($w) > 2 && !isset($this->stop[$w])));
    }

    private function shingles(array $w): array
    {
        $out = [];
        for ($i = 0; $i + 2 < count($w); $i++) {
            // Integer keys take a fraction of the memory of string keys; a crc32 collision is negligible here.
            $out[crc32("{$w[$i]} {$w[$i + 1]} {$w[$i + 2]}")] = true;
        }

        return $out;
    }

    /** Proper names: capitalised words that are not ordinary words and do not open a sentence. */
    private function names(string $text, array $lowerDocs): array
    {
        $out = [];
        $ws = self::WS;
        preg_match_all('/(?<![\p{L}\p{N}])\p{Lu}\p{L}{2,}/u', $text, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$word, $offset]) {
            $name = mb_strtolower($word);
            // The 6 UTF-16 units before the word, as JS text.slice(index - 6, index) gives them.
            $start = max(0, $offset - 32);
            while ($start < $offset && (ord($text[$start]) & 0xC0) === 0x80) {
                $start++;
            }
            $before = $this->jsSlice(substr($text, $start, $offset - $start), -6);
            $opensSentence = preg_match("/(*UTF)(?:^|[.!?:\"“”«»])[$ws]*$/D", $before)
                && !preg_match("/(*UTF)\\b(?:Mr|Mrs|Ms|Dr|Prof|St)\\.[$ws]*$/D", $before);
            if (!isset($this->generic[$name]) && ($lowerDocs[$name] ?? 0) < 2 && !$opensSentence) {
                $out[$name] = true;
            }
        }

        return $out;
    }

    private function oneLine(?string $s): string
    {
        return preg_replace('/[\r\n\x{0B}\f\x{85}\x{2028}\x{2029}]+/u', ' ', (string) $s);
    }

    /** JS String length: UTF-16 code units. */
    private function jsLength(string $s): int
    {
        return intdiv(strlen(mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** JS String slice() in UTF-16 code units; a negative start counts from the end. */
    private function jsSlice(string $s, int $start, ?int $length = null): string
    {
        $u = mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');
        $part = $length === null ? substr($u, $start * 2) : substr($u, $start * 2, $length * 2);

        return mb_convert_encoding($part, 'UTF-8', 'UTF-16LE');
    }

    /** JS Number toFixed() for 0 <= x < 10: the nearest, ties to the larger, on the exact binary value. */
    private function toFixed(float $x, int $digits): string
    {
        [$int, $frac] = explode('.', sprintf('%.53F', $x));
        $n = (int) ($int . substr($frac, 0, $digits)) + ($frac[$digits] >= '5' ? 1 : 0);
        $n = str_pad((string) $n, $digits + 1, '0', STR_PAD_LEFT);

        return substr($n, 0, -$digits) . '.' . substr($n, -$digits);
    }

    private function jaccard(array $a, array $b): float
    {
        if (!$a || !$b) {
            return 0;
        }
        $common = count(array_intersect_key($a, $b));

        return $common / (count($a) + count($b) - $common);
    }

    private function containment(array $part, array $whole): float
    {
        return $part ? count(array_intersect_key($part, $whole)) / count($part) : 0;
    }

    private function host(?string $url): string
    {
        $host = parse_url((string) $url, PHP_URL_HOST);

        return $host ? preg_replace('/^www\./', '', $host) : '?';
    }

    private function day(?string $s): string
    {
        return substr((string) $s, 0, 10) ?: '?';
    }

    private function age(array $item): string
    {
        return $item['date'] ? "pub {$this->day($item['date'])}" : "added {$this->day($item['created_at'])}";
    }

    private function file(string $run): string
    {
        return storage_path("app/news-filter/$run.json");
    }

    private function load(string $run): array
    {
        $file = $this->file($run);
        if (!file_exists($file)) {
            return ['run' => $run, 'decisions' => [], 'kept' => []];
        }
        $data = json_decode(file_get_contents($file), true);
        if (!is_array($data)) {
            throw new RuntimeException("run file $run is not valid JSON");
        }

        return $data + ['decisions' => [], 'kept' => []];
    }

    private function record(string $run, callable $change): void
    {
        $file = $this->file($run);
        is_dir(dirname($file)) || mkdir(dirname($file), 0775, true);
        $lock = fopen("$file.lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException("cannot lock run file $run");
        }
        try {
            $data = $this->load($run);
            $change($data);
            $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $tmp = "$file." . bin2hex(random_bytes(4)) . '.tmp';
            if (file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $file)) {
                @unlink($tmp);
                throw new RuntimeException("cannot write run file $run");
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
