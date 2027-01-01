<?php
declare(strict_types=1);

namespace FileMagician\Core\Storage;

use FileMagician\Core\Configuration\Projects;
use RuntimeException;

/** Resolve an opaque staging ID only within its approved live project. */
final class StageLocation
{
    private static ?array $selected = null;
    public const ROUTES = ['manager','assistant','files','uploads','download','image','imageNew','server','activity','source','session','updates','logout','settings'];

    public static function id(): ?string { return self::$selected['id'] ?? null; }
    public static function version(): string { return self::$selected['version']; }
    public static function name(): ?string { return self::$selected['name'] ?? null; }
    public static function root(): ?string { return self::$selected['root'] ?? null; }

    public static function projectState(): string { return self::$selected['scope']; }
    public static function policy(): string { return self::$selected['policy'] ?? ''; }
    public static function live(): string { return self::$selected['live']; }

    public static function scope(string $root): string
    {
        $stat = @stat($root);
        if (!$stat || $root === '/' || !is_dir($root) || realpath($root) !== $root) {
            throw new RuntimeException('The live project folder is unavailable.', 409);
        }
        if ($link = ActiveRelease::link()) {
            if ($root !== ActiveRelease::target($link)) throw new RuntimeException('Active release changed.', 409);
            return State::directory() . '/releases-' . hash('sha256', 'static:' . $link);
        }
        return State::directory() . '/releases-' . hash('sha256', json_encode([
            Projects::id(), $root, $stat['dev'], $stat['ino']
        ], JSON_THROW_ON_ERROR));
    }

    public static function destination(string $scope, string $id): string
    {
        self::validate($id);
        $root = dirname(State::directory()) . '/.filemagician-stage-' . hash('sha256', $scope . '/' . $id);
        State::assertPrivate($root);
        return $root;
    }

    public static function validate(mixed $id): void
    {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new RuntimeException('Unknown workspace or release.', 404);
        }
    }

    public static function identity(string $path): string
    {
        clearstatcache(true);
        $stat = @lstat($path);
        if (!$stat || realpath($path) !== $path || !is_dir($path) || $stat['dev'] !== stat(State::directory())['dev']) {
            throw new RuntimeException('The staging directory is missing or has been replaced.', 409);
        }
        return $stat['dev'] . ':' . $stat['ino'];
    }

    public static function select(mixed $id, string $route): void
    {
        self::validate($id);
        if (!in_array($route, self::ROUTES, true)
            || ($route === 'settings' && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['section'] ?? '') !== 'backup')
            || Projects::mode() === 'readonly'
            || (Projects::managed() && !Projects::id())) {
            throw new RuntimeException('This operation is unavailable in staging.', 403);
        }
        $live = State::workspace();
        State::assertWorkspaceSelection($live);
        $scope = self::scope(realpath($live) ?: '');
        $file = "$scope/stage-$id.json";
        if (realpath($file) !== $file || !is_file($file)) throw new RuntimeException('Staging workspace unavailable.', 404);
        $meta = json_decode(file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
        $root = self::destination($scope, $id);
        if ($meta['status'] !== 'ready' || $meta['id'] !== $id || self::identity($root) !== $meta['identity']) {
            throw new RuntimeException('Staging workspace changed. Reopen Releases.', 409);
        }
        self::$selected = ['root'=>$root, 'scope'=>$scope, 'live'=>realpath($live)] + $meta;
    }

    public static function verify(string $path): void
    {
        if ($path !== self::root() || self::identity($path) !== self::$selected['identity']) {
            throw new RuntimeException('The staging workspace changed.', 409);
        }
    }
}
