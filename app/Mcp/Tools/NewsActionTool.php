<?php

namespace App\Mcp\Tools;

use App\Enums\NewsStatus;
use App\Http\Controllers\NewsController;
use App\Jobs\TranslateNewsJob;
use App\Models\News;
use App\Services\BigCatsService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Longman\TelegramBot\Entities\Message;

#[IsDestructive]
class NewsActionTool extends BigCatsTool
{
    protected string $name = 'news_action';

    protected string $description = "Does to one news item what the user does by hand, right away, and only where the user could do it: a button of its review message in the Telegram bot while it is in review (whichever the bot shows: approve, publishArticle, clean, translate, auto, analyze, apply, analysis (returns the text), deep, deepest, reset, counter, translation, decline, offtopic); approve, decline, offtopic for pending news, publishArticle and cancel (Cancel Approval / Send to Review) for approved news, restore for declined news, as on the admin page; delete_record (the admin's Delete); title, tags, image (the bot's text commands, `value`); republish (artisan article:republish: updates a published article on the site); full_reset (the CLAUDE.md re-processing reset: back to the original text, status 10, translation queued; refused while a job for the item is queued). publishArticle can take up to a minute: if the call times out, check news_list with the id before pressing again. Returns the item's state afterwards.";

    private const ACTIONS = ['approve', 'cancel', 'publishArticle', 'decline', 'offtopic', 'clean', 'translate', 'auto', 'analyze', 'apply',
        'analysis', 'deep', 'deepest', 'reset', 'counter', 'translation', 'restore', 'delete_record', 'title', 'tags', 'image', 'republish', 'full_reset'];

    private const FIELDS = ['title' => 'publish_title', 'tags' => 'publish_tags', 'image' => 'media'];

    /** Admin row and bulk buttons by status (news-review-actions.blade.php and the bulk actions' filters). */
    private const ADMIN = [
        3 => ['approve', 'decline', 'offtopic'],
        5 => ['publishArticle', 'cancel'],
        4 => ['restore'],
        9 => ['restore'],
    ];

    /** Available in any state: the admin's Delete, the bot's text commands, the artisan command and the reset procedure. */
    private const ANY = ['delete_record', 'title', 'tags', 'image', 'republish', 'full_reset'];

    public function handle(Request $request, NewsController $controller): Response
    {
        $v = Validator::validate($this->input($request), [
            'id' => 'required|integer|min:1',
            'action' => ['required', Rule::in(self::ACTIONS)],
            'value' => ['required_if:action,title,tags,image', 'string', 'max:' . (($request->get('action') === 'image') ? 1024 : 255), 'not_regex:/<(secret|token)>/'],
        ]);
        $news = News::find($v['id']);
        if ($news === null) {
            return Response::error("news {$v['id']} not found");
        }

        $action = $v['action'];
        if (!in_array($action, $this->available($news), true)) {
            return Response::error("news {$news->id} (status {$news->status->value}): no $action button in this state");
        }

        $post = $news->message_id;
        $extra = [];
        switch ($action) {
            case 'delete_record':
                $news->delete();
                $this->note("news #{$news->id} deleted", $post);

                return $this->json(['id' => $news->id, 'action' => $action, 'deleted' => true]);
            case 'restore':
                $extra = ['result' => $controller->restore($news)];
                break;
            case 'republish':
                $extra = ['result' => (new BigCatsService())->publishArticle($news, true)];
                break;
            case 'full_reset':
                if (DB::table('jobs')->where('payload', 'like', "%i:{$news->id};%")->exists()) {
                    return Response::error("a job for news {$news->id} is queued: delete it first (queue_jobs)");
                }
                $news->publish_title = $news->title;
                $news->publish_content = $news->content;
                $news->is_translated = false;
                $news->status = NewsStatus::BEING_PROCESSED;
                $news->analysis = null;
                $news->previous_analysis = null;
                $news->content_hashes = null;
                $news->analysis_count = 0;
                $news->is_deep = false;
                $news->is_deepest = false;
                $news->is_auto = true;
                $news->save();
                TranslateNewsJob::dispatch($news->id);
                break;
            case 'title':
            case 'tags':
            case 'image':
                $news->{self::FIELDS[$action]} = $v['value'];
                $news->save();
                break;
            default:
                // The review message the buttons sit on, as the bot's callback passes it.
                $controller->{$action}($news, new Message([
                    'message_id' => $news->message_id,
                    'chat' => ['id' => explode(',', (string) config('telegram.admins'))[0], 'type' => 'private'],
                    'date' => time(),
                ]));
        }

        $news->refresh();
        if ($action !== 'analysis') {
            $this->note("news #{$news->id} $action", $news->message_id ?: $post);
        }

        return $this->json([
            'id' => $news->id,
            'action' => $action,
            'status' => $news->status->value,
            'is_content_cleaned' => (bool) $news->is_content_cleaned,
            'is_translated' => (bool) $news->is_translated,
            'is_auto' => (bool) $news->is_auto,
            'is_deep' => (bool) $news->is_deep,
            'is_deepest' => (bool) $news->is_deepest,
            'analysis_count' => (int) $news->analysis_count,
            'publish_title' => $news->publish_title,
            'publish_tags' => $news->publish_tags,
            ...($action === 'analysis' ? ['analysis' => $news->analysis] : []),
            ...$extra,
        ]);
    }

    /** What the user could press for this item now: the bot's review keyboard while in review, the admin's buttons by status. */
    private function available(News $news): array
    {
        $status = $news->status;
        $actions = array_merge(self::ANY, self::ADMIN[$status->value] ?? []);
        if (in_array($status, [NewsStatus::PENDING_REVIEW, NewsStatus::BEING_PROCESSED], true)) {
            $keyboard = json_decode(json_encode($news->getInlineKeyboard()->getRawData()), true);
            foreach ($keyboard['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    if (preg_match('/^news_(\w+) /', $button['callback_data'] ?? '', $m)) {
                        $actions[] = $m[1];
                    }
                }
            }
        }

        return $actions;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('News id.'),
            'action' => $schema->string()->enum(self::ACTIONS)->required(),
            'value' => $schema->string()->max(1024)->description('New value for title (up to 255), tags (#word separated by spaces, up to 255) or image (URL, up to 1024).'),
        ];
    }
}
