<?php
declare(strict_types=1);

namespace FileMagician\Modules\Files\Services;

use FileMagician\Core\Storage\MetadataIndex;
use RuntimeException;

/** Bounded, literal search. Paths are still resolved by Workspace on every read. */
final class WorkspaceSearch
{
    private const FILE_BYTES = 262144;
    private const SEARCH_BYTES = 16777216;
    private const SCAN_LIMIT = 5000;
    private const RESULT_LIMIT = 100;
    private const REPLACE_LIMIT = 20;
    private const OMIT = ['.git', 'node_modules', 'vendor', '.svn', '.hg', '.cache'];
    private int $seen = 0;
    private int $bytes = 0;
    private bool $limited = false;

    public function __construct(private readonly Workspace $workspace) {}

    public function search(string $term, bool $text, bool $fresh = false): array
    {
        $this->validate($term);
        $index = null;
        if ($text && !$fresh) {
            $root = $this->workspace->path('/');
            $index = MetadataIndex::open($root, "search\0$term") ?? new SearchIndex($root, $term);
        }
        $results = [];
        foreach ($this->files('/', $index) as $id => [$path, $stat]) {
            if (!$text) {
                if (stripos($id, $term) === false) continue;
                $results[] = ['id'=>$id];
            } else {
                $stat = $this->eligible($id, $path, $stat);
                if (!$stat) continue;
                $scan = static function () use ($path, $term, $stat) {
                    $content = self::read($path, $stat['size']);
                    if ($content === null) return null;
                    if (($offset = strpos($content, $term)) === false) return [];
                    if (!self::isText($content)) return null;
                    return [substr_count($content, "\n", 0, $offset) + 1, substr_count($content, $term)];
                };
                $hit = $index ? $index->lookup($id, $stat, $scan) : $scan();
                if (!$hit) continue;
                $results[] = ['id'=>$id, 'line'=>$hit[0], 'matches'=>$hit[1]];
            }
            if (count($results) === self::RESULT_LIMIT) { $this->limited = true; break; }
        }
        $index?->save();
        return ['results'=>$results,'limited'=>$this->limited];
    }

    public function preview(string $term, string $replacement): array
    {
        $this->validate($term, $replacement);
        $files = [];
        $bytes = 0;
        foreach ($this->files('/') as $id => [$path, $stat]) {
            $content = $this->eligible($id, $path, $stat) ? self::read($path) : null;
            if ($content === null || !str_contains($content, $term) || !self::isText($content)) continue;
            $change = $this->replacement($content, $term, $replacement);
            if ($change === $content) continue;
            $bytes += strlen($content) + strlen($change);
            if ($bytes > 2097152 || count($files) === self::REPLACE_LIMIT) { $this->limited = true; break; }
            $files[] = ['id'=>$id,'revision'=>hash('sha256',$content),
                'before'=>base64_encode($content),'after'=>base64_encode($change)];
        }
        return ['files'=>$files,'limited'=>$this->limited];
    }

    public function stage(string $term, string $replacement, string $reviewed): array
    {
        $this->validate($term,$replacement);
        $review = json_decode($reviewed, true, 4);
        if (!is_array($review) || !array_is_list($review) || !$review || count($review) > self::REPLACE_LIMIT) {
            throw new RuntimeException('Select up to 20 reviewed files.',400);
        }
        $edits = [];
        foreach ($review as $item) {
            $id = $item['id'] ?? null;
            $revision = $item['revision'] ?? null;
            if (!is_string($id) || !is_string($revision) || isset($edits[$id])) throw new RuntimeException('Invalid review.',400);
            $content = $this->readText($id);
            if ($content === null || !hash_equals(hash('sha256',$content),$revision)) {
                throw new RuntimeException('File changed: ' . $id . '. Preview the replacement again.',409);
            }
            $data = $this->replacement($content,$term,$replacement);
            if ($data !== $content) $edits[$id] = ['id'=>$id,'kind'=>'text','before'=>$revision,'bytes'=>strlen($data),'data'=>$data];
        }
        if (!$edits) throw new RuntimeException('There are no changes to stage.',400);
        return (new PublishBatch($this->workspace))->stageReplacements(array_values($edits));
    }

    private function validate(string $term, string $replacement = ''): void
    {
        // Each operation re-evaluates inherited ignore files and its own scan budget.
        clearstatcache(true);
        $this->ignores = [];
        $this->seen = $this->bytes = 0;
        $this->limited = false;
        if ($term === '' || strlen($term) > 200 || strlen($replacement) > 2000
            || preg_match('//u',$term) !== 1 || preg_match('//u',$replacement) !== 1
            || str_contains($term . $replacement,"\0")) throw new RuntimeException('Enter a valid search term or replacement.',400);
    }

