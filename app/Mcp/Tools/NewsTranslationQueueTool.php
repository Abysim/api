<?php

namespace App\Mcp\Tools;

use App\Services\News\NewsTranslationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class NewsTranslationQueueTool extends BigCatsTool
{
    protected string $name = 'news_translation_queue';

    protected string $description = 'Cleaned news in review still waiting for translation or translation QA, oldest first: waiting (the total) and items (id, title, language, platform, is_translated, created_at). Run translation-qa on each id. Leaves out Ukrainian news, news already through the deepest analysis, news on the bot\'s auto translation and news with a queued job.';

    public function handle(Request $request, NewsTranslationService $service): Response
    {
        $v = Validator::validate($this->input($request), ['limit' => 'integer|min:1|max:100']);

        return $this->json($service->queue((int) ($v['limit'] ?? 50)));
    }

    public function schema(JsonSchema $schema): array
    {
        return ['limit' => $schema->integer()->min(1)->max(100)->description('How many items to list (default 50).')];
    }
}
