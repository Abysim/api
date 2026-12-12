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

        $php = explode("\n", rtrim($this->service->sheet($this->dump, 100), "\n"));

        // Only the header differs: the PHP one also gives the page.
        $this->assertStringStartsWith($js[0] . ' | shown: 14 after id 0 | next after_id: none', $php[0]);
        $this->assertSame(array_slice($js, 1), array_slice($php, 1));
    }

    public function test_pages_by_id_and_keeps_only_the_pages_pairs(): void
    {
        $sheet = $this->service->sheet($this->dump, 2);

        $this->assertStringContainsString('shown: 2 after id 0 | next after_id: 102', $sheet);
        $this->assertStringContainsString("\n#101 |", $sheet);
        $this->assertStringContainsString("\n#102 |", $sheet);
        $this->assertStringNotContainsString("\n#103 |", $sheet);
        foreach (preg_grep('/^  #\d+ .*~ #\d+/', explode("\n", $sheet)) as $pair) {
            $this->assertMatchesRegularExpression('/#10[12]\b/', $pair);
        }
        $this->assertStringContainsString("shown: 3 after id 111 | next after_id: none", $this->service->sheet($this->dump, 5, 111));
        $this->assertStringContainsString("\n#112 |", $this->service->sheet($this->dump, 1, 111));
    }
}
