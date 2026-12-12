<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class ArtisanTool extends BigCatsTool
{
    protected string $name = 'artisan';

    protected string $description = 'Runs one of the artisan commands that are run by hand over SSH (the scheduler runs none of them), as `php artisan <command> <args>` in the background, since some run for many minutes: news:clear-url-cache; news {load?} {force?} {lang?} {publish?}; publish:news {days?}; news:retrigger-ifttt --since= [--delay=] [--limit=]; flickr-photo:hash-backfill [--detect] [--dry-run] [--reject] [--threshold=]; flickr-photo:thumbnails; photo:copyright; words (article:republish is news_action republish). Returns a run id; call again with `output` set to it to read the output so far and whether it still runs.';

    public const COMMANDS = ['news:clear-url-cache', 'news', 'publish:news', 'news:retrigger-ifttt',
        'flickr-photo:hash-backfill', 'flickr-photo:thumbnails', 'photo:copyright', 'words'];

    public function handle(Request $request): Response
    {
        $v = Validator::validate($this->input($request), [
            'command' => ['required_without:output', Rule::in(self::COMMANDS)],
            'args' => 'string|max:500',
            'output' => ['string', 'regex:/^\d{8}-\d{6}-[a-f0-9]{6}$/D'],
        ]);
        $dir = storage_path('app/mcp-artisan');

        if (isset($v['output'])) {
            $log = "$dir/{$v['output']}.log";
            if (!File::exists($log)) {
                return Response::error("no run {$v['output']}");
            }
            $pid = (int) @file_get_contents("$dir/{$v['output']}.pid");

            return $this->json([
                'running' => $pid > 0 && posix_kill($pid, 0),
                'output' => NewsReadTool::mask(mb_substr((string) file_get_contents($log), -20000)),
            ]);
        }

        // A web request's PHP_BINARY is the server's PHP; the CLI binary sits next to it.
        $php = PHP_SAPI === 'cli' ? PHP_BINARY : PHP_BINDIR . '/php';
        if (!is_executable($php)) {
            return Response::error("no PHP CLI at $php");
        }
        File::ensureDirectoryExists($dir);
        $run = now()->format('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $args = preg_split('/\s+/', $v['args'] ?? '', -1, PREG_SPLIT_NO_EMPTY);
        $cmd = implode(' ', array_map('escapeshellarg', [$php, base_path('artisan'), $v['command'], ...$args]));
        $pid = (int) exec(sprintf('nohup %s > %s 2>&1 & echo $!', $cmd, escapeshellarg("$dir/$run.log")));
        file_put_contents("$dir/$run.pid", (string) $pid);
        $this->note(trim("artisan {$v['command']} " . ($v['args'] ?? '')) . " (run $run)");

        return $this->json(['run' => $run, 'pid' => $pid]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'command' => $schema->string()->enum(self::COMMANDS),
            'args' => $schema->string()->max(500)->description('Arguments and options as typed after the command.'),
            'output' => $schema->string()->description('A run id from an earlier call: returns its output.'),
        ];
    }
}
