<?php

namespace App\Mcp\Tools;

use App\Mcp\McpNotifier;
use App\Services\Flickr\PhotoFilterInput;
use App\Services\Flickr\PhotoFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class PhotoUndoTool extends BigCatsTool
{
    protected string $name = 'photo_undo';

    protected string $description = 'Reverses what a run changed for up to 10 photos: a declined photo goes back to review with a new review message, a title or tags fix is set back. Skips photos changed again since. A dry run unless apply is true. Use only when the user asks.';

    public function handle(Request $request, PhotoFilterService $service): Response
    {
        $v = PhotoFilterInput::undo($this->input($request));
        set_time_limit(300);
        $result = $service->undo($v['run'], $v['ids'], $v['apply']);
        $result === null || $this->notify($result, $v['run'], McpNotifier::PHOTO);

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
