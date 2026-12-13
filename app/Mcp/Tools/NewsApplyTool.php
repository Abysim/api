<?php

namespace App\Mcp\Tools;

use App\Mcp\McpNotifier;
use App\Enums\NewsStatus;
use App\Services\News\NewsFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class NewsApplyTool extends BigCatsTool
{
    protected string $name = 'news_apply';

    protected string $description = 'news-filter steps 4-5: declines pending news through the bot\'s own actions (4 declined, 9 off-topic), so captions update and review messages younger than 48h are deleted, and records the ids judged keep. A dry run unless apply is true. Skips items no longer pending or picked by the user; each change is recorded in the run file first, so news_undo can reverse it. About 2 s per item.';

    public function handle(Request $request, NewsFilterService $service): Response
    {
        $input = $this->input($request);
        $v = Validator::validate($input, [
            'run' => ['required', 'string', 'max:64', 'regex:/^[\w.-]+$/D'],
            'apply' => 'boolean',
            'decisions' => 'array|max:20',
            'decisions.*.to' => 'required|integer|in:' . NewsStatus::REJECTED_MANUALLY->value . ',' . NewsStatus::REJECTED_AS_OFF_TOPIC->value,
            'decisions.*.step' => 'nullable|string|max:32',
            'decisions.*.reason' => 'nullable|string|max:200',
            'kept' => 'array|max:1000',
            'kept.*' => 'integer|min:1',
        ]);
        foreach (array_keys($v['decisions'] ?? []) as $id) {
            if (!preg_match('/^[1-9]\d*$/D', (string) $id)) {
                return Response::error("decisions: \"$id\" is not a news id");
            }
        }
        set_time_limit(300);

        $result = $service->apply($v['run'], array_intersect_key($v, array_flip(['decisions', 'kept'])), (bool) ($v['apply'] ?? false));
        $this->notify($result, $v['run'], McpNotifier::NEWS);

        return $this->json($result);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'run' => $schema->string()->pattern('^[A-Za-z0-9_.-]+$')->max(64)->required()->description('Run id, the same for every call of one run.'),
            'apply' => $schema->boolean()->description('true to make the changes; default false (dry run).'),
            'decisions' => $schema->object()->description('Up to 20 (one call must finish within a minute): {"<news id>": {"to": 4 or 9, "step": "offtopic|duplicate|no-text|ad|attack|zoo|cougar|viral|ai-site|death", "reason": "<80 chars; user-confirmed ones start with user:>"}}.'),
            'kept' => $schema->array()->items($schema->integer()->min(1))->description('Ids judged keep; added to the run file\'s list for news_followup.'),
        ];
    }
}
