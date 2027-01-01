<?php
declare(strict_types=1);

use FileMagician\Modules\Server\Services\UpdatePackage;

/**
 * Publish a shared-hosting ZIP and its SHA-256 checksum. Only the compiled
 * entry point, static assets, starter library, server rules and license notices enter the release.
 */
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/bundle.php';
require __DIR__ . '/starter-media.php';
require __DIR__ . '/release-version.php';
require __DIR__ . '/update-keys.php';
chdir(dirname(__DIR__));
if (!extension_loaded('zip')) throw new RuntimeException('Builds require PHP ZIP.');
if (!is_dir('dist') && !mkdir('dist', 0755)) throw new RuntimeException('Cannot create dist.');
$output = 'dist/fileMagician.zip';
$assets = BundleAssets::paths();
$files = ['LICENSE.txt', 'public/.htaccess', 'public/favicon.ico'];
foreach ($assets as $path => $destination) $files[] = 'public/' . $path;

$bundle = new Bundle();
$files[] = 'tools/library.htaccess';
array_push($files, ...starterMedia());

// Include the full notices for the pinned browser dependencies only in the ZIP.
$assetHeaders = file_get_contents(__DIR__ . '/static-assets.htaccess');
if ($assetHeaders === false) throw new RuntimeException('Cannot read static asset cache rules.');
$manifest = json_decode(file_get_contents('package.json'), true, flags: JSON_THROW_ON_ERROR);
$notices = "fileMagician third-party licenses\n";
foreach ($manifest['dependencies'] as $name => $version) {
    $path = "node_modules/$name/LICENSE";
    if ($name === '@fortawesome/free-brands-svg-icons') $path .= '.txt';
    if (realpath($path) !== getcwd() . '/' . $path || !is_file($path)) {
        throw new RuntimeException("Missing or invalid license for $name");
    }
    $text = file_get_contents($path);
    if ($text === false || trim($text) === '') throw new RuntimeException("Cannot read license for $name");
    $notices .= "\n" . str_repeat('=', 72) . "\n$name $version\n\n$text\n";
}

$mailLicense = $bundle->mailLicense();
$notices .= "\n" . str_repeat('=', 72) . "\nPHPMailer (https://github.com/PHPMailer/PHPMailer)\n\n" . $mailLicense;
$program = $bundle->compile($assets);
// Fingerprint the packaged inputs even for tagged releases, for precise bug reports.
$digest = hash_init('sha256');
hash_update($digest, $program);
foreach ($files as $file) {
    if (!is_file($file) || ($fileHash = hash_file('sha256', $file, true)) === false) throw new RuntimeException("Cannot identify release input $file");
    hash_update($digest, "\0" . $file . "\0" . $fileHash);
}
hash_update($digest, $assetHeaders);
hash_update($digest, $notices);
$gitTag = releaseGitTag(getcwd());
$keys = $gitTag === null ? null : releaseKeys();
if ($keys) hash_update($digest, json_encode($keys, JSON_THROW_ON_ERROR));
$buildId = substr(hash_final($digest), 0, 12);
$gitVersion = $gitTag === null ? null : normalizeReleaseVersion($gitTag);
$override = getenv('FM_VERSION');
if ($override !== false && $override !== '') {
    $version = normalizeReleaseVersion($override);
    if ($version === null) throw new RuntimeException('FM_VERSION must be a valid version such as 1.2.3 or 1.2.3-rc.1+build.2.');
    $buildKind = $version === $gitVersion ? 'tag' : 'override';
} elseif ($gitVersion !== null) {
    $version = $gitVersion;
    $buildKind = 'tag';
} else {
    $version = 'dev-' . $buildId;
    $buildKind = 'development';
}
$marker = 'namespace {const FM_PACKAGED=true;';
if (!str_contains($program, $marker)) throw new RuntimeException('Cannot embed release version.');
if ($buildKind !== 'tag') $keys = null;
$inventory = [];
foreach ($assets as $source => $target) $inventory[$target] = hash_file('sha256', 'public/' . $source);
$program = substr_replace($program, 'const FM_VERSION=' . var_export($version, true)
    . ';const FM_BUILD_KIND=' . var_export($buildKind, true) . ';const FM_BUILD_ID=' . var_export($buildId, true)
    . ';const FM_RELEASE_TAG=' . var_export($buildKind === 'tag' ? $gitTag : '', true)
    . ';const FM_UPDATE_KEY=' . var_export($keys['release'] ?? '', true)
    . ';const FM_RECOVERY_KEY=' . var_export($keys['recovery'] ?? '', true)
    . ';const FM_KEY_GENERATION=' . ($keys['generation'] ?? 0)
    . ";const FM_ENTRY_HASH='" . str_repeat('0', 64) . "';const FM_UPDATE_INVENTORY='" . UpdatePackage::inventory($inventory) . "';",
    strpos($program, $marker) + strlen($marker), 0);
$program = UpdatePackage::seal($program);
$stage = tempnam('dist', 'fileMagician-');
if (!$stage) throw new RuntimeException('Cannot stage release.');
try {
    if (file_put_contents($stage, $program) !== strlen($program)) throw new RuntimeException('Could not stage PHP.');
    passthru(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($stage), $status);
    if ($status !== 0) throw new RuntimeException('Generated PHP failed lint.');

    $zip = new ZipArchive();
    if ($zip->open($stage . '.zip', ZipArchive::CREATE | ZipArchive::EXCL) !== true
        || !$zip->addFromString('index.php', $program)
        || !$zip->addFromString('THIRD-PARTY-LICENSES.txt', $notices)) {
        throw new RuntimeException('Cannot create release.');
    }
    if (!$zip->addFromString(BundleAssets::DIRECTORY . '.htaccess', $assetHeaders)) {
        throw new RuntimeException('Could not include static asset cache rules.');
    }
    foreach ($files as $file) {
        $name = str_starts_with($file, 'public/') ? substr($file, 7) : $file;
        if (!is_file($file) || realpath($file) !== getcwd() . '/' . $file) {
            throw new RuntimeException("Invalid release input $file");
        }
        if ($file === 'tools/library.htaccess') {
            $name = 'library/.htaccess';
        } elseif (str_starts_with($file, 'library/builtin/')) {
            $name = 'library/' . substr($file, strlen('library/builtin/'));
        } elseif (isset($assets[$name])) {
            $name = $assets[$name];
        }
        if (!$zip->addFile($file, $name)) throw new RuntimeException("Could not include $file");
    }
    if (!$zip->close()) throw new RuntimeException('Could not finish release.');
    $checksum = hash_file('sha256', $stage . '.zip') . '  fileMagician.zip' . PHP_EOL;
    if (is_file($output . '.sig') && !unlink($output . '.sig')) throw new RuntimeException('Cannot clear stale release signature.');
    if (file_put_contents($stage . '.sha256', $checksum) !== strlen($checksum)
        || !rename($stage . '.zip', $output) || !rename($stage . '.sha256', $output . '.sha256')) {
        throw new RuntimeException('Could not publish ZIP and checksum.');
    }
} finally {
    // Release an open archive before removing its staging path after an error.
    unset($zip);
    foreach ([$stage, $stage . '.zip', $stage . '.sha256'] as $temp) {
        if (is_file($temp)) unlink($temp);
    }
}
echo "Created $output and its SHA-256 checksum. Bundled index.php is ", strlen($program), " bytes.", PHP_EOL;
