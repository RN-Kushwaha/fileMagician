<?php
declare(strict_types=1);

/**
 * Publish a shared-hosting ZIP and its SHA-256 checksum. Only the compiled
 * entry point, static assets and license notices can enter the release.
 */
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/bundle.php';
require __DIR__ . '/release-version.php';
chdir(dirname(__DIR__));
if (!extension_loaded('zip')) throw new RuntimeException('Builds require PHP ZIP.');
if (!is_dir('dist') && !mkdir('dist', 0755)) throw new RuntimeException('Cannot create dist.');
$output = 'dist/fileMagician.zip';
$files = [
    'LICENSE.txt', 'public/.htaccess', 'public/favicon.ico', 'public/favicon-32x32.png',
    'public/favicon-512x512.png', 'public/apple-touch-icon.png', 'public/images/logo.png',
    'public/assets/css/style.css', 'public/assets/js/manager.js', 'public/assets/js/image.js',
];
foreach (['appearance', 'icons', 'shared', 'system', 'systemView', 'api', 'activity', 'settings', 'editor-preferences', 'preferences', 'keybindings', 'panels', 'loading', 'screen', 'sidebar-width', 'not-found', 'office-worker', 'ace-loader', 'ace', 'ace-web', 'ace-code', 'ace-php', 'ext-prompt',
          'worker-css', 'worker-html', 'worker-javascript', 'worker-json', 'worker-php', 'worker-xml', 'worker-yaml', 'workspace-picker',
          'mail', 'database-workspace', 'sidebarResize', 'editorSidebars', 'page-builder', 'builder-preview', 'builder-runtime', 'formReceiver', 'design-library', 'project-notes', 'clipboard', 'download', 'toast'] as $script) {
    $files[] = "public/assets/js/$script.js";
}

foreach (['webp','svg'] as $extension) {
    foreach (glob(__DIR__ . '/../src/Pages/placeholders/*.' . $extension) as $asset) {
        $files[] = 'public/assets/img/' . basename($asset);
    }
}
$files[] = 'public/assets/video/studio-reel.webm';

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

$mailLicense = file_get_contents('vendor/php/phpmailer/phpmailer/LICENSE');
if (!$mailLicense) throw new RuntimeException('Cannot read the PHPMailer license.');
$notices .= "\n" . str_repeat('=', 72) . "\nPHPMailer (https://github.com/PHPMailer/PHPMailer)\n\n" . $mailLicense;
$program = (new Bundle())->compile();
// Fingerprint the packaged inputs even for tagged releases, for precise bug reports.
$digest = hash_init('sha256');
hash_update($digest, $program);
foreach ($files as $file) {
    if (!is_file($file) || ($fileHash = hash_file('sha256', $file, true)) === false) throw new RuntimeException("Cannot identify release input $file");
    hash_update($digest, "\0" . $file . "\0" . $fileHash);
}
hash_update($digest, $assetHeaders);
hash_update($digest, $notices);
$buildId = substr(hash_final($digest), 0, 12);
$gitTag = releaseGitTag(getcwd());
$gitVersion = $gitTag === null ? null : normalizeReleaseVersion($gitTag);
$override = getenv('FILEMAGICIAN_VERSION');
if ($override !== false && $override !== '') {
    $version = normalizeReleaseVersion($override);
    if ($version === null) throw new RuntimeException('FILEMAGICIAN_VERSION must be a valid version such as 1.2.3 or 1.2.3-rc.1+build.2.');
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
$program = str_replace($marker, $marker . 'const FM_VERSION=' . var_export($version, true)
    . ';const FM_BUILD_KIND=' . var_export($buildKind, true) . ';const FM_BUILD_ID=' . var_export($buildId, true)
    . ';const FM_RELEASE_TAG=' . var_export($buildKind === 'tag' ? $gitTag : '', true) . ';', $program);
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
    $assetDirectory = 'assets/' . $buildId . '/';
    if (!$zip->addFromString($assetDirectory . '.htaccess', $assetHeaders)) {
        throw new RuntimeException('Could not include static asset cache rules.');
    }
    foreach ($files as $file) {
        $name = str_starts_with($file, 'public/') ? substr($file, 7) : $file;
        if (!is_file($file) || realpath($file) !== getcwd() . '/' . $file) {
            throw new RuntimeException("Invalid release input $file");
        }
        if (str_starts_with($name, 'assets/')) {
            $name = $assetDirectory . substr($name, 7);
        } elseif (str_ends_with($name, '.png')) {
            $name = $assetDirectory . 'img/' . basename($name);
        }
        if (!$zip->addFile($file, $name)) throw new RuntimeException("Could not include $file");
    }
    if (!$zip->close()) throw new RuntimeException('Could not finish release.');
    $checksum = hash_file('sha256', $stage . '.zip') . '  fileMagician.zip' . PHP_EOL;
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
echo "Created $output and its SHA-256 checksum.", PHP_EOL;