    private function replacement(string $content, string $term, string $replacement): string
    {
        if (strlen($content) + substr_count($content,$term) * (strlen($replacement) - strlen($term)) > self::FILE_BYTES) {
            throw new RuntimeException('A replacement would exceed the 256 KiB per-file limit.',413);
        }
        return str_replace($term,$replacement,$content);
    }

    private function ignoreRules(string $directory): array
    {
        if (isset($this->ignores[$directory])) return $this->ignores[$directory];
        $rules = [];
        try {
            $path = $this->workspace->file($this->workspace->child($directory,'.filemagicianignore'));
            if (filesize($path) <= 8192) {
                $rules = array_slice(array_filter(array_map('trim', file($path, FILE_IGNORE_NEW_LINES) ?: []),
                    static fn($line) => $line !== '' && $line[0] !== '#'),0,100);
            }
        } catch (RuntimeException $error) {
            if (!in_array($error->getCode(),[400,403,404],true)) throw $error;
        }
        return $this->ignores[$directory] = $rules;
    }

    private array $ignores = [];

    private function ignored(string $id): bool
    {
        $parts = explode('/',$id);
        $parent = '/';
        foreach ($parts as $index => $name) {
            if (str_starts_with($name,'.') || in_array(strtolower($name),self::OMIT,true)
                || preg_match('/(?:secret|credential|password|private[-_]?key)|\.(?:env|pem|key|pfx|p12|sql)$/i',$name)) return true;
            $rules = $this->ignoreRules($parent);
            if ($rules) $relative = implode('/',array_slice($parts,$index));
            foreach ($rules as $rule) {
                $pattern = trim($rule,'/');
                if (fnmatch($pattern,$name) || fnmatch($pattern,$relative,FNM_PATHNAME)) return true;
            }
            if ($index + 1 < count($parts)) $parent = $this->workspace->child($parent,$name);
        }
        return false;
    }

    private function files(string $directory, SearchIndex|MetadataIndex|null $index = null, ?array $folder = null): iterable
    {
        // A directory stamp proves membership only. Never use it to skip text
        // content, nested folders, unknown entries or changes to ignore rules.
        $leaf = null;
        $before = $this->seen;
        if ($index && $folder && is_readable($this->workspace->path($directory))) {
            $leaf = "leaf\0" . implode(',', Workspace::TEXT) . "\0" . $directory;
            $cached = $index->lookup($leaf, $folder, static fn() => null);
            if (isset($cached['nonTextFiles'])) {
                $this->seen += $cached['nonTextFiles'];
                if ($this->seen > self::SCAN_LIMIT) $this->limited = true;
                return;
            }
        }
        foreach ($this->workspace->scanChildren($directory) as $entry) {
            if (++$this->seen > self::SCAN_LIMIT || $this->bytes >= self::SEARCH_BYTES) { $this->limited = true; return; }
            if (!$entry) { $leaf = null; continue; }
            [$id, $path, $stat] = $entry;
            $isDirectory = ($stat['mode'] & 0170000) === 0040000;
            if ($leaf !== null && ($isDirectory || Workspace::supportsText($id))) $leaf = null;
            if ($this->ignored($id)) continue;
            if ($isDirectory) yield from $this->files($id, $index, $stat);
            else yield $id => [$path, $stat];
            // A skipped file may still leave room for smaller files later in the walk.
            if ($this->seen > self::SCAN_LIMIT) return;
        }
        // Record a count only after an uninterrupted, complete listing. Charge
        // it on every hit so cached and fresh scans stop at the same entry.
        if ($leaf !== null) {
            $index->lookup($leaf, $folder, fn() => ['nonTextFiles'=>$this->seen - $before]);
        }
    }

    private function readText(string $id): ?string
    {
        if ($this->ignored($id)) return null;
        $path = $this->workspace->file($id);
        $content = $this->eligible($id, $path) ? self::read($path) : null;
        return $content !== null && self::isText($content) ? $content : null;
    }

    private function eligible(string $id, string $path, ?array $stat = null): ?array
    {
        if (!Workspace::supportsText($id)) return null;
        $stat ??= @lstat($path);
        if (!$stat || !is_readable($path) || $stat['size'] > self::FILE_BYTES) return null;
        if ($this->bytes + $stat['size'] > self::SEARCH_BYTES) {
            $this->limited = true;
            return null;
        }
        $this->bytes += $stat['size'];
        return $stat;
    }

    private static function read(string $path, int $limit = self::FILE_BYTES): ?string
    {
        $content = file_get_contents($path, false, null, 0, $limit + 1);
        return $content !== false && strlen($content) <= $limit ? $content : null;
    }

    private static function isText(string $content): bool
    {
        return !str_contains($content,"\0") && preg_match('//u',$content) === 1;
    }
}
