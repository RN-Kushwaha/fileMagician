<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

/** Rebuild the editable email shell. Never pass authored head markup through to a browser or mail client. */
final class EmailDocument
{
    public static function parse(string $html): \DOMDocument
    {
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        return $dom;
    }

    public static function head(\DOMDocument $dom, array &$warnings): string
    {
        $head = '<meta charset="utf-8">';
        foreach ($dom->getElementsByTagName('head')->item(0)?->childNodes ?? [] as $node) {
            if (!$node instanceof \DOMElement) continue;
            if ($node->tagName === 'title') {
                $head .= '<title>' . htmlspecialchars($node->textContent, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</title>';
            } elseif ($node->tagName === 'meta' && $node->hasAttribute('charset')) {
                continue;
            } elseif ($node->tagName === 'meta' && in_array(strtolower($node->getAttribute('name')), [
                'viewport','x-apple-disable-message-reformatting','format-detection','color-scheme','supported-color-schemes','description',
            ], true)) {
                $content = htmlspecialchars($node->getAttribute('content'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $head .= '<meta name="' . strtolower($node->getAttribute('name')) . '" content="' . $content . '">';
            } elseif ($node->tagName === 'style') {
                $head .= '<style>' . self::rules($node->textContent, $warnings) . '</style>';
            } else {
                $warnings['Unsupported head elements were removed.'] = true;
            }
        }
        return $head;
    }

    // Only flat selector lists and one level of email media queries are supported.
    private static function rules(string $input, array &$warnings, bool $nested = false): string
    {
        $css = preg_replace('~/\*.*?\*/~s', '', $input);
        $out = '';
        $offset = 0;
        while ($offset < strlen($css) && ($open = strpos($css, '{', $offset)) !== false) {
            $selector = trim(substr($css, $offset, $open - $offset));
            $start = $open + 1;
            $depth = 1;
            for ($offset = $start; $offset < strlen($css) && $depth; $offset++) {
                if ($css[$offset] === '{') $depth++;
                if ($css[$offset] === '}') $depth--;
            }
            if ($depth) {
                $warnings['Check the braces in your style rules.'] = true;
                break;
            }
            $body = substr($css, $start, $offset - $start - 1);
            if (!$nested && preg_match('/^@media\s+(?:only\s+)?(?:screen\s+and\s+)?\(\s*(?:(?:max|min)-width\s*:\s*\d{1,4}px|prefers-color-scheme\s*:\s*(?:dark|light))\s*\)$/iD', $selector)) {
                $out .= $selector . '{' . self::rules($body, $warnings, true) . '}';
            } elseif (preg_match('/^[a-z0-9.*#_:\s,+>~-]{1,512}$/iD', $selector)) {
                $out .= $selector . '{' . self::declarations($body, $warnings) . '}';
            } else {
                $warnings['Unsupported CSS rules were removed.'] = true;
            }
        }
        if (trim(substr($css, $offset)) !== '') $warnings['Unsupported CSS rules were removed.'] = true;
        return $out;
    }

    public static function declarations(string $css, array &$warnings): string
    {
        $styles = [];
        foreach (explode(';', $css) as $entry) {
            if (trim($entry) === '') continue;
            [$key,$value] = array_map('trim', explode(':', $entry, 2) + [1=>'']);
            // Permit typography, layout and decorative gradients. Reject URLs, escapes and active content.
            if (preg_match('/^(?:background(?:-color|-image)?|color|font(?:-size|-family|-weight|-style)?|line-height|letter-spacing|text-(?:align|decoration|transform)|vertical-align|overflow(?:-wrap)?|word-wrap|white-space|table-layout|display|(?:max-|min-)?(?:width|height)|border-(?:radius|spacing|collapse)|(?:border|margin|padding)(?:-top|-bottom|-left|-right)?|mso-(?:padding-alt|hide)|-webkit-text-size-adjust)$/D', $key)
                && preg_match("/^[a-z0-9#., %'()\\/-]{1,1200}(?:!important)?$/iD", $value)
                && !str_contains(preg_replace('/(?:radial-gradient|(?:repeating-)?linear-gradient|rgba?)\(/', '', $value), '(')) {
                $styles[] = $key . ':' . $value;
            } else {
                $warnings['Unsupported HTML styles were removed.'] = true;
            }
        }
        return implode(';', $styles);
    }
}
