<?php

namespace App\Services\Flickr;

use App\Enums\FlickrPhotoStatus;
use App\Http\Controllers\FlickrPhotoController;
use App\Mcp\Secrets;
use App\Models\FlickrPhoto;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use JeroenG\Flickr\FlickrLaravelFacade;
use RuntimeException;
use Throwable;

/**
 * Data and writes for the photo-filter skill (.claude/skills/photo-filter), served by PhotoFilterController.
 * Writes go through FlickrPhotoController, so files and review messages go the same way as with the bot's buttons,
 * and only photos still in review (status 3) change.
 */
class PhotoFilterService
{
    private const HINTS = [
        'not-animal' => "/sculpt|statue|bronze|marble|granite|mural|graffiti|street ?art|paint|drawing|illustrat|figurine|porcelain|ceramic|carv|mosaic|plush|toy\\b|costume|mascot|fursuit|cosplay|taxiderm|specimen|museum|artwork|\\bart\\b|cartoon|sticker|tattoo|скульпт|статуя|пам'ятник/iu",
        'ai' => '/\bai\b|aiart|aigen|ai-gen|midjourney|generative|stable ?diffusion|dall-?e|chatgpt|grok|meta ?ai|firefly/iu',
        'cat-name' => '/\bcar\b|jaguar ?(?:xj|xk|e-?type|f-?type|mk|mark)|sunbeam|aircraft|airplane|airbus|\bjet\b|tank\b|panzer|shoe|sneaker|jersey|football|rugby|hockey|baseball|beer|\bshop\b|store|\bmart\b|logo|\bsign\b|bus\b|train/iu',
        'filename-title' => '/^(?:img|dsc|dscf|dji|p\d|_mg|\d{6,}|\d+_)/iu',
    ];

    private const STATUS = [3 => 'in review', 4 => 'declined', 5 => 'approved', 6 => 'published', 7 => 'removed by author'];

    public function __construct(
        private readonly FlickrPhotoDuplicateFinder $finder,
        private readonly FlickrPhotoController $controller,
    ) {
    }

