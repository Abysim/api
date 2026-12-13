<?php

namespace App\Mcp\Tools;

use App\Mcp\McpNotifier;
use App\Services\News\NewsFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class NewsUndoTool extends BigCatsTool
{
    protected string $name = 'news_undo';

    protected string $description = 'Reverses what a news-filter run did to up to 10 items: a declined item goes back to review with a new review message; an item cleared as old goes back to pending (its review message was kept). Skips items changed since. A dry run unless apply is true. Use only when the user asks.';

    public function handle(Request $request, NewsFilterService $service): Response
    {
        $v = Validator::validate($this->input($request), [
            'run' => ['required', 'string', 'max:64', 'regex:/^[\w.-]+$/D'],
            'ids' => 'required|array|min:1|max:10',
            'ids.*' => 'integer|min:1',
            'apply' => 'boolean',
        ]);
        set_time_limit(300);
        $result = $service->undo($v['run'], array_values(array_unique(array_map('intval', $v['ids']))), (bool) ($v['apply'] ?? false));
        $result === null || $this->notify($result, $v['run'], McpNotifier::NEWS);

        return $result === null ? Response::error("no run file {$v['run']}") : $this->json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'run' => $schema->string()->pattern('^[A-Za-z0-9_.-]+$')->max(64)->required(),
            'ids' => $schema->array()->items($schema->integer()->min(1))->min(1)->max(10)->required(),
            'apply' => $schema->boolean()->description('true to undo; default false (dry run).'),
        ];
    }
}
