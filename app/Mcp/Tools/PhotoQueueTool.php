<?php

namespace App\Mcp\Tools;

use App\Services\Flickr\PhotoFilterInput;
use App\Services\Flickr\PhotoFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class PhotoQueueTool extends BigCatsTool
{
    protected string $name = 'photo_queue';

    protected string $description = 'The next Flickr photos in review (status 3), grouped by photographer, with pHash matches, image URLs on our server and hints. format "text" (default) is the review sheet; "json" gives every field.';

    public function handle(Request $request, PhotoFilterService $service): Response
    {
        $input = $this->input($request);
        $input['format'] ??= 'text';
        $v = PhotoFilterInput::queue($input);
        $dump = $service->queue($v['limit'], $v['offset'], $v['fresh']);

        return $v['format'] === 'json' ? $this->json($dump) : Response::text($service->sheet($dump, $v['gone']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->min(1)->max(PhotoFilterInput::MAX_QUEUE)->description('Batch size, default 50.'),
            'offset' => $schema->integer()->min(0)->description('Skip this many photos (by id).'),
            'fresh' => $schema->boolean()->description('Skip photos earlier runs kept.'),
            'format' => $schema->string()->enum(['text', 'json']),
            'gone' => $schema->string()->description('Results of photo_gone as "id:code,id:code", to mark those photos in the sheet.'),
        ];
    }
}
