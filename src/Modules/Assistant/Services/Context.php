<?php
declare(strict_types=1);

namespace FileMagician\Modules\Assistant\Services;

use FileMagician\Core\Storage\StageLocation;
use FileMagician\Modules\Files\Services\Workspace;
use FileMagician\Modules\Releases\Services\ReleaseTree;
use RuntimeException;

/** Only selected UTF-8 ranges leave the server. Revisions cover whole files. */
final class Context
{
    private ReleaseTree $tree;
    private const TYPES = ['txt','md','html','htm','css','less','scss','sass','js','mjs','ts','json','php',
        'twig','tmpl','blade','xml','svg','yaml','yml','py','rb','java','c','h','cpp','cs'];
    private array $ranges = [];

    public function __construct()
    {
        $this->tree = new ReleaseTree(StageLocation::live());
        if ($this->tree->policy !== StageLocation::policy()) throw new RuntimeException('Release exclusions changed. Create a fresh workspace.',409);
    }

    private function allowed(string $path): bool
    {
        return !$this->tree->excluded($path)
            && !preg_match('~(?:^|[./_-])(?:auth|tokens?|keys?|certificates?|dumps?|env|pem|sql|bak|sqlite3?|p12|pfx|keystore|archives?|customers?|subscribers?|inbox|sessions?|payments?|id_rsa|id_ed25519)(?:[./_-]|$)~i',$path);
    }

    private function editable(string $path): bool
    {
        return $this->allowed($path) && in_array(strtolower(pathinfo($path,PATHINFO_EXTENSION)),self::TYPES,true);
    }

    public function browse(Workspace $workspace, string $folder): array
    {
        if ($folder !== '/' && !$this->allowed($folder)) throw new RuntimeException('Excluded folder.',403);
        $items = [];
        foreach ($workspace->listing($folder) as $item) {
            if ($item['children'] ? $this->allowed($item['id']) : $this->editable($item['id'])) $items[] = $item;
        }
        return $items;
    }

    public static function safe(string $text, #[\SensitiveParameter] string $key): void
    {
        if (ReleaseTree::sensitive($text)
            || preg_match('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u',$text) !== 0
            || ($key !== '' && str_contains($text,$key))) {
            throw new RuntimeException('Binary data, hidden controls or possible credentials detected. Review the selection before continuing.',403);
        }
    }

    public function select(array $selection, #[\SensitiveParameter] string $key): array
    {
        if (!array_is_list($selection) || !$selection || count($selection)>8) throw new RuntimeException('Choose one to eight files.',400);
        $root = StageLocation::root();
        StageLocation::verify($root);
        $seen = $files = [];
        $size = 0;
        foreach ($selection as $i=>$item) {
            $path = $item['path'] ?? null;
            $access = $item['access'] ?? null;
            $start = $item['start'] ?? 1;
            $end = $item['end'] ?? null;
            if (!is_string($path) || !$this->editable($path) || isset($seen[strtolower($path)])
                || !in_array($access,['read','edit','new'],true) || !is_int($start) || $start<1
                || ($end !== null && (!is_int($end) || $end<$start))) {
                throw new RuntimeException('Check file permissions, duplicate paths and line numbers.',400);
            }
            self::safe($path,$key);
            $seen[strtolower($path)] = true;
            $file = $this->tree->path($root,$path);
            $text = '';
            $revision = null;
            if ($access === 'new') {
                if (file_exists($file) || !is_dir(dirname($file)) || $start !== 1 || $end !== null) {
                    throw new RuntimeException('Choose an unused filename inside an existing folder.',409);
                }
            } else {
                $text = $this->read($root,$path,$file);
                self::safe($text,$key);
                $revision = hash('sha256',$text);
            }
            [$from,$to] = self::range($text,$start,$end);
            $excerpt = substr($text,$from,$to-$from);
            $size += strlen($excerpt);
            if ($size > 49152) throw new RuntimeException('Select shorter excerpts. The combined limit is 48 KiB.',413);
            $this->ranges[$i+1] = [$text,$from,$to];
            $files[] = ['file'=>$i+1] + compact('path','access','start','end','excerpt','revision');
        }
        return $files;
    }

    /** Bind the bounded read to the validated file, even if the editor replaces it concurrently. */
    private function read(string $root, string $path, string $file): string
    {
        $expected = @lstat($file);
        if (!$expected || !is_file($file) || !($stream = @fopen($file,'rb'))) {
            throw new RuntimeException('A selected file is unavailable.',409);
        }
        try {
            $opened = fstat($stream);
            if (!$opened || $opened['ino'] !== $expected['ino'] || $opened['dev'] !== $expected['dev'] || $opened['nlink'] !== 1) {
                throw new RuntimeException('A selected file changed. Review it again.',409);
            }
            $text = stream_get_contents($stream,262145);
        } finally {
            fclose($stream);
        }
        if ($text === false || strlen($text)>262144) throw new RuntimeException('Select text files of at most 256 KiB each.',413);
        $current = @lstat($this->tree->path($root,$path));
        if (!$current || $current['ino'] !== $opened['ino'] || $current['size'] !== strlen($text)
            || $current['mtime'] !== $opened['mtime']) {
            throw new RuntimeException('A selected file changed. Review it again.',409);
        }
        return $text;
    }

    /** Byte offsets keep the delimiter after an excerpt intact, without allocating an array per line. */
    private static function range(string $text, int $start, ?int $end): array
    {
        $from = self::skipLines($text,0,$start-1);
        if ($end === null) return [$from,strlen($text)];
        $offset = self::skipLines($text,$from,$end-$start);
        $to = strpos($text,"\n",$offset);
        if ($to === false) $to = strlen($text);
        elseif ($to > $offset && $text[$to-1] === "\r") $to--;
        return [$from,$to];
    }

    private static function skipLines(string $text, int $offset, int $count): int
    {
        // Skip large runs in blocks, then locate the exact boundary in the final block.
        $remaining = strlen($text)-$offset;
        while ($count > 32 && $remaining > 128) {
            $block = intdiv($remaining,2);
            $lines = substr_count($text,"\n",$offset,$block);
            if ($lines < $count) {
                $offset += $block;
                $remaining -= $block;
                $count -= $lines;
            } else {
                $remaining = $block;
            }
        }
        while ($count-- > 0) {
            $newline = strpos($text,"\n",$offset);
            if ($newline === false) throw new RuntimeException('Line numbers are outside this file.',400);
            $offset = $newline+1;
        }
        return $offset;
    }

    public function normalize(int $number, string $text): string
    {
        [$source] = $this->ranges[$number];
        if (!str_contains($source,"\r\n") || substr_count($source,"\r\n") !== substr_count($source,"\n")) return $text;
        return str_replace("\n","\r\n",str_replace("\r\n","\n",$text));
    }

    public function replacement(array $file, string $text): string
    {
        [$source,$from,$to] = $this->ranges[$file['file']];
        return substr_replace($source,$text,$from,$to-$from);
    }
}
