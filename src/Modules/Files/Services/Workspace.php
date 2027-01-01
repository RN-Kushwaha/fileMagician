<?php
declare(strict_types=1);

/**
 * Resolve relative file IDs inside one workspace. Validate each path component
 * and coordinate reads, staged writes and history through Storage.
 */
namespace FileMagician\Modules\Files\Services;

use FileMagician\Core\Configuration\Config;
use FileMagician\Core\Storage\MediaCatalogCache;
use FileMagician\Core\Storage\RecoveryWorkspace;
use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\Storage;
use FileMagician\Core\Storage\WorkspacePaths;
use FileMagician\Modules\Archives\Services\ArchiveExtractor;
use FileMagician\Modules\Images\Services\Images;
use RuntimeException;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

final class Workspace implements RecoveryWorkspace
{
    private const PAGE_SIZE = 2048;
    private const BROWSE_LIMIT = 20000;
    private const FOLDER_LIMIT = 5000;
    // Reuse identical display metadata in this request only. Always restat before lookup.
    private array $displayInfo = [];
    private array $directoryCounts = [];
    private readonly string $root;
    private readonly array $applicationPaths;
    private readonly array $mediaRoots;
    public readonly Storage $storage;

    /** A move can affect both the source and the destination, even when a whole folder moves. */
    public function changed(string ...$ids): void
    {
        foreach ($this->mediaRoots as $root) {
            foreach ($ids as $id) {
                $path = strtolower(rtrim($this->root . '/' . $id, '/'));
                if (WorkspacePaths::inside($path, strtolower($root)) || WorkspacePaths::inside(strtolower($root), $path)) {
                    MediaCatalogCache::invalidate($root);
                    break;
                }
            }
        }
    }

    public static function configured(bool $readOnly = false, bool $wait = true): self
    {
        $root = State::workspace();
        State::assertWorkspaceSelection($root);
        return new self($root, $readOnly, $wait);
    }

    public const TEXT = [
        'txt','text','svg','md','markdown','ts','js','mjs','json','css','scss','sass','less','html','htm','xml','yml',
        'yaml','c','cpp','h','sql','pgsql','log','py','rb','pl','asp','aspx','java','htaccess',
        'sh','php','blade','tmpl','twig','env','csv',
    ];

    public function __construct(string $root, bool $readOnly = false, bool $wait = true)
    {
        $path = realpath($root);
        if (!$path || !is_dir($path)) {
            throw new RuntimeException('Configure an existing workspace directory.');
        }
        if (WorkspacePaths::isPrivateFormPath($path)) throw new RuntimeException('Private form storage is unavailable as a workspace.', 403);
        $this->root = $path;
        $this->applicationPaths = array_map('strtolower', WorkspacePaths::applicationPaths($path));
        // Use discovery's canonical paths before a move or delete can remove the root.
        $roots = [$path . '/library'];
        if (!defined('FM_PACKAGED')) $roots[] = State::project() . '/library/builtin';
        $shared = Config::get('FM_LIBRARY');
        if ($shared && ($canonical = realpath($shared)) && $canonical !== '/') $roots[] = $canonical;
        $this->mediaRoots = array_unique($roots);
        // Verified read-only POST handlers can share the lock. Storage still upgrades for recovery.
        $write = !$readOnly && (PHP_SAPI === 'cli' || $_SERVER['REQUEST_METHOD'] !== 'GET');
        $this->storage = new Storage($path, $write, $wait);
        if (is_file($this->storage->journal())) {
            (new ArchiveExtractor($this))->rollback();
        }
        if ($this->storage->batchPending()) (new PublishBatch($this))->recover();
        if ($write) {
            $this->storage->cleanup();
            (new PublishBatch($this))->cleanup();
        }
    }

