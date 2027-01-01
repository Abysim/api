<?php

namespace Tests\Unit\Prompts;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** The translation-qa skill's scripts, run by node (the skill's machine has it, the server doesn't). */
class TranslationScriptsTest extends TestCase
{
    private const SKILL = __DIR__ . '/../../../.claude/skills/translation-qa';

    private string $dir;

    protected function setUp(): void
    {
        if ((new ExecutableFinder())->find('node') === null) {
            $this->markTestSkipped('no node');
        }
        $this->dir = sys_get_temp_dir() . '/tqa-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            array_map('unlink', glob("$this->dir/*"));
            rmdir($this->dir);
        }
    }

    private function node(string $script, array $args): Process
    {
        // Port 9 answers nothing: curl fails.
        $process = new Process(
            ['node', self::SKILL . "/$script", ...$args],
            $this->dir,
            ['TQA_API_TOKEN' => 'tqa-token-0123456789', 'TQA_BASE_URL' => 'http://127.0.0.1:9', 'NO_PROXY' => '127.0.0.1', 'no_proxy' => '127.0.0.1']
        );
        $process->run();

        return $process;
    }

    #[TestWith(['fetch-api.mjs'])]
    #[TestWith(['post-api.mjs'])]
    public function test_a_failed_curl_does_not_print_the_token(string $script): void
    {
        file_put_contents("$this->dir/result.json", json_encode(['title' => 'Т', 'content' => 'Текст', 'outcome' => 'converged-clean', 'cycles' => 1]));
        file_put_contents("$this->dir/source.json", json_encode(['publish_content' => 'Текст', 'lock' => str_repeat('a', 32)]));

        $process = $this->node($script, ['--id', '1', '--out', "$this->dir/out.json", '--result', "$this->dir/result.json", '--source', "$this->dir/source.json", '--apply']);

        $output = $process->getOutput() . $process->getErrorOutput();
        $this->assertSame(1, $process->getExitCode(), $output);
        $this->assertStringContainsString('curl failed: curl: (', $output);
        $this->assertStringNotContainsString('tqa-token', $output);
    }

    public function test_dollar_signs_in_an_article_are_baked_as_they_are(): void
    {
        $text = 'Ціна $& і $1, $` та $$ за рись';
        file_put_contents("$this->dir/source.json", json_encode(['publish_title' => 'Т', 'publish_content' => $text, 'lock' => str_repeat('a', 32)]));

        $process = $this->node('bake-workflow.mjs', ['--source', "$this->dir/source.json", '--out', "$this->dir/baked.js"]);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString(json_encode($text, JSON_UNESCAPED_UNICODE), file_get_contents("$this->dir/baked.js"));
    }
}
