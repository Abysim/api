<?php

namespace App\Mcp\Tools;

use App\Bluesky;
use App\Models\BlueskyConnection;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class BlueskyPostTool extends BigCatsTool
{
    protected string $name = 'bluesky_post';

    protected string $description = 'The /bluesky endpoint: posts `text`, with an optional `image` URL, to the connected Bluesky account `handle`. Posts right away.';

    public function handle(Request $request): Response
    {
        $v = Validator::validate($this->input($request), ['handle' => 'required|string|max:255', 'text' => 'required|string', 'image' => 'string|max:1024']);
        $connection = BlueskyConnection::query()->where('handle', $v['handle'])->first();
        if ($connection === null) {
            return Response::error("no Bluesky connection {$v['handle']}");
        }

        $response = (new Bluesky($connection))->post(['text' => $v['text']], isset($v['image']) ? [['url' => $v['image']]] : []);
        Log::info('Response:' . json_encode($response));
        $this->note("posted to Bluesky {$v['handle']}");

        return $this->json($response);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'handle' => $schema->string()->required(),
            'text' => $schema->string()->required(),
            'image' => $schema->string()->max(1024)->description('Image URL.'),
        ];
    }
}
