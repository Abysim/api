<?php

namespace App\Http\Controllers;

use App\Bluesky;
use App\Models\BlueskyConnection;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class BlueskyController extends Controller
{

    /**
     * @param Request $request
     *
     * @return mixed
     * @throws Exception
     */
    public function index(Request $request): mixed
    {
        Log::info('Request:' . json_encode($request->all()));

        // Both values are text; a JSON body may carry one made of digits as a number.
        [$handle, $secret] = array_map(
            static fn ($value) => is_int($value) ? (string) $value : $value,
            [$request->handle, $request->secret]
        );

        /** @var BlueskyConnection|null $connection */
        $connection = is_string($handle) && is_string($secret)
            ? BlueskyConnection::query()->where('handle', '=', $handle)->get()->first(
                static fn (BlueskyConnection $c) => (string) $c->secret !== '' && hash_equals((string) $c->secret, $secret)
            )
            : null;

        if ($connection) {
            $bluesky = new Bluesky($connection);
            $response = $bluesky->post(['text' => $request->text], $request->image ? [['url' => $request->image]] : []);

            Log::info('Response:' . json_encode($response));

            return $response;
        }

        return $request->all();
    }
}
