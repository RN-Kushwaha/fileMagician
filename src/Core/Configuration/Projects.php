<?php
declare(strict_types=1);

namespace FileMagician\Core\Configuration;

use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\Storage;
use FileMagician\Core\Storage\WorkspacePaths;
use RuntimeException;

/** Resolve an approved project once per request. Paths never come from file operation requests. */
final class Projects
{
    private const LIMIT = 50;
    private static ?array $current = null;

    public static function managed(): bool
    {
        return Config::get('FILEMAGICIAN_PROJECTS') !== false;
    }

    public static function enabled(): bool
    {
        if (self::managed()) return true;
        $file = self::file();
        clearstatcache(true, $file);
        return file_exists($file) || is_link($file);
    }

    public static function id(): ?string { return self::$current['id'] ?? null; }
    public static function slug(): ?string { return self::$current['slug'] ?? null; }
    public static function root(): ?string { return self::$current['root'] ?? null; }
    public static function name(): ?string { return self::$current['name'] ?? null; }
    public static function mode(): string
    {
        if (\FileMagician\Core\Storage\StageLocation::id()) return 'local';
        if (self::$current !== null) return self::effectiveMode(self::$current);
        $mode = self::effectiveMode([]);
        if (self::managed() || !self::enabled()) return $mode;

        // The default workspace can overlap a saved project. Keep its strongest write policy.
        try {
            $root = State::workspace();
            $workspace = ['root'=>realpath($root) ?: $root];
            foreach (self::all() as $project) {
                if (!self::overlaps($workspace, $project)) continue;
                $projectMode = self::effectiveMode($project);
                if ($projectMode === 'readonly') return 'readonly';
                if ($projectMode === 'live') $mode = 'live';
            }
        } catch (RuntimeException) {
            return 'readonly';
        }
        return $mode;
    }

    public static function effectiveMode(array $project): string
    {
        return $project['mode'] ?? (Config::get('FILEMAGICIAN_SAVE_MODE') === 'review'
            || PHP_SAPI !== 'cli-server' || !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
            ? 'live' : 'local');
    }

