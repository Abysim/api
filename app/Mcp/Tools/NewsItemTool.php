<?php

namespace App\Mcp\Tools;

use App\Services\News\NewsFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class NewsItemTool extends BigCatsTool
{
    protected string $name = 'news_item';

    protected string $description = 'One news item in full: status, title, publish_title, source, link, species, the original content and the picked-by-user flags (cleaned, translated, auto, queued job).';

    public function handle(Request $request, NewsFilterService $service): Response
    {
        $id = (int) $request->validate(['id' => 'required|integer|min:1'])['id'];
        $item = $service->item($id);

        return $item === null ? Response::error("news $id not found") : $this->json($item);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->min(1)->required()];
    }
}