    private function isApplicationPath(string $path, bool $includeParents = false): bool
    {
        if (WorkspacePaths::isPrivateFormPath($path) || WorkspacePaths::isApplicationAsset($path)) return true;
        $path = strtolower($path);
        foreach ($this->applicationPaths as $protected) {
            if (WorkspacePaths::inside($path, $protected)
                || ($includeParents && WorkspacePaths::inside($protected, $path))) return true;
        }
        return false;
    }

    private function protectApplication(string $path, bool $includeParents = false): void
    {
        if ($this->isApplicationPath($path, $includeParents)) {
            throw new RuntimeException('This item is part of the fileMagician installation.', 403);
        }
    }

    /** Resolve an existing ID one segment at a time so no parent can redirect through a symlink. */
    public function path(string $id): string
    {
        if (substr_count($id, '/') >= 32 || strlen($id) > 2048) {
            throw new RuntimeException('Path too deep or long.', 413);
        }
        $path = $this->root;
        if ($id === '' || $id === '/') {
            return $path;
        }
        foreach (explode('/', $id) as $part) {
            WorkspacePaths::checkName($part);
            $path .= DIRECTORY_SEPARATOR . $part;
            if (is_link($path)) {
                throw new RuntimeException('Symbolic links are not supported.', 400);
            }
        }
        $real = realpath($path);
        if (!$real || !WorkspacePaths::inside($real, $this->root)) {
            throw new RuntimeException('Item not found.', 404);
        }
        $this->protectApplication($real);
        return $real;
    }

    public function file(string $id): string
    {
        $path = $this->path($id);
        if (!is_file($path)) {
            throw new RuntimeException('File not found.', 404);
        }
        return $path;
    }

    public function child(string $parent, string $name): string
    {
        WorkspacePaths::checkName($name);
        $id = trim($parent, '/') === '' ? $name : $parent . '/' . $name;
        if (substr_count($id, '/') >= 32 || strlen($id) > 2048) throw new RuntimeException('Path limit reached.', 413);
        return $id;
    }

