<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\NewsController;
use App\Models\News;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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

    protected string $description = "Presses a button of a news item's review message in the Telegram bot, as the user would: approve, cancel (Cancel Approval), publishArticle, decline, offtopic, clean, translate, auto (Auto Translate), analyze, apply, analysis (returns the analysis text), deep, deepest, reset, counter (reset the cycle counter), translation (reset the translation). restore (Restore to Review, for declined news: new review message), delete_record (the admin's Delete: removes the row). title, tags and image set publish_title, publish_tags or the image URL to `value`, like the bot's text commands. Does it right away; returns the item's state afterwards.";

    /** Bot callback names: NewsController methods the review buttons call. */
    public const BUTTONS = ['approve', 'cancel', 'publishArticle', 'decline', 'offtopic', 'clean', 'translate', 'auto', 'analyze', 'apply', 'analysis', 'deep', 'deepest', 'reset', 'counter', 'translation'];

    private const FIELDS = ['title' => 'publish_title', 'tags' => 'publish_tags', 'image' => 'media'];

    private const ADMIN = ['restore', 'delete_record'];

    public function handle(Request $request, NewsController $controller): Response
    {
        $v = Validator::validate($this->input($request), [
            'id' => 'required|integer|min:1',
            'action' => ['required', Rule::in([...self::BUTTONS, ...self::ADMIN, ...array_keys(self::FIELDS)])],
            'value' => 'required_if:action,title,tags,image|string|max:1000',
        ]);
        $news = News::find($v['id']);
        if ($news === null) {
            return Response::error("news {$v['id']} not found");
        }

        $action = $v['action'];
        $extra = [];
        if ($action === 'delete_record') {
            $news->delete();
            $this->note("news #{$v['id']} deleted");

            return $this->json(['id' => (int) $v['id'], 'action' => $action, 'deleted' => true]);
        } elseif ($action === 'restore') {
            $extra = ['result' => $controller->restore($news)];
        } elseif (isset(self::FIELDS[$action])) {
            $news->{self::FIELDS[$action]} = $v['value'];
            $news->save();
        } else {
            // The review message the buttons sit on, as the bot's callback passes it.
            $message = new Message([
                'message_id' => $news->message_id,
                'chat' => ['id' => explode(',', (string) config('telegram.admins'))[0], 'type' => 'private'],
                'date' => time(),
            ]);
            $controller->{$action}($news, $message);
        }

        $news->refresh();
        if ($action !== 'analysis') {
            $this->note("news #{$news->id} $action");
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

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('News id.'),
            'action' => $schema->string()->enum([...self::BUTTONS, ...self::ADMIN, ...array_keys(self::FIELDS)])->required(),
            'value' => $schema->string()->max(1000)->description('New value for title, tags (#word separated by spaces) or image (URL).'),
        ];
    }
}
