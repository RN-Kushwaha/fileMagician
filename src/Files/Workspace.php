<?php
declare(strict_types=1);

/**
 * Resolve relative file IDs inside one workspace. Validate each path component
 * and coordinate reads, staged writes and history through Storage.
 */
namespace FileMagician\Files;

use FileMagician\Storage\Storage;
use FileMagician\Storage\State;
use FileMagician\Images\Images;
use FileMagician\Archives\ArchiveExtractor;
use RuntimeException;

if (PHP_SAPI !== 'cli' && !defined('FM_PUBLIC')) {
    header_remove('X-Powered-By');
    http_response_code(404);
    exit;
}

final class Workspace
{
    private const FOLDER_LIMIT = 5000;
    private array $directoryCounts = [];
    private readonly string $root;
    private readonly array $applicationPaths;
    public readonly Storage $storage;

    public static function configured(): self
    {
        $root = State::workspace();
        State::assertWorkspaceSelection($root);
        return new self($root);
    }

    private const TEXT = [
        'txt','text','svg','md','markdown','ts','js','mjs','json','css','scss','sass','less','html','htm','xml','yml',
        'yaml','c','cpp','h','sql','pgsql','log','py','rb','pl','asp','aspx','java','htaccess',
        'sh','php','blade','tmpl','twig','env','csv',
    ];

    public function __construct(string $root)
    {
        $path = realpath($root);
        if (!$path || !is_dir($path)) {
            throw new RuntimeException('Configure an existing workspace directory.');
        }
        if (self::isPrivateFormPath($path)) throw new RuntimeException('Private form storage is unavailable as a workspace.', 403);
        $this->root = $path;
        $this->applicationPaths = self::applicationPaths($path);
        $write = PHP_SAPI === 'cli' || $_SERVER['REQUEST_METHOD'] !== 'GET';
        $this->storage = new Storage($path, $write);
        if (is_file($this->storage->journal())) {
            (new ArchiveExtractor($this))->rollback();
        }
        if ($this->storage->batchPending()) (new PublishBatch($this))->recover();
        if ($write) {
            $this->storage->cleanup();
            (new PublishBatch($this))->cleanup();
        }
    }

    private static function inside(string $path, string $dir): bool
    {
        return $path === $dir || str_starts_with($path, rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR);
    }

    private static function isPrivateFormPath(string $path): bool
    {
        return preg_match('~(?:^|/)\.filemagician-forms-[a-f0-9]{64}(?:/|$)~i', $path) === 1;
    }

    /** Exclude the installed app while leaving its neighboring website files editable. */
    private static function applicationPaths(string $root): array
    {
        $config = State::configPath();
        $paths = $config !== null && self::inside($config, $root) ? [$config] : [];
        if (!defined('FM_PACKAGED')) return $paths;
        $app = State::project();
        if ($app !== $root) return self::inside($app, $root) ? [...$paths, $app] : $paths;
        return [...$paths, ...array_map(static fn(string $item): string => $app . '/' . $item, [
            'index.php', '.htaccess', 'LICENSE.txt', 'THIRD-PARTY-LICENSES.txt',
            'favicon.ico', 'favicon-32x32.png', 'favicon-512x512.png', 'apple-touch-icon.png',
            'images/logo.png', 'assets/' . FM_BUILD_ID,
        ])];
    }

    public static function isSiteWorkspace(string $path, string $site): bool
    {
        if (!self::inside($path, $site) || self::isPrivateFormPath($path)) return false;
        foreach (self::applicationPaths($site) as $protected) {
            if (self::inside(strtolower($path), strtolower($protected))) return false;
        }
        return true;
    }

    private function isApplicationPath(string $path, bool $includeParents = false): bool
    {
        if (self::isPrivateFormPath($path)) return true;
        foreach ($this->applicationPaths as $protected) {
            if (self::inside(strtolower($path), strtolower($protected))
                || ($includeParents && self::inside(strtolower($protected), strtolower($path)))) return true;
        }
        return false;
    }

    private function protectApplication(string $path, bool $includeParents = false): void
    {
        if ($this->isApplicationPath($path, $includeParents)) {
            throw new RuntimeException('This item is part of the fileMagician installation.', 403);
        }
    }

