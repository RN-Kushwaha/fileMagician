<?php
declare(strict_types=1);

namespace FileMagician\Core\Http;

/** Only successful folder and source control listings are eligible. Never mix credentials or CSRF tokens into this response. */
final class FolderResponse
{
    public static function send(string $json): void
    {
        if (strlen($json) < 2048 || headers_sent() || ini_get('zlib.output_compression')
            || in_array('ob_gzhandler', ob_list_handlers(), true)) {
            echo $json;
            return;
        }
        header('Vary: Accept-Encoding', false);
        foreach (self::encodings($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '') as $encoding) {
            if ($encoding === 'br' && function_exists('brotli_compress')) {
                $compressed = brotli_compress($json, 3);
            } elseif ($encoding === 'gzip' && function_exists('gzencode')) {
                $compressed = gzencode($json, 3);
            } else continue;
            if (is_string($compressed) && strlen($compressed) < strlen($json)) {
                header('Content-Encoding: ' . $encoding);
                echo $compressed;
                return;
            }
        }
        echo $json;
    }

    public static function encodings(string $accept): array
    {
        $weights = [];
        foreach (explode(',', strtolower($accept)) as $item) {
            if (preg_match('/^\s*(br|gzip|identity|\*)\s*(?:;\s*q=(0(?:\.\d{0,3})?|1(?:\.0{0,3})?))?\s*$/D', $item, $m)) {
                $weights[$m[1]] = (float)($m[2] ?? 1);
            }
        }
        $choices = [];
        foreach (['br','gzip'] as $encoding) {
            $weight = $weights[$encoding] ?? $weights['*'] ?? 0;
            if ($weight > 0 && $weight >= ($weights['identity'] ?? 0)) $choices[$encoding] = $weight;
        }
        arsort($choices);
        return array_keys($choices);
    }
}
