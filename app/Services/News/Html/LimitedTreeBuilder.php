<?php

namespace App\Services\News\Html;

use fivefilters\Readability\ParseException;
use Masterminds\HTML5\Parser\DOMTreeBuilder;

/**
 * The HTML5 parser's tree builder with limits: the parser and Readability walk up the tree at every tag, go through the
 * page's elements again and again and keep every node, so their time and memory grow with a page's depth and size. A
 * real page is a few dozen levels deep and has a few thousand elements; one far beyond that is refused, so that it
 * takes seconds of the hourly news run and not the whole of it.
 */
class LimitedTreeBuilder extends DOMTreeBuilder
{
    /** Browsers stop nesting at 512 levels too. */
    public const MAX_DEPTH = 512;

    /** Levels walked up over the whole page (the depth at each tag, added up): about a second. */
    public const MAX_STEPS = 5_000_000;

    /** Readability takes 3 seconds for 5,000 paragraphs, 11 for 10,000 and 100 for 40,000. */
    public const MAX_ELEMENTS = 15_000;

    /** Elements, texts and comments: each takes memory. */
    public const MAX_NODES = 60_000;

    /** Of one tag: every attribute is compared with the ones before it. */
    public const MAX_ATTRIBUTES = 1_000;

    private int $elements = 0;
    private int $nodes = 0;
    private int $depth = 0;
    private int $steps = 0;
    private ?\DOMNode $counted = null;

    /** @throws ParseException */
    public function startTag($name, $attributes = [], $selfClosing = false)
    {
        $this->countNode();
        $this->check(++$this->elements, self::MAX_ELEMENTS, 'elements');
        $this->check(count($attributes), self::MAX_ATTRIBUTES, 'attributes in a tag');
        $result = parent::startTag($name, $attributes, $selfClosing);
        $this->countSteps();

        return $result;
    }

    /** @throws ParseException */
    public function endTag($name)
    {
        parent::endTag($name);
        $this->countSteps();
    }

    /** @throws ParseException */
    public function text($data)
    {
        $this->countNode();
        parent::text($data);
    }

    /** @throws ParseException */
    public function comment($cdata)
    {
        $this->countNode();
        parent::comment($cdata);
    }

    /** @throws ParseException */
    private function countNode(): void
    {
        $this->check(++$this->nodes, self::MAX_NODES, 'nodes');
    }

    /** @throws ParseException */
    private function check(int $count, int $limit, string $what): void
    {
        if ($count > $limit) {
            throw new ParseException("More than $limit $what.");
        }
    }

    /** @throws ParseException */
    private function countSteps(): void
    {
        if ($this->current !== $this->counted) {
            if ($this->counted !== null && $this->current->parentNode === $this->counted) {
                $this->depth++;
            } else {
                for ($this->depth = 0, $node = $this->current; $node = $node->parentNode; $this->depth++);
            }
            $this->counted = $this->current;
        }
        $this->steps += $this->depth;
        if ($this->depth > self::MAX_DEPTH || $this->steps > self::MAX_STEPS) {
            throw new ParseException("Tags nested too deep ($this->depth levels, $this->steps steps).");
        }
    }
}
