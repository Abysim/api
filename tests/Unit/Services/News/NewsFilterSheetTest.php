<?php

namespace Tests\Unit\Services\News;

use App\Http\Controllers\NewsController;
use App\Services\News\NewsFilterService;
use Mockery;
use Tests\TestCase;

class NewsFilterSheetTest extends TestCase
{
    private array $dump;
    private NewsFilterService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dump = json_decode(file_get_contents(base_path('tests/fixtures/news-filter-dump.json')), true);
        $this->service = new NewsFilterService(Mockery::mock(NewsController::class));
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_matches_the_skills_sheet_mjs_line_for_line(): void
    {
        exec('command -v node', $out, $code);
        if ($code !== 0) {
            $this->markTestSkipped('node is not installed');
        }
        // shell_exec, not exec(): exec() strips trailing spaces from each line.
        $js = explode("\n", rtrim((string) shell_exec('node ' . escapeshellarg(base_path('.claude/skills/news-filter/sheet.mjs'))
            . ' ' . escapeshellarg(base_path('tests/fixtures/news-filter-dump.json'))), "\n"));

        $php = explode("\n", rtrim($this->service->sheet($this->dump, 100, 0), "\n"));

        // Only the header differs: the PHP one also gives the page.
        $this->assertStringStartsWith($js[0] . ' | shown: 10 from offset 0 | next offset: none', $php[0]);
        $this->assertSame(array_slice($js, 1), array_slice($php, 1));
    }

    public function test_pages_items_and_keeps_only_their_pairs(): void
    {
        $sheet = $this->service->sheet($this->dump, 2, 0);

        $this->assertStringContainsString('shown: 2 from offset 0 | next offset: 2', $sheet);
        $this->assertStringContainsString("\n#101 |", $sheet);
        $this->assertStringContainsString("\n#102 |", $sheet);
        $this->assertStringNotContainsString("\n#103 |", $sheet);
        foreach (preg_grep('/^  #\d+ .*~ #\d+/', explode("\n", $sheet)) as $pair) {
            $this->assertMatchesRegularExpression('/#10[12]\b/', $pair);
        }
        $this->assertStringContainsString('next offset: none', $this->service->sheet($this->dump, 5, 5));
    }
}
