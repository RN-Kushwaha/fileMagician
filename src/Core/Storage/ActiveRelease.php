<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

use FileMagician\Core\Configuration\Config;
use FileMagician\Core\Configuration\Projects;
use RuntimeException;

/** A host must explicitly opt in to a dedicated, static document-root link. */
final class ActiveRelease
{
    public static function link(): ?string
    {
        $link = Config::get('FILEMAGICIAN_RELEASE_LINK');
        if (!$link || Projects::id() || Projects::managed()) return null;
        if ($link !== State::workspaceOverride() || basename($link) !== 'current' || dirname($link) === '/'
            || realpath(dirname($link)) !== dirname($link) || !is_link($link)) {
            throw new RuntimeException('Check the configured static release link.', 503);
        }
        return $link;
    }

    /** Invalidate old tabs even when rollback returns to the same directory. */
    public static function version(string $link): string
    {
        $file = State::directory() . '/active-' . hash('sha256', $link);
        if (is_link($file)) throw new RuntimeException('Invalid active release state.', 503);
        $generation = is_file($file) ? file_get_contents($file) : '';
        if ($generation === false) throw new RuntimeException('Cannot read the active release state.', 503);
        return 'release:' . self::target($link) . ':' . $generation;
    }

    public static function invalidate(string $link): void
    {
        $file = State::directory() . '/active-' . hash('sha256', $link);
        if (!Storage::replaceStagedFile($file . '.' . bin2hex(random_bytes(12)), $file, bin2hex(random_bytes(16)), 0600)) {
            throw new RuntimeException('Cannot refresh active release state.', 503);
        }
    }

    public static function target(string $link): string
    {
        clearstatcache(true);
        $root = realpath($link);
        $versions = dirname($link) . '/versions';
        State::assertPrivate($versions);
        if (!is_link($link) || realpath($versions) !== $versions || !$root || dirname($root) !== $versions || !is_dir($root)
            || !preg_match('/^[a-zA-Z0-9_-]+$/D', basename($root))
            || WorkspacePaths::inside(State::directory(), $versions)
            || WorkspacePaths::inside($versions, State::directory())
            || stat($root)['dev'] !== stat(State::directory())['dev']) {
            throw new RuntimeException('The active static directory cannot be verified.', 503);
        }
        return $root;
    }
}
