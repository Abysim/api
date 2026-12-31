<?php

namespace App\Mcp;

use App\Enums\FlickrPhotoStatus;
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

    /** Seconds between a run's replies: Telegram takes about one message a second in a chat. */
    private const REPLY_PAUSE = 1;

    /** The most replies one run sends, so the tool call stays well inside the gateway's time limit. */
    private const MAX_REPLIES = 40;

    /** The longest wait, in seconds, when Telegram asks to slow down, before the one retry. */
    private const MAX_WAIT = 40;

    /**
     * A run's lines. With $kind, the lines that start with "#<id>" are grouped per item, and each item that still has
     * a review post gets its own note replying to that post, a second apart; the other lines go into one note, in
     * their order.
     */
    public function applied(string $tool, ?string $run, array $lines, ?string $kind = null): void
    {
        $header = "MCP $tool" . ($run === null ? '' : ", run $run") . ':';
        $rest = $lines;
        if ($kind !== null) {
            $perItem = [];
            foreach ($lines as $line) {
                ($id = $this->itemId($line)) === null || $perItem[$id][] = $line;
            }
            $posts = $this->reviewPosts($kind, array_keys($perItem));
            $replied = [];
            foreach (array_slice(array_intersect_key($perItem, $posts), 0, self::MAX_REPLIES, true) as $id => $itemLines) {
                // A burst gets the chat's flood limit (429), and until it lifts the bot's own review posts fail too.
                $replied === [] || $this->wait(self::REPLY_PAUSE);
                if (!$this->send($tool, $run, $header . "\n" . implode("\n", $itemLines), $posts[$id], false)) {
                    // Refused or unreachable: no more replies. The lines not sent yet go into the one note below.
                    break;
                }
                $replied[$id] = true;
            }
            $rest = array_values(array_filter($lines, function ($line) use ($replied) {
                $id = $this->itemId($line);

                return $id === null || !isset($replied[$id]);
            }));
            if ($rest === [] && $replied !== []) {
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

    /** The item a run line is about: lines start with "#<id>". */
    private function itemId(mixed $line): ?int
    {
        return preg_match('/^#(\d+)\b/', (string) $line, $m) ? (int) $m[1] : null;
    }

    /** @return array<int, int> item id => message_id of its review post, for the items that have one */
    protected function reviewPosts(string $kind, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            // A rejected photo keeps its message_id, but its post was deleted (FlickrPhotoController::delete()).
            $query = $kind === self::PHOTO
                ? FlickrPhoto::whereNotIn('status', array_map(fn ($status) => $status->value, FlickrPhotoStatus::rejectedCases()))
                : News::query();

            return array_map('intval', array_filter(
                $query->whereIn('id', $ids)->whereNotNull('message_id')->pluck('message_id', 'id')->all()
            ));
        } catch (Throwable $e) {
            Log::warning("MCP note: review posts not read ($kind): {$e->getMessage()}");

            return [];
        }
    }

    /**
     * Sends one note; false when it did not go out. When Telegram asks to slow down and $waitOnFlood is set, waits as
     * long as it says (at most MAX_WAIT) and tries once more.
     */
    private function send(string $tool, ?string $run, string $text, ?int $replyTo = null, bool $waitOnFlood = true): bool
    {
        // A line can quote a failed request, whose address holds a key or the bot's token.
        $text = (string) Secrets::scrub($text);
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
            if ($waitOnFlood && ($seconds = $this->retryAfter($response)) !== null) {
                $this->wait(min($seconds, self::MAX_WAIT));
                $response = $this->sendMessage($params);
            }
            if (!$response->isOk()) {
                Log::warning("MCP note not sent ($tool, $run): {$response->getDescription()}");
            }

            return $response->isOk();
        } catch (Throwable $e) {
            Log::warning("MCP note not sent ($tool, $run): " . Secrets::scrub($e->getMessage()));

            return false;
        }
    }

    /** The seconds Telegram asks to wait when the chat's flood limit is hit (HTTP 429), else null. */
    private function retryAfter(ServerResponse $response): ?int
    {
        if ($response->isOk() || (int) $response->getErrorCode() !== 429) {
            return null;
        }

        return max(1, (int) ($response->getProperty('parameters')['retry_after'] ?? 1));
    }

    protected function wait(int $seconds): void
    {
        sleep($seconds);
    }

    protected function sendMessage(array $params): ServerResponse
    {
        return Request::sendMessage($params);
    }
}
