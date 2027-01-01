<?php
declare(strict_types=1);

namespace FileMagician\Core\Http;

use RuntimeException;

/** Stream selected top-level fields after the controller has released its workspace. */
final class PreviewResponse
{
    private const CHUNK = 3 * 32768; // Base64 padding belongs only on the final block.

    public function __construct(private array $data, private array $fields, private bool $base64 = false) {}

    public function send(): void
    {
        // Validate metadata and text before sending a partial JSON object.
        $parts = [];
        foreach ($this->data as $key=>$value) {
            $prefix = ($parts ? ',' : '{') . json_encode($key, JSON_THROW_ON_ERROR) . ':';
            if (!in_array($key, $this->fields, true) || $value === null) {
                $parts[] = [$prefix . json_encode($value, JSON_THROW_ON_ERROR), null, 0];
                continue;
            }
            if (!$this->base64 && !preg_match('//u', $value)) throw new RuntimeException('Invalid preview text.');
            $length = is_resource($value) ? (fstat($value)['size'] ?? null) : strlen($value);
            if ($length === null) throw new RuntimeException('Cannot read preview.');
            $parts[] = [$prefix, $value, $length];
        }
        foreach ($parts as [$prefix, $value, $length]) {
            echo $prefix;
            if ($value === null) continue;
            echo '"';
            for ($offset = 0; $offset < $length; $offset += $size) {
                $size = min(self::CHUNK, $length - $offset);
                if ($this->base64) {
                    $bytes = is_resource($value) ? stream_get_contents($value, $size) : substr($value, $offset, $size);
                    if ($bytes === false || strlen($bytes) !== $size) {
                        // Fail closed with incomplete JSON rather than presenting a truncated edit.
                        error_log('Incomplete staged preview.');
                        return;
                    }
                    echo str_replace('/', '\\/', base64_encode($bytes));
                } else {
                    // Never split a UTF-8 sequence between calls to json_encode.
                    while ($offset + $size < $length && (ord($value[$offset + $size]) & 0xc0) === 0x80) --$size;
                    echo substr(json_encode(substr($value, $offset, $size), JSON_THROW_ON_ERROR), 1, -1);
                }
            }
            echo '"';
        }
        echo '}';
    }
}
