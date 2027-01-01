<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Services;

/** Presentation shared by previews, downloads, queued mail and the standalone receiver.
 * Content passed to these methods is already escaped by EmailTemplate.
 */
final class EmailLayout
{
    private const TABLE = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"';
    public const OUTLOOK_START = '[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]';
    public const OUTLOOK_END = '[if mso]></td></tr></table><![endif]';
    private const FONT = 'Arial,Helvetica,sans-serif';
    private const INK = '#182332';
    private readonly string $onAccent;
    private readonly string $ink;
    private readonly string $canvas;

    public function __construct(private readonly string $layout, private readonly string $accent)
    {
        // Choose text that stays legible even when a light brand color is selected.
        $luminance = 0;
        foreach ([0.2126, 0.7152, 0.0722] as $i => $weight) {
            $channel = hexdec(substr($accent, 1 + $i * 2, 2)) / 255;
            $luminance += $weight * ($channel <= .04045 ? $channel / 12.92 : (($channel + .055) / 1.055) ** 2.4);
        }
        $this->onAccent = $luminance > .175 ? '#000000' : '#ffffff';
        $this->ink = $luminance > .15 ? self::INK : $accent;
        $this->canvas = match ($layout) {
            'receipt','letter','ledger'=>'#f2efe9',
            'ticket'=>'#e2f0ee',
            'editorial'=>'#e5e8e2',
            'poster'=>'#edeaf3',
            default=>'#edf1f6',
        };
    }

    public function document(string $rows, string $preheader, ?string $head = null): string
    {
        $radius = match ($this->layout) {
            'receipt','editorial','letter','ledger'=>0,
            default=>16,
        };
        $paper = $this->layout === 'editorial' ? '#fffdf5' : '#ffffff';
        $table = self::TABLE;
        $start = self::OUTLOOK_START;
        $end = self::OUTLOOK_END;
        // Fluid, inline base styles also work without the media query. Word-based Outlook needs a fixed wrapper.
        $head ??= <<<HTML
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="x-apple-disable-message-reformatting">
<style>
table{border-spacing:0} img{max-width:100%;height:auto}
td,a,pre{overflow-wrap:anywhere;word-wrap:break-word} pre{white-space:pre-wrap}
@media only screen and (max-width:520px){
.outer{padding:0!important}.sheet{border-radius:0!important}
.cell{padding-left:20px!important;padding-right:20px!important}
.headline{font-size:28px!important;letter-spacing:-.7px!important}
.stack{display:block!important;width:100%!important;padding:0!important}
.stack+.stack{padding-top:18px!important}
.cta{display:block!important;text-align:center!important}
}
</style>
HTML;
        return <<<HTML
<!doctype html><html lang="en"><head>$head</head>
<body style="margin:0;padding:0;background:$this->canvas;-webkit-text-size-adjust:100%">
<span style="display:none;max-height:0;overflow:hidden;mso-hide:all">$preheader</span>
$table style="background-color:$this->canvas;table-layout:fixed"><tr><td class="outer" align="center" style="padding:24px 12px">
<!--$start-->
$table class="sheet" style="width:100%;max-width:600px;text-align:left;table-layout:fixed;background:$paper;border-radius:{$radius}px;overflow:hidden">
$rows</table>
<!--$end-->
</td></tr></table></body></html>
HTML;
    }

    public function row(string $type, string $content): string
    {
        $style = 'font:16px/1.55 ' . self::FONT . ';color:#344255;padding:14px 36px;overflow-wrap:anywhere;';
        $style .= match ($this->layout) {
            'centered','poster'=>'text-align:center;',
            'letter'=>'font:18px/1.65 Georgia,serif;',
            'editorial'=>'font:18px/1.5 Georgia,serif;',
            'receipt'=>'font-size:15px;',
            default=>'',
        };
        $style .= match ($type) {
            'header'=>$this->headingStyle(),
            'footer'=>'padding:20px 36px;background:#f6f7fa;color:#536176;font:13px/1.6 ' . self::FONT . ';border-top:1px solid #e5e9ee;',
            'button'=>'padding:14px 36px 28px;',
            'columns'=>in_array($this->layout, ['ledger','receipt','report'], true) ? 'padding:10px 36px;' : 'padding:20px 36px;',
            'divider'=>'padding:6px 36px;',
            'highlight'=>'padding:12px 36px;',
            'logo'=>'padding:24px 36px 12px;',
            'text'=>$this->layout === 'report' ? 'padding:24px 36px;' : 'padding:16px 36px;',
            default=>'',
        };
        return '<tr><td class="cell" style="' . $style . '">' . $content . '</td></tr>';
    }

    private function headingStyle(): string
    {
        $solid = "background:$this->accent;color:$this->onAccent;";
        return "padding:32px 36px 14px;color:$this->ink;" . match ($this->layout) {
            'report'=>"border-top:5px solid $this->accent;background:#f6f8fc;padding-bottom:24px;border-bottom:1px solid #e0e6ee;",
            'letter'=>"border-top:8px double $this->accent;font-family:Georgia,serif;",
            'centered'=>'padding-top:38px;',
            'banner'=>$solid . 'padding:44px 36px;background-image:radial-gradient(circle at 100% 0,transparent 0 55px,rgba(255,255,255,.18) 56px 98px,transparent 99px 125px,rgba(255,255,255,.12) 126px 178px,transparent 179px);',
            'editorial'=>"font-family:Georgia,serif;border-bottom:4px double $this->accent;padding-bottom:26px;",
            'ledger'=>"border-left:8px solid $this->accent;background:#fbf9f5;padding-bottom:26px;",
            'receipt'=>"text-align:center;border-bottom:2px dashed #d5cfc5;padding-bottom:26px;",
            'ticket'=>$solid . 'padding:30px 36px;background-image:repeating-linear-gradient(120deg,transparent 0 10px,rgba(255,255,255,.055) 10px 12px);',
            'poster'=>$solid . 'padding:48px 36px;background-image:radial-gradient(circle at 0 100%,rgba(255,255,255,.12) 0 12%,transparent 12.3%),radial-gradient(circle at 100% 0,rgba(255,255,255,.12) 0 14%,transparent 14.3%);',
            default=>'',
        };
    }

