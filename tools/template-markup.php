<?php
declare(strict_types=1);

/** Compact literal application markup while keeping PHP and whitespace-sensitive content intact. */
function compactTemplateMarkup(array $tokens): void
{
    $fragments = [];
    foreach ($tokens as $index => $token) {
        if ($token->id !== T_INLINE_HTML) continue;
        if (str_contains($token->text, "\0")) return;
        $fragments[$index] = $token->text;
    }
    if (!$fragments) return;

    // A delimiter stands for PHP. A dynamic tag name makes the surrounding markup ambiguous.
    $markup = implode("\0", $fragments);
    if (preg_match('~</?\x00~', $markup)) return;
    $pattern = <<<'REGEX'
~ <!-- .*? (?: --!? > | \z )
| <!\[CDATA\[ .*? (?: \]\]> | \z )
| <!doctype \b [^<>]* >
| <plaintext(?=[\s\x00/>]) .* \z
| <(?<raw>script|style|textarea|title|xmp|iframe|noembed|noframes|noscript)
    (?=[\s\x00/>]) (?:"[^"]*"|'[^']*'|[^"'<>])* >
    .*? (?: </\k<raw> [\x09\x0a\x0c\x0d\x20]* > | \z )
| (?<tag><(?<closing>/)?(?<name>[a-z][a-z0-9:-]*)
    (?=[\s\x00/>]) (?:"[^"]*"|'[^']*'|[^"'<>])* >)
| (?<gap>(?<=>)[\x09\x0a\x0c\x0d\x20]+(?=</?(?<next>[a-z][a-z0-9:-]*)(?=[\s\x00/>])))
| (?<text>[^<\x00]+)
~isx
REGEX;

    // Retain text and indentation inside foreign markup and containers that can show it verbatim.
    $preserve = ['pre', 'listing', 'code', 'samp', 'kbd', 'svg', 'math', 'template'];
    $structural = ['html', 'head', 'body', 'main', 'section', 'article', 'aside',
        'div', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'ul', 'ol', 'dl'];
    $protected = [];
    $previous = '';
    $result = preg_replace_callback($pattern, static function (array $match) use ($preserve, $structural, &$protected, &$previous): string {
        $original = $match[0];
        $inside = $protected !== [];
        $left = $previous;
        $previous = strtolower($match['name'] ?? '');
        if (!empty($match['name'])) {
            $name = strtolower($match['name']);
            $closing = $match['closing'] === '/';
            if ($closing && $name === end($protected)) array_pop($protected);
            if (!$closing && in_array($name, $preserve, true)) {
                // A self-closing slash only closes a tag in foreign markup.
                if (!(str_ends_with($original, '/>') && in_array($name, ['svg', 'math'], true))) {
                    $protected[] = $name;
                }
                return $original;
            }
            if ($inside || $closing) return $original;

            $dynamic = false;
            return preg_replace_callback('~"[^"]*"|\'[^\']*\'|\x00|[\x09\x0a\x0c\x0d\x20]+~',
                static function (array $part) use (&$dynamic): string {
                    $text = $part[0];
                    // PHP between attributes can emit arbitrary attribute syntax.
                    $dynamic = $dynamic || $text === "\0";
                    return $dynamic || $text[0] === '"' || $text[0] === "'" ? $text : ' ';
                }, $original);
        }

        if (!$inside && !empty($match['gap']) && in_array($left, $structural, true)
            && in_array(strtolower($match['next']), $structural, true)) return '';

        // Keep one space where indentation could separate inline elements.
        if (!$inside && (!empty($match['text']) || !empty($match['gap'])) && strpbrk($original, "\r\n") !== false
            && strspn($original, " \t\r\n\f") === strlen($original)) {
            return ' ';
        }
        return $original;
    }, $markup);
    if ($result === null) throw new RuntimeException('Cannot compact template markup.');

    $parts = explode("\0", $result);
    foreach (array_keys($fragments) as $offset => $index) $tokens[$index]->text = $parts[$offset];
}
