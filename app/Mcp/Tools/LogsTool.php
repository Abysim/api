<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class LogsTool extends BigCatsTool
{
    protected string $name = 'logs';

    protected string $description = 'Reads the logs, as tail/grep over SSH or the admin Logs page: without `file`, lists the files in storage/logs (and the PHP error_log); with `file`, its last `lines` lines (default 200, at most 1000), only those containing `grep` if given. Telegram bot tokens and Bluesky secrets are masked.';

    public function handle(Request $request): Response
    {
        $v = Validator::validate($this->input($request), [
            'file' => ['string', 'regex:/^([\w.-]+\.log|error_log)$/D'],
            'grep' => 'string|max:200',
            'lines' => 'integer|min:1|max:1000',
        ]);
        if (!isset($v['file'])) {
            $files = collect(File::files(storage_path('logs')))
                ->filter(fn ($f) => str_ends_with($f->getFilename(), '.log'))
                ->sortByDesc(fn ($f) => $f->getFilename())
                ->map(fn ($f) => ['file' => $f->getFilename(), 'bytes' => $f->getSize()])
                ->values()->all();
            if (File::exists(base_path('error_log'))) {
                $files[] = ['file' => 'error_log', 'bytes' => File::size(base_path('error_log'))];
            }

            return $this->json($files);
        }

        $path = $v['file'] === 'error_log' ? base_path('error_log') : storage_path('logs/' . $v['file']);
        if (!File::exists($path)) {
            return Response::error("no log file {$v['file']}");
        }

        $wanted = $v['lines'] ?? 200;
        $out = [];
        $handle = fopen($path, 'r');
        while (($line = fgets($handle)) !== false) {
            if (isset($v['grep']) && !str_contains($line, $v['grep'])) {
                continue;
            }
            $out[] = rtrim($line, "\n");
            if (count($out) > $wanted) {
                array_shift($out);
            }
        }
        fclose($handle);

        $text = implode("\n", array_map(fn ($l) => mb_strimwidth($l, 0, 2000, '…'), $out));
        $text = NewsReadTool::mask($text);
        $text = preg_replace('/("secret"\s*:\s*")[^"]*/', '$1<secret>', $text);

        return Response::text($text);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'file' => $schema->string()->description('e.g. laravel-2026-12-12.log (UTC dates) or error_log; leave out to list.'),
            'grep' => $schema->string()->max(200)->description('Only lines containing this text.'),
            'lines' => $schema->integer()->min(1)->max(1000),
        ];
    }
}
