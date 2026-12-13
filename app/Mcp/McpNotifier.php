<?php

namespace App\Mcp;

use Illuminate\Support\Facades\Log;
use Longman\TelegramBot\Request;
use Throwable;

/** Tells the admin in Telegram what an MCP write changed. A failed note never fails the tool. */
class McpNotifier
{
    public function applied(string $tool, ?string $run, array $lines): void
    {
        $text = "MCP $tool" . ($run === null ? '' : ", run $run") . ":\n" . implode("\n", $lines);
        if (mb_strlen($text) > 3500) {
            $text = mb_substr($text, 0, 3500) . "\n…";
        }
        try {
            Request::sendMessage(['chat_id' => explode(',', (string) config('telegram.admins'))[0], 'text' => $text]);
        } catch (Throwable $e) {
            Log::warning("MCP note not sent ($tool, $run): {$e->getMessage()}");
        }
    }
}
