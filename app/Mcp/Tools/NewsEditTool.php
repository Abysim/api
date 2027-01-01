<?php

namespace App\Mcp\Tools;

use App\Enums\NewsStatus;
use App\Helpers\FileHelper;
use App\Models\News;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Enum;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[IsDestructive]
class NewsEditTool extends BigCatsTool
{
    protected string $name = 'news_edit';

    protected string $description = "The admin's news edit form: sets the given fields and saves, as the Save button does (the bot's review caption refreshes). Without id, the create form: external_id, publish_title, publish_content, link and source are needed; platform, language, author, status and date default to article, en, the app name, 3 and today. An empty string empties a field, as in the form. Returns the record.";

    /** The fields of the admin's edit form, with its rules. */
    public const FIELDS = [
        'publish_title' => 'nullable|string|max:255',
        'publish_content' => 'nullable|string',
        'date' => 'sometimes|required|date',
        'publish_tags' => 'nullable|string|max:255',
        'media' => ['nullable', 'string', 'max:1024', 'not_regex:/<(secret|token)>/'],
        'source' => 'nullable|string|max:255',
        'link' => 'nullable|string|max:1024',
        'is_auto' => 'boolean',
        'is_translated' => 'boolean',
        'is_deep' => 'boolean',
        'is_deepest' => 'boolean',
        'analysis' => 'nullable|string',
    ];

    private const CREATE = [
        'platform' => 'string|max:255',
        'external_id' => 'string|max:255',
        'language' => 'string|max:2',
        'author' => 'string|max:255',
    ];

    public function handle(Request $request): Response
    {
        // Like the form: text is trimmed and an emptied field is saved as null.
        $input = array_map(fn ($value) => is_string($value) && trim($value) === '' ? null : (is_string($value) ? trim($value) : $value), $request->all());
        $create = !isset($input['id']);
        $rules = ['id' => 'integer|min:1', 'status' => [new Enum(NewsStatus::class)]] + self::FIELDS + self::CREATE;
        if ($create) {
            foreach (['external_id', 'publish_title', 'publish_content', 'link', 'source'] as $field) {
                $rules[$field] = 'required|' . $rules[$field];
            }
        }
        $v = Validator::validate($input, $rules);
        if (isset($v['media']) && !FileHelper::isPublicUrl($v['media'])) {
            return Response::error('media must be an http(s) address on a public host');
        }
        if (!$create) {
            $news = News::find($v['id']);
            if ($news === null) {
                return Response::error("news {$v['id']} not found");
            }
            $v = array_intersect_key($v, self::FIELDS);
        } else {
            $news = new News();
            $v += ['platform' => 'article', 'language' => 'en', 'author' => config('app.name'), 'status' => 3, 'date' => now()->toDateString()];
        }
        if ($v === []) {
            return Response::error('no field to change');
        }

        foreach ($v as $field => $value) {
            $news->{$field} = $value;
        }
        $news->save();
        $news->refresh();
        $this->note(($news->wasRecentlyCreated ? 'created' : 'edited') . " news #{$news->id}: " . implode(', ', array_keys($v)), $news->message_id);

        return $this->json(NewsReadTool::record($news));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->description('News id to edit; leave out to create a news item.'),
            'publish_title' => $schema->string()->max(255),
            'publish_content' => $schema->string(),
            'date' => $schema->string()->description('YYYY-MM-DD'),
            'publish_tags' => $schema->string()->max(255),
            'media' => $schema->string()->max(1024)->description('Image URL.'),
            'source' => $schema->string()->max(255),
            'link' => $schema->string()->max(1024),
            'is_auto' => $schema->boolean(),
            'is_translated' => $schema->boolean(),
            'is_deep' => $schema->boolean(),
            'is_deepest' => $schema->boolean(),
            'analysis' => $schema->string(),
            'platform' => $schema->string()->description('Create only.'),
            'external_id' => $schema->string()->description('Create only.'),
            'language' => $schema->string()->max(2)->description('Create only.'),
            'author' => $schema->string()->description('Create only.'),
            'status' => $schema->integer()->description('Create only.'),
        ];
    }
}
