<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

// The designer, queue and installed form receiver render the same template snapshot.
final class EmailTemplate
{
    public const BLOCKS = ['header','logo','text','image','button','columns','divider','social','footer','html'];

    public static function normalize(array $value): array
    {
        $blocks = [];
        foreach (array_slice(is_array($value['blocks'] ?? null) ? $value['blocks'] : [], 0, 24) as $block) {
            if (!is_array($block) || !in_array($block['type'] ?? null, self::BLOCKS, true)) continue;
            $blocks[] = ['type'=>$block['type'], 'text'=>self::string($block, 'text', 4800), 'second'=>self::string($block, 'second', 2400),
                'url'=>self::string($block, 'url', 1200), 'when'=>self::string($block, 'when', 80),
                'equals'=>self::string($block, 'equals', 240)];
        }
        $accent = self::string($value, 'accent', 7);
        return [
            'name'=>trim(self::string($value, 'name', 120)) ?: 'Untitled email',
            'subject'=>trim(self::string($value, 'subject', 240)),
            'preheader'=>self::string($value, 'preheader', 240),
            'text'=>self::string($value, 'text', 12000),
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
        foreach (self::normalize($input)['blocks'] as $block) {
            if ($block['when'] !== '') continue;
            if ($block['type'] === 'html') {
                $parts[] = trim(html_entity_decode(strip_tags(self::safeHtml($block['text'])), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            } else {
                $parts[] = trim(implode("\n", array_filter([$block['text'],$block['second'],$block['url']], 'strlen')));
            }
        }
        return implode("\n\n",array_filter($parts, 'strlen'));
    }

    public static function render(array $input, array $fields): array
    {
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
        $subject = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $fill($template['subject'])));
        $subject = self::string(['subject'=>$subject], 'subject', 256);
        if ($subject === '') $warnings['Add a subject.'] = true;
        $rows = '';
        $plain = [];
        foreach ($template['blocks'] as $block) {
            if ($block['when'] !== '' && !array_key_exists($block['when'],$fields)) {
                $warnings['Missing condition field ' . $block['when']] = true;
                continue;
            }
            if ($block['when'] !== '' && $fields[$block['when']] !== $block['equals']) continue;
            $label = $fill($block['text']);
            $secondary = $fill($block['second']);
            $text = nl2br(self::escape($label));
            $second = nl2br(self::escape($secondary));
            $url = $fill($block['url']);
            $link = self::url($url);
            if ($url !== '' && $link === '') $warnings['Use a valid HTTP or HTTPS URL.'] = true;
            $href = self::escape($link);
            $color = $template['accent'];
            $content = match ($block['type']) {
                'header'=>"<h1 style=\"font-size:28px;line-height:1.2;margin:0\">$text</h1>",
                'text'=>"<p style=\"margin:0;line-height:1.6\">$text</p>",
                'logo','image'=>$link !== '' ? '<img src="' . $href . '" alt="' . self::escape($label)
                    . '" width="' . ($block['type'] === 'logo' ? '144' : '552') . '" style="display:block;max-width:100%;height:auto;border:0">' : '',
                'button'=>$link !== '' ? "<a href=\"$href\" style=\"display:inline-block;background:$color;color:white;padding:12px 18px;border-radius:5px;text-decoration:none\">$text</a>" : $text,
                'columns'=>"<div style=\"display:inline-block;vertical-align:top;width:100%;max-width:260px;margin:0 12px 8px 0\">$text</div>"
                    . "<div style=\"display:inline-block;vertical-align:top;width:100%;max-width:260px\">$second</div>",
                'divider'=>'<hr style="border:0;border-top:1px solid #d9e1ed;margin:0">',
                'social'=>$link !== '' ? "<a href=\"$href\" style=\"color:$color\">$text</a>" : $text,
                'footer'=>"<div style=\"font-size:13px;color:#49586c\">$text"
                    . ($link !== '' ? "<br><a href=\"$href\" style=\"color:$color\">$second</a>" : ($second === '' ? '' : "<br>$second")) . '</div>',
                'html'=>self::safeHtml($fill($block['text'], true),$warnings),
            };
            if ($content !== '') $rows .= '<tr><td style="padding:12px 24px;color:#142137;font:16px Arial,sans-serif">' . $content . '</td></tr>';
            if ($block['type'] === 'html') {
                $plain[] = trim(html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            } else {
                $plain[] = trim($label . ($secondary === '' ? '' : "\n" . $secondary) . ($link === '' ? '' : "\n" . $link));
            }
            if (in_array($block['type'], ['logo','image'], true) && $link === '') $warnings['Add an image URL.'] = true;
            if ($block['type'] === 'social' && $link === '') $warnings['Add a social link destination.'] = true;
            if ($block['type'] === 'button' && $link === '') $warnings['Add a button destination.'] = true;
        }
        $text = $template['text'] === '' ? implode("\n\n", array_filter($plain, static fn($line) => $line !== '')) : $fill($template['text']);
        $preheader = self::escape($fill($template['preheader']));
        if ($rows === '' && trim($text) === '') $warnings['Add message content.'] = true;
        elseif ($rows === '') $rows = '<tr><td style="padding:24px;font:16px Arial,sans-serif">' . nl2br(self::escape($text)) . '</td></tr>';
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="margin:0;background:#eef2f8"><span style="display:none;mso-hide:all">' . $preheader . '</span>'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center" style="padding:16px 0">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;max-width:600px;background:#fff">'
            . $rows . '</table></td></tr></table></body></html>';
        return ['subject'=>$subject, 'text'=>$text, 'html'=>$html, 'warnings'=>array_keys($warnings)];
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

    private static function safeHtml(string $source, array &$warnings = []): string
    {
        // Rebuild an allowlisted tree without scripts, raw CSS or visitor-controlled attributes.
        if (!class_exists(\DOMDocument::class)) return nl2br(self::escape(html_entity_decode(strip_tags($source), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $dom = new \DOMDocument();
        @$dom->loadHTML('<!doctype html><meta charset="UTF-8"><body>' . $source . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $dom->getElementsByTagName('body')->item(0);
        return $body ? self::safeChildren($body,$warnings) : '';
    }

    private static function safeChildren(\DOMNode $node, array &$warnings): string
    {
        $result = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $result .= self::escape($child->nodeValue);
                continue;
            }
            if (!$child instanceof \DOMElement) continue;
            $tag = strtolower($child->tagName);
            if (in_array($tag, ['script','style','iframe','svg','object','template','form'], true)) continue;
            if ($tag === 'img') {
                $src = self::url($child->getAttribute('src'));
                if ($src === '') $warnings['Add an image URL.'] = true;
                if ($src !== '') $result .= '<img src="' . self::escape($src) . '" alt="' . self::escape($child->getAttribute('alt')) . '" style="max-width:100%;height:auto">';
            } elseif (in_array($tag, ['br','hr'], true)) {
                $result .= "<$tag>";
            } elseif ($tag === 'a') {
                $href = self::url($child->getAttribute('href'));
                if ($href === '') $warnings['Use a valid HTTP or HTTPS URL.'] = true;
                $body = self::safeChildren($child,$warnings);
                $result .= $href === '' ? $body : '<a href="' . self::escape($href) . '">' . $body . '</a>';
            } elseif (in_array($tag, ['p','div','span','strong','em','b','i','h1','h2','h3','h4','ul','ol','li','table','tbody','thead','tr','th','td','blockquote','pre','code'], true)) {
                $result .= "<$tag>" . self::safeChildren($child,$warnings) . "</$tag>";
            } else {
                $result .= self::safeChildren($child,$warnings);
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
