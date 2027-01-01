<?php
declare(strict_types=1);

namespace FileMagician\Modules\Server\Services;

use RuntimeException;

/** A recovery signature delegates release signing to one key at a numbered generation. */
final class UpdateKeys
{
    public static function message(int $generation, string $release): string
    {
        return "fileMagician release key v1\n$generation\n$release\n";
    }

    public static function decode(mixed $value, int $length): string
    {
        $bytes = is_string($value) ? base64_decode($value, true) : false;
        if ($bytes === false || strlen($bytes) !== $length || base64_encode($bytes) !== $value) {
            throw new RuntimeException('Invalid update key or signature encoding.', 409);
        }
        return $bytes;
    }

    /** Only initial offline setup and local release tools may start without installed trust. */
    public static function validate(array $keys, ?array $installed = null): void
    {
        $generation = $keys['generation'] ?? null;
        $root = self::decode($keys['recovery'] ?? null, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        $release = self::decode($keys['release'] ?? null, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        $proof = self::decode($keys['authorization'] ?? null, SODIUM_CRYPTO_SIGN_BYTES);
        if (count($keys) !== 4 || $root === $release || !is_int($generation) || $generation < 1 || $generation > 999999999) {
            throw new RuntimeException('Invalid release key record.', 409);
        }
        if ($installed !== null) {
            $sameKey = $keys['release'] === $installed['release'];
            if ($keys['recovery'] !== $installed['recovery']
                || ($sameKey ? $generation !== $installed['generation'] : $generation <= $installed['generation'])) {
                throw new RuntimeException('Untrusted release key or generation.', 409);
            }
        }
        if (!sodium_crypto_sign_verify_detached($proof, self::message($generation, $keys['release']), $root)) {
            throw new RuntimeException('Invalid release key authorization.', 409);
        }
    }
}
