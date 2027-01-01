<?php
declare(strict_types=1);

namespace FileMagician\Modules\SourceControl\Providers;

use FileMagician\Modules\SourceControl\Services\Checkpoints;
use FileMagician\Modules\SourceControl\Services\Snapshots;
use RuntimeException;

/** Git plumbing operates on a private bare repository and never loads workspace configuration. */
final class Git
{
    private array $env = [];
    private string $parent = '';
    private const REF = 'refs/heads/checkpoints';
    private const BATCH_SIZE = 16;

    public function __construct(private string $dir) {}

    private function run(array $args, $input = null, $output = null, array $descriptors = []): string
    {
        $env = $this->env + [
            'PATH'=>getenv('PATH') ?: '/usr/bin:/bin', 'LC_ALL'=>'C',
            'GIT_CONFIG_NOSYSTEM'=>'1', 'GIT_CONFIG_GLOBAL'=>'/dev/null',
            'GIT_AUTHOR_NAME'=>'FileMagician', 'GIT_AUTHOR_EMAIL'=>'workspace@localhost',
            'GIT_COMMITTER_NAME'=>'FileMagician', 'GIT_COMMITTER_EMAIL'=>'workspace@localhost',
        ];
        $process = @proc_open(['git', '--git-dir=' . $this->dir, '-c', 'core.hooksPath=/dev/null', ...$args],
            [0=>$input ?? ['file','/dev/null','r'], 1=>$output ?? ['pipe','w'], 2=>['file','/dev/null','w'], ...$descriptors], $pipes, '/', $env);
        if (!$process) throw new RuntimeException('Git could not start.', 503);
        $result = '';
        if ($output === null) {
            $result = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
        }
        if (proc_close($process) !== 0 || $result === false) throw new RuntimeException('Git could not complete the checkpoint operation.', 503);
        return $result;
    }

    public function available(): bool
    {
        if (!function_exists('proc_open') || !function_exists('proc_close')) return false;
        try {
            return preg_match('/^git version (\d+\.\d+)/', $this->run(['--version']), $version) === 1
                && version_compare($version[1], '2.29', '>=');
        } catch (RuntimeException) {
            return false;
        }
    }

    /** History needs the trusted head for reachability, but does not need the entire tree. */
    public function loadHead(): void
    {
        $ref = $this->dir . '/' . self::REF;
        if (!is_file($ref) && !is_file($this->dir . '/packed-refs')) return;
        $this->parent = trim($this->run(['rev-parse',self::REF]));
    }

    public function baseline(): array
    {
        return $this->parent === '' ? ['id'=>'','message'=>'','files'=>[]] : $this->checkpoint($this->parent);
    }

