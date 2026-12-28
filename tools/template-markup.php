<?php
declare(strict_types=1);

use FileMagician\Core\Http\Markup;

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
| (?<gap>(?<=>)[\x09\x0a\x0c\x0d\x20]+(?=<(?<next>/?[a-z][a-z0-9:-]*)(?=[\s\x00/>])))
| (?<text>[^<\x00]+)
~isx
REGEX;

    // Retain text and indentation inside foreign markup and containers that can show it verbatim.
    $preserve = ['pre', 'listing', 'code', 'samp', 'kbd', 'svg', 'math', 'template'];
    $structural = ['html', 'head', 'body', 'main', 'section', 'article', 'aside',
        'header', 'footer', 'nav', 'form', 'fieldset', 'details', 'summary',
        'div', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'ul', 'ol', 'dl'];
    $protected = [];
    $previous = '';
    $result = preg_replace_callback($pattern, static function (array $match) use ($preserve, $structural, &$protected, &$previous): string {
        $original = $match[0];
        $inside = $protected !== [];
        $left = $previous;
        $previous = ($match['closing'] ?? '') . strtolower($match['name'] ?? '');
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

        if (!$inside && !empty($match['gap'])) {
            $right = strtolower($match['next']);
            if (in_array(ltrim($left,'/'),$structural,true) && in_array(ltrim($right,'/'),$structural,true)) return '';
            if (in_array($left,['select','optgroup','/option','/optgroup'],true)
                && in_array($right,['option','optgroup','/optgroup','/select'],true)) return '';
        }

        // PHP consumes the newline after a closing tag. The remaining indentation
        // can separate inline content, so keep one space at these boundaries.
        if (!$inside && (!empty($match['text']) || (!empty($match['gap']) && strpbrk($original,"\r\n") !== false))
            && strspn($original, " \t\r\n\f") === strlen($original)) {
            return ' ';
        }
        return $original;
    }, $markup);
    if ($result === null) throw new RuntimeException('Cannot compact template markup.');

    $parts = explode("\0", $result);
    foreach (array_keys($fragments) as $offset => $index) $tokens[$index]->text = $parts[$offset];
}

/** Emit only static HTML data. PHP expressions and schema placeholders stay outside the payload. */
function bundleTemplateFragment(string $html): string
{
    $size = strlen($html);
    if ($size < 512 || $size > Markup::LIMIT || str_contains($html,'__FORM_SCHEMA__')) return $html;
    $stream = deflate_init(ZLIB_ENCODING_RAW,['level'=>9,'strategy'=>ZLIB_FIXED]);
    $data = deflate_add($stream,$html,ZLIB_FINISH);
    if ($data === false || $data === '') throw new RuntimeException('Cannot compress template.');
    // zlib may choose stored blocks or split incompressible inputs. Leave those as literal HTML.
    if ((ord($data[0]) & 7) !== 3) return $html;

    $encoded = base64_encode($data);
    $expression = '<?=\\' . Markup::class . "::decode('$encoded',$size)?>";
    if (strlen($expression) >= $size) return $html;
    if (Markup::decode($encoded,$size) !== $html || Markup::inflateFixed($data,$size) !== $html) {
        throw new RuntimeException('Template compression changed the output.');
    }
    return $expression;
}
