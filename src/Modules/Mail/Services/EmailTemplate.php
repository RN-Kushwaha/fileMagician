<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

// The designer, queue and installed form receiver render the same template snapshot.
final class EmailTemplate
{
    public const LAYOUTS = [
        'classic'=>'Classic', 'report'=>'Report', 'letter'=>'Letter', 'centered'=>'Centered',
        'banner'=>'Banner', 'editorial'=>'Editorial', 'ledger'=>'Ledger', 'receipt'=>'Receipt',
        'ticket'=>'Ticket', 'poster'=>'Poster',
    ];
    public const ARTWORK = ['landscape'=>'Sunset hills', 'tiles'=>'Geometric tiles'];
    public const BLOCKS = ['header','logo','text','image','button','columns','highlight','divider','social','footer','html'];

    public static function normalize(array $value): array
    {
        $blocks = [];
        foreach (array_slice(is_array($value['blocks'] ?? null) ? $value['blocks'] : [], 0, 24) as $block) {
            if (!is_array($block) || !in_array($block['type'] ?? null, self::BLOCKS, true)) continue;
            $art = self::string($block, 'artwork', 32);
            $decoration = in_array($block['type'], ['header','text'], true) && isset(self::ARTWORK[$art]) ? ['artwork'=>$art] : [];
            $formatted = in_array($block['type'], ['header','text','footer'], true);
            if ($formatted && is_string($block['text'] ?? null) && strlen($block['text']) > 4800) {
                throw new \RuntimeException('Shorten this text block to 4,800 bytes.', 413);
            }
            if ($formatted && isset($block['rich'])) {
                $rich = self::string($block, 'rich', 16000);
                if ($rich !== $block['rich']) throw new \RuntimeException('Shorten this formatted block to 16,000 bytes.', 413);
                if ($rich !== '') $decoration['rich'] = $rich;
            }
            $blocks[] = $decoration + ['type'=>$block['type'], 'text'=>self::string($block, 'text', 4800), 'second'=>self::string($block, 'second', 2400),
                'url'=>self::string($block, 'url', 1200), 'when'=>self::string($block, 'when', 80),
                'equals'=>self::string($block, 'equals', 240)];
        }
        $layout = $value['layout'] ?? 'classic';
        $accent = self::string($value, 'accent', 7);
        $source = self::string($value, 'customHtml', 60000);
        if (isset($value['customHtml']) && $value['customHtml'] !== $source) {
            throw new \RuntimeException('Custom HTML can contain up to 60,000 bytes.', 413);
        }
        $overrides = isset($value['customHtml']) ? ['customHtml'=>$source] : [];
        if (isset($value['customHead'])) {
            $head = self::string($value, 'customHead', 16000);
            if ($head !== $value['customHead']) throw new \RuntimeException('The email head can contain up to 16,000 bytes.', 413);
            $overrides['customHead'] = $head;
        }
        if (isset($overrides['customHtml']) && ($value['fullDocument'] ?? false) === true) $overrides['fullDocument'] = true;
        return $overrides + [
            'name'=>trim(self::string($value, 'name', 120)) ?: 'Untitled email',
            'subject'=>trim(self::string($value, 'subject', 240)),
            'preheader'=>self::string($value, 'preheader', 240),
            'text'=>self::string($value, 'text', 12000),
            'layout'=>is_string($layout) && isset(self::LAYOUTS[$layout]) ? $layout : 'classic',
            'accent'=>preg_match('/^#[a-f0-9]{6}$/iD', $accent) ? $accent : '#244eaa',
            'blocks'=>$blocks,
        ];
    }

    private static function string(array $data, string $key, int $size): string
    {
        $value = $data[$key] ?? '';
        if (!is_string($value) || !preg_match('//u', $value)) return '';
        $value = substr(str_replace("\0", '', $value), 0, $size);
        while (!preg_match('//u', $value)) $value = substr($value, 0, -1);
        return $value;
    }

    public static function fields(array $entry, string $id, array $site = []): array
    {
        $fields = [
            'form.name'=>$entry['form'] ?? '',
            'submission.id'=>$id,
            'submission.date'=>$entry['received'] ?? '',
            'site.name'=>$site['name'] ?? '',
            'site.logo'=>$site['logo'] ?? '',
            'verification_url'=>$site['verification_url'] ?? '',
            'unsubscribe_url'=>$site['unsubscribe_url'] ?? '',
        ];
        $lines = [];
        foreach ($entry['answers'] ?? [] as $answer) {
            $fields[$answer['name']] ??= $answer['value'];
            $fields['fields.' . $answer['name']] = $answer['value'];
            $lines[] = $answer['label'] . ': ' . $answer['value'];
        }
        $fields['submission.answers'] = implode("\n", $lines);
        return $fields;
    }

