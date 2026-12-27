<?php
declare(strict_types=1);

namespace FileMagician\Modules\Mail\Providers;

use RuntimeException;

final class TemplateLink
{
    // Only inspect the original block. Rendered URLs can contain private answers or tokens.
    public static function check(array $block): string
    {
        $target = $block['url'] ?? '';
        if (!in_array($block['type'] ?? '', ['logo','image','button','social','footer'], true)
            || !PublicHttps::valid($target) || strpbrk($target, '?{}') !== false) {
            throw new RuntimeException('Choose a static public HTTPS URL without query parameters or fragments.',400);
        }
        $curl = PublicHttps::open($target);
        if (!$curl || !curl_setopt_array($curl, [CURLOPT_NOBODY=>true, CURLOPT_RETURNTRANSFER=>true])
            || curl_exec($curl) === false) {
            throw new RuntimeException('Could not verify this URL. Check public DNS, TLS and PHP cURL support.',503);
        }
        return self::result((int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE),
            (string)curl_getinfo($curl,CURLINFO_CONTENT_TYPE), in_array($block['type'], ['logo','image'],true));
    }

    public static function result(int $status, string $mime, bool $image): string
    {
        $label = match (true) {
            $status === 404 || $status === 410 => 'Broken link',
            $status >= 300 && $status < 400 => 'Redirect. Check the destination manually',
            $status < 200 || $status >= 300 => 'Could not verify with HEAD',
            $image && stripos($mime,'image/') !== 0 => 'Expected an image. Check the content type',
            default => 'Reachable',
        };
        return $label . ' (HTTP ' . $status . ').';
    }
}
