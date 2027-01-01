<?php

namespace Tests\Unit\Services\News;

use App\Services\News\Html\LimitedReadability;
use fivefilters\Readability\Configuration;
use fivefilters\Readability\ParseException;
use fivefilters\Readability\Readability;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LimitedReadabilityTest extends TestCase
{
    private const TEXT = '<p>A lion was seen near the river on Monday morning, and the rangers followed its tracks, which led to a waterhole, where it rested in the shade of an old acacia for the whole day.</p>';

    /** @param class-string<Readability> $class */
    private function parse(string $class, string $html): Readability
    {
        $config = new Configuration();
        $config->setSubstituteEntities(true);
        $readability = new $class($config);
        $readability->parse($html);

        return $readability;
    }

    public static function pages(): array
    {
        $text = str_repeat(self::TEXT, 5);

        return [
            'plain' => ["<html><head><title>Lion</title><meta property='og:image' content='https://x.example/a.jpg'></head><body><nav><a href='/a'>Home</a></nav><article>$text</article></body></html>"],
            'base address' => ["<html><head><base href='https://x.example/b/'></head><body><article>$text<img src='a.jpg'><a href='c'>c</a></article></body></html>"],
            'careless tags' => ["<body><div><p>one<p>two<ul><li>a<li>b</ul><table><tr><td>x<td>y<tr><td>z</table></b></i><br/>$text<div>$text"],
            'nested as real pages are' => ['<html><body>' . str_repeat('<div class="wrap">', 60) . $text . str_repeat('</div>', 60) . '</body></html>'],
            'svg and scripts' => ["<body><svg><g><path d='M0'/></g></svg><script>if (a < b) { x('<div>') }</script><article>$text</article></body>"],
        ];
    }

    #[DataProvider('pages')]
    public function test_a_page_is_read_as_before(string $html): void
    {
        $old = $this->parse(Readability::class, $html);
        $new = $this->parse(LimitedReadability::class, $html);

        $this->assertStringContainsString('A lion was seen', $new->getContent());
        foreach (['getContent', 'getTitle', 'getImage', 'getAuthor', 'getExcerpt'] as $method) {
            $this->assertSame($old->$method(), $new->$method(), $method);
        }
    }

    public static function heavyPages(): array
    {
        return [
            'nested tags' => [str_repeat('<div>', 16000)],
            'unknown closing tags, deep' => [str_repeat('<div>', 500) . str_repeat('</x>', 400000)],
            'short elements, deep' => [str_repeat('<div>', 500) . str_repeat('<b></b>', 200000)],
            'many elements' => [str_repeat('<b>x</b>', 200000)],
            'many comments' => [str_repeat('a<!---->', 260000)],
            'many attributes' => ['<div ' . implode(' ', array_map(fn ($i) => "a$i=1", range(1, 40000))) . '>'],
        ];
    }

    #[DataProvider('heavyPages')]
    public function test_a_page_that_would_hold_the_run_is_refused_soon(string $body): void
    {
        $start = microtime(true);
        memory_reset_peak_usage();
        try {
            $this->parse(LimitedReadability::class, "<html><body>$body" . self::TEXT);
            $this->fail('Expected an exception');
        } catch (ParseException $e) {
            $this->assertMatchesRegularExpression('/nested too deep|More than/', $e->getMessage());
        }
        $this->assertLessThan(10, microtime(true) - $start);
        $this->assertLessThan(100 << 20, memory_get_peak_usage());
    }
}
