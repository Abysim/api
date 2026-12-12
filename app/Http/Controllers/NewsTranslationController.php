<?php

namespace App\Http\Controllers;

use App\Services\News\NewsTranslationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read/write endpoints for the translation-QA workflow.
 *
 * These let the workflow's haiku agents fetch an article and post the corrected
 * translation over plain HTTPS instead of the orchestrator shelling into bigcats.
 * ALL verification (optimistic lock, byte-cap, payload shape) lives in
 * NewsTranslationService, shared with the MCP news tools, so the AI never spends
 * tokens validating — it only relays the verdict.
 */
class NewsTranslationController extends Controller
{
    public function __construct(private readonly NewsTranslationService $service)
    {
    }

    /** An article's translatable fields, with `lock` (md5 of publish_content) for update(). */
    public function show(int $id): JsonResponse
    {
        $data = $this->service->show($id);

        return $data === null
            ? response()->json(['error' => 'not found'], 404)
            : response()->json($data, 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** Writes the QA-corrected translation back; NewsTranslationService does every check. */
    public function update(int $id, Request $request): JsonResponse
    {
        [$status, $body] = $this->service->update($id, $request->all(), [
            'ip' => $request->ip(),
            'ua' => $request->userAgent(),
        ]);

        return $status === 200
            ? response()->json($body, 200, [], JSON_UNESCAPED_UNICODE)
            : response()->json($body, $status);
    }
}
