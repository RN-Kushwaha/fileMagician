<?php
declare(strict_types=1);

namespace FileMagician\Core\Http;

use RuntimeException;

/** Only for trusted, build-generated single-block templates. Never accepts request data. */
final class Markup
{
    public const LIMIT = 32768;

    public static function decode(string $encoded, int $size): string
    {
        $data = base64_decode($encoded,true);
        if (!$data || $size < 1 || $size > self::LIMIT || strlen($data) > self::LIMIT) {
            throw new RuntimeException('Invalid template.');
        }
        $html = function_exists('gzinflate') ? gzinflate($data,$size) : self::inflateFixed($data,$size);
        if ($html === false || strlen($html) !== $size) throw new RuntimeException('Invalid template size.');
        return $html;
    }

    /** RFC 1951 sections 3.2.5–6. The builder admits only a single final fixed-Huffman block. */
    public static function inflateFixed(string $data, int $size): string
    {
        if ($data === '' || strlen($data) > self::LIMIT || $size < 1 || $size > self::LIMIT || (ord($data[0]) & 7) !== 3) {
            throw new RuntimeException('Invalid template block.');
        }
        // Codes arrive most-significant bit first, extra length and distance bits in reverse order.
        $bits = '';
        foreach (str_split($data) as $byte) $bits .= strrev(sprintf('%08b',ord($byte)));
        $position = 3;
        $read = static function (int $count, bool $extra = false) use ($bits,&$position): int {
            if (!$count) return 0;
            $part = substr($bits,$position,$count);
            if (strlen($part) !== $count) throw new RuntimeException('Truncated template.');
            $position += $count;
            return bindec($extra ? strrev($part) : $part);
        };

        $html = '';
        while (true) {
            $code = $read(7);
            if ($code < 24) {
                $symbol = 256 + $code;
            } else {
                $code = 2 * $code + $read(1);
                $symbol = match (true) {
                    $code < 192 => $code - 48,
                    $code < 200 => $code + 88,
                    default => 2 * $code + $read(1) - 256,
                };
            }
            if ($symbol === 256) break;
            if ($symbol < 256) {
                if (strlen($html) >= $size) throw new RuntimeException('Oversized template.');
                $html .= chr($symbol);
                continue;
            }

            $index = $symbol - 257;
            $base = [3,4,5,6,7,8,9,10,11,13,15,17,19,23,27,31,35,43,51,59,67,83,99,115,131,163,195,227,258];
            if (!isset($base[$index])) throw new RuntimeException('Invalid template length.');
            $length = $base[$index] + $read($index === 28 ? 0 : max(0,($index >> 2) - 1),true);
            $code = $read(5);
            $extra = max(0,($code >> 1) - 1);
            $distance = $code < 4 ? $code + 1 : ((2 + ($code & 1)) << $extra) + 1 + $read($extra,true);
            if ($distance > strlen($html) || strlen($html) + $length > $size) {
                throw new RuntimeException('Invalid template reference.');
            }
            // A run may overlap the bytes currently being copied.
            for ($i = 0; $i < $length; ++$i) $html .= $html[-$distance];
        }
        if (strlen($html) !== $size) throw new RuntimeException('Incomplete template.');
        return $html;
    }
}
