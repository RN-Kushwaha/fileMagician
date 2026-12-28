<?php
declare(strict_types=1);

namespace FileMagician\Modules\MediaLibrary\Services;

use FileMagician\Core\Http\FileStream;
use FileMagician\Modules\Images\Services\Images;

/** Validate media bytes at discovery and again at delivery, independent of cached metadata. */
final class MediaFile
{
    // Preserve reviewed artwork already installed when upgrading the manager.
    private const SVG_REVIEW_KEYS = [
        'pyW23d+uBPuZp3n0XQ7zNcGOmQlPWVx7LgFY87iBrvo=',
        'yGdLf21+uSR0lMVmZXzkFlo6I60n2V80SewPXXfvYnM=',
    ];

    public const TYPES = [
        'jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg', 'png'=>'image/png', 'gif'=>'image/gif',
        'webp'=>'image/webp', 'avif'=>'image/avif', 'svg'=>'image/svg+xml',
        'mp4'=>'video/mp4', 'webm'=>'video/webm', 'ogv'=>'video/ogg',
    ];

    public static function inspect(string $file, string $ext, bool $includeXml = false, bool $installation = false): ?array
    {
        $mime = self::TYPES[$ext] ?? null;
        if (!$mime || !is_readable($file) || filesize($file) > 50 * 1024 * 1024) return null;
        if (str_starts_with($mime, 'video/')) {
            if ((new \finfo(FILEINFO_MIME_TYPE))->file($file) !== $mime) return null;
            return ['video'=>true, 'mime'=>$mime];
        }
        if ($ext === 'svg') {
            // Only exact copies of reviewed artwork may use animations and embedded styling.
            $xml = filesize($file) <= 524288 ? file_get_contents($file) : false;
            if (!$xml) return null;
            if ($installation && self::reviewedSvg($xml)) {
                if (!preg_match('/<svg\b[^>]*\bwidth="(\d+)"/', $xml, $width)
                    || !preg_match('/<svg\b[^>]*\bheight="(\d+)"/', $xml, $height)) return null;
                $svg = ['width'=>(int)$width[1], 'height'=>(int)$height[1], 'xml'=>$xml];
            } else {
                $svg = self::staticSvg($xml);
            }
            if (!$svg) return null;
            if (!$includeXml) unset($svg['xml']);
            return ['video'=>false, 'mime'=>$mime] + $svg;
        }
        $size = @getimagesize($file);
        if (!$size || $size['mime'] !== $mime || Images::exceedsLimits($size, filesize($file)) || min($size[0],$size[1]) < 1) return null;
        return ['video'=>false, 'mime'=>$mime, 'width'=>$size[0], 'height'=>$size[1]];
    }

    /** A signature covers all bytes before the final comment. Never trust the filename or cache. */
    private static function reviewedSvg(string $xml): bool
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')
            || !preg_match('~<!-- fm-reviewed:([A-Za-z0-9+/]{86}==) -->$~D', $xml, $match)) return false;
        $signature = base64_decode($match[1], true);
        $content = substr($xml, 0, -strlen($match[0]));
        foreach (self::SVG_REVIEW_KEYS as $key) {
            if (sodium_crypto_sign_verify_detached($signature, $content, base64_decode($key, true))) return true;
        }
        return false;
    }

    /** Export only a small, static SVG vocabulary. No scripts, links, external resources or CSS. */
    private static function staticSvg(string $xml): ?array
    {
        if (!class_exists(\DOMDocument::class)) return null;
        if (!$xml || !preg_match('//u', $xml) || str_contains($xml, "\0") || stripos($xml, '<!') !== false) return null;
        $doc = new \DOMDocument();
        if (!@$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype) return null;
        $root = $doc->documentElement;
        if ($root->nodeName !== 'svg' || $root->namespaceURI !== 'http://www.w3.org/2000/svg') return null;
        $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox')));
        $width = (int)($root->getAttribute('width') ?: ($box[2] ?? 0));
        $height = (int)($root->getAttribute('height') ?: ($box[3] ?? 0));
        if (min($width, $height) < 1 || Images::exceedsLimits([$width,$height])) return null;
        foreach ($doc->getElementsByTagName('*') as $node) {
            if ($node->namespaceURI !== $root->namespaceURI || !in_array($node->nodeName,
                ['svg','title','desc','g','path','circle','ellipse','rect','polygon','polyline','line'], true)) return null;
            foreach ($node->attributes as $attr) {
                if (!in_array($attr->nodeName, ['width','height','viewBox','fill','stroke','stroke-width','stroke-linecap',
                    'stroke-linejoin','opacity','fill-rule','fill-opacity','stroke-opacity','transform','d','points',
                    'x','y','cx','cy','x1','y1','x2','y2','r','rx','ry'], true)
                    || !preg_match('/^[a-z0-9 #.,()+%\-]*$/iD', $attr->value) || stripos($attr->value, 'url') !== false) return null;
            }
        }
        if ($doc->getElementsByTagName('*')->length > 4096 || (new \DOMXPath($doc))->query('//processing-instruction()')->length) return null;
        return ['width'=>$width, 'height'=>$height, 'xml'=>$doc->saveXML($root)];
    }

    public static function send(string $file, array $info, bool $thumbnail): never
    {
        $styles = isset($info['xml']) ? " style-src 'unsafe-inline';" : '';
        header("Content-Security-Policy: default-src 'none';$styles sandbox");
        header('Content-Type: ' . $info['mime']);
        if (isset($info['xml'])) {
            echo $info['xml'];
        } elseif (!$info['video'] && $thumbnail) {
            header('Cache-Control: private, no-cache');
            header('Vary: Accept', false);
            $webp = function_exists('imagewebp')
                && preg_match('~(?:^|,)\s*image/webp\s*(?:,|$)~i', $_SERVER['HTTP_ACCEPT'] ?? '') === 1;
            $etag = '"' . ($webp ? 'webp-' : 'png-') . hash_file('sha256', $file) . '"';
            header('ETag: ' . $etag);
            if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) httpResCode(304);
            else Images::thumbnail($file, $info, $webp);
        } else {
            FileStream::send($file, $info['video']);
        }
        exit;
    }
}
