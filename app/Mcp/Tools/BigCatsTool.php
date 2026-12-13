<?php

namespace App\Mcp\Tools;

use App\Mcp\McpNotifier;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

abstract class BigCatsTool extends Tool
{
    /**
     * Tool arguments as the HTTP endpoints see them: the MCP transport reads the raw body, so TrimStrings and
     * ConvertEmptyStringsToNull don't run. Empty top-level arguments are dropped, as an absent query parameter.
     */
    protected function input(Request $request): array
    {
        $clean = function ($value) use (&$clean) {
            if (is_array($value)) {
                return array_map($clean, $value);
            }
            if (is_string($value)) {
                $value = trim($value);

                return $value === '' ? null : $value;
            }

            return $value;
        };

        return array_filter($clean($request->all()), fn ($v) => $v !== null);
    }

    /** A Telegram note after a write that changed something (result ['applied' => true, 'lines' => [...]]). */
    protected function notify(array $result, string $run): void
    {
        if (!empty($result['applied'])) {
            app(McpNotifier::class)->applied($this->name(), $run, $result['lines'] ?? []);
        }
    }

    /** A Telegram note after an immediate write (a button press, an admin edit). */
    protected function note(string $line): void
    {
        app(McpNotifier::class)->applied($this->name(), null, [$line]);
    }

    /** Response::json() escapes non-ASCII, which triples Ukrainian text. */
    protected function json(mixed $data): Response
    {
        return Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
