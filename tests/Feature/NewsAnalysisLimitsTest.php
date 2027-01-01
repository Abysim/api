<?php

namespace Tests\Feature;

use App\AI;
use App\Http\Controllers\NewsController;
use App\Jobs\AnalyzeNewsJob;
use App\Jobs\ApplyNewsAnalysisJob;
use App\Models\News;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Longman\TelegramBot\Entities\Message;
use Longman\TelegramBot\Request;
use Longman\TelegramBot\Telegram;
use OpenAI;
use OpenAI\Laravel\Facades\OpenAI as OpenAIFacade;
use OpenAI\Responses\Chat\CreateResponse;
use Psr\Http\Message\RequestInterface;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Every paid loop over one article ends, with a note to the user: the deep analysis batches, the analysis cycle, the
 * text that a classification reads. Also the bot's text preview, which needs the same setting.
 *
 * Strategy: an in-memory SQLite table, faked Anthropic and OpenRouter, the real bot library with a recording client.
 */
class NewsAnalysisLimitsTest extends TestCase
{
    /** Calls to Telegram: [method, parameters]. */
    private array $calls = [];

    /** What OpenRouter answers with. */
    private ?string $openRouterText = '';
    private int $openRouterCalls = 0;

    /** Telegram can't be reached. */
    private bool $telegramDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'telegram.admins' => '42',
            'services.anthropic' => ['api_key' => 'k', 'api_endpoint' => 'anthropic.example/v1', 'api_timeout' => 30],
        ]);
        DB::purge('sqlite');
        Schema::create('news', function (Blueprint $t) {
            $t->id();
            $t->integer('status')->default(3);
            $t->timestamps();
            $t->date('date')->nullable();
            foreach (['platform', 'language', 'title', 'content', 'publish_title', 'publish_content', 'publish_tags', 'media', 'filename',
                'link', 'analysis', 'previous_analysis', 'content_hashes', 'published_url', 'classification'] as $c) {
                $t->text($c)->nullable();
            }
            foreach (['is_auto', 'is_deep', 'is_deepest'] as $c) {
                $t->boolean($c)->default(false);
            }
            $t->integer('analysis_count')->default(0);
            $t->integer('max_tokens')->default(0);
            $t->integer('message_id')->nullable();
        });
        DB::table('news')->insert([
            'id' => 1, 'status' => 3, 'date' => '2026-12-30', 'platform' => 'FreeNews', 'language' => 'en', 'message_id' => 50, 'is_auto' => 1,
            'is_deep' => 1, 'title' => 'Lions', 'content' => 'Text.', 'publish_title' => 'Леви', 'publish_content' => 'Текст.', 'publish_tags' => '#лев',
        ]);

        new Telegram('123456:ABC', 'TestBot');
        Request::setClient(new Client([
            'base_uri' => 'https://api.telegram.org',
            'handler' => function (RequestInterface $request) {
                parse_str((string) $request->getBody(), $parameters);
                if ($this->telegramDown) {
                    return Create::rejectionFor(new ConnectException('Connection refused', $request));
                }
                $this->calls[] = [basename($request->getUri()->getPath()), $parameters];

                return Create::promiseFor(new Response(200, [], json_encode(['ok' => true, 'result' => true])));
            },
        ]));
        $openRouter = OpenAI::factory()->withApiKey('k')->withBaseUri('openrouter.example')->withHttpClient(new Client([
            'handler' => function () {
                $this->openRouterCalls++;

                return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'id' => 'x', 'object' => 'chat.completion', 'created' => 1, 'model' => 'm',
                    'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $this->openRouterText], 'finish_reason' => 'stop']],
                    'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
                ])));
            },
        ]))->make();
        (new ReflectionProperty(AI::class, 'clients'))->setValue(null, ['openrouter' => $openRouter]);

        Cache::flush();
        Sleep::fake();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(AI::class, 'clients'))->setValue(null, []);
        Request::setClient(new Client(['base_uri' => 'https://api.telegram.org']));
        Sleep::fake(false);
        parent::tearDown();
    }

    private function item(): object
    {
        return DB::table('news')->find(1);
    }

    /** @return string[] */
    private function notes(): array
    {
        return array_map(fn ($c) => $c[1]['text'], array_values(array_filter($this->calls, fn ($c) => $c[0] === 'sendMessage')));
    }

    /** @param array|null $message the finished batch's message, null for a batch that never finishes */
    private function fakeBatches(?array $message): void
    {
        Http::preventStrayRequests();
        Http::fake(function (\Illuminate\Http\Client\Request $request) use ($message) {
            return match (true) {
                $request->method() === 'POST' => Http::response(['id' => 'batch1', 'processing_status' => 'in_progress']),
                str_ends_with($request->url(), '/results') => Http::response(['result' => ['type' => 'succeeded', 'message' => $message]]),
                default => Http::response($message === null
                    ? ['id' => 'batch1', 'processing_status' => 'in_progress']
                    : ['id' => 'batch1', 'processing_status' => 'ended', 'results_url' => 'https://anthropic.example/v1/results']),
            };
        });
    }

    private function startedBatches(): int
    {
        return Http::recorded(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/batches'))->count();
    }

    public function test_a_refused_analysis_is_tried_four_times_and_ends_with_a_note(): void
    {
        $this->fakeBatches(['type' => 'message', 'content' => [], 'stop_reason' => 'refusal']);

        (new AnalyzeNewsJob(1))->handle();

        $this->assertSame([2, 2], [$this->startedBatches(), $this->openRouterCalls]);
        $this->assertSame(['Analysis failed'], $this->notes());
        $this->assertSame([3, null], [(int) $this->item()->status, $this->item()->analysis]);
        Queue::assertNothingPushed();
    }

    public function test_a_refused_analysis_may_still_come_from_openrouter(): void
    {
        $this->fakeBatches(['type' => 'message', 'content' => [['type' => 'thinking', 'thinking' => '']], 'stop_reason' => 'max_tokens']);
        $this->openRouterText = 'Так. «а» → «б»';

        (new AnalyzeNewsJob(1))->handle();

        $this->assertSame([2, 1], [$this->startedBatches(), $this->openRouterCalls]);
        $this->assertSame([], $this->notes());
        $this->assertSame([3, 'Так. «а» → «б»', 1], [(int) $this->item()->status, $this->item()->analysis, (int) $this->item()->analysis_count]);
        Queue::assertPushed(ApplyNewsAnalysisJob::class, 1);
    }

    public function test_batches_that_run_out_of_time_are_started_three_times_and_end_with_a_note(): void
    {
        $this->fakeBatches(null);

        for ($run = 1; $run <= AnalyzeNewsJob::MAX_TIMEOUTS; $run++) {
            (new AnalyzeNewsJob(1))->handle();
            $this->assertSame(3, (int) $this->item()->status);
            Queue::assertPushed(AnalyzeNewsJob::class, min($run, AnalyzeNewsJob::MAX_TIMEOUTS - 1));
        }

        $this->assertSame(3, $this->startedBatches());
        $this->assertSame(['Analysis stopped: 3 batches in a row ran out of time'], $this->notes());
    }

    public function test_an_item_declined_during_the_analysis_stays_declined(): void
    {
        $this->fakeBatches(null);
        Sleep::whenFakingSleep(fn () => DB::table('news')->where('id', 1)->update(['status' => 4]));

        (new AnalyzeNewsJob(1))->handle();

        $this->assertSame(4, (int) $this->item()->status);
        Queue::assertNothingPushed();
        $this->assertSame([], $this->notes());
    }

    public function test_no_more_tries_are_paid_for_once_the_item_is_declined(): void
    {
        $this->fakeBatches(['type' => 'message', 'content' => [], 'stop_reason' => 'refusal']);
        Sleep::whenFakingSleep(fn () => DB::table('news')->where('id', 1)->update(['status' => 4]));

        (new AnalyzeNewsJob(1))->handle();

        $this->assertSame([1, 0], [$this->startedBatches(), $this->openRouterCalls]);
        $this->assertSame([4, []], [(int) $this->item()->status, $this->notes()]);
    }

    public function test_an_unreachable_telegram_does_not_start_the_analysis_anew(): void
    {
        DB::table('news')->where('id', 1)->update(['status' => 10]);
        $this->fakeBatches(['type' => 'message', 'content' => [], 'stop_reason' => 'refusal']);
        $this->telegramDown = true;

        (new AnalyzeNewsJob(1))->handle();
        $this->assertSame([2, 2, 3], [$this->startedBatches(), $this->openRouterCalls, (int) $this->item()->status]);

        DB::table('news')->where('id', 1)->update(['status' => 10]);
        Cache::put(AnalyzeNewsJob::TIMEOUTS_KEY_PREFIX . 1, AnalyzeNewsJob::MAX_TIMEOUTS - 1);
        $this->fakeBatches(null);
        (new AnalyzeNewsJob(1))->handle();

        $this->assertSame(3, (int) $this->item()->status);
        Queue::assertNothingPushed();
    }

    public function test_an_answer_that_is_only_thinking_is_a_failed_try(): void
    {
        $this->fakeBatches(['type' => 'message', 'content' => [], 'stop_reason' => 'refusal']);
        $this->openRouterText = "міркування </think>\n";

        (new AnalyzeNewsJob(1))->handle();

        $this->assertSame(2, $this->openRouterCalls);
        $this->assertSame([null, 0, ['Analysis failed']], [$this->item()->analysis, (int) $this->item()->analysis_count, $this->notes()]);
    }

    public function test_a_job_that_is_killed_every_time_is_taken_up_again_a_few_times(): void
    {
        $this->fakeBatches(null);
        foreach ([[new AnalyzeNewsJob(1), AnalyzeNewsJob::RESUMES_KEY_PREFIX, null], [new ApplyNewsAnalysisJob(1), ApplyNewsAnalysisJob::RESUMES_KEY_PREFIX, 'Так. «а» → «б»']] as [$job, $key, $analysis]) {
            $this->calls = [];
            DB::table('news')->where('id', 1)->update(['status' => 10, 'analysis' => $analysis]);
            Cache::put($key . 1, $job::MAX_RESUMES);

            $job->handle();

            $this->assertSame([0, 3, $analysis], [$this->startedBatches(), (int) $this->item()->status, $this->item()->analysis]);
            $this->assertCount(1, $this->notes());
            $this->assertStringContainsString('the job was killed 6 times in a row', $this->notes()[0]);
            $this->assertNull(Cache::get($key . 1));
        }
        Queue::assertNothingPushed();
    }

    public function test_corrections_of_a_declined_item_are_not_applied(): void
    {
        OpenAIFacade::fake([]);
        foreach ([4, 9] as $status) {
            DB::table('news')->where('id', 1)->update(['status' => $status, 'analysis' => 'Так. «Текст» → «Слова»']);

            (new ApplyNewsAnalysisJob(1))->handle();

            $this->assertSame([$status, 'Текст.'], [(int) $this->item()->status, $this->item()->publish_content]);
        }
        Queue::assertNothingPushed();
        $this->assertSame([], $this->calls);
    }

    public function test_corrections_that_cannot_be_applied_end_with_a_note(): void
    {
        DB::table('news')->where('id', 1)->update(['analysis' => 'Так. «Текст» → «Слова»']);
        OpenAIFacade::fake([new \TypeError('usage is null'), new \Exception('503')]);

        (new ApplyNewsAnalysisJob(1))->handle();

        $this->assertSame(2, $this->openRouterCalls);
        $this->assertSame([3, 'Так. «Текст» → «Слова»'], [(int) $this->item()->status, $this->item()->analysis]);
        $this->assertSame(['Applying the analysis failed'], $this->notes());
        Queue::assertNothingPushed();
    }

    public function test_an_item_declined_while_its_corrections_fail_stays_declined(): void
    {
        DB::table('news')->where('id', 1)->update(['analysis' => 'Так. «Текст» → «Слова»']);
        OpenAIFacade::fake([new \Exception('503'), new \Exception('503')]);
        News::updated(fn () => DB::table('news')->where('id', 1)->update(['status' => 4]));

        (new ApplyNewsAnalysisJob(1))->handle();

        $this->assertSame([4, []], [(int) $this->item()->status, $this->notes()]);
    }

    public function test_the_escalation_goes_on_when_telegram_cannot_be_reached(): void
    {
        $hashes = json_encode(['cycles' => [['hashes' => ['a'], 'pairs' => [['old' => 'б', 'new' => 'а']]]], 'flipflop_ni_count' => 0]);
        DB::table('news')->where('id', 1)->update(['status' => 10, 'is_deep' => 0, 'analysis' => 'Так. «а» → «б»', 'content_hashes' => $hashes, 'analysis_count' => 16, 'message_id' => null]);
        $this->telegramDown = true;

        (new ApplyNewsAnalysisJob(1))->handle();

        $this->assertSame([3, 1, 0], [(int) $this->item()->status, (int) $this->item()->is_deep, (int) $this->item()->analysis_count]);
        Queue::assertPushed(AnalyzeNewsJob::class, 1);
    }

    public function test_corrections_that_only_undo_each_other_count_towards_the_cycle_limit(): void
    {
        $hashes = json_encode(['cycles' => [['hashes' => ['a'], 'pairs' => [['old' => 'б', 'new' => 'а']]]], 'flipflop_ni_count' => 0]);
        DB::table('news')->where('id', 1)->update(['analysis' => 'Так. «а» → «б»', 'content_hashes' => $hashes, 'analysis_count' => 15]);

        (new ApplyNewsAnalysisJob(1))->handle();
        Queue::assertPushed(AnalyzeNewsJob::class, 1);
        $this->assertSame([], $this->notes());

        DB::table('news')->where('id', 1)->update(['analysis' => 'Так. «а» → «б»', 'content_hashes' => $hashes, 'analysis_count' => 16]);
        (new ApplyNewsAnalysisJob(1))->handle();

        Queue::assertPushed(AnalyzeNewsJob::class, 1);
        $this->assertSame(['Deepest analysis limit reached without success'], $this->notes());
        $this->assertSame([0, 1], [(int) $this->item()->is_auto, (int) $this->item()->is_deepest]);
    }

    public function test_a_classification_reads_the_first_part_of_a_long_text(): void
    {
        DB::table('news')->where('id', 1)->update(['content' => str_repeat('лев ', 15000)]);
        OpenAIFacade::fake([CreateResponse::fake(['choices' => [['message' => ['content' => '{"lion": 1}']]]])]);

        (new \ReflectionMethod(NewsController::class, 'classifyNews'))
            ->invoke($this->app->make(NewsController::class), $news = News::find(1), 'species', true);

        $this->assertSame(['lion' => 1], (array) $news->classification['species']);
        OpenAIFacade::assertSent(OpenAI\Resources\Chat::class, fn ($method, $params) => mb_strlen($params['messages'][1]['content']) === 20000 + mb_strlen("Lions\n\n"));
    }

    public function test_the_text_preview_is_one_code_block_whatever_the_text_has(): void
    {
        $text = "Рись 🐆 ```\n[тут](https://evil.example) *b*";
        DB::table('news')->where('id', 1)->update(['publish_content' => "$text\n\nДругий абзац."]);
        $message = new Message(['message_id' => 50, 'date' => 1, 'chat' => ['id' => 42, 'type' => 'private']]);

        $this->app->make(NewsController::class)->content(News::find(1), $message);

        $this->assertCount(1, $this->calls);
        $sent = $this->calls[0][1];
        $this->assertSame("$text\n\nДругий абзац.", $sent['text']);
        $this->assertArrayNotHasKey('parse_mode', $sent);
        // 🐆 is two UTF-16 units.
        $this->assertSame([['type' => 'pre', 'offset' => 0, 'length' => mb_strlen($sent['text']) + 1]], json_decode($sent['entities'], true));
        $this->assertStringContainsString('news_content 1 0 ', $sent['reply_markup']);
    }

    public function test_a_long_text_preview_is_sent_in_blocks(): void
    {
        DB::table('news')->where('id', 1)->update(['publish_content' => str_repeat('а', 3000) . "\n\n" . str_repeat('б', 3000) . "\n\n" . str_repeat('в', 9000)]);
        $message = new Message(['message_id' => 50, 'date' => 1, 'chat' => ['id' => 42, 'type' => 'private']]);

        $this->app->make(NewsController::class)->content(News::find(1), $message);

        $this->assertSame([3000, 3000, 4096, 4096, 808], array_map(fn ($c) => mb_strlen($c[1]['text']), $this->calls));
        foreach ($this->calls as [, $sent]) {
            $this->assertSame(mb_strlen($sent['text']), json_decode($sent['entities'], true)[0]['length']);
        }
    }
}
