<?php

namespace App\Mcp\Tools;

use App\Services\News\NewsFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class NewsFollowupTool extends BigCatsTool
{
    protected string $name = 'news_followup';

    protected string $description = 'news-filter step 0: how a run ended (default: the latest run with decisions or kept items). The groups "kept, user rejected" and "declined by the skill, reversed by user" show where criteria.md and the user disagree.';

    public function handle(Request $request, NewsFilterService $service): Response
    {
        $run = Validator::validate($this->input($request), ['run' => ['string', 'max:64', 'regex:/^[\w.-]+$/D']])['run'] ?? null;
        $text = $service->followup($run);

        return $text === null ? Response::error($run !== null ? "no run file $run" : 'no run file yet') : Response::text($text);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['run' => $schema->string()->pattern('^[A-Za-z0-9_.-]+$')->max(64)];
    }
}