    /** Photos in review by id, with pHash matches and per-owner counts. $fresh skips photos a run already kept. */
    public function queue(int $limit, int $offset, bool $fresh = false): array
    {
        $query = FlickrPhoto::where('status', FlickrPhotoStatus::PENDING_REVIEW);
        $kept = $fresh ? $this->keptIds() : [];
        $kept && $query->whereNotIn('id', $kept);
        $photos = $query->orderBy('id')->offset($offset)->limit($limit)->get();
        $matches = $this->finder->findForIds($photos->pluck('id')->all());

        $matchIds = collect($matches)->flatMap(fn ($m) => collect($m['matches'])->pluck('id'))->unique()->all();
        $matchOwners = DB::table('flickr_photos')->whereIn('id', $matchIds ?: [0])->pluck('owner', 'id');

        $owners = DB::table('flickr_photos')->whereIn('owner', $photos->pluck('owner')->unique()->all() ?: [''])
            ->selectRaw('owner, status, count(*) c')->groupBy('owner', 'status')->get()
            ->groupBy('owner')->map(fn ($rows) => $rows->pluck('c', 'status'));

        $text = fn ($s, $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode((string) $s)))), 0, $n);

        return [
            'threshold' => $this->finder->threshold(),
            'total_in_review' => FlickrPhoto::where('status', FlickrPhotoStatus::PENDING_REVIEW)->count(),
            'approved' => FlickrPhoto::where('status', FlickrPhotoStatus::APPROVED)->count(),
            'skipped_kept' => count($kept),
            'offset' => $offset,
            'queue' => $photos->map(fn (FlickrPhoto $p) => [
                'id' => $p->id,
                'owner' => $p->owner,
                'owner_name' => $p->owner_realname ?: $p->owner_username,
                'created_at' => (string) $p->created_at,
                'taken_at' => (string) $p->taken_at,
                'title' => $p->title,
                'publish_title' => $p->publish_title,
                'tags' => $p->tags ?? [],
                'publish_tags' => $p->publish_tags,
                'description' => $text($p->description, 300),
                'classification' => collect($p->classification ?? [])->filter(fn ($c) => is_array($c) && isset($c['label'], $c['score']))->take(3)
                    ->map(fn ($c) => $c['label'] . ' ' . (int) round($c['score'] * 100))->values()->all(),
                'page' => $p->url,
                'file_url' => $p->getFileUrl(),
                'file_size' => $p->getFilePath() && is_file($p->getFilePath()) ? filesize($p->getFilePath()) : null,
                'matches' => collect($matches[$p->id]['matches'] ?? [])->map(fn ($m) => [
                    'id' => $m['id'],
                    'distance' => $m['distance'],
                    'status' => $m['status']->value,
                    'same_owner' => ($matchOwners[$m['id']] ?? null) === $p->owner,
                    // Flickr's own copy (live.staticflickr.com, up to 640 px): published photos lose our file a day after posting.
                    'image' => $m['image'] ?? null,
                ])->values()->all(),
                'match_total' => $matches[$p->id]['total'] ?? 0,
            ])->values()->all(),
            'owners' => $owners->all(),
        ];
    }

    /**
     * Asks Flickr (photos.getInfo) about photos in review or approved, by id, or only about $ids among them.
     * Code 1 = deleted, 2 = private.
     */
    public function gone(int $limit, int $offset, array $ids = []): array
    {
        $query = FlickrPhoto::whereIn('status', [FlickrPhotoStatus::PENDING_REVIEW, FlickrPhotoStatus::APPROVED]);
        $ids && $query->whereIn('id', $ids);
        $total = $query->count();
        $photos = $query->orderBy('id')->offset($offset)->limit($limit)->get(['id', 'secret', 'status']);

        $gone = $unknown = [];
        foreach ($photos as $p) {
            try {
                $r = FlickrLaravelFacade::request('flickr.photos.getInfo', ['photo_id' => $p->id, 'secret' => $p->secret]);
                if ($r->getStatus() !== 'ok') {
                    $code = (int) ($r->code ?? 0);
                    $row = ['id' => $p->id, 'status' => $p->status->value, 'code' => $code, 'message' => (string) ($r->message ?? '')];
                    in_array($code, [1, 2], true) ? $gone[] = $row : $unknown[] = $row;
                }
            } catch (Throwable $e) {
                $unknown[] = ['id' => $p->id, 'status' => $p->status->value, 'code' => 0, 'message' => Secrets::scrub($e->getMessage())];
            }
            usleep(200000);
        }

        return [
            'total' => $total,
            'offset' => $offset,
            'checked' => $photos->count(),
            'next_offset' => $offset + $photos->count() < $total ? $offset + $photos->count() : null,
            'gone' => $gone,
            'unknown' => $unknown,
        ];
    }

    /**
     * Review sheet: photos gone from Flickr, then one block per photo grouped by photographer. Hints only point at
     * candidates. $gone maps photo id => Flickr error code, from gone().
     */
    public function sheet(array $dump, array $gone, ?int $now = null): string
    {
        $now ??= time();
        $cut = function ($s, int $n): string {
            $s = trim(preg_replace('/\s+/u', ' ', (string) $s));

            return mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1) . '…' : $s;
        };

        $out = ["photos in review: {$dump['total_in_review']} (this sheet: " . count($dump['queue'])
            . " from offset {$dump['offset']}); approved by the user: {$dump['approved']} (picked, leave as they are); "
            . "pHash threshold {$dump['threshold']}"];
        $out[] = '';
        if ($gone) {
            $out[] = 'GONE FROM FLICKR (' . count($gone) . '; code 1 deleted, 2 private): '
                . implode(' ', array_map(fn ($id, $code) => "#$id (code $code)", array_keys($gone), $gone));
        } else {
            $out[] = 'GONE FROM FLICKR: none given (pass the ids from the gone check)';
        }

        $byOwner = [];
        foreach ($dump['queue'] as $p) {
            $byOwner[$p['owner']][] = $p;
        }
        uksort($byOwner, fn ($a, $b) => count($byOwner[$b]) <=> count($byOwner[$a]) ?: strcmp($a, $b));

        foreach ($byOwner as $owner => $photos) {
            $c = $dump['owners'][$owner] ?? [];
            $out[] = '';
            $out[] = '== ' . ($photos[0]['owner_name'] ?: $owner) . " ($owner): " . count($photos) . ' in review here; all-time published '
                . ($c[6] ?? 0) . ', declined ' . ($c[4] ?? 0) . ', auto-rejected ' . (($c[1] ?? 0) + ($c[2] ?? 0) + ($c[8] ?? 0));
            foreach ($photos as $p) {
                $text = implode(' ', [$p['title'], implode(' ', $p['tags']), $p['description']]);
                $hints = array_keys(array_filter(self::HINTS, fn ($re) => preg_match($re, $text)));
                $age = intdiv($now - strtotime($p['created_at'] . ' UTC'), 86400);
                $out[] = "#{$p['id']} | {$age}d in queue | file " . ($p['file_size'] ? round($p['file_size'] / 1024) . 'K' : 'none')
                    . (isset($gone[$p['id']]) ? ' | GONE FROM FLICKR' : '') . ($hints ? ' | hints: ' . implode(',', $hints) : '');
                $out[] = '  T: ' . $cut($p['title'], 90) . '  →  ' . $cut($p['publish_title'], 70) . '  ' . ($p['publish_tags'] ?? '');
                $out[] = '  tags: ' . $cut(implode(' ', $p['tags']), 150) . ' | class: ' . implode(', ', $p['classification']);
                if ($p['description'] !== '') {
                    $out[] = '  desc: ' . $cut($p['description'], 160);
                }
                if ($p['match_total']) {
                    $ms = array_map(fn ($m) => "#{$m['id']} d={$m['distance']} " . (self::STATUS[$m['status']] ?? $m['status'])
                        . ($m['same_owner'] ? '' : ' (other owner)') . (isset($gone[$m['id']]) ? ' GONE' : ''), $p['matches']);
                    $more = $p['match_total'] - count($p['matches']);
                    $out[] = '  similar: ' . implode('; ', $ms) . ($more > 0 ? "; +$more more" : '');
                    foreach ($p['matches'] as $m) {
                        if (! empty($m['image'])) {
                            $out[] = "    #{$m['id']} image: {$m['image']}";
                        }
                    }
                }
                $out[] = '  ' . ($p['page'] ?? '') . '  ' . ($p['file_url'] ?? '');
            }
        }

        return implode("\n", $out) . "\n";
    }

    /**
     * Applies a payload (already validated by the controller): decisions (to 4 = decline(), to 7 = gone on Flickr:
     * status 7, then delete()), titles (publish_title/publish_tags; the model's updated hook refreshes the review
     * caption) and kept ids. Dry run unless $apply. Each change is recorded in storage/app/photo-filter/{run}.json
     * before it is made (titles with their old values), so a cut-off run can be repeated as is.
     */
    public function apply(string $run, array $payload, bool $apply): array
    {
        $lines = [];
        $file = storage_path("app/photo-filter/$run.json");

        foreach ($payload['decisions'] ?? [] as $id => $decision) {
            $to = (int) $decision['to'];
            $model = FlickrPhoto::find((int) $id);
            if (!$model || $model->status !== FlickrPhotoStatus::PENDING_REVIEW) {
                $lines[] = "#$id skipped (status " . ($model?->status?->value ?? 'missing') . ')';
                continue;
            }
            if (!$apply) {
                $lines[] = "#$id would go to $to: {$decision['reason']}";
                continue;
            }

            $this->record($file, $run, function (array &$data) use ($id, $to, $decision, $model) {
                $data['decisions'][$id] = [
                    'to' => $to, 'step' => $decision['step'], 'reason' => $decision['reason'],
                    'message_id' => $model->message_id, 'at' => now()->toDateTimeString(),
                ];
                $data['kept'] = array_values(array_diff($data['kept'], [(int) $id]));
            });
            // Claimed with a conditional update, so an approval made in the bot meanwhile is never overwritten; then
            // the same file and message cleanup as decline().
            $claimed = FlickrPhoto::where('id', $model->id)->where('status', FlickrPhotoStatus::PENDING_REVIEW)
                ->update(['status' => $to, 'updated_at' => now()]);
            if (!$claimed) {
                $this->record($file, $run, function (array &$data) use ($id) {
                    unset($data['decisions'][$id]);
                });
                $lines[] = "#$id skipped (status changed meanwhile), removed from the run file";
                continue;
            }
            try {
                $this->controller->delete($model->refresh());
            } catch (Throwable $e) {
                $lines[] = "#$id cleanup error: " . Secrets::scrub($e->getMessage());
            }
            $lines[] = "#$id -> status $to";
        }

        foreach ($payload['titles'] ?? [] as $id => $change) {
            if (isset($payload['decisions'][$id])) {
                $lines[] = "#$id title skipped (declined in this payload)";
                continue;
            }
            $model = FlickrPhoto::find((int) $id);
            if (!$model || $model->status !== FlickrPhotoStatus::PENDING_REVIEW) {
                $lines[] = "#$id title skipped (status " . ($model?->status?->value ?? 'missing') . ')';
                continue;
            }
            $new = [];
            isset($change['title']) && $change['title'] !== $model->publish_title && $new['publish_title'] = $change['title'];
            isset($change['tags']) && $change['tags'] !== $model->publish_tags && $new['publish_tags'] = $change['tags'];
            if (!$new) {
                $lines[] = "#$id title unchanged";
                continue;
            }
            $show = implode(' | ', array_map(fn ($k) => "{$model->$k} → {$new[$k]}", array_keys($new)));
            if (!$apply) {
                $lines[] = "#$id would set: $show";
                continue;
            }
            $this->record($file, $run, fn (array &$data) => $data['titles'][$id] = [
                'from_title' => $model->publish_title, 'from_tags' => $model->publish_tags, 'reason' => $change['reason'] ?? '',
            ] + $new);
            $model->fill($new)->save();
            $lines[] = "#$id set: $show";
        }

        if (isset($payload['kept'])) {
            $requested = array_values(array_unique(array_map('intval', $payload['kept'])));
            $existing = FlickrPhoto::whereIn('id', $requested ?: [0])->pluck('id')->all();
            $merge = function (array $data) use ($existing, $apply, $payload): array {
                $decided = $data['decisions'] + ($apply ? [] : ($payload['decisions'] ?? []));

                return array_values(array_diff(array_unique(array_merge($data['kept'], $existing)), array_keys($decided)));
            };
            $kept = [];
            if ($apply) {
                $this->record($file, $run, function (array &$data) use ($merge, &$kept) {
                    $data['kept'] = $kept = $merge($data);
                });
            } else {
                $kept = $merge($this->load($file, $run));
            }
            $missing = array_values(array_diff($requested, $kept));
            if ($apply) {
                $lines[] = 'run file: ' . count($kept) . ' kept';
            } else {
                $lines[] = 'would keep: ' . (count($requested) - count($missing));
            }
            $missing && $lines[] = 'not kept (missing or decided): ' . implode(',', $missing);
        }

        return [
            'applied' => $apply,
            'lines' => $lines,
            'still_in_review' => FlickrPhoto::where('status', FlickrPhotoStatus::PENDING_REVIEW)->count(),
        ];
    }

    /**
     * Undoes changes a run recorded, for the given ids. A declined photo still at the status the run gave it goes back
     * to review through FlickrPhotoController::review(), like the ✅Review button (reprocessed, new review message).
     * A title or tags fix is reverted while the photo is in review and still has the run's value. Dry run unless
     * $apply. Null when the run file doesn't exist.
     */
    public function undo(string $run, array $ids, bool $apply): ?array
    {
        $file = storage_path("app/photo-filter/$run.json");
        if (!file_exists($file)) {
            return null;
        }
        $data = $this->load($file, $run);
        $lines = [];

        foreach ($ids as $id) {
            $decision = $data['decisions'][$id] ?? null;
            $change = $data['titles'][$id] ?? null;
            if (!$decision && !$change) {
                $lines[] = "#$id not in run $run";
                continue;
            }
            $model = FlickrPhoto::find($id);
            if (!$model) {
                $lines[] = "#$id missing";
                continue;
            }

            if ($decision) {
                $changedSince = isset($decision['at']) && $model->updated_at?->gt(Carbon::parse($decision['at'])->addMinutes(2));
                if ($model->status->value !== $decision['to']) {
                    $lines[] = "#$id decline not undone (status is now {$model->status->value})";
                } elseif ($changedSince) {
                    $lines[] = "#$id decline not undone (photo changed since, at {$model->updated_at})";
                } elseif (!$apply) {
                    $lines[] = "#$id would go back to review";
                } else {
                    $this->record($file, $run, function (array &$data) use ($id) {
                        $data['undone'][$id] = $data['decisions'][$id] + ['undone_at' => now()->toDateTimeString()];
                        unset($data['decisions'][$id]);
                    });
                    try {
                        // The declined photo's review message is gone; without this processPhotos() sends no new one.
                        $model->message_id = null;
                        $this->controller->review($model);
                    } catch (Throwable $e) {
                        $lines[] = "#$id error: " . Secrets::scrub($e->getMessage());
                    }
                    $lines[] = "#$id -> status {$model->refresh()->status->value}";
                }
            }

            if ($change) {
                $revert = [];
                foreach (['publish_title' => 'from_title', 'publish_tags' => 'from_tags'] as $field => $from) {
                    array_key_exists($field, $change) && $model->$field === $change[$field] && $revert[$field] = $change[$from];
                }
                if ($model->status !== FlickrPhotoStatus::PENDING_REVIEW || !$revert) {
                    $lines[] = "#$id title not undone (" . ($revert ? "status {$model->status->value}" : 'changed since') . ')';
                    continue;
                }
                $show = implode(' | ', array_map(fn ($k) => "{$model->$k} → {$revert[$k]}", array_keys($revert)));
                if (!$apply) {
                    $lines[] = "#$id would set back: $show";
                    continue;
                }
                $this->record($file, $run, function (array &$data) use ($id) {
                    $data['undone_titles'][$id] = $data['titles'][$id] + ['undone_at' => now()->toDateTimeString()];
                    unset($data['titles'][$id]);
                });
                $model->fill($revert)->save();
                $lines[] = "#$id set back: $show";
            }
        }

        return ['applied' => $apply, 'lines' => $lines];
    }

    /** What happened after a run (default: the latest with decisions or kept photos). Null when there is none. */
    public function followup(?string $run): ?array
    {
        $files = glob(storage_path('app/photo-filter') . '/*.json') ?: [];
        rsort($files);
        $data = null;
        foreach ($files as $file) {
            $candidate = json_decode(file_get_contents($file), true);
            if (is_array($candidate) && ($run !== null ? basename($file, '.json') === $run : !empty($candidate['decisions']) || !empty($candidate['kept']))) {
                $data = $candidate;
                break;
            }
        }
        if (!is_array($data)) {
            return null;
        }

        $decisions = $data['decisions'] ?? [];
        $kept = $data['kept'] ?? [];
        $title = fn (FlickrPhoto $p) => mb_substr($p->publish_title ?: $p->title, 0, 80) . ' 📷' . ($p->owner_realname ?: $p->owner_username);
        $groups = [];
        foreach (FlickrPhoto::whereIn('id', $kept ?: [0])->orderBy('id')->get() as $p) {
            $group = match ($p->status) {
                FlickrPhotoStatus::APPROVED, FlickrPhotoStatus::PUBLISHED => 'kept, user approved or published',
                FlickrPhotoStatus::PENDING_REVIEW => 'kept, still in review',
                FlickrPhotoStatus::REJECTED_MANUALLY => 'kept, user rejected',
                default => 'kept, then changed by the pipeline',
            };
            $groups[$group][] = "#{$p->id} status {$p->status->value} | " . $title($p);
        }
        foreach (FlickrPhoto::whereIn('id', array_keys($decisions) ?: [0])->orderBy('id')->get() as $p) {
            if ($p->status->value === ($decisions[$p->id]['to'] ?? null)) {
                continue;
            }
            $at = $decisions[$p->id]['at'] ?? null;
            if ($p->status === FlickrPhotoStatus::PENDING_REVIEW && $at && $p->updated_at?->lte(Carbon::parse($at))) {
                $groups['recorded but not applied (run cut off)'][] = "#{$p->id} ({$decisions[$p->id]['step']}) | " . $title($p);
                continue;
            }
            $group = in_array($p->status, [FlickrPhotoStatus::PENDING_REVIEW, FlickrPhotoStatus::APPROVED, FlickrPhotoStatus::PUBLISHED], true)
                ? 'declined by the skill, reversed by user'
                : 'declined by the skill, then changed by the pipeline';
            $groups[$group][] = "#{$p->id} status {$p->status->value} ({$decisions[$p->id]['step']}) | " . $title($p);
        }
        foreach ($data['titles'] ?? [] as $id => $change) {
            $p = FlickrPhoto::find((int) $id);
            if ($p && isset($change['publish_title']) && $p->publish_title !== $change['publish_title']) {
                $groups['title changed again by user'][] = "#$id {$change['publish_title']} → {$p->publish_title}";
            }
            if ($p && isset($change['publish_tags']) && $p->publish_tags !== $change['publish_tags']) {
                $groups['tags changed again by user'][] = "#$id {$change['publish_tags']} → {$p->publish_tags}";
            }
        }

        return [
            'run' => $data['run'] ?? null,
            'decisions' => count($decisions),
            'titles' => count($data['titles'] ?? []),
            'kept' => count($kept),
            'groups' => $groups,
        ];
    }

    private function keptIds(): array
    {
        $ids = [];
        foreach (glob(storage_path('app/photo-filter') . '/*.json') ?: [] as $file) {
            $data = json_decode(file_get_contents($file), true);
            array_push($ids, ...array_map('intval', is_array($data['kept'] ?? null) ? $data['kept'] : []));
        }

        return array_values(array_unique($ids));
    }

    private function load(string $file, string $run): array
    {
        if (!file_exists($file)) {
            return ['run' => $run, 'decisions' => [], 'titles' => [], 'kept' => []];
        }
        $data = json_decode(file_get_contents($file), true);
        if (!is_array($data)) {
            throw new RuntimeException("run file $run is not valid JSON");
        }

        return $data + ['decisions' => [], 'titles' => [], 'kept' => []];
    }

    private function record(string $file, string $run, callable $change): void
    {
        is_dir(dirname($file)) || mkdir(dirname($file), 0775, true);
        $lock = fopen("$file.lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException("cannot lock run file $run");
        }
        try {
            $data = $this->load($file, $run);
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
