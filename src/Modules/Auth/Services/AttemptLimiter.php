<?php
declare(strict_types=1);

namespace FileMagician\Modules\Auth\Services;

use FileMagician\Core\Configuration\SettingsRepository;
use FileMagician\Core\Storage\State;

final class AttemptLimiter
{
    /** Serialize the check and update across cookies. Null means the window is full. */
    public static function attempt(string $name, ?callable $verify = null): ?bool
    {
        $lock = State::lock('attempts.lock');
        try {
            $now = time();
            $attempts = SettingsRepository::read($name) ?? [];
            $attempts = array_values(array_filter($attempts, static fn($at) => $at > $now - 300));
            if (count($attempts) >= 5) {
                header('Retry-After: ' . ($attempts[0] + 300 - $now));
                http_response_code(429);
                return null;
            }
            $ok = $verify && $verify();
            $attempts[] = $now;
            SettingsRepository::save($name, $ok ? [] : $attempts);
            return $ok;
        } finally {
            fclose($lock);
        }
    }
}
