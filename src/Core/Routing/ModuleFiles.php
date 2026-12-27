<?php
declare(strict_types=1);

namespace FileMagician\Core\Routing;

use RuntimeException;

/** Development and release builds discover the same trusted source files in stable order. */
final class ModuleFiles
{
    public static function routes(): array
    {
        return self::discover('Modules/*/routes.php');
    }

    public static function components(): array
    {
        return self::discover('Shared/Components/*.php', 'Modules/*/Views/Components/*.php');
    }

    private static function discover(string ...$patterns): array
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        foreach ($patterns as $pattern) {
            $matches = glob("$root/$pattern");
            if ($matches === false) throw new RuntimeException("Cannot discover $pattern.");
            foreach ($matches as $file) {
                if (!is_file($file) || realpath($file) !== $file) throw new RuntimeException("Invalid module source $file.");
                $files[] = $file;
            }
        }
        sort($files, SORT_STRING);
        return $files;
    }
}
