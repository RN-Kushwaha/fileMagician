<?php
declare(strict_types=1);

use FileMagician\Modules\Server\Services\UpdateKeys;

// Run on the offline recovery machine with the latest reviewed public key record.
if (PHP_SAPI !== 'cli') exit;
ini_set('zend.exception_ignore_args', '1');
require __DIR__ . '/update-keys.php';

$path = realpath($argv[1] ?? '');
$release = $argv[2] ?? '';
if ($argc !== 3 || !$path || !is_file($path) || str_starts_with(strtolower($path), strtolower(dirname(__DIR__) . '/'))
    || filesize($path) !== 44 || (fileperms($path) & 0077)) {
    throw new RuntimeException('Usage: php tools/authorize-update-key.php /private/recovery.seed RELEASE_PUBLIC_KEY (owner-only seed file outside checkout)');
}
$public = UpdateKeys::decode($release, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
$current = releaseKeys();
$generation = ($current['generation'] ?? 0) + 1;
$seed = UpdateKeys::decode(file_get_contents($path), SODIUM_CRYPTO_SIGN_SEEDBYTES);
if (hash_equals($seed, $public)) throw new RuntimeException('Expected the release public key.');
$pair = sodium_crypto_sign_seed_keypair($seed);
sodium_memzero($seed);
$recovery = base64_encode(sodium_crypto_sign_publickey($pair));
$authorization = base64_encode(sodium_crypto_sign_detached(
    UpdateKeys::message($generation, $release), sodium_crypto_sign_secretkey($pair)
));
sodium_memzero($pair);
$keys = compact('recovery', 'release', 'generation', 'authorization');
UpdateKeys::validate($keys, $current);
$json = json_encode($keys, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
$temp = tempnam(__DIR__, 'update-keys-');
if (!$temp || file_put_contents($temp, $json) !== strlen($json) || !rename($temp, __DIR__ . '/update-keys.json')) {
    throw new RuntimeException('Could not save public keys.');
}
echo "Authorized release key generation $generation in tools/update-keys.json. Review and commit only the public record.\n";
