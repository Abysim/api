<?php

namespace App\Services\News;

use App\Http\Controllers\NewsController;
use App\Models\News;
use Longman\TelegramBot\Entities\Message;

/**
 * The Telegram bot's review keyboard for one news item, for other places that offer the same buttons
 * (the admin's review page, the MCP news_action tool). A press calls the same NewsController method as the
 * bot's callback, with the review message the buttons sit on.
 */
class NewsReviewKeyboard
{
    /** The bot's text commands behind its 🛠️ buttons: field each one sets. */
    public const EDITS = ['title' => 'publish_title', 'image' => 'media', 'tags' => 'publish_tags'];

    /**
     * The keyboard's rows as the bot shows them now. Each button is
     * ['text' => label, 'action' => callback method] or ['text', 'url'] or ['text', 'edit' => title|image|tags].
     *
     * @return array<int, array<int, array<string, string>>>
     */
    public static function rows(News $news): array
    {
        $keyboard = json_decode(json_encode($news->getInlineKeyboard()->getRawData()), true);
        $rows = [];
        foreach ($keyboard['inline_keyboard'] ?? [] as $row) {
            $buttons = [];
            foreach ($row as $button) {
                $text = (string) ($button['text'] ?? '');
                if (preg_match('/^news_(\w+) /', $button['callback_data'] ?? '', $m)) {
                    $buttons[] = ['text' => $text, 'action' => $m[1]];
                } elseif (!empty($button['url'])) {
                    $buttons[] = ['text' => $text, 'url' => $button['url']];
                } elseif (preg_match('/^news_(title|image|tags) /', $button['switch_inline_query_current_chat'] ?? '', $m)) {
                    $buttons[] = ['text' => $text, 'edit' => $m[1]];
                }
            }
            if ($buttons) {
                $rows[] = $buttons;
            }
        }

        return $rows;
    }

    /** Callback actions on the keyboard now. */
    public static function actions(News $news): array
    {
        $actions = [];
        foreach (self::rows($news) as $row) {
            foreach ($row as $button) {
                if (isset($button['action'])) {
                    $actions[] = $button['action'];
                }
            }
        }

        return $actions;
    }

    /** The review message the buttons sit on, as the bot's callback passes it to the controller. */
    public static function message(News $news): Message
    {
        return new Message([
            'message_id' => $news->message_id,
            'chat' => ['id' => explode(',', (string) config('telegram.admins'))[0], 'type' => 'private'],
            'date' => time(),
        ]);
    }

    /** Press a callback button as the bot's CallbackqueryCommand does. */
    public static function press(News $news, string $action, ?NewsController $controller = null): void
    {
        ($controller ?? app(NewsController::class))->{$action}($news, self::message($news));
    }
}
