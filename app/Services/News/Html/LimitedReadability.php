<?php

namespace App\Services\News\Html;

use fivefilters\Readability\Nodes\DOM\DOMDocument;
use fivefilters\Readability\Readability;
use Masterminds\HTML5\Parser\Scanner;
use Masterminds\HTML5\Parser\Tokenizer;

/** Readability with its HTML5 parser (the only one used here) building the tree through LimitedTreeBuilder. */
class LimitedReadability extends Readability
{
    public function loadHTML(string $html): void
    {
        // As the parent does with the html5 parser, which has no option for the tree builder.
        libxml_use_internal_errors(true);
        $builder = new LimitedTreeBuilder(false, ['disable_html_ns' => true, 'target_document' => new DOMDocument('1.0', 'utf-8')]);
        (new Tokenizer(new Scanner($html), $builder, Tokenizer::CONFORMANT_HTML))->parse();
        $dom = $builder->document();
        $base = $dom->getElementsByTagName('base')->item(0)?->getAttribute('href');
        if ($base != '') {
            $this->baseURI = $base;
        }
        $dom->encoding = 'UTF-8';
        $this->dom = $dom;
    }
}