    public static function checkName(string $name): void
    {
        if (strlen($name) > 255 || in_array(strtolower($name), ['', '.', '..', '.git', '.gitkeep'], true)
            || strpbrk($name, "/\\") !== false || preg_match('/[[:cntrl:]]/u', $name) !== 0) {
            throw new RuntimeException('Invalid file or folder name.', 400);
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
            self::checkName($part);
            $path .= DIRECTORY_SEPARATOR . $part;
            if (is_link($path)) {
                throw new RuntimeException('Symbolic links are not supported.', 400);
            }
        }
        $real = realpath($path);
        if (!$real || !self::inside($real, $this->root)) {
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
        self::checkName($name);
        $id = trim($parent, '/') === '' ? $name : $parent . '/' . $name;
        if (substr_count($id, '/') >= 32 || strlen($id) > 2048) throw new RuntimeException('Path limit reached.', 413);
        return $id;
    }

    public function listing(string $id, bool $root = false): array
    {
        $dir = $this->path($id);
        if (!is_dir($dir)) {
            throw new RuntimeException('Expected a folder.', 400);
        }
        $nodes = [];
        foreach (new \FilesystemIterator($dir) as $entry) {
            $name = $entry->getFilename();
            if ($entry->isLink() || in_array(strtolower($name), ['.git', '.gitkeep'], true)
                || $this->isApplicationPath($entry->getPathname())
                || (!$entry->isFile() && !$entry->isDir())) {
                continue;
            }
            if (count($nodes) >= self::FOLDER_LIMIT) throw new RuntimeException('Folder exceeds 5,000 entries.', 413);
            $folder = $entry->isDir();
            $nodes[] = [
                'id' => $this->child($id, $name), 'text' => $name, 'children' => $folder,
                'type' => $folder ? 'default' : 'file',
            ];
        }
        usort($nodes, fn($a, $b) => strnatcasecmp($a['text'], $b['text']));
        return $root ? [[
            'id' => '/', 'text' => basename($dir), 'children' => $nodes,
            'type' => 'default',
        ]] : $nodes;
    }

    public function metadata(string $id): array
    {
        $path = $this->path($id);
        $mode = substr(sprintf('%04o', fileperms($path)), -4);
        $flags = ['---','--x','-w-','-wx','r--','r-x','rw-','rwx'];
        $bytes = filesize($path);
        return [
            'path' => $id, 'sizeByte' => $bytes, 'size' => self::size($bytes),
            'permission' => $mode,
            'permissionFull' => (is_dir($path) ? 'd' : '-') . $flags[$mode[1]] . $flags[$mode[2]] . $flags[$mode[3]],
            'createdAt' => filectime($path), 'modifiedAt' => filemtime($path), 'accessedAt' => fileatime($path),
            'created' => date('Y-m-d H:i:s', filectime($path)),
            'modified' => date('Y-m-d H:i:s', filemtime($path)),
            'accessed' => date('Y-m-d H:i:s', fileatime($path)),
        ];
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

    public function content(string $id): array
    {
        $path = $this->path($id);
        if (is_dir($path)) {
            return ['type' => 'folder', 'content' => $id];
        }
        $type = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $info = $this->metadata($id);
        $content = \routeUrl('download', ['preview'=>'1', 'id'=>$id]);
        $editable = in_array($type, self::TEXT, true);
        if ($editable) {
            if (filesize($path) > 16 * 1024 * 1024) {
                throw new RuntimeException('File exceeds the 16 MiB editing limit.', 413);
            }
            $text = file_get_contents($path);
            if ($text === false) {
                throw new RuntimeException('Unable to read file.');
            }
            $info['revision'] = hash('sha256', $text);
            $content = base64_encode($text);
        } elseif ($image = Images::inspect($path)) {
            $info += $image;
            $info['revision'] = hash_file('sha256', $path);
        }
        return compact('type', 'content', 'info', 'editable');
    }

    public static function checkImport(string $name): void
    {
        self::checkName($name);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, [...self::TEXT, 'jpg','jpeg','png','gif','webp','ico','bmp',
            'mp3','ogg','wav','webm','mp4','pdf','zip','tar','gz','doc','docx','xls','xlsx','ppt','pptx'], true)
            || $name[0] === '.') {
            throw new RuntimeException('Unsupported import type or hidden filename.', 415);
        }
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
        return ['id' => $this->child($parent, $name)];
    }

    /** A missing payload is invalid. An empty base64 string is a valid zero-byte save. */
    public function save(string $id, ?string $content, bool $new, ?string $revision): array
    {
        $data = self::textData($id, $content);
        if ($new) {
            $this->create(self::parent($id), basename($id), false, $data);
        } else {
            $this->replace($id, $data, $revision);
        }
        return ['success' => 'File saved.', 'revision' => hash('sha256', $data)];
    }

    public static function textData(string $id, ?string $content): string
    {
        if (strlen($content ?? '') > 22369624) throw new RuntimeException('Text exceeds 16 MiB.', 413);
        if ($content === null || ($data = base64_decode($content, true)) === false) {
            throw new RuntimeException('Invalid file contents.', 400);
        }
        if (strlen($data) > 16777216) throw new RuntimeException('Text exceeds 16 MiB.', 413);
        if (!in_array(strtolower(pathinfo($id, PATHINFO_EXTENSION)), self::TEXT, true)) {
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
        } finally {
            Storage::discard($stage);
        }
    }

    public static function parent(string $id): string
    {
        return dirname($id) === '.' ? '/' : dirname($id);
    }

    public function transfer(string $id, string $parent, string $name, bool $copy = false): array
    {
        $source = $this->path($id);
        if ($source === $this->root || self::inside($this->path($parent), $source)) {
            throw new RuntimeException('Invalid destination.', 400);
        }
        $target = $this->destination($parent, $name, $copy || self::parent($id) !== $parent);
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
        return ['id'=>$id];
    }

    public function remove(string $id): array
    {
        $path = $this->path($id);
        if ($path === $this->root) throw new RuntimeException('Cannot remove workspace.', 400);
        $this->protectApplication($path, true);
        return ['status' => 'OK', 'recovery' => $this->storage->retain($id, $path, true)];
    }
}
