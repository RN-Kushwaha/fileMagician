<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

/** Each engine owns validation, connection setup and native database operations. */
interface DatabaseAdapter
{
    public const SQL_TIMEOUT = 1800;

    public static function profile(#[\SensitiveParameter] array $input, bool $environment = false): array;
    public static function browse(#[\SensitiveParameter] array $profile, string $operation, array $input = []): array;
}
