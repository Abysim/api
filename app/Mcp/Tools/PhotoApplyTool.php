<?php

namespace App\Mcp\Tools;

use App\Mcp\McpNotifier;
use App\Services\Flickr\InvalidPhotoInput;
use App\Services\Flickr\PhotoFilterInput;
use App\Services\Flickr\PhotoFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class PhotoApplyTool extends BigCatsTool
{
    protected string $name = 'photo_apply';

    protected string $description = 'Declines photos in review and fixes their publish title and tags. A dry run unless apply is true. Only photos still in review change; every change is recorded in the run file first, so photo_undo can reverse it.';

    public function handle(Request $request, PhotoFilterService $service): Response
    {
        try {
            $v = PhotoFilterInput::apply($this->input($request));
        } catch (InvalidPhotoInput $e) {
            return Response::error($e->getMessage());
        }
        set_time_limit(300);

        $result = $service->apply($v['run'], $v['payload'], $v['apply']);
        $this->notify($result, $v['run'], McpNotifier::PHOTO);

        return $this->json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'run' => $schema->string()->pattern('^[A-Za-z0-9_.-]+$')->max(64)->required()->description('Run id, e.g. the UTC time YYYY-MM-DD-HHMM; the same for every call of one run.'),
            'apply' => $schema->boolean()->description('true to make the changes; default false (dry run).'),
            'decisions' => $schema->object()->description('Up to 50: {"<photo id>": {"to": 4 (rejected) or 7 (removed by author on Flickr), "step": "gone|not-animal|cat-name|repeat|similar|gore|fence", "reason": "..."}}.'),
            'titles' => $schema->object()->description('Up to 100: {"<photo id>": {"title": "<new publish_title>", "tags": "#лев #білийлев", "reason": "..."}}, only the fields that change; tags are #words separated by single spaces.'),
            'kept' => $schema->array()->items($schema->integer()->min(1))->description('Ids judged keep, so later batches with fresh skip them.'),
        ];
    }
}
