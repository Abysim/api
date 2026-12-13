<?php

namespace App\Mcp\Tools;

use App\Services\Flickr\PhotoFilterInput;
use App\Services\Flickr\PhotoFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class PhotoGoneTool extends BigCatsTool
{
    protected string $name = 'photo_gone';

    protected string $description = 'Asks Flickr whether photos in review or approved still exist. "gone" rows: code 1 deleted, 2 made private. "unknown" rows are failed API calls, not gone photos. About 0.4 s per photo, at most 50 per call.';

    public function handle(Request $request, PhotoFilterService $service): Response
    {
        $input = $this->input($request);
        Validator::validate($input, ['ids' => 'array|max:' . PhotoFilterInput::MAX_GONE, 'ids.*' => 'integer|min:1']);
        if (empty($input['ids'])) {
            unset($input['ids']);
        } else {
            $input['ids'] = implode(',', $input['ids']);
        }
        $v = PhotoFilterInput::gone($input);
        set_time_limit(120);

        return $this->json($service->gone($v['limit'], $v['offset'], $v['ids']));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ids' => $schema->array()->items($schema->integer()->min(1))->max(PhotoFilterInput::MAX_GONE)->description('Check only these photos (a batch and its matches).'),
            'limit' => $schema->integer()->min(1)->max(PhotoFilterInput::MAX_GONE)->description('Without ids: how many photos to check from offset.'),
            'offset' => $schema->integer()->min(0),
        ];
    }
}
