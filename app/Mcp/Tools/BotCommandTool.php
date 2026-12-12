<?php

namespace App\Mcp\Tools;

use App\Jobs\NewsJob;
use App\Models\ExcludedTag;
use App\Services\NewsCatcher3Service;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class BotCommandTool extends BigCatsTool
{
    protected string $name = 'bot_command';

    protected string $description = "The Telegram bot's commands: excludetag (`args`: words to add to the excluded Flickr tags), deleteexcludedtag (`args`: the first word is removed from them), showexcludedtags, news (`args`: \"load force lang\", e.g. \"1 1 uk\": queues the news job as /news does), subscription (the NewsCatcher subscription status).";

    private const COMMANDS = ['excludetag', 'deleteexcludedtag', 'showexcludedtags', 'news', 'subscription'];

    public function handle(Request $request): Response
    {
        $v = Validator::validate($this->input($request), ['command' => ['required', Rule::in(self::COMMANDS)], 'args' => 'string|max:1000']);
        $words = preg_split('/\s+/', $v['args'] ?? '', -1, PREG_SPLIT_NO_EMPTY);

        switch ($v['command']) {
            case 'excludetag':
                $data = array_map(fn ($w) => ['name' => Str::lower($w)], $words);
                if ($data !== []) {
                    ExcludedTag::query()->insertOrIgnore($data);
                    Log::info('Tags excluded: ' . implode(' ', array_column($data, 'name')));
                    $this->note('excludetag ' . implode(' ', array_column($data, 'name')));
                }

                return Response::text('excluded: ' . implode(' ', array_column($data, 'name')));
            case 'deleteexcludedtag':
                if ($words === []) {
                    return Response::error('no tag given');
                }
                ExcludedTag::query()->where('name', Str::lower($words[0]))->delete();
                Log::info('Excluded tag deleted: ' . $words[0]);
                $this->note("deleteexcludedtag {$words[0]}");

                return Response::text("removed: {$words[0]}");
            case 'showexcludedtags':
                return Response::text(implode(' ', ExcludedTag::query()->pluck('name')->all()));
            case 'news':
                [$load, $force, $lang] = array_pad($words, 3, null);
                NewsJob::dispatch($load ?? false, $force ?? false, $lang ?? null);
                $this->note('news ' . ($v['args'] ?? ''));

                return Response::text('news job queued');
            default:
                return Response::text(app(NewsCatcher3Service::class)->subscription());
        }
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'command' => $schema->string()->enum(self::COMMANDS)->required(),
            'args' => $schema->string()->max(1000)->description('The text after the command, as typed in the bot.'),
        ];
    }
}