    // Preserve placeholders when the author edits the generated text. Never copy preview answers into a template.
    public static function editableText(array $input): string
    {
        $parts = [];
        $template = self::normalize($input);
        if (isset($template['customHtml'])) {
            $warnings = [];
            if (isset($template['fullDocument'])) {
                return self::htmlText(self::customDocument($template['customHtml'], [], $warnings, null, '')[1]);
            }
            return self::htmlText(self::customRows($template['customHtml'], [], $warnings));
        }
        foreach ($template['blocks'] as $block) {
            if (isset($block['rich'])) $block['text'] = self::htmlText(self::inlineHtml($block['rich']));
            if ($block['when'] !== '') continue;
            if ($block['type'] === 'html') {
                $parts[] = trim(html_entity_decode(strip_tags(self::safeHtml($block['text'])), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            } else {
                $parts[] = self::plainBlock($block['type'],$block['text'],$block['second'],$block['url']);
            }
        }
        return implode("\n\n",array_filter($parts, 'strlen'));
    }

    private static function plainBlock(string $type, string $text, string $second, string $url): string
    {
        $lines = in_array($type, ['header','text'], true) ? [$second,$text,$url] : [$text,$second,$url];
        return trim(implode("\n", array_filter($lines, 'strlen')));
    }

    public static function render(array $input, array $fields): array
    {
        return self::build($input, $fields, 'message');
    }

    // Authoring views never consume answers from a sample submission.
    public static function authoring(array $input, string $mode): string
    {
        return self::build($input, [], $mode)['html'];
    }

    private static function build(array $input, array $fields, string $mode): array
    {
        $canvas = $mode === 'canvas';
        $source = $mode === 'source' || $mode === 'document';
        $template = self::normalize($input);
        $warnings = [];
        // Bound expansion when a long public answer is referenced by many blocks.
        $remaining = 262144;
        $fill = static function (string $source, bool $html = false) use ($fields, &$warnings, &$remaining): string {
            return preg_replace_callback('/\{\{\s*([a-z][a-z0-9_.-]*)(?:\s*\|\s*([^{}]*))?\s*\}\}/i', static function ($match) use ($fields, $html, &$warnings, &$remaining) {
                $value = $fields[$match[1]] ?? '';
                if (!is_string($value) || $value === '') {
                    $value = trim($match[2] ?? '');
                    if ($value === '') $warnings['Missing value for ' . $match[1]] = true;
                }
                $remaining -= strlen($value);
                if ($remaining < 0) {
                    $warnings['The rendered message exceeds the size limit.'] = true;
                    return '';
                }
                return $html ? self::escape($value) : $value;
            }, $source);
        };
        if ($canvas || $source) $fill = static fn(string $value): string => $value;
        $subject = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $fill($template['subject'])));
        $subject = self::string(['subject'=>$subject], 'subject', 256);
        if ($subject === '') $warnings['Add a subject.'] = true;
        $layout = $template['layout'];
        $color = $template['accent'];
        $design = new EmailLayout($layout, $color);
        $rule = match ($layout) { 'ticket','receipt'=>'2px dashed #a6b3c3', 'editorial'=>"2px solid $color", default=>'1px solid #d9e1ed' };
        $rows = '';
        $plain = [];
        $custom = $template['customHtml'] ?? null;
        if ($mode === 'document' && isset($template['fullDocument'])) return ['html'=>$custom];
        $visible = [];
        foreach ($template['blocks'] as $index=>$block) {
            if (!$canvas && !$source && $block['when'] !== '' && !array_key_exists($block['when'],$fields)) {
                $warnings['Missing condition field ' . $block['when']] = true;
                continue;
            }
            if (!$canvas && !$source && $block['when'] !== '' && $fields[$block['when']] !== $block['equals']) continue;
            $visible[$index] = true;
            if ($custom !== null && !$source && !$canvas) continue;
            $secondary = $fill($block['second']);
            $second = nl2br(self::escape($secondary));
            if (isset($block['rich'])) {
                $text = self::inlineHtml($block['rich'], $fill);
                $label = self::htmlText($text);
            } else {
                $label = $fill($block['text']);
                $text = nl2br(self::escape($label));
            }
            if ($canvas) {
                // Only fixed field slots enter the interactive frame. Populate them via DOM text nodes.
                $text = '<span data-field="text"></span>';
                $second = $secondary !== '' || in_array($block['type'], ['highlight','columns'], true)
                    ? '<span data-field="second"></span>' : '';
            }
            $url = $fill($block['url']);
            $link = self::url($url);
            if ($source && str_contains($url, '{{')) $link = $url;
            if ($canvas) $link = $url !== '' ? '#' : '';
            if ($url !== '' && $link === '') $warnings['Use a valid HTTP or HTTPS URL.'] = true;
            $href = self::escape($link);
            $content = match ($block['type']) {
                'header'=>$design->heading($text,$second),
                'text'=>$design->label($second) . "<p style=\"margin:0;line-height:1.6\">$text</p>",
                'logo','image'=>$canvas ? self::escape($label ?: ucfirst($block['type'])) : ($link !== '' ? '<img src="' . $href . '" alt="' . self::escape($label)
                    . '" width="' . ($block['type'] === 'logo' ? '144' : '528') . '" style="display:block;max-width:100%;height:auto;border:0;margin:auto">' : ''),
                'button'=>$link !== '' ? $design->button($href,$text) : $text,
                'columns'=>$design->columns($text,$second),
                'highlight'=>$design->highlight($text,$second),
                'divider'=>"<hr style=\"border:0;border-top:$rule;margin:0\">",
                'social'=>$link !== '' ? $design->link($href,$text) : $text,
                'footer'=>$text . ($link !== '' ? '<br>' . $design->link($href,$second) : ($second === '' ? '' : '<br>' . $second)),
                'html'=>$canvas ? 'HTML · Edit in Content' : ($source ? $block['text'] : self::safeHtml($fill($block['text'], true),$warnings)),
            };
            $row = $content !== '' ? $design->row($block['type'], $content) : '';
            if (isset($block['artwork'])) $row .= $design->artwork($block['artwork']);
            if ($canvas) {
                $rows .= '<section><table role="presentation" width="100%" style="table-layout:fixed" cellpadding="0" cellspacing="0">' . $row . '</table></section>';
                continue;
            }
            if ($source) {
                if ($block['when'] !== '') $row = str_replace('<tr><td', '<tr data-if="' . $index . '"><td', $row);
                $row = str_replace(['<td class="cell"', '</td></tr>'], ["\n  <td class=\"cell\"", "</td>\n</tr>"], $row) . "\n\n";
            }
            $rows .= $row;
            if ($block['type'] === 'html') {
                $plain[] = trim(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            } else {
                $plain[] = self::plainBlock($block['type'],$label,$secondary,$link);
            }
            if (in_array($block['type'], ['logo','image'], true) && $link === '') $warnings['Add an image URL.'] = true;
            if ($block['type'] === 'social' && $link === '') $warnings['Add a social link destination.'] = true;
            if ($block['type'] === 'button' && $link === '') $warnings['Add a button destination.'] = true;
        }
        if ($canvas) return ['html'=>$design->document('<tr><td><main>' . $rows . '</main></td></tr>', '')];
        if ($mode === 'document') {
            return ['html'=>$design->document($custom ?? $rows, '{{email.preheader}}', $template['customHead'] ?? null)];
        }
        if ($source) return ['html'=>$custom ?? $rows];
        $preheader = $fill($template['preheader']);
        $document = null;
        if ($custom !== null) {
            if (isset($template['fullDocument'])) {
                [$document, $rows] = self::customDocument($custom, $visible, $warnings, $fill, $preheader);
            } else {
                $rows = self::customRows($custom, $visible, $warnings, $fill);
            }
            $plain = [self::htmlText($rows)];
        }
        $text = $template['text'] === '' ? implode("\n\n", array_filter($plain, static fn($line) => $line !== '')) : $fill($template['text']);
        if (trim($rows) === '' && trim($text) === '') $warnings['Add message content.'] = true;
        elseif ($rows === '') $rows = $design->row('text',nl2br(self::escape($text)));
        $head = null;
        if ($document === null && isset($template['customHead']) && class_exists(\DOMDocument::class)) {
            $head = EmailDocument::head(EmailDocument::parse('<html><head>' . $template['customHead'] . '</head></html>'), $warnings);
        }
        $html = $document ?? $design->document($rows, self::escape($preheader), $head);
        return compact('subject','text','html','preheader') + ['warnings'=>array_keys($warnings)];
    }

    public static function subscription(array $template, string $siteName, bool $verify, string $url, string $submission = '', string $logo = ''): array
    {
        $label = $verify ? 'Confirm subscription' : 'Unsubscribe';
        $field = $verify ? 'verification_url' : 'unsubscribe_url';
        $subject = $verify ? 'Confirm your newsletter subscription' : 'You’re subscribed';
        $body = $verify ? 'Please confirm your subscription.' : 'Thanks for subscribing.';
        $defaults = ['subject'=>$subject, 'blocks'=>[['type'=>'text','text'=>$body]]];
        // Keep bearer tokens out of subjects, tracking URLs, images and authored markup.
        $input = self::normalize($template ?: $defaults);
        $placeholder = '/^\{\{\s*' . $field . '\s*\}\}$/D';
        foreach ($input['blocks'] as &$block) {
            if (in_array($block['type'], ['button','footer','social'], true) && preg_match($placeholder, $block['url'])) {
                $block['url'] = $url;
            }
        }
        unset($block);
        $message = self::render($input, ['site.name'=>$siteName,'site.logo'=>$logo,'submission.id'=>$submission]);
        if (strlen($message['html']) > 64000 || strlen($message['text']) > 64000) {
            $message = self::render($defaults, []);
        }
        if ($message['subject'] === '') $message['subject'] = $subject;
        $href = self::escape($url);
        if (!str_contains($message['html'], 'href="' . $href . '"')) {
            $link = '<p style="text-align:center"><a href="' . $href . '">' . $label . '</a></p>';
            $message['html'] = str_replace('</body>', $link . '</body>', $message['html']);
        }
        if (!str_contains($message['text'], $url)) $message['text'] .= "\n\n" . $label . ": " . $url;
        return $message;
    }

    private static function htmlText(string $html): string
    {
        $lines = preg_replace('~<br\s*/?>|</(?:p|div|li|h[1-4]|blockquote|pre|td)>~i', "\n", $html);
        $lines = preg_replace('~<a href="([^"]+)"[^>]*>(.*?)</a>~s', '$2 ($1)', $lines);
        return trim(html_entity_decode(strip_tags($lines), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function inlineHtml(string $markup, ?callable $fill = null): string
    {
        $warnings = [];
        return strip_tags(self::safeHtml($markup, $warnings, null, $fill), '<b><i><u><s><strike><strong><em><br><a>');
    }

    /** Compose literal correspondence without interpreting template placeholders. */
    public static function richMessage(string $source, string $signature): array
    {
        if (strlen($source) > 32000) throw new \RuntimeException('Formatted messages can contain up to 32000 bytes.',400);
        $content = self::safeHtml($source);
        $text = self::htmlText($content);
        if ($text === '') throw new \RuntimeException('Add text to the message.',400);
        if ($signature !== '') {
            $text .= "\n\n" . $signature;
            $content .= '<br><br>' . nl2br(self::escape($signature));
        }
        $html = '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $content . '</body></html>';
        return compact('html','text');
    }

    /** Keep the head and hidden preview text out of the plain-text alternative. */
    private static function customDocument(string $source, array $visible, array &$warnings, ?callable $fill, string $preheader): array
    {
        if (!class_exists(\DOMDocument::class)) {
            $warnings['Custom HTML requires PHP DOM.'] = true;
            return [null, ''];
        }
        $dom = EmailDocument::parse($source);
        $root = $dom->documentElement;
        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$root || !$body) {
            $warnings['Add a body to your email document.'] = true;
            return [null, ''];
        }
        $head = EmailDocument::head($dom, $warnings);
        $snippet = '';
        foreach ($body->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->tagName === 'span' && trim($child->textContent) === '{{email.preheader}}') {
                $snippet = '<span style="display:none;max-height:0;overflow:hidden;mso-hide:all">' . self::escape($preheader) . '</span>';
                $body->removeChild($child);
                break;
            }
        }
        $content = self::safeChildren($body, $warnings, $visible, $fill);
        $html = '<!doctype html><html' . self::layoutAttributes($root, $warnings) . '><head>' . $head . '</head>'
            . '<body' . self::layoutAttributes($body, $warnings) . '>' . $snippet . $content . '</body></html>';
        return [$html, $content];
    }

    // Templates saved by the original row editor retain their responsive shell.
    private static function customRows(string $source, array $visible, array &$warnings, ?callable $fill = null): string
    {
        if (!class_exists(\DOMDocument::class)) {
            $warnings['Custom HTML requires PHP DOM.'] = true;
            // Without a parser, conditional rows cannot be safely evaluated.
            return '';
        }
        return self::safeHtml($source, $warnings, $visible, $fill);
    }

    private static function layoutAttributes(\DOMElement $node, array &$warnings): string
    {
        $attributes = '';
        foreach (['lang','dir','id','width','height','border','cellpadding','cellspacing','align','valign','role','aria-hidden','class','colspan'] as $key) {
            $value = $node->getAttribute($key);
            if (preg_match('/^[a-z0-9 %_-]{1,64}$/iD', $value)) $attributes .= ' ' . $key . '="' . $value . '"';
        }
        $styles = EmailDocument::declarations($node->getAttribute('style'), $warnings);
        return $attributes . ($styles !== '' ? ' style="' . self::escape($styles) . '"' : '');
    }

    private static function safeHtml(string $source, array &$warnings = [], ?array $visible = null, ?callable $fill = null): string
    {
        // Rebuild an allowlisted tree without scripts, raw CSS or visitor-controlled attributes.
        if (!class_exists(\DOMDocument::class)) {
            $text = self::htmlText($source);
            return nl2br(self::escape($fill ? $fill($text) : $text));
        }
        $dom = new \DOMDocument();
        @$dom->loadHTML('<!doctype html><meta charset="UTF-8"><body>' . $source . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $dom->getElementsByTagName('body')->item(0);
        return $body ? self::safeChildren($body,$warnings,$visible,$fill) : '';
    }

    private static function safeChildren(\DOMNode $node, array &$warnings, ?array $visible, ?callable $fill): string
    {
        $result = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                // Resolve tokens only in text and validated destinations, never in markup or CSS.
                $text = $child->nodeValue;
                if ($visible !== null && $fill) {
                    // Keep authored source indentation separate from line breaks in merged answers.
                    $text = str_replace(["\r\n","\n","\r"], ' ', $text);
                }
                $text = self::escape($fill ? $fill($text) : $text);
                $result .= $fill ? str_replace(["\r\n","\n","\r"], '<br>', $text) : $text;
                continue;
            }
            if ($visible !== null && $child instanceof \DOMComment
                && in_array($child->nodeValue, [EmailLayout::OUTLOOK_START, EmailLayout::OUTLOOK_END], true)) {
                $result .= '<!--' . $child->nodeValue . '-->';
            }
            if (!$child instanceof \DOMElement) continue;
            $tag = strtolower($child->tagName);
            if (in_array($tag, ['script','style','iframe','svg','object','template','form','meta','link','base'], true)) {
                if ($visible !== null) $warnings['Unsupported HTML elements were removed.'] = true;
                continue;
            }
            if ($visible !== null && $child->hasAttribute('data-if') && !isset($visible[$child->getAttribute('data-if')])) continue;
            $attributes = $visible === null ? '' : self::layoutAttributes($child, $warnings);
            if ($tag === 'img') {
                $url = $child->getAttribute('src');
                $alt = $child->getAttribute('alt');
                $src = self::url($fill ? $fill($url) : $url);
                if ($src === '') $warnings['Add an image URL.'] = true;
                if ($src !== '') $result .= '<img src="' . self::escape($src) . '" alt="' . self::escape($fill ? $fill($alt) : $alt) . '"' . ($attributes ?: ' style="max-width:100%;height:auto"') . '>';
            } elseif (in_array($tag, ['br','hr'], true)) {
                $result .= "<$tag$attributes>";
            } elseif ($tag === 'a') {
                $url = $child->getAttribute('href');
                $href = self::url($fill ? $fill($url) : $url);
                // Keep link tokens in the editable plain-text fallback only.
                if ($visible !== null && !$fill && str_contains($url, '{{')) $href = $url;
                if ($href === '') $warnings['Use a valid HTTP or HTTPS URL.'] = true;
                $body = self::safeChildren($child,$warnings,$visible,$fill);
                $result .= $href === '' ? $body : '<a href="' . self::escape($href) . '"' . $attributes . '>' . $body . '</a>';
            } elseif (in_array($tag, ['p','div','span','strong','em','b','i','u','s','strike','h1','h2','h3','h4','ul','ol','li','table','tbody','thead','tr','th','td','blockquote','pre','code'], true)) {
                $result .= "<$tag$attributes>" . self::safeChildren($child,$warnings,$visible,$fill) . "</$tag>";
            } else {
                $result .= self::safeChildren($child,$warnings,$visible,$fill);
            }
        }
        return $result;
    }

    private static function url(string $value): string
    {
        if (!preg_match('~^https?://~i',$value) || !filter_var($value,FILTER_VALIDATE_URL)) return '';
        $parts = parse_url($value);
        return $parts && !isset($parts['user']) && !isset($parts['pass']) ? $value : '';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
