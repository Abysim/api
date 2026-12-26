<?php

namespace Tests\Unit\Prompts;

use PHPUnit\Framework\TestCase;

/**
 * The translation prompts are read by the server jobs and copied into the translation-qa skill's agents
 * (.claude/skills/translation-qa/generate-agents.mjs). These checks keep the copies and the parts the code
 * slices by position from drifting apart. No Laravel boot: the files are read directly.
 */
class TranslationPromptsTest extends TestCase
{
    private const SCIENCE_FROM = ['Публіцистичн', 'журналістик', 'журналістськ', 'публіцистичн', 'журналістом'];
    private const SCIENCE_TO = ['Науков', 'наук', 'науков', 'науков', 'вченим'];

    private const SHARED_BLOCKS = [
        'Єдиний глосарій (ті самі відповідники в усіх статтях):',
        'Слова-маркери машинного перекладу.',
        'Єдина типографіка (однакова в усіх статтях):',
        'Пряма мова (сказане людьми й подане в лапках):',
        'Вилучення повторів, приміток і пафосу (це адаптація, а не пропуск і не зміна фактів):',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function raw(string $name): string
    {
        return file_get_contents(self::root() . '/resources/prompts/' . $name . '.md');
    }

    /** NewsController::getPrompt(): every line trimmed, the whole trimmed, then the science replacements. */
    private static function prompt(string $name, bool $isScience = false): string
    {
        $text = trim(implode("\n", array_map('trim', explode("\n", self::raw($name)))));

        return $isScience ? str_replace(self::SCIENCE_FROM, self::SCIENCE_TO, $text) : $text;
    }

    private static function agentBody(string $agent): string
    {
        $file = file_get_contents(self::root() . '/.claude/agents/' . $agent . '.md');
        self::assertSame(1, preg_match('/\A---\n.*?\n---\n\n(.*)\n\z/s', $file, $m), $agent . ': frontmatter');

        return $m[1];
    }

    /** ApplyNewsAnalysisJob and generate-agents.mjs: analyzer preamble in the third person inside editor.md. */
    private static function editorPrompt(bool $isScience): string
    {
        $analyzer = self::prompt('analyzer', $isScience);
        $preamble = trim(substr($analyzer, 0, strpos($analyzer, '1.')));
        $preamble = str_replace(['Ти — ', 'Твоя задача', 'Надавай одразу'], ['Це — ', 'Його задача', 'Надає одразу'], $preamble);

        return str_replace(
            ['{analyzer_preamble}', '{date}'],
            [$preamble, '(дата статті вказана у повідомленні користувача)'],
            self::prompt('editor', $isScience)
        );
    }

    /** Lines of the block under a 4-space header: everything indented deeper, until the next shallower line. */
    private static function block(string $name, string $header): array
    {
        $lines = explode("\n", self::raw($name));
        foreach ($lines as $i => $line) {
            if (str_starts_with($line, '    - ' . $header)) {
                $block = [trim($line)];
                for ($j = $i + 1; isset($lines[$j]) && str_starts_with($lines[$j], '        - '); $j++) {
                    $block[] = trim($lines[$j]);
                }

                return $block;
            }
        }
        self::fail($name . '.md has no block "' . $header . '"');
    }

    public function testSkillAgentsAreCopiesOfThePrompts(): void
    {
        foreach ([false, true] as $isScience) {
            $suffix = $isScience ? '-science' : '';
            $hint = 'run node .claude/skills/translation-qa/generate-agents.mjs';
            $this->assertSame(self::prompt('analyzer', $isScience), self::agentBody('translation-analyzer' . $suffix), $hint);
            $this->assertSame(self::prompt('translate', $isScience), self::agentBody('translation-translator' . $suffix), $hint);
            $this->assertSame(self::editorPrompt($isScience), self::agentBody('translation-editor' . $suffix), $hint);
        }
    }

    public function testAnalyzerKeepsThePartsTheJobsSliceByPosition(): void
    {
        $analyzer = self::prompt('analyzer');
        $lines = explode("\n", $analyzer);

        // ApplyNewsAnalysisJob: Str::before($analyzer, '1.') must be the three preamble lines only.
        $preamble = trim(substr($analyzer, 0, strpos($analyzer, '1.')));
        $this->assertSame(array_slice($lines, 0, 3), explode("\n", $preamble));
        $this->assertStringStartsWith('1. ', $lines[3]);

        // AnalyzeNewsJob appends the date after the last line; workflow.mjs calls it rule 26.
        $this->assertStringStartsWith('26. Дата', end($lines));
        $this->assertStringEndsWith(':', end($lines));
    }

    public function testTranslatorEndsWithTheDateLine(): void
    {
        $lines = explode("\n", self::prompt('translate'));

        $this->assertStringEndsWith('сьогоднішню дату для правильної адаптації часу:', end($lines));
    }

    public function testSharedBlocksAreTheSameForTranslatorAndAnalyzer(): void
    {
        foreach (self::SHARED_BLOCKS as $header) {
            $block = self::block('translate', $header);
            $this->assertGreaterThan(3, count($block), $header);
            $this->assertSame($block, self::block('analyzer', $header), $header);
        }
    }

    public function testVowelRuleFollowsTheOrthography(): void
    {
        foreach (['analyzer', 'translate'] as $name) {
            $prompt = self::prompt($name);
            $this->assertStringContainsString('Правопис 2019, §23', $prompt, $name);
            $this->assertStringContainsString('Перед голосним', $prompt, $name);
            $this->assertStringNotContainsString('Після приголосної перед голосним: «у»', $prompt, $name);
            $this->assertStringNotContainsString('§129', $prompt, $name);
        }
    }
}
