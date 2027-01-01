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

    /**
     * A Telegram note after a write that changed something (result ['applied' => true, 'lines' => [...]]).
     * $kind (McpNotifier::PHOTO or ::NEWS) makes the lines about one item reply to its review post.
     */
    protected function notify(array $result, string $run, ?string $kind = null): void
    {
        if (!empty($result['applied'])) {
            app(McpNotifier::class)->applied($this->name(), $run, $result['lines'] ?? [], $kind);
        }
    }

    /**
     * A Telegram note after an immediate write (a button press, an admin edit). $replyTo is the message_id of the
     * item's review post: the note replies to it.
     */
    protected function note(string $line, ?int $replyTo = null): void
    {
        if ($replyTo) {
            app(McpNotifier::class)->item($this->name(), $line, $replyTo);
        } else {
            app(McpNotifier::class)->applied($this->name(), null, [$line]);
        }
    }

    /**
     * The process id in $pidFile while that process runs and has every one of $args in its command line: a pid is given
     * to another process once its own has ended, and that one must be neither reported as the run nor stopped.
     */
    protected function livePid(string $pidFile, string ...$args): ?int
    {
        $pid = (int) @file_get_contents($pidFile);
        if ($pid <= 0 || !posix_kill($pid, 0)) {
            return null;
        }
        $running = explode("\0", (string) @file_get_contents("/proc/$pid/cmdline"));

        return array_diff($args, $running) === [] ? $pid : null;
    }

    /**
     * The tools/list entry. laravel/mcp lists a tool without arguments with "properties":{}, but the gateway on
     * bot.abysim.com decodes the list into PHP arrays and writes {} back as [], and claude.ai leaves a tool whose
     * properties are a JSON array out of the connector (admin_stats went missing). So empty properties and
     * annotations are left out: {"type":"object"} is a complete schema for a tool that takes nothing, and it reads
     * the same after any JSON round trip.
     */
    public function toArray(): array
    {
        $tool = parent::toArray();
        $empty = fn ($v) => $v === [] || ($v instanceof \stdClass && get_object_vars($v) === []);
        if (array_key_exists('properties', $tool['inputSchema'] ?? []) && $empty($tool['inputSchema']['properties'])) {
            unset($tool['inputSchema']['properties']);
        }
        if (array_key_exists('annotations', $tool) && $empty($tool['annotations'])) {
            unset($tool['annotations']);
        }

        return $tool;
    }

    /** Response::json() escapes non-ASCII, which triples Ukrainian text. */
    protected function json(mixed $data): Response
    {
        return Response::text(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