    public static function modeLabels(): array
    {
        return ['local'=>'Local', 'live'=>'Live', 'readonly'=>'Read-only'];
    }
    public static function version(): ?string
    {
        if (self::$current === null) return null;
        $version = self::$current['id'] . ':' . self::$current['identity'];
        return $version . ':' . self::mode() . (isset(self::$current['rootVersion']) ? ':' . self::$current['rootVersion'] : '');
    }

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^p-[a-f0-9]{32}$/D', $id) === 1;
    }

    public static function validReference(mixed $reference): bool
    {
        return self::validId($reference) || (is_string($reference)
            && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $reference) === 1 && strlen($reference) <= 64);
    }

    public static function findId(mixed $reference, array $projects): ?string
    {
        if (!self::validReference($reference)) return null;
        if (isset($projects[$reference])) return $reference;
        foreach ($projects as $id => $project) {
            if ($project['slug'] === $reference || ($project['legacySlug'] ?? null) === $reference) return $id;
        }
        return null;
    }

    public static function select(mixed $reference): void
    {
        if (!self::validReference($reference)) throw new RuntimeException('Invalid project identifier.', 404);
        $projects = self::all();
        $id = self::findId($reference, $projects);
        if ($id === null) {
            throw new RuntimeException('This project is no longer approved. Open the Projects picker.', 404);
        }
        $project = $projects[$id];
        $identity = self::directoryIdentity($project['root'], self::effectiveMode($project) === 'readonly');
        if ($identity === null || (!self::managed() && ($identity !== $project['identity']
            || !WorkspacePaths::isSiteWorkspace($project['root'], State::projectBoundary())))) {
            throw new RuntimeException('This project folder is no longer available. Review it in the Projects picker.', 409);
        }
        self::$current = ['id'=>$id, 'identity'=>$identity] + $project;
    }

    public static function verifyRoot(string $path): void
    {
        if ($path !== self::root() || self::directoryIdentity($path, self::mode() === 'readonly') !== self::$current['identity']) {
            throw new RuntimeException('This project folder changed. Review it in the Projects picker.', 409);
        }
    }

    public static function all(): array
    {
        if (self::managed()) {
            $configured = json_decode((string) Config::get('FILEMAGICIAN_PROJECTS'), true, 4);
            if (!is_array($configured) || count($configured) > self::LIMIT) self::invalid();
            $projects = [];
            foreach ($configured as $name => $entry) {
                $root = is_array($entry) ? ($entry['root'] ?? null) : $entry;
                $mode = is_array($entry) ? ($entry['mode'] ?? null) : null;
                if (!self::validName($name) || !is_string($root) || !str_starts_with($root, '/') || str_contains($root, "\0")) self::invalid();
                if ($mode !== null && !self::validMode($mode)) self::invalid();
                // Server configuration may use a hosting alias. Bind links to its resolved directory.
                $root = @realpath($root) ?: $root;
                $id = 'p-' . substr(hash('sha256', json_encode([$name, $root], JSON_THROW_ON_ERROR)), 0, 32);
                $projects[$id] = compact('name', 'root');
                if ($mode !== null) $projects[$id]['mode'] = $mode;
            }
        } else {
            $file = self::file();
            clearstatcache(true, $file);
            if (is_link($file)) self::invalid();
            if (!file_exists($file)) return [];
            if (!is_file($file)) self::invalid();
            $json = file_get_contents($file, false, null, 0, 256_001);
            $projects = $json === false ? null : json_decode($json, true, 5);
            if (!is_array($projects) || count($projects) > self::LIMIT) self::invalid();
            foreach ($projects as $id => $project) {
                if (!self::validId($id) || !is_array($project) || !self::validName($project['name'] ?? null)
                    || !is_string($project['root'] ?? null) || !is_string($project['identity'] ?? null)
                    || (array_key_exists('mode',$project) && !self::validMode($project['mode']))
                    || (array_key_exists('rootVersion', $project) && (!is_string($project['rootVersion'])
                        || !preg_match('/^[a-f0-9]{32}$/D', $project['rootVersion'])))) self::invalid();
            }
        }
        // Reserve existing URLs first so generated slugs cannot shadow an alias.
        $reserved = [];
        foreach ($projects as $id => &$project) {
            $suffix = '-' . substr($id, 2, 8);
            if (!isset($project['slug'])) {
                $project['legacySlug'] = self::slugBase($project['name']) . $suffix;
            } elseif (is_string($project['slug']) && str_ends_with($project['slug'], $suffix)) {
                $project['legacySlug'] = $project['slug'];
                unset($project['slug']);
            }
            foreach (['slug', 'legacySlug'] as $key) {
                if (!isset($project[$key])) continue;
                $reference = $project[$key];
                if (!self::validReference($reference) || self::validId($reference) || isset($reserved[$reference])) self::invalid();
                $reserved[$reference] = true;
            }
        }
        unset($project);
        foreach ($projects as &$project) {
            $project['slug'] ??= self::availableSlug($project['name'], $reserved);
            $reserved[$project['slug']] = true;
        }
        unset($project);
        $roots = array_values($projects);
        foreach ($roots as $index => $project) {
            foreach (array_slice($roots, $index + 1) as $other) {
                if (self::conflictingRoots($project, $other)) self::invalid();
            }
        }
        uasort($projects, static fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
        return $projects;
    }

    public static function add(mixed $name, mixed $folder, mixed $mode = null): void
    {
        $projects = self::editable();
        if (count($projects) >= self::LIMIT) throw new RuntimeException('The saved project limit is 50.', 409);
        $project = self::validateEntry($projects, $name, $folder, $mode);
        do {
            $id = 'p-' . bin2hex(random_bytes(16));
        } while (isset($projects[$id]));
        $reserved = array_fill_keys(array_column($projects, 'slug'), true)
            + array_fill_keys(array_column($projects, 'legacySlug'), true);
        $projects[$id] = $project + ['slug'=>self::availableSlug($project['name'], $reserved)];
        self::save($projects);
    }

    public static function revision(array $project): string
    {
        return hash('sha256', json_encode($project, JSON_THROW_ON_ERROR));
    }

    public static function update(mixed $id, mixed $name, mixed $folder, mixed $revision, mixed $mode = null): void
    {
        $projects = self::editable();
        $id = self::findId($id, $projects);
        if ($id === null) throw new RuntimeException('Project not found.', 404);
        $current = $projects[$id];
        if (!is_string($revision) || !hash_equals(self::revision($current), $revision)) {
            throw new RuntimeException('This project changed. Reopen Edit before saving.', 409);
        }
        unset($projects[$id]);
        $updated = self::validateEntry($projects, $name, $folder, $mode ?? ($current['mode'] ?? null));
        if ($updated['root'] === $current['root'] && $updated['identity'] !== $current['identity']) {
            throw new RuntimeException('The approved folder was replaced. Choose a different folder or approve the replacement as a new project.', 409);
        }
        if ($updated['root'] !== $current['root'] || self::effectiveMode($updated) !== self::effectiveMode($current)) {
            // Keep old tabs invalid after a root or mode change, including a switch back.
            $updated['rootVersion'] = bin2hex(random_bytes(16));
        }
        $projects[$id] = $updated + $current;
        self::save($projects);
    }

    private static function validateEntry(array $projects, mixed $name, mixed $folder, mixed $mode): array
    {
        $name = is_string($name) ? trim($name) : null;
        if (!self::validName($name)) throw new RuntimeException('Enter a project name of up to 80 bytes.', 400);
        if ($mode !== null && !self::validMode($mode)) throw new RuntimeException('Choose a project mode.', 400);
        $root = State::projectFolder($folder);
        $identity = self::directoryIdentity($root, $mode === 'readonly');
        if ($identity === null) throw new RuntimeException('Choose an existing writable project folder on the state filesystem.', 400);
        $entry = compact('name', 'root', 'identity');
        if ($mode !== null) $entry['mode'] = $mode;
        foreach ($projects as $project) {
            if ($project['root'] === $root) throw new RuntimeException('This folder is already an approved project.', 409);
            if (strcasecmp($project['name'], $name) === 0) throw new RuntimeException('Use a different project name.', 409);
            if (self::conflictingRoots($project, $entry)) {
                throw new RuntimeException('A read-only project cannot overlap a writable project.', 409);
            }
        }
        return $entry;
    }

    private static function validMode(mixed $mode): bool
    {
        return is_string($mode) && isset(self::modeLabels()[$mode]);
    }

    private static function conflictingRoots(array $first, array $second): bool
    {
        if ((self::effectiveMode($first) === 'readonly') === (self::effectiveMode($second) === 'readonly')) return false;
        return self::overlaps($first, $second);
    }

    private static function overlaps(array $first, array $second): bool
    {
        $left = strtolower(rtrim($first['root'], '/')) . '/';
        $right = strtolower(rtrim($second['root'], '/')) . '/';
        return str_starts_with($left, $right) || str_starts_with($right, $left);
    }

    public static function remove(mixed $id): void
    {
        $projects = self::editable();
        $id = self::findId($id, $projects);
        if ($id === null) throw new RuntimeException('Project not found.', 404);
        unset($projects[$id]);
        self::save($projects);
    }

    private static function directoryIdentity(string $path, bool $readOnly = false): ?string
    {
        if (!str_starts_with($path, '/') || str_contains($path, "\0")) return null;
        clearstatcache(true);
        if (str_contains(strtolower($path), '/.filemagician-stage-') || $path === '/' || @realpath($path) !== $path || !is_dir($path) || !is_readable($path)
            || !is_executable($path) || (!$readOnly && !is_writable($path))) return null;
        $state = State::directory();
        $site = State::siteRoot();
        $directory = @stat($path);
        if (!$directory || $directory['dev'] !== stat($state)['dev']
            || str_starts_with($state . '/', $path . '/') || str_starts_with($path . '/', $state . '/')
            || (str_starts_with($path . '/', FM_PUBLIC . '/') && (!$site || !WorkspacePaths::isSiteWorkspace($path, $site)))) return null;
        return $directory['dev'] . ':' . $directory['ino'];
    }

    private static function validName(mixed $name): bool
    {
        return is_string($name) && trim($name) !== '' && strlen($name) <= 80 && preg_match('/^[^\p{C}]+$/uD', $name) === 1;
    }

    private static function slugBase(string $name): string
    {
        $name = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        return rtrim(substr($name, 0, 48), '-') ?: 'project';
    }

    private static function availableSlug(string $name, array $reserved): string
    {
        $base = self::slugBase($name);
        $slug = $base;
        for ($number = 2; isset($reserved[$slug]) || self::validId($slug); ++$number) {
            $slug = $base . '-' . $number;
        }
        return $slug;
    }

    private static function editable(): array
    {
        if (self::managed()) throw new RuntimeException('Approved projects are managed by the server configuration.', 403);
        return self::all();
    }

    private static function file(): string { return State::directory() . '/projects.json'; }

    /** The dispatcher holds the exclusive workspace configuration lock for picker writes. */
    private static function save(array $projects): void
    {
        $file = self::file();
        $stage = $file . '.' . bin2hex(random_bytes(16));
        $data = json_encode($projects, JSON_THROW_ON_ERROR);
        if (!Storage::replaceStagedFile($stage, $file, $data)) self::invalid();
    }

    private static function invalid(): never
    {
        throw new RuntimeException('The approved project configuration is unavailable.', 503);
    }
}