    public function heading(string $title, string $label): string
    {
        $size = match ($this->layout) {
            'poster'=>44, 'editorial'=>40, 'letter','banner'=>36, 'report','receipt'=>26, default=>30,
        };
        $above = $this->label($label);
        return $above . "<h1 class=\"headline\" style=\"font-size:{$size}px;line-height:1.14;letter-spacing:-.9px;margin:0\">$title</h1>";
    }

    public function label(string $label): string
    {
        return $label === '' ? '' : '<div style="font:700 12px/1.5 ' . self::FONT
            . ';text-transform:uppercase;letter-spacing:1.6px;padding-bottom:10px">' . $label . '</div>';
    }

    /** Optional full-width print motifs. Solid table cells remain if a client drops gradients. */
    public function artwork(string $motif): string
    {
        $cells = match ($motif) {
            'landscape'=>[
                '#ffdeb4;background-image:radial-gradient(ellipse 65% 100% at 79% 130%,#183f3e 99%,transparent 100%),radial-gradient(ellipse 64% 106% at 5% 120%,#689580 99%,transparent 100%),radial-gradient(ellipse 48% 116% at 100% 123%,#d77854 99%,transparent 100%),radial-gradient(circle at 63% 36%,#f66538 0 29px,transparent 30px)',
            ],
            'tiles'=>[
                "$this->accent;background-image:radial-gradient(circle at 100% 100%,#ffb745 0 68%,transparent 69%)",
                '#f7ead2;background-image:radial-gradient(circle at center,#c84d36 0 56%,transparent 57%)',
                "$this->accent;background-image:repeating-linear-gradient(135deg,transparent 0 12px,#adc6b7 12px 25px)",
                '#f39574;background-image:radial-gradient(circle at 0 0,#753451 0 68%,transparent 69%)',
            ],
            default=>[],
        };
        if (!$cells) return '';
        $art = self::TABLE . ' aria-hidden="true" style="table-layout:fixed"><tr>';
        foreach ($cells as $background) {
            $art .= '<td height="132" style="line-height:1px;font-size:1px;background-color:' . $background . '">&nbsp;</td>';
        }
        return '<tr><td>' . $art . '</tr></table></td></tr>';
    }

    public function button(string $href, string $text): string
    {
        $radius = in_array($this->layout, ['centered','poster','banner'], true) ? 32 : 6;
        return "<a href=\"$href\" class=\"cta\" style=\"display:inline-block;background:$this->accent;color:$this->onAccent;"
            . "font:700 16px/22px " . self::FONT . ";padding:13px 24px;mso-padding-alt:13px 24px;border-radius:{$radius}px;text-decoration:none\">$text</a>";
    }

    public function link(string $href, string $text): string
    {
        return "<a href=\"$href\" style=\"color:$this->ink;text-decoration:underline\">$text</a>";
    }

    public function highlight(string $caption, string $value): string
    {
        $style = $this->layout === 'ledger' ? "background:$this->accent;color:$this->onAccent" : "background:#f1f5f9;color:$this->ink";
        $align = in_array($this->layout, ['centered','receipt'], true) ? 'center' : 'left';
        return self::TABLE . ' style="table-layout:fixed"><tr><td align="' . $align . '" style="padding:18px 22px;border-radius:10px;' . $style
            . ';font:700 12px/1.5 ' . self::FONT . ';text-transform:uppercase;letter-spacing:1px">' . $caption
            . '<div style="font-size:26px;line-height:1.25;letter-spacing:-.5px;text-transform:none;margin-top:4px">' . $value . '</div></td></tr></table>';
    }

    public function columns(string $left, string $right): string
    {
        $start = self::TABLE . ' style="table-layout:fixed"><tr>';
        $end = '</tr></table>';
        if (in_array($this->layout, ['report','ledger','receipt','letter'], true)) {
            $font = $this->layout === 'receipt' ? "'Courier New',monospace" : self::FONT;
            $style = "vertical-align:top;font:15px/1.5 $font;";
            return $start . "<td width=\"46%\" style=\"{$style}color:#475569;padding-right:8px\">$left</td>"
                . "<td align=\"right\" style=\"{$style}color:" . self::INK . "\"><strong>$right</strong></td>" . $end;
        }
        $cells = '';
        foreach ([$left,$right] as $index=>$content) {
            $side = $index ? 'left' : 'right';
            $parts = explode("<br />", $content, 2);
            $heading = '<strong style="display:block;color:' . $this->ink . ';font:700 16px/1.5 ' . self::FONT . '">' . $parts[0] . '</strong>';
            $style = $this->layout === 'editorial' ? 'border-top:2px solid ' . $this->accent . ';padding-top:10px;' : '';
            $cells .= "<td class=\"stack\" valign=\"top\" width=\"50%\" style=\"padding-$side:12px;font:16px/1.55 " . self::FONT . ';color:#344255">'
                . '<div style="' . $style . '">' . $heading . ($parts[1] ?? '') . '</div></td>';
        }
        return $start . $cells . $end;
    }
}
