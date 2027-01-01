<?php
declare(strict_types=1);

use FileMagician\Modules\Server\Services\UpdateKeys;
use FileMagician\Modules\Server\Services\UpdatePackage;

if (PHP_SAPI !== 'cli') exit;
ini_set('zend.exception_ignore_args', '1');
require __DIR__ . '/update-keys.php';
require __DIR__ . '/../src/Modules/Server/Services/UpdatePackage.php';

$tag = $argv[1] ?? '';
$archive = $argv[2] ?? __DIR__ . '/../dist/fileMagician.zip';
$keys = releaseKeys();
if (!$keys) throw new RuntimeException('Authorize a release key in tools/update-keys.json before signing.');
if (!preg_match('/^v?\d+\.\d+\.\d+$/D', $tag)) throw new RuntimeException('Expected a release tag.');
$zip = new ZipArchive();
if (filesize($archive) > UpdatePackage::MAX_ZIP || $zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
    throw new RuntimeException('Invalid release archive.');
}
UpdatePackage::identity((string)$zip->getFromName('index.php', UpdatePackage::MAX_ENTRY + 1), $tag, $keys);
$zip->close();

// The recovery seed is never used by CI. The release seed must match the reviewed record.
if (!getenv('FM_UPDATE_SIGNING_SEED')) throw new RuntimeException('Set FM_UPDATE_SIGNING_SEED in the release environment.');
$seed = UpdateKeys::decode(getenv('FM_UPDATE_SIGNING_SEED'), SODIUM_CRYPTO_SIGN_SEEDBYTES);
putenv('FM_UPDATE_SIGNING_SEED');
$pair = sodium_crypto_sign_seed_keypair($seed);
sodium_memzero($seed);
if (base64_encode(sodium_crypto_sign_publickey($pair)) !== $keys['release']) {
    throw new RuntimeException('Signing seed does not match the authorized release key.');
}
$signature = sodium_crypto_sign_detached(UpdatePackage::message($tag, $archive), sodium_crypto_sign_secretkey($pair));
sodium_memzero($pair);
$envelope = json_encode($keys + ['signature'=>base64_encode($signature)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
UpdatePackage::verify($archive, $tag, $keys, $envelope);
if (file_put_contents($archive . '.sig', $envelope) !== strlen($envelope)) {
    throw new RuntimeException('Could not save the release signature.');
}