    private function requireCheckpoint(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{40}$/D', $id) || $this->parent === '' ||
            ($this->parent !== $id && !in_array($id, explode("\n", trim($this->run(['rev-list','--first-parent',$this->parent]))), true))) {
            throw new RuntimeException('Unknown checkpoint.', 404);
        }
    }

    public function history(string $cursor): array
    {
        if ($this->parent === '') return ['rows'=>[], 'next'=>''];
        $id = $cursor ?: $this->parent;
        $this->requireCheckpoint($id);
        $log = $this->run(['log','--first-parent','-21','--format=%H%x00%ct%x00%s',$id]);
        $rows = [];
        foreach (explode("\n", rtrim($log, "\n")) as $line) {
            [$id,$time,$message] = explode("\0",$line,3);
            $rows[] = ['id'=>$id,'at'=>(int)$time,'message'=>$message];
        }
        $next = count($rows) > 20 ? array_pop($rows)['id'] : '';
        return compact('rows','next');
    }

    public function checkpoint(string $id): array
    {
        $this->requireCheckpoint($id);
        [$parent,$at,$message] = explode("\0", rtrim($this->run(['log','-1','--format=%P%x00%ct%x00%s',$id]), "\n"), 3);
        $files = [];
        $tree = $this->run(['ls-tree','-rlz',$id]);
        foreach (explode("\0", rtrim($tree,"\0")) as $row) {
            if ($row === '') continue;
            [$meta, $path] = explode("\t", $row, 2);
            [, , $hash, $size] = preg_split('/\s+/', $meta);
            $files[$path] = ['hash'=>$hash, 'size'=>(int)$size];
        }
        return compact('id','parent','message','files') + ['at'=>(int)$at];
    }

    public function preview(array $file): string
    {
        return $this->run(['cat-file','blob',$file['hash']]);
    }

    public function export(array $file, $stream): void
    {
        $this->run(['cat-file','blob',$file['hash']], null, $stream);
    }

    /** Pass only checked, open files to Git. Never ask Git to resolve a workspace path. */
    private function writeBlobs(array $paths, callable $open): array
    {
        $streams = $args = [];
        try {
            foreach ($paths as $index => $path) {
                $streams[] = $open($path);
                $args[] = '/dev/fd/' . (3 + $index);
            }
            $result = count($streams) === 1
                ? $this->run(['hash-object','-w','--stdin'], $streams[0])
                : $this->run(['hash-object','-w','--no-filters','--', ...$args], null, null, $streams);
            $hashes = explode("\n", rtrim($result, "\n"));
            if (count($hashes) !== count($paths)) throw Checkpoints::conflict();
            return $hashes;
        } finally {
            foreach ($streams as $stream) fclose($stream);
        }
    }

    public function prepare(string $stage, array $files, array $selected, callable $open, string $message): string
    {
        if (!is_file($this->dir . '/HEAD')) {
            $this->run(['init','--bare','--template=','--initial-branch=checkpoints','--object-format=sha1',$this->dir]);
        }
        if (!mkdir("$stage/objects", 0700)) throw new RuntimeException('Cannot stage Git objects.');
        $this->env = ['GIT_INDEX_FILE'=>"$stage/index", 'GIT_OBJECT_DIRECTORY'=>"$stage/objects",
            'GIT_ALTERNATE_OBJECT_DIRECTORIES'=>$this->dir . '/objects'];
        if ($this->parent !== '') $this->run(['read-tree',$this->parent]);
        $remove = $add = '';
        $writes = [];
        foreach ($selected as $path) {
            if (!isset($files[$path])) {
                $remove .= '0 ' . str_repeat('0', 40) . "\t$path\0";
            } else {
                $writes[] = $path;
            }
        }
        $limit = @is_dir('/dev/fd') ? self::BATCH_SIZE : 1;
        for ($offset = 0; $offset < count($writes); ) {
            $paths = array_slice($writes, $offset, $limit);
            try {
                $hashes = $this->writeBlobs($paths, $open);
            } catch (RuntimeException $error) {
                // Git may lack access to descriptor paths. Only immutable, unpublished blobs
                // can be retried via stdin. Never retry a conflict or a ref update.
                if (count($paths) === 1 || $error->getCode() !== 503) throw $error;
                $limit = 1;
                continue;
            }
            foreach ($paths as $index => $path) {
                $hash = $hashes[$index];
                if ($hash !== $files[$path]['hash']) throw Checkpoints::conflict();
                $add .= "100644 $hash\t$path\0";
            }
            $offset += count($paths);
        }
        Snapshots::write("$stage/entries", $remove . $add);
        $entries = fopen("$stage/entries", 'rb');
        try {
            $this->run(['update-index','-z','--index-info'], $entries);
        } finally {
            fclose($entries);
        }
        $tree = trim($this->run(['write-tree']));
        $parents = $this->parent === '' ? [] : ['-p',$this->parent];
        return trim($this->run(['commit-tree',$tree,...$parents,'-m',$message]));
    }

    public function publish(string $stage, string $id): void
    {
        $this->env = [];
        foreach (new \FilesystemIterator("$stage/objects") as $prefix) {
            $target = $this->dir . '/objects/' . $prefix->getFilename();
            if (!is_dir($target) && !mkdir($target,0700)) throw new RuntimeException('Cannot publish Git objects.');
            foreach (new \FilesystemIterator($prefix->getPathname()) as $object) {
                if (!rename($object->getPathname(), $target . '/' . $object->getFilename())) throw new RuntimeException('Cannot publish Git object.');
            }
        }
        $this->run(['update-ref',self::REF,$id,$this->parent ?: str_repeat('0',40)]);
    }
}