    /**
     * Resolve the parent once per search directory. Only direct, canonical children
     * with a non-following stat are eligible. Even skipped entries consume scan budget.
     */
    public function scanChildren(string $id): iterable
    {
        $dir = $this->path($id);
        foreach (self::directoryNames($dir) as $name) {
            try {
                $child = $this->child($id, $name);
            } catch (RuntimeException $error) {
                if (!in_array($error->getCode(), [400,413], true)) throw $error;
                yield null;
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            $stat = @lstat($path);
            if (!$stat || !in_array($stat['mode'] & 0170000, [0100000,0040000], true)
                || $this->isApplicationPath($path) || realpath($path) !== $path) {
                yield null;
                continue;
            }
            yield [$child, $path, $stat];
        }
    }

    /** Iterate visible names without building a second tree for backups. */
    public function names(string $id): iterable
    {
        $dir = $this->path($id);
        if (!is_dir($dir)) throw new RuntimeException('Expected a folder.', 400);
        foreach ($this->visibleNames($dir) as $name) {
            if (in_array(@filetype($dir . '/' . $name), ['file', 'dir'], true)) yield $name;
        }
    }

    private function visibleNames(string $dir): iterable
    {
        foreach (self::directoryNames($dir) as $name) {
            if (!in_array(strtolower($name), ['.git', '.gitkeep'], true)
                && !$this->isApplicationPath($dir . '/' . $name)) yield $name;
        }
    }

    private static function directoryNames(string $dir): iterable
    {
        $handle = opendir($dir);
        if (!$handle) throw new RuntimeException('Cannot open directory.', 403);
        try {
            while (($name = readdir($handle)) !== false) {
                if ($name !== '.' && $name !== '..') yield $name;
            }
        } finally {
            closedir($handle);
        }
    }

    private function node(string $id, string $dir, string $name, bool $details, bool $compact): ?array
    {
        $path = $dir . '/' . $name;
        if ($details) {
            $stat = @lstat($path);
            if (!$stat) return null;
            $type = $stat['mode'] & 0170000;
            if ($type !== 0100000 && $type !== 0040000) return null;
            $folder = $type === 0040000;
        } else {
            $type = @filetype($path);
            if ($type !== 'file' && $type !== 'dir') return null;
            $folder = $type === 'dir';
        }
        $node = [
            'id'=>$this->child($id, $name), 'text'=>$name, 'children'=>$folder,
            'type'=>$folder ? 'default' : 'file',
        ];
        if ($details) {
            if ($compact) {
                $key = $stat['mode'] . ':' . $stat['size'] . ':' . $stat['ctime'] . ':' . $stat['mtime'];
                $info = $this->displayInfo[$key] ?? self::describeStat($node['id'], $stat, true);
                if (count($this->displayInfo) < 256) $this->displayInfo[$key] = $info;
                $node['metadata'] = $info;
            } else {
                $node['metadata'] = self::describeStat($node['id'], $stat, false);
            }
            if (!$folder && Images::supports($name) && Images::inspect($this->file($node['id']))) {
                $node['thumbnail'] = true;
            }
        }
        return $node;
    }

    /** Bind continuation pages to the sorted name set. Recheck access and file types on each read. */
    public function page(string $id, bool $details, mixed $page, mixed $snapshot): array
    {
        if (!is_string($page) || !preg_match('/^(?:0|[1-9][0-9]{0,2})$/D', $page)
            || (int)$page * self::PAGE_SIZE >= self::BROWSE_LIMIT) {
            throw new RuntimeException('Invalid folder page.', 400);
        }
        $offset = (int)$page * self::PAGE_SIZE;
        $dir = $this->path($id);
        if (!is_dir($dir)) throw new RuntimeException('Expected a folder.', 400);
        $names = [];
        foreach ($this->visibleNames($dir) as $name) {
            if (count($names) >= self::BROWSE_LIMIT) throw new RuntimeException('Folder exceeds 20,000 entries.', 413);
            $names[] = $name;
        }
        $result = ['name'=>basename($dir), 'nodes'=>[]];
        if ($offset || count($names) > self::PAGE_SIZE) {
            sort($names, SORT_STRING);
            $hash = hash_init('sha256');
            hash_update($hash, $dir . "\0");
            foreach ($names as $name) hash_update($hash, $name . "\0");
            $result['snapshot'] = hash_final($hash);
            if ($offset && ($snapshot !== $result['snapshot'] || $offset >= count($names))) {
                throw new RuntimeException('Folder changed during loading. Refresh to try again.', 409);
            }
            if ($offset + self::PAGE_SIZE < count($names)) $result['next'] = (int)$page + 1;
        }
        $end = min(count($names), $offset + self::PAGE_SIZE);
        for ($i = $offset; $i < $end; $i++) {
            $node = $this->node($id, $dir, $names[$i], $details, true);
            if ($node) $result['nodes'][] = $node;
        }
        return $result;
    }

    /** Stream the same authorized entries and enforce the same limits as the sorted folder view. */
    public function nodes(string $id, bool $details = false, bool $compact = false): iterable
    {
        $dir = $this->path($id);
        if (!is_dir($dir)) throw new RuntimeException('Expected a folder.', 400);
        $count = 0;
        foreach ($this->visibleNames($dir) as $name) {
            $node = $this->node($id, $dir, $name, $details, $compact);
            if (!$node) continue;
            if (++$count > self::FOLDER_LIMIT) throw new RuntimeException('Folder exceeds 5,000 entries.', 413);
            yield $node;
        }
    }

    public function listing(string $id, bool $root = false, bool $details = false, bool $compact = false): array
    {
        $nodes = iterator_to_array($this->nodes($id, $details, $compact), false);
        usort($nodes, fn($a, $b) => strnatcasecmp($a['text'], $b['text']));
        return $root ? [[
            'id' => '/', 'text' => basename($this->path($id)), 'children' => $nodes,
            'type' => 'default',
        ]] : $nodes;
    }

    public function metadata(string $id): array
    {
        return self::describePath($id, $this->path($id));
    }

    /** Read one consistent stat snapshot, after resolving the workspace path. */
    private static function describePath(string $id, string $path): array
    {
        $stat = @stat($path);
        if (!$stat) throw new RuntimeException('Item not found.', 404);
        return self::describeStat($id, $stat, false);
    }

    private static function describeStat(string $id, array $stat, bool $compact): array
    {
        $mode = sprintf('%04o', $stat['mode'] & 07777);
        $bytes = $stat['size'];
        $info = [
            'sizeByte'=>$bytes, 'size'=>self::size($bytes), 'permission'=>$mode,
            'createdAt'=>$stat['ctime'], 'modifiedAt'=>$stat['mtime'],
        ];
        if ($compact) return $info;
        $flags = ['---','--x','-w-','-wx','r--','r-x','rw-','rwx'];
        return $info + [
            'path'=>$id, 'accessedAt'=>$stat['atime'],
            'permissionFull' => (($stat['mode'] & 0170000) === 0040000 ? 'd' : '-') . $flags[$mode[1]] . $flags[$mode[2]] . $flags[$mode[3]],
            'created' => date('Y-m-d H:i:s', $stat['ctime']),
            'modified' => date('Y-m-d H:i:s', $stat['mtime']),
            'accessed' => date('Y-m-d H:i:s', $stat['atime']),
        ];
    }

    public function fileDetails(string $id): array
    {
        $path = $this->file($id);
        return ['id'=>$id, 'metadata'=>self::describePath($id, $path), 'thumbnail'=>Images::inspect($path) !== null];
    }

    public static function size(int $bytes): string
    {
        foreach (['B','KB','MB','GB','TB'] as $unit) {
            if ($bytes < 1024 || $unit === 'TB') {
                return round($bytes, 2) . ' ' . $unit;
            }
            $bytes /= 1024;
        }
    }

    public function content(string $id, bool $encodeText = true): array
    {
        $path = $this->path($id);
        if (is_dir($path)) {
            return ['type' => 'folder', 'content' => $id];
        }
        $type = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $info = self::describePath($id, $path);
        $editable = in_array($type, self::TEXT, true);
        if ($editable) {
            $limit = 16 * 1024 * 1024;
            if ($info['sizeByte'] > $limit) {
                throw new RuntimeException('File exceeds the 16 MiB editing limit.', 413);
            }
            // An external editor can change the file between stat and read.
            $text = file_get_contents($path, false, null, 0, $limit + 1);
            if ($text === false) {
                throw new RuntimeException('Unable to read file.');
            }
            if (strlen($text) > $limit) throw new RuntimeException('File exceeds the 16 MiB editing limit.', 413);
            if (strlen($text) !== $info['sizeByte']) throw new RuntimeException('File changed. Reopen it.', 409);
            $info['revision'] = hash('sha256', $text);
            $content = $encodeText ? base64_encode($text) : $text;
        } else {
            $content = \routeUrl('download', ['preview'=>'1', 'id'=>$id]);
            if ($image = Images::inspect($path)) {
                $info += $image;
                $info['revision'] = hash_file('sha256', $path);
            }
        }
        return compact('type', 'content', 'info', 'editable');
    }

    public static function checkImport(string $name): void
    {
        WorkspacePaths::checkName($name);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, [...self::TEXT, 'jpg','jpeg','png','gif','webp','ico','bmp',
            'mp3','ogg','wav','webm','mp4','pdf','zip','tar','gz','doc','docx','xls','xlsx','ppt','pptx'], true)
            || $name[0] === '.') {
            throw new RuntimeException('Unsupported import type or hidden filename.', 415);
        }
    }

    /** Reuse the quota walk for this upload's destination only, under the same exclusive lock. */
    public function reserveUpload(string $parent, int $bytes, int $entries): void
    {
        $dir = $this->path($parent);
        $this->storage->reserve($bytes, $entries, function (string $path, int $children) use ($dir) {
            if ($path === $dir) $this->directoryCounts[$dir] ??= $children;
        });
    }

    public function destination(string $parent, string $name, bool $addsEntry = true): string
    {
        $this->child($parent, $name);
        $dir = $this->path($parent);
        if (!is_dir($dir)) {
            throw new RuntimeException('Expected a folder.', 400);
        }
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        $this->protectApplication($path);
        if (is_link($path) || file_exists($path)) {
            throw new RuntimeException('That name already exists.', 409);
        }
        if ($addsEntry) {
            // The exclusive workspace lock keeps these counts stable during a batch.
            if (!isset($this->directoryCounts[$dir])) {
                $count = 0;
                foreach (new \FilesystemIterator($dir) as $entry) {
                    if (++$count >= self::FOLDER_LIMIT) break;
                }
                $this->directoryCounts[$dir] = $count;
            }
            if (++$this->directoryCounts[$dir] > self::FOLDER_LIMIT) {
                throw new RuntimeException('Folder is full.', 413);
            }
        }
        return $path;
    }

    /** Publish by hard link so a competing create cannot truncate an existing file. */
    public function create(string $parent, string $name, bool $folder, string $data = ''): array
    {
        $path = $this->destination($parent, $name);
        $this->storage->reserve(strlen($data));
        if ($folder) {
            if (!mkdir($path, 0750)) throw new RuntimeException('Could not create folder.');
        } else {
            $stage = $this->storage->stage();
            try {
                if (file_put_contents($stage, $data) !== strlen($data) || !@link($stage, $path)) {
                    throw new RuntimeException('Cannot create new file.', file_exists($path) ? 409 : 500);
                }
            } finally {
                Storage::discard($stage);
            }
        }
        $id = $this->child($parent, $name);
        $this->changed($id);
        return ['id' => $id];
    }

    /** Publish a verified stream without buffering it or overwriting a concurrent create. */
    public function createFromStream(string $parent, string $name, $source): array
    {
        $path = $this->destination($parent, $name);
        $size = fstat($source)['size'];
        $this->storage->reserve($size);
        $stage = $this->storage->stage();
        try {
            $output = @fopen($stage, 'wb');
            if (!$output) throw new RuntimeException('Cannot stage file.', 507);
            try {
                if (!rewind($source) || @stream_copy_to_stream($source, $output) !== $size || !@fflush($output)) {
                    throw new RuntimeException('Cannot copy complete file.', 507);
                }
            } finally { fclose($output); }
            if (!@link($stage, $path)) throw new RuntimeException('Cannot create new file.', file_exists($path) ? 409 : 500);
        } finally { Storage::discard($stage); }
        $id = $this->child($parent, $name);
        $this->changed($id);
        return ['id'=>$id];
    }

    /** A missing payload is invalid. An empty base64 string is a valid zero-byte save. */
    public function save(string $id, ?string $content, bool $new, ?string $revision): array
    {
        $data = self::textData($id, $content);
        if ($new) {
            $this->create(WorkspacePaths::parent($id), basename($id), false, $data);
        } else {
            $this->replace($id, $data, $revision);
        }
        return ['success' => 'File saved.', 'revision' => hash('sha256', $data)];
    }

    public static function supportsText(string $id): bool
    {
        return in_array(strtolower(pathinfo($id, PATHINFO_EXTENSION)), self::TEXT, true);
    }

    public static function textData(string $id, ?string $content): string
    {
        if (strlen($content ?? '') > 22369624) throw new RuntimeException('Text exceeds 16 MiB.', 413);
        if ($content === null || ($data = base64_decode($content, true)) === false) {
            throw new RuntimeException('Invalid file contents.', 400);
        }
        if (strlen($data) > 16777216) throw new RuntimeException('Text exceeds 16 MiB.', 413);
        if (!self::supportsText($id)) {
            throw new RuntimeException('Unsupported file type.', 415);
        }
        return $data;
    }

    public function replace(string $id, string $data, ?string $revision): void
    {
        $path = $this->file($id);
        if (!$revision) throw new RuntimeException('Reopen this file before saving.', 428);
        if (filesize($path) > 16777216 || !hash_equals(hash_file('sha256', $path), $revision)) {
            throw new RuntimeException('File changed. Copy your edits and reopen before saving.', 409);
        }
        $this->storage->reserve(strlen($data));
        $stage = $this->storage->stage();
        try {
            if (file_put_contents($stage, $data) !== strlen($data) || !chmod($stage, fileperms($path) & 0777)) {
                throw new RuntimeException('Incomplete write.');
            }
            $this->storage->retain($id, $path, false);
            if (!rename($stage, $path)) throw new RuntimeException('Cannot publish new version.');
            $this->changed($id);
        } finally {
            Storage::discard($stage);
        }
    }

    public function transfer(string $id, string $parent, string $name, bool $copy = false): array
    {
        $source = $this->path($id);
        if ($source === $this->root || WorkspacePaths::inside($this->path($parent), $source)) {
            throw new RuntimeException('Invalid destination.', 400);
        }
        $target = $this->destination($parent, $name, $copy || WorkspacePaths::parent($id) !== $parent);
        $newId = $this->child($parent, $name);
        if (!$copy) {
            $this->protectApplication($source, true);
            if (is_dir($source)) $this->checkMove($id, $newId);
            if (!rename($source, $target)) {
                throw new RuntimeException('Move failed.');
            }
        } else {
            $stage = $this->storage->stage();
            try {
                $this->copyTree($id, $stage, $newId);
                if (!rename($stage, $target)) throw new RuntimeException('Copy failed.');
            } finally {
                Storage::discard($stage);
            }
        }
        $this->changed(...($copy ? [$newId] : [$id, $newId]));
        return ['id' => $newId];
    }

    private function checkMove(string $id, string $newId): void
    {
        foreach ($this->listing($id) as $item) {
            $next = $this->child($newId, $item['text']);
            if ($item['children']) $this->checkMove($item['id'], $next);
        }
    }

    private function copyTree(string $id, string $target, string $newId): void
    {
        $source = $this->path($id);
        if (is_dir($source)) {
            $this->storage->reserve(0);
            if (!mkdir($target, 0700)) throw new RuntimeException('Copy failed.');
            foreach ($this->listing($id) as $item) {
                $this->copyTree($item['id'], $target . '/' . $item['text'], $this->child($newId, $item['text']));
            }
        } else {
            $this->storage->reserve(filesize($source));
            if (!copy($source, $target) || filesize($source) !== filesize($target)) {
                throw new RuntimeException('Copy failed.');
            }
        }
    }

    public function permissions(string $id, string $mode, string $expected): array
    {
        $path = $this->path($id);
        if ($path === $this->root || (!is_dir($path) && !is_file($path)) || !preg_match('/^[0-7]{3}$/D', $mode)) {
            throw new RuntimeException('Choose a file or folder and enter three octal digits.', 400);
        }
        $this->protectApplication($path, true);
        if (is_file($path) && stat($path)['nlink'] !== 1) {
            throw new RuntimeException('Cannot change permissions on a hard-linked file.', 409);
        }
        if ($this->metadata($id)['permission'] !== $expected) {
            throw new RuntimeException('Permissions changed. Check the current mode and retry.', 409);
        }
        if (!@chmod($path, octdec($mode))) throw new RuntimeException('Cannot change permissions.', 403);
        $this->changed($id);
        return ['id'=>$id];
    }

    public function remove(string $id): array
    {
        $path = $this->path($id);
        if ($path === $this->root) throw new RuntimeException('Cannot remove workspace.', 400);
        $this->protectApplication($path, true);
        $recovery = $this->storage->retain($id, $path, true);
        $this->changed($id);
        return ['status' => 'OK', 'recovery' => $recovery];
    }
}
