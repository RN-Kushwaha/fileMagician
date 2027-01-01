<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Repositories;

use RuntimeException;

/** Store connection profiles in authenticated ciphertext in private installation state. */
final class ConnectionStore
{
    public static function profiles(): array
    {
        return DatabaseVault::readAll('database-connections');
    }

    public static function add(#[\SensitiveParameter] array $profile): string
    {
        $id = 'saved-' . bin2hex(random_bytes(16));
        DatabaseVault::change('database-connections',static function (array $profiles) use ($id, $profile): array {
            if (count($profiles) >= 32) throw new RuntimeException('This installation supports up to 32 saved connections.', 413);
            $profiles[$id] = $profile;
            return $profiles;
        });
        return $id;
    }

    public static function update(string $id, string $revision, #[\SensitiveParameter] array $profile): void
    {
        DatabaseVault::change('database-connections',static function (array $profiles) use ($id, $revision, $profile): array {
            $current = $profiles[$id] ?? throw new RuntimeException('Connection unavailable.', 404);
            if (self::revision($current) !== $revision) {
                throw new RuntimeException('This connection changed. Reopen the form and try again.', 409);
            }
            $profiles[$id] = $profile + ['revision'=>bin2hex(random_bytes(16))];
            return $profiles;
        });
    }

    public static function remove(string $id): void
    {
        DatabaseVault::change('database-connections',static function (array $profiles) use ($id): array {
            if (!isset($profiles[$id])) throw new RuntimeException('Connection unavailable.', 404);
            unset($profiles[$id]);
            return $profiles;
        });
    }

    public static function revision(#[\SensitiveParameter] array $profile): string
    {
        return $profile['revision'] ?? 'initial';
    }
}
