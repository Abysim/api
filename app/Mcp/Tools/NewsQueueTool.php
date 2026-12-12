<?php

namespace App\Mcp\Tools;

use App\Services\News\NewsFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class NewsQueueTool extends BigCatsTool
{
    protected string $name = 'news_queue';

    protected string $description = 'The news review sheet (news-filter steps 2-3): one block per pending news item (status 3) with hints, then possible duplicates among pending items and repeats of news approved in the last 21 days. Pages through the items with limit/offset; duplicate checks always run against every pending item. Items marked as picked by the user stay as they are.';

    public function handle(Request $request, NewsFilterService $service): Response
    {
        $v = Validator::validate($this->input($request), ['limit' => 'integer|min:1|max:100', 'offset' => 'integer|min:0']);
        set_time_limit(120);

        return Response::text($service->sheet($service->dump(), (int) ($v['limit'] ?? 40), (int) ($v['offset'] ?? 0)));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->min(1)->max(100)->description('Items per page, default 40.'),
            'offset' => $schema->integer()->min(0)->description('Start from this item; the sheet header gives the next offset.'),
        ];
    }
}
