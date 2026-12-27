<?php
declare(strict_types=1);

// Vite embeds the linked receiver template. Only the schema varies at export time.
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/bundle.php';
chdir(dirname(__DIR__));
$bundle = new Bundle();
$receiver = $bundle->receiver();
$license = $bundle->mailLicense();
$tools = array_filter(get_included_files(), static fn(string $file): bool => str_starts_with($file, __DIR__ . '/'));
echo json_encode([
    'receiver' => $receiver,
    'license' => $license,
    'inputs' => ['composer.json', 'composer.lock', ...$tools, ...$bundle->inputs()],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
