<?php

namespace App\Http\Controllers;

use App\Bluesky;
use App\Models\BlueskyConnection;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class BlueskyController extends Controller
{
    /** The largest request taken, in bytes: a post is text and an image address, so this is far above a real one. */
    private const MAX_BYTES = 256 * 1024;

    /**
     * Anyone can send a request here, so nothing of it is logged before the handle and the secret match: a log line
     * per request would let a stranger fill the disk, and it would hold the senders' secrets.
     *
     * @param Request $request
     *
     * @return mixed
     * @throws Exception
     */
    public function index(Request $request): mixed
    {
        // A multipart body isn't in getContent(), a chunked one has no length header.
        if (max((int) $request->header('Content-Length'), strlen($request->getContent())) > self::MAX_BYTES) {
            return response()->json(['message' => 'The request is too large.'], 413);
        }

        // Both values are text; a JSON body may carry one made of digits as a number.
        [$handle, $secret] = array_map(
            static fn ($value) => is_int($value) ? (string) $value : $value,
            [$request->handle, $request->secret]
        );

        // A failed query's error is logged with its values, so only a value that can be a handle gets into one.
        $isHandle = is_string($handle) && strlen($handle) <= 255 && mb_check_encoding($handle, 'UTF-8');

        /** @var BlueskyConnection|null $connection */
        $connection = $isHandle && is_string($secret)
            ? BlueskyConnection::query()->where('handle', '=', $handle)->get()->first(
                static fn (BlueskyConnection $c) => (string) $c->secret !== '' && hash_equals((string) $c->secret, $secret)
            )
            : null;

        if ($connection) {
            Log::info('Bluesky request: ' . json_encode([
                'handle' => $connection->handle,
                'text_length' => is_string($request->text) ? mb_strlen($request->text) : null,
                'image' => !empty($request->image),
            ]));

            $bluesky = new Bluesky($connection);
            $response = $bluesky->post(['text' => $request->text], $request->image ? [['url' => $request->image]] : []);

            Log::info('Response:' . json_encode($response));

            return $response;
        }

        // A value that can't be written as JSON (1e999 is read as infinity) must not end in a logged error either.
        return response()->json($request->all(), 200, [], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
