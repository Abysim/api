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
class NewsCleanTool extends BigCatsTool
{
    protected string $name = 'news_clean';

    protected string $description = 'The 🧹Clean button for up to 20 news ids the user named: queues the same AI cleaning of the article text. A translated article is then translated again from its cleaned original, as with the button. Only where the button is: news in review that is not cleaned yet. Only lists what it would do unless apply is true.';

    public function handle(Request $request, NewsFilterService $service): Response
    {
        $v = Validator::validate($this->input($request), [
            'run' => ['required', 'string', 'max:64', 'regex:/^[\w.-]+$/D'],
            'ids' => 'required|array|min:1|max:20',
            'ids.*' => 'integer|min:1',
            'apply' => 'boolean',
        ]);

        $result = $service->clean(array_map('intval', $v['ids']), (bool) ($v['apply'] ?? false));
        $this->notify($result, $v['run'], McpNotifier::NEWS);

        return $this->json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'run' => $schema->string()->pattern('^[A-Za-z0-9_.-]+$')->max(64)->required()->description('Run id, e.g. the UTC time YYYY-MM-DD-HHMM.'),
            'ids' => $schema->array()->items($schema->integer()->min(1))->min(1)->max(20)->required(),
            'apply' => $schema->boolean()->description('true to queue the cleaning; default false (list only).'),
        ];
    }
}
