<?php

namespace App\Mcp\Tools;

use App\Services\Flickr\PhotoFilterInput;
use App\Services\Flickr\PhotoFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class PhotoFollowupTool extends Tool
{
    protected string $name = 'photo_followup';

    protected string $description = 'How a photo-filter run ended (default: the latest one): kept photos the user later rejected or approved, declines the user reversed, titles changed again. These show where the criteria and the user disagree.';

    public function handle(Request $request, PhotoFilterService $service): Response
    {
        $run = PhotoFilterInput::followup($request->all());
        $result = $service->followup($run);

        return $result === null ? Response::error($run !== null ? "no run file $run" : 'no run file yet') : Response::json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'run' => $schema->string()->pattern('^[A-Za-z0-9_.-]+$')->max(64),
        ];
    }
}
