<?php

namespace App\Mcp\Tools;

use App\Services\News\NewsTranslationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class NewsTranslationSaveTool extends BigCatsTool
{
    protected string $name = 'news_translation_save';

    protected string $description = "Saves a corrected Ukrainian translation (publish_title and publish_content) and marks the article translated and reviewed. Needs the lock from news_translation_get: if the article changed since, nothing is saved (409). Content is capped at 65,535 bytes. An existing translation is backed up on the server for 30 days before it is overwritten. Two options: without publish it only saves the translation (Перекласти, translate only: the article stays in review); with publish true (Перекласти та підтвердити, translate and approve) a successful save then sends the article to publication as the review bot's button does (✅Approve, or 📤Publish for articles), and `published` in the reply says what happened.";

    public function handle(Request $request, NewsTranslationService $service): Response
    {
        $id = (int) $request->validate(['id' => 'required|integer|min:1'])['id'];
        [$status, $body] = $service->update($id, $this->input($request), ['via' => 'mcp'], true);

        return $status === 200 ? $this->json($body) : Response::error("HTTP $status: " . json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required(),
            'title' => $schema->string()->max(255)->required()->description('New publish_title.'),
            'content' => $schema->string()->required()->description('New publish_content (Markdown).'),
            'lock' => $schema->string()->min(32)->max(32)->required()->description('lock from news_translation_get.'),
            'cycles' => $schema->integer()->min(0)->max(64)->description('QA cycles, stored as analysis_count.'),
            'outcome' => $schema->string()->max(64),
            'publish' => $schema->boolean()->description('Translate and approve: after a successful save, press the bot\'s ✅Approve (📤Publish for articles) button. Leave out to translate only. Nothing is pressed when the save fails.'),
        ];
    }
}
