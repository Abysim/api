<?php

use App\Http\Controllers\BlueskyController;
use App\Http\Controllers\FlickrPhotoController;
use App\Http\Controllers\NewsController;
use App\Http\Controllers\NewsTranslationController;
use App\Http\Controllers\PhotoFilterController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

Route::any('/bluesky', [BlueskyController::class, 'index']);

// Start the hourly processing by hand, publishing included. The scheduler runs it as an artisan command, not here.
Route::middleware('api.token:mcp')->group(function () {
    Route::get('flickr-photo', [FlickrPhotoController::class, 'process']);
    Route::get('news', [NewsController::class, 'process']);
});

// translation-QA workflow I/O (haiku agents call these; all verification is PHP-side).
// Bearer-token guarded (TQA_API_TOKEN). {id} is numeric-only.
Route::middleware('api.token')->group(function () {
    Route::get('news/{id}/translation', [NewsTranslationController::class, 'show'])->whereNumber('id');
    Route::post('news/{id}/translation', [NewsTranslationController::class, 'update'])->whereNumber('id');
});

// photo-filter skill I/O (.claude/skills/photo-filter); dry run unless the body says "apply": true.
Route::middleware('api.token:photo_filter')->prefix('flickr-photo/filter')->group(function () {
    Route::get('queue', [PhotoFilterController::class, 'queue']);
    Route::get('gone', [PhotoFilterController::class, 'gone']);
    Route::post('apply', [PhotoFilterController::class, 'apply']);
    Route::post('undo', [PhotoFilterController::class, 'undo']);
    Route::get('followup', [PhotoFilterController::class, 'followup']);
});
