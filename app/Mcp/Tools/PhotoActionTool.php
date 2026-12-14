<?php

namespace App\Mcp\Tools;

use App\Enums\FlickrPhotoStatus;
use App\Http\Controllers\FlickrPhotoController;
use App\Models\FlickrPhoto;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Longman\TelegramBot\Entities\Message;

#[IsDestructive]
class PhotoActionTool extends BigCatsTool
{
    protected string $name = 'photo_action';

    protected string $description = "Does to a Flickr photo what the Telegram bot's buttons and the admin page do, right away: approve and decline (photos in review), review (✅Review / Send to Review, for approved and declined photos: back to review, reprocessed), cancel (Cancel Approval, approved photos), delete (the ❌Delete on duplicate and classifier notices: deletes the photo's file), original (returns the original title, tags and description), translate_title, reset_title, add_tag_to_title, clear_title, title / tags (set publish_title or publish_tags to `value`), find_replace (replace `search` with `value` in publish_title). Returns the photo's state afterwards.";

    public const BUTTONS = ['approve', 'decline', 'review', 'cancel'];

    private const ACTIONS = [...self::BUTTONS, 'delete', 'original', 'translate_title', 'reset_title', 'add_tag_to_title', 'clear_title', 'title', 'tags', 'find_replace'];

    public function handle(Request $request, FlickrPhotoController $controller): Response
    {
        $v = Validator::validate($this->input($request), [
            'id' => 'required|integer|min:1',
            'action' => ['required', Rule::in(self::ACTIONS)],
            'value' => 'required_if:action,title,tags|string|max:255',
            'search' => 'required_if:action,find_replace|string|max:100',
        ]);
        $photo = FlickrPhoto::find($v['id']);
        if ($photo === null) {
            return Response::error("photo {$v['id']} not found");
        }

        $action = $v['action'];
        $status = $photo->status;
        $allowed = match ($action) {
            'approve', 'decline' => $status === FlickrPhotoStatus::PENDING_REVIEW,
            'cancel' => $status === FlickrPhotoStatus::APPROVED,
            'review' => $status === FlickrPhotoStatus::APPROVED || in_array($status->value, FlickrPhotoStatus::reviewableRejectedValues(), true),
            default => true,
        };
        if (!$allowed) {
            return Response::error("photo {$photo->id} (status {$status->value}): no $action button in this state");
        }

        $post = $photo->message_id;
        $extra = [];
        switch ($action) {
            case 'delete':
                $photo->deleteFile();
                break;
            case 'original':
                $extra = ['original' => ['title' => $photo->title, 'tags' => $photo->tags, 'description' => $photo->description]];
                break;
            case 'translate_title':
                $controller->translateText($photo, $photo->publish_title ?: $photo->title);
                break;
            case 'reset_title':
                $photo->publish_title = $photo->title;
                $photo->save();
                break;
            case 'add_tag_to_title':
                if (!$photo->addTagToTitle()) {
                    return Response::error('No tags available');
                }
                break;
            case 'clear_title':
                if (!blank($photo->publish_title)) {
                    $photo->publish_title = null;
                    $photo->save();
                }
                break;
            case 'title':
            case 'tags':
                $photo->{"publish_$action"} = $v['value'];
                $photo->save();
                break;
            case 'find_replace':
                if (blank($photo->publish_title) || !str_contains($photo->publish_title, $v['search'])) {
                    return Response::error('No matches found');
                }
                $title = str_replace($v['search'], $v['value'] ?? '', $photo->publish_title);
                if (mb_strlen($title) > 255) {
                    return Response::error('skipped: the title would exceed 255 characters');
                }
                $photo->publish_title = $title;
                $photo->save();
                break;
            default:
                $controller->{$action}($photo, new Message([
                    'message_id' => $photo->message_id,
                    'chat' => ['id' => explode(',', (string) config('telegram.admins'))[0], 'type' => 'private'],
                    'date' => time(),
                ]));
        }

        $photo->refresh();
        if ($action !== 'original') {
            $this->note("photo #{$photo->id} $action", $photo->message_id ?: $post);
        }

        return $this->json([
            'id' => $photo->id,
            'action' => $action,
            'status' => $photo->status->value,
            'publish_title' => $photo->publish_title,
            'publish_tags' => $photo->publish_tags,
            ...$extra,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('Photo id.'),
            'action' => $schema->string()->enum(self::ACTIONS)->required(),
            'value' => $schema->string()->max(255)->description('title / tags: the new value (clear_title empties the title); find_replace: the replacement.'),
            'search' => $schema->string()->max(100)->description('find_replace: literal text to find.'),
        ];
    }
}
