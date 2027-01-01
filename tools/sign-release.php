<?php
declare(strict_types=1);

use FileMagician\Modules\Server\Services\UpdatePackage;

if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../src/Modules/Server/Services/UpdatePackage.php';

// Keep the private seed out of the build, ZIP, command line and tool output.
$tag = $argv[1] ?? '';
$archive = $argv[2] ?? __DIR__ . '/../dist/fileMagician.zip';
$seed = base64_decode((string)getenv('FM_UPDATE_SIGNING_SEED'), true);
putenv('FM_UPDATE_SIGNING_SEED');
if (!preg_match('/^v?\d+\.\d+\.\d+$/D', $tag) || !$seed || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
    throw new RuntimeException('Expected a release tag and base64 Ed25519 signing seed.');
}
$keys = sodium_crypto_sign_seed_keypair($seed);
sodium_memzero($seed);
$public = sodium_crypto_sign_publickey($keys);
$zip = new ZipArchive();
if ($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true || filesize($archive) > UpdatePackage::MAX_ZIP) {
    throw new RuntimeException('Invalid release archive.');
}
UpdatePackage::identity((string)$zip->getFromName('index.php', UpdatePackage::MAX_ENTRY + 1), $tag, base64_encode($public));
$zip->close();
$message = UpdatePackage::message($tag, $archive);
$signature = sodium_crypto_sign_detached($message, sodium_crypto_sign_secretkey($keys));
sodium_memzero($keys);
if (!sodium_crypto_sign_verify_detached($signature, $message, $public)
    || file_put_contents($archive . '.sig', $signature) !== strlen($signature)) {
    throw new RuntimeException('Could not sign the release.');
}
