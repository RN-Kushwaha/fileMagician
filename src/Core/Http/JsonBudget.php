<?php
declare(strict_types=1);

namespace FileMagician\Core\Http;

use RuntimeException;

/** Limit container and member allocations before json_decode expands compact inputs. */
final class JsonBudget
{
    public static function check(string $json, int $limit): void
    {
        if (strlen($json) <= $limit || substr_count($json, ',') + substr_count($json, '[') + substr_count($json, '{') <= $limit) return;
        // Ignore punctuation inside strings, including escaped quotes. Syntax and depth
        // remain the responsibility of the JSON decoder.
        $quoted = false;
        for ($i = 0, $end = strlen($json); $i < $end; ++$i) {
            $i += strcspn($json, $quoted ? '"\\' : '"[{,', $i);
            if ($i >= $end) break;
            if ($json[$i] === '"') $quoted = !$quoted;
            elseif ($quoted) ++$i;
            elseif (--$limit < 0) throw new RuntimeException('Too many JSON elements.', 413);
        }
    }
}
