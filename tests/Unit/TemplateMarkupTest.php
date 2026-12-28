<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/template-markup.php';

final class TemplateMarkupTest extends TestCase
{
    public function testCompactsStartTagsAndPreservesContent(): void
    {
        $source = <<<'HTML'
<div
    class="a  b" title='both > and <'>
    <span>Keep  text</span> <span> and spacing </span>
    <!-- <div   hidden> -->
    <textarea   cols="10"><?= $value ?><div   hidden></textarea>
    <pre>  text
        <span   hidden>keep indentation</span></pre>
    <script>const example = "<div   hidden>";</script>
    <style>span::after { content: "<div   hidden>"; }</style>
    <button
        id="test" title="<?= $title ?>  description"
        <?= $attributes ?>   disabled>Save</button>
</div>
HTML;
        $expected = <<<'HTML'
<div class="a  b" title='both > and <'> <span>Keep  text</span> <span> and spacing </span> <!-- <div   hidden> --> <textarea   cols="10"><?= $value ?><div   hidden></textarea> <pre>  text
        <span   hidden>keep indentation</span></pre> <script>const example = "<div   hidden>";</script> <style>span::after { content: "<div   hidden>"; }</style> <button id="test" title="<?= $title ?>  description" <?= $attributes ?>   disabled>Save</button> </div>
HTML;

        $tokens = PhpToken::tokenize($source);
        compactTemplateMarkup($tokens);
        self::assertSame($expected, implode('', array_column($tokens, 'text')));
        compactTemplateMarkup($tokens);
        self::assertSame($expected, implode('', array_column($tokens, 'text')));
    }

    public function testCompactsOptionsAndPhpIndentationWithoutJoiningInlineText(): void
    {
        $source = "<select> <option>One</option> <option>Two</option> </select><?php if (true): ?>\n    <b>A</b> <i>B</i><?php endif ?>";
        $tokens = PhpToken::tokenize($source);
        compactTemplateMarkup($tokens);
        self::assertSame("<select><option>One</option><option>Two</option></select><?php if (true): ?>\n <b>A</b> <i>B</i><?php endif ?>",
            implode('',array_column($tokens,'text')));
    }

    public function testLeavesMarkupWithGeneratedTagNamesAlone(): void
    {
        $source = '<<?= $tag ?>><div   hidden>';
        $tokens = PhpToken::tokenize($source);
        compactTemplateMarkup($tokens);
        self::assertSame($source, implode('', array_column($tokens, 'text')));
    }

    public function testKeepsWhitespaceWithinSvgAndTemplatesAndAroundMixedText(): void
    {
        $source = <<<'HTML'
<svg>
    <svg><text xml:space="preserve"> A  B </text></svg>
    <text>
        CD
    </text>
</svg>
<template>
    <span   hidden><?= $value ?></span>
</template>
<div    hidden> Some text
    <code>   <?= $value ?>   </code>
    after code </div>
HTML;
        $expected = str_replace(
            ["</svg>\n<template>", "</template>\n<div    hidden>"],
            ['</svg> <template>', '</template> <div hidden>'],
            $source,
        );
        $tokens = PhpToken::tokenize($source);
        compactTemplateMarkup($tokens);
        self::assertSame($expected, implode('', array_column($tokens, 'text')));
    }

    public function testRemovesSpaceBetweenStructuralTagsAndKeepsInlineGaps(): void
    {
        $source = "<main> <section>\n    <div><span>One</span> <span>Two</span></div>\n</section> </main>";
        $tokens = PhpToken::tokenize($source);
        compactTemplateMarkup($tokens);
        self::assertSame('<main><section><div><span>One</span> <span>Two</span></div></section></main>',
            implode('', array_column($tokens, 'text')));
    }
}
