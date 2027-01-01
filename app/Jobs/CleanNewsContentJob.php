<?php

namespace App\Jobs;

use App\Enums\NewsStatus;
use App\Helpers\AddedText;
use App\Http\Controllers\NewsController;
use App\Models\News;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use OpenAI\Laravel\Facades\OpenAI;

class CleanNewsContentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 120;

    protected int $id;
    protected string $mode;

    /**
     * @param string $mode 'auto' (pipeline cleaning for FreeNews) or 'manual' (Telegram button, any platform)
     */
    public function __construct(int $id, string $mode = 'manual')
    {
        $this->id = $id;
        $this->mode = $mode;
    }

    public function handle(): void
    {
        $model = News::find($this->id);
        if (!$model) {
            return;
        }

        if ($this->mode === 'auto') {
            $this->handleAuto($model);
        } else {
            $this->handleManual($model);
        }
    }

    private function handleAuto($model): void
    {
        if ($model->platform !== 'FreeNews' || $model->is_content_cleaned) {
            if ($model->language !== 'uk') {
                TranslateNewsJob::dispatch($model->id);
            }
            return;
        }

        try {
            $cleaned = $this->cleanViaAI($model->publish_content);

            // Ukrainian news is cleaned after its approval and goes out without another look: only cuts are taken.
            if ($model->language === 'uk' && AddedText::has((string) $model->publish_content, $cleaned)) {
                Log::warning("{$model->id}: AI cleanup added text that the approved one doesn't have, proceeding with original");
            } elseif (!empty($cleaned) && mb_strlen($cleaned) > 100) {
                $model->publish_content = $cleaned;
            } else {
                Log::warning("{$model->id}: AI cleanup returned insufficient content, proceeding with original");
            }

            $model->is_content_cleaned = true;
            $model->save();

            if ($model->language !== 'uk') {
                TranslateNewsJob::dispatch($model->id);
            }
        } catch (\Throwable $e) {
            Log::warning("{$model->id}: AI content cleanup failed: {$e->getMessage()}");
            throw $e;
        }
    }

    private function handleManual($model): void
    {
        if ($model->is_content_cleaned) {
            return;
        }

        $needsRetranslation = $model->is_translated && $model->language !== 'uk';
        $textToClean = $needsRetranslation ? $model->original_content : $model->publish_content;

        try {
            $cleaned = $this->cleanViaAI($textToClean);

            $contentChanged = !empty($cleaned) && mb_strlen($cleaned) > 100;

            if (
                $contentChanged
                && $model->language === 'uk'
                && AddedText::has((string) $textToClean, $cleaned)
                // Approved while the job was waiting: as in handleAuto(), only cuts are taken.
                && News::find($this->id)?->status !== NewsStatus::PENDING_REVIEW
            ) {
                Log::warning("{$model->id}: AI cleanup added text that the approved one doesn't have, proceeding with original");
                $contentChanged = false;
            } elseif ($contentChanged) {
                if ($needsRetranslation) {
                    $model->original_content = $cleaned;
                    $model->publish_title = $model->original_title;
                    $model->publish_content = $cleaned;
                    $model->is_translated = false;
                } else {
                    $model->publish_content = $cleaned;
                }
            } else {
                Log::warning("{$model->id}: AI cleanup returned insufficient content, proceeding with original");
            }

            $model->is_content_cleaned = true;
            $model->save();

            if ($contentChanged && $needsRetranslation) {
                TranslateNewsJob::dispatch($model->id);
            } elseif (!$contentChanged) {
                $model->updateReplyMarkup();
            }
        } catch (\Throwable $e) {
            Log::warning("{$model->id}: AI content cleanup failed: {$e->getMessage()}");
            throw $e;
        }
    }

    private function cleanViaAI(string $text): string
    {
        $response = OpenAI::chat()->create([
            'model' => 'gpt-5.6-terra',
            'reasoning_effort' => 'medium',
            'messages' => [
                ['role' => 'system', 'content' => NewsController::getPrompt('cleaner')],
                ['role' => 'user', 'content' => $text],
            ],
        ]);

        $content = $response->choices[0]->message->content ?? '';
        if (trim($content) === '') {
            throw new \RuntimeException('AI cleanup returned no text');
        }

        return $content;
    }

    public function failed(?\Throwable $exception): void
    {
        $model = News::find($this->id);
        if (!$model || $model->is_content_cleaned) {
            return;
        }

        if ($this->mode === 'auto') {
            Log::warning("{$model->id}: AI cleanup exhausted retries, publishing with original content");
            $model->is_content_cleaned = true;
            $model->save();

            if ($model->language !== 'uk') {
                TranslateNewsJob::dispatch($model->id);
            }
        } else {
            Log::warning("{$model->id}: AI cleanup exhausted retries, marking cleaned with original content");
            $model->is_content_cleaned = true;
            $model->save();

            $model->updateReplyMarkup();
        }
    }
}
