<?php
declare(strict_types=1);

// Run once on a trusted machine. Never print the signing seed or write it inside the repository.
if (PHP_SAPI !== 'cli') exit;
umask(0077);
$path = $argv[1] ?? '';
$dir = realpath(dirname($path));
$root = realpath(__DIR__ . '/..');
if (!$dir || !str_starts_with($path, '/') || str_starts_with(strtolower($dir . '/'), strtolower($root . '/'))
    || !is_dir($dir) || ($file = @fopen($dir . '/' . basename($path), 'xb')) === false) {
    throw new RuntimeException('Choose a new file outside the checkout using an absolute path.');
}
$seed = random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES);
$public = sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed));
$encoded = base64_encode($seed);
sodium_memzero($seed);
if (fwrite($file, $encoded) !== strlen($encoded) || !fsync($file)) throw new RuntimeException('Cannot save the signing seed.');
fclose($file);
sodium_memzero($encoded);
echo base64_encode($public), PHP_EOL;
