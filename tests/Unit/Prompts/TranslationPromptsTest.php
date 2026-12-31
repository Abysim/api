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

    /** The agents read text from outside websites, so none of them may have a tool that acts on something. */
    public function testSkillAgentsHaveNoToolsThatAct(): void
    {
        $files = glob(self::root() . '/.claude/agents/translation-{analyzer,editor,translator}*.md', GLOB_BRACE);
        $this->assertCount(6, $files);
        foreach ($files as $file) {
            $this->assertSame(1, preg_match('/^disallowedTools: (.+)$/m', (string) file_get_contents($file), $m), $file);
            $denied = array_map('trim', explode(',', $m[1]));
            foreach ([
                'mcp__*', 'ReadMcpResourceTool', 'ReadMcpResourceDirTool', 'ListMcpResourcesTool', 'Bash', 'PowerShell', 'Monitor', 'REPL',
                'Read', 'Write', 'Edit', 'NotebookEdit', 'Grep', 'Glob', 'Agent', 'Workflow', 'Skill', 'SendMessage', 'SendUserFile',
                'PushNotification', 'RemoteTrigger', 'Artifact', 'CronCreate', 'CronDelete', 'ScheduleWakeup', 'TaskStop',
            ] as $tool) {
                $this->assertContains($tool, $denied, basename($file));
            }
        }
    }

    public static function mcpCalls(): array
    {
        $publish = ['id' => 1, 'publish' => true];

        return [
            'session saves' => ['allow', 'mcp__API__news_translation_save', $publish, []],
            'session approves' => ['allow', 'mcp__API__news_action', ['action' => 'approve'], []],
            'session publishes an article' => ['allow', 'mcp__API__news_action', ['action' => 'publishArticle'], []],
            'session declines' => [null, 'mcp__API__news_action', ['action' => 'decline'], []],
            'session deploys' => [null, 'mcp__API__deploy', ['action' => 'deploy'], []],
            'translation agent saves' => ['deny', 'mcp__API__news_translation_save', $publish, ['agent_id' => 'a1', 'agent_type' => 'translation-editor']],
            'translation agent uses another connector' => ['deny', 'mcp__Gmail__send_message', [], ['agent_id' => 'a1', 'agent_type' => 'translation-translator-science']],
            'another agent saves' => [null, 'mcp__API__news_translation_save', $publish, ['agent_id' => 'a1', 'agent_type' => 'general-purpose']],
            'another agent approves' => [null, 'mcp__API__news_action', ['action' => 'approve'], ['agent_id' => 'a1', 'agent_type' => 'general-purpose']],
        ];
    }

    /** The hook of .claude/settings.json: null = it says nothing, and the call goes through the normal check. */
    #[\PHPUnit\Framework\Attributes\DataProvider('mcpCalls')]
    public function testTheHookLetsOnlyTheSessionPublish(?string $decision, string $tool, array $input, array $agent): void
    {
        $process = new \Symfony\Component\Process\Process(['node', self::root() . '/.claude/hooks/guard-mcp-tools.mjs']);
        $process->setInput(json_encode(['tool_name' => $tool, 'tool_input' => (object) $input] + $agent));
        try {
            $process->run();
        } catch (\Throwable) {
            $this->markTestSkipped('No node here.');
        }
        if ($process->getExitCode() === 127) {
            $this->markTestSkipped('No node here.');
        }

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $output = json_decode($process->getOutput(), true);
        $this->assertSame($decision, $output['hookSpecificOutput']['permissionDecision'] ?? null);
    }

    public function testTheHookIsSetForEveryMcpTool(): void
    {
        $settings = json_decode((string) file_get_contents(self::root() . '/.claude/settings.json'), true);
        $hook = $settings['hooks']['PreToolUse'][0];
        $this->assertSame('mcp__.*', $hook['matcher']);
        $this->assertStringContainsString('.claude/hooks/guard-mcp-tools.mjs', $hook['hooks'][0]['command']);
        // A permission rule would hold for every agent too.
        $this->assertArrayNotHasKey('permissions', $settings);
    }
}
