<?php
declare(strict_types=1);

/** Map public source paths to ZIP paths once, before linking the PHP templates. */
final class BundleAssets
{
    public const DIRECTORY = 'assets/';

    public static function paths(): array
    {
        $json = @file_get_contents('public/assets/.build.json');
        $inventory = $json === false ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!isset($inventory['css/style.css'], $inventory['js/manager.js'])) {
            throw new RuntimeException('Run the frontend build first.');
        }
        $paths = [];
        foreach ($inventory as $name => $hash) {
            $source = self::DIRECTORY . $name;
            $file = 'public/' . $source;
            if (!preg_match('~^(?:css/style\.css|js/(?:[a-zA-Z0-9_-]+|fm-[a-zA-Z0-9_-]+\.[a-f0-9]{16})\.js)$~D', $name)
                || realpath($file) !== getcwd() . '/' . $file || !is_file($file) || hash_file('sha256', $file) !== $hash) {
                throw new RuntimeException("Invalid or stale frontend asset $name. Rebuild the frontend.");
            }
            // Vite already linked scripts referenced by other scripts.
            $paths[$source] = self::DIRECTORY . (preg_match('/\.[a-f0-9]{16}\.js$/D', $name)
                ? $name : self::fingerprint($name, $hash));
        }
        foreach (['favicon-32x32.png', 'favicon-512x512.png', 'apple-touch-icon.png', 'images/logo.png'] as $source) {
            $file = 'public/' . $source;
            if (realpath($file) !== getcwd() . '/' . $file || !is_file($file) || !($hash = hash_file('sha256', $file))) {
                throw new RuntimeException("Invalid image asset $source");
            }
            $paths[$source] = self::DIRECTORY . self::fingerprint('img/' . basename($source), $hash);
        }
        return $paths;
    }

    private static function fingerprint(string $path, string $digest): string
    {
        $path = dirname($path) . '/fm-' . basename($path);
        $dot = strrpos($path, '.');
        return substr($path, 0, $dot) . '.' . substr($digest, 0, 16) . substr($path, $dot);
    }
}
