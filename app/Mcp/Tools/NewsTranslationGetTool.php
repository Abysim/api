<?php

namespace App\Mcp\Tools;

use App\Services\News\NewsTranslationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class NewsTranslationGetTool extends Tool
{
    protected string $name = 'news_translation_get';

    protected string $description = "A news article's translatable fields: publish_title, publish_content, language, is_translated, platform, date, and lock (pass it to news_translation_save).";

    public function handle(Request $request, NewsTranslationService $service): Response
    {
        $id = (int) $request->validate(['id' => 'required|integer|min:1'])['id'];
        $data = $service->show($id);

        return $data === null ? Response::error("news $id not found") : Response::json($data);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->min(1)->required()->description('News article id.')];
    }
}
