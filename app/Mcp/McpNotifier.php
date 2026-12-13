<?php

namespace App\Mcp;

use App\Models\FlickrPhoto;
use App\Models\News;
use Illuminate\Support\Facades\Log;
use Longman\TelegramBot\Entities\InlineKeyboard;
use Longman\TelegramBot\Entities\ServerResponse;
use Longman\TelegramBot\Request;
use Throwable;

/**
 * Tells the admin in Telegram what an MCP write changed. A failed note never fails the tool.
 *
 * A note about one photo or news item replies to that item's review post, when it has one, and every note carries
 * the bot's standard ❌Delete button, as the bot's other service messages do.
 */
class McpNotifier
{
    public const PHOTO = 'photo';
    public const NEWS = 'news';

    private const MAX_LENGTH = 3500;

    /**
     * A run's lines. With $kind, the lines that start with "#<id>" are grouped per item, and each item that still has
     * a review post gets its own note replying to that post; the other lines go into one note, as before.
     */
    public function applied(string $tool, ?string $run, array $lines, ?string $kind = null): void
    {
        $header = "MCP $tool" . ($run === null ? '' : ", run $run") . ':';
        $rest = $lines;
        if ($kind !== null) {
            [$perItem, $rest] = $this->splitByItem($lines);
            $posts = $this->reviewPosts($kind, array_keys($perItem));
            foreach ($perItem as $id => $itemLines) {
                if (isset($posts[$id])) {
                    $this->send($tool, $run, $header . "\n" . implode("\n", $itemLines), $posts[$id]);
                } else {
                    array_push($rest, ...$itemLines);
                }
            }
            if ($rest === [] && $perItem !== []) {
                return;
            }
        }
        $this->send($tool, $run, $header . "\n" . implode("\n", $rest));
    }

    /** One line about one item, replying to its review post ($replyTo, its message_id) when there is one. */
    public function item(string $tool, string $line, ?int $replyTo): void
    {
        $this->send($tool, null, "MCP $tool:\n$line", $replyTo ?: null);
    }

    /** @return array{0: array<int, string[]>, 1: string[]} lines per item id, and the lines that name no item */
    private function splitByItem(array $lines): array
    {
        $perItem = [];
        $rest = [];
        foreach ($lines as $line) {
            if (preg_match('/^#(\d+)\b/', (string) $line, $m)) {
                $perItem[(int) $m[1]][] = $line;
            } else {
                $rest[] = $line;
            }
        }

        return [$perItem, $rest];
    }

    /** @return array<int, int> item id => message_id of its review post, for the items that have one */
    protected function reviewPosts(string $kind, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            $model = $kind === self::PHOTO ? FlickrPhoto::class : News::class;

            return array_map('intval', array_filter(
                $model::whereIn('id', $ids)->whereNotNull('message_id')->pluck('message_id', 'id')->all()
            ));
        } catch (Throwable $e) {
            Log::warning("MCP note: review posts not read ($kind): {$e->getMessage()}");

            return [];
        }
    }

    private function send(string $tool, ?string $run, string $text, ?int $replyTo = null): void
    {
        if (mb_strlen($text) > self::MAX_LENGTH) {
            $text = mb_substr($text, 0, self::MAX_LENGTH) . "\n…";
        }
        $params = [
            'chat_id' => explode(',', (string) config('telegram.admins'))[0],
            'text' => $text,
            'reply_markup' => new InlineKeyboard([['text' => '❌Delete', 'callback_data' => 'delete']]),
        ];
        if ($replyTo !== null) {
            // If the post was deleted meanwhile (a decline removes it), the note still goes out, without the quote.
            $params['reply_to_message_id'] = $replyTo;
            $params['allow_sending_without_reply'] = true;
        }
        try {
            $response = $this->sendMessage($params);
            if (!$response->isOk()) {
                Log::warning("MCP note not sent ($tool, $run): {$response->getDescription()}");
            }
        } catch (Throwable $e) {
            Log::warning("MCP note not sent ($tool, $run): {$e->getMessage()}");
        }
    }

    protected function sendMessage(array $params): ServerResponse
    {
        return Request::sendMessage($params);
    }
}
