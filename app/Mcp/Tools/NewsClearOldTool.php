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
class NewsClearOldTool extends BigCatsTool
{
    protected string $name = 'news_clear_old';

    protected string $description = 'news-filter step 1: moves every pending news item created more than `days` ago (at least 7, default 7) to 4, except items the user picked (cleaned, translated, auto or with a queued job). Only counts unless apply is true. Review captions are not edited. Returns the ids it moved (or would move); they are recorded in the run file first, so news_undo can set them back.';

    public function handle(Request $request, NewsFilterService $service): Response
    {
        $v = Validator::validate($this->input($request), [
            'run' => ['required', 'string', 'max:64', 'regex:/^[\w.-]+$/D'],
            'days' => 'integer|min:7|max:365',
            'apply' => 'boolean',
        ]);
        set_time_limit(120);

        $result = $service->clearOld((int) ($v['days'] ?? 7), $v['run'], (bool) ($v['apply'] ?? false));
        $this->notify($result, $v['run'], McpNotifier::NEWS);

        return $this->json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'run' => $schema->string()->pattern('^[A-Za-z0-9_.-]+$')->max(64)->required()->description('Run id, e.g. the UTC time YYYY-MM-DD-HHMM; the same for every call of one run.'),
            'days' => $schema->integer()->min(7)->max(365)->description('Age in days, at least and by default 7.'),
            'apply' => $schema->boolean()->description('true to make the change; default false (count only).'),
        ];
    }
}
