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

    protected string $description = 'The news review sheet (news-filter steps 2-3): one block per pending news item (status 3) with hints, then possible duplicates among pending items and repeats of news approved in the last 21 days. Pages through the items by id (after_id; the header gives the next one), so declining items between pages skips nothing; duplicate checks always run against every pending item. Items marked as picked by the user stay as they are.';

    public function handle(Request $request, NewsFilterService $service): Response
    {
        $v = Validator::validate($this->input($request), ['limit' => 'integer|min:1|max:100', 'after_id' => 'integer|min:0']);
        [$pending, $bytes] = $service->pendingSize();
        if ($pending > NewsFilterService::MAX_SHEET_PENDING || $bytes > NewsFilterService::MAX_SHEET_BYTES) {
            return Response::error(sprintf('%d pending items (%.1f MB of text), more than one sheet can hold (%d items, %.1f MB): run news_clear_old first',
                $pending, $bytes / 1e6, NewsFilterService::MAX_SHEET_PENDING, NewsFilterService::MAX_SHEET_BYTES / 1e6));
        }
        set_time_limit(120);

        return Response::text($service->sheet($service->dump(), (int) ($v['limit'] ?? 40), (int) ($v['after_id'] ?? 0)));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->min(1)->max(100)->description('Items per page, default 40.'),
            'after_id' => $schema->integer()->min(0)->description('Show items with a higher id; the sheet header gives the next after_id.'),
        ];
    }
}
