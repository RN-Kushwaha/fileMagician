<?php
declare(strict_types=1);

namespace FileMagician\Modules\Releases\Services;

use FileMagician\Core\Storage\ActiveRelease;
use FileMagician\Core\Storage\StageLocation;
use RuntimeException;

/** Optional static-only deployment. The host provisions current -> versions/<name>. */
final class DirectoryPublisher
{
    public function __construct(private ReleaseStore $store, private ReleaseTree $tree, private string $link) {}

    private function check(): void
    {
        $parent = dirname($this->link);
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('symlink') || !is_writable($parent)
            || !is_writable("$parent/versions") || ActiveRelease::target($this->link) !== $this->store->live) {
            throw new RuntimeException('The host does not support this release directory layout.', 409);
        }
        $test = $parent . '/.fm-probe-' . bin2hex(random_bytes(12));
        try {
            if (!@symlink($this->store->live, $test) || !@symlink("$parent/versions", "$test-next")
                || !@rename("$test-next", $test) || realpath($test) !== "$parent/versions") {
                throw new RuntimeException('Cannot verify directory link replacement on this host.', 409);
            }
        } finally {
            foreach ([$test, "$test-next"] as $path) if (is_link($path)) unlink($path);
        }
    }

    /** Both sides must remain safe to serve, including after rollback. */
    public function candidate(array $review): array
    {
        $live = $review['live'];
        if ($live['skipped']) throw new RuntimeException('Directory switching requires a complete static site. Move excluded content outside the document root.', 409);
        $files = $live['files'];
        foreach ($files + $review['changes'] as $path=>$_) {
            if (!preg_match('~\.(?:html?|css|js|mjs|txt|xml|json|png|jpe?g|svg|ico|webp|avif|gif|woff2?|ttf|webm|mp4|pdf)$~iD', (string)$path)
                || preg_match('~\.(?:php\w*|phtml|phar|cgi|fcgi|pl|sh|py|rb|shtml|asp[x]?|jsp)(?:[./]|$)~i', (string)$path)) {
                throw new RuntimeException('Only static files can be switched. Use file publishing for application code.', 409);
            }
        }
        foreach ($review['changes'] as $path=>$change) {
            if ($change['after']) $files[$path] = $change['after'];
            else unset($files[$path]);
        }
        $dirs = $live['dirs'];
        foreach ($files as $path => $_) {
            if (isset($dirs[$path])) throw new RuntimeException('A static release cannot replace a directory with a file.', 409);
            for ($dir = dirname((string)$path); $dir !== '.'; $dir = dirname($dir)) {
                if (isset($files[$dir])) throw new RuntimeException('A static file blocks a release folder.', 409);
                $dirs[$dir] ??= 0755;
            }
        }
        if (count($files) + count($dirs) > 10000) throw new RuntimeException('Combined static tree exceeds 10,000 entries.', 413);
        ksort($dirs, SORT_STRING);
        ksort($files, SORT_STRING);
        $this->check();
        return compact('dirs','files');
    }

    private function activate(string $from, string $to, array $record, bool $rollback = false): void
    {
        [$source, $target] = $rollback ? ['new','old'] : ['old','new'];
        $temp = $this->link . '.next-' . bin2hex(random_bytes(12));
        try {
            if (!@symlink($to, $temp) || realpath($temp) !== $to
                || $this->tree->scan($from)['revision'] !== $record[$source.'Revision']
                || $this->tree->scan($to)['revision'] !== $record[$target.'Revision']
                || StageLocation::identity($from) !== $record[$source.'Identity']
                || StageLocation::identity($to) !== $record[$target.'Identity']
                || ActiveRelease::target($this->link) !== $from) throw ReleaseTree::changed();
            if ($rollback) $this->store->log($record,'recovering');
            ActiveRelease::invalidate($this->link);
            if (!@rename($temp, $this->link)
                || ActiveRelease::target($this->link) !== $to) throw ReleaseTree::changed();
        } finally {
            if (is_link($temp)) unlink($temp);
        }
    }

    public function publish(array $stage, array $review): array
    {
        ['files'=>$files, 'dirs'=>$dirs] = $this->candidate($review);
        $old = $this->store->live;
        $live = $review['live'];
        $root = $this->store->stagePath($stage);
        $this->store->reserve(array_sum(array_column($files,'size')));
        $id = bin2hex(random_bytes(16));
        $new = dirname($old) . '/release-' . $id;
        $record = $this->store->log(['id'=>$id,'method'=>'directory','stage'=>$stage['id'],'name'=>$stage['name'],
            'created'=>microtime(true),'count'=>count($review['changes']),'kept'=>$review['conflicts'],'retained'=>true,
            'previous'=>basename($old),'oldRevision'=>$live['revision'],'oldIdentity'=>$this->store->identity], 'preparing');
        if (!@mkdir($new, 0700)) throw new RuntimeException('Cannot prepare a new static directory.', 507);
        $record['newIdentity'] = StageLocation::identity($new);
        $this->store->write('release', $id, $record);
        foreach ($dirs as $dir => $_) {
            if (realpath(dirname("$new/$dir")) !== dirname("$new/$dir") || !@mkdir("$new/$dir", 0700)) throw new RuntimeException('Cannot prepare a static folder.', 507);
        }
        foreach ($files as $path=>$file) {
            $path = (string)$path;
            $source = isset($review['changes'][$path]) ? $root : $old;
            ReleaseTree::copy($this->tree->path($source,$path), $this->tree->path($new,$path), $file, $file['mode']);
        }
        // Set permissions from the leaves up. Verify the exact intended tree at activation.
        foreach (array_reverse($dirs, true) as $dir => $mode) {
            if (realpath("$new/$dir") !== "$new/$dir" || !chmod("$new/$dir", $mode)) throw ReleaseTree::changed();
        }
        if (StageLocation::identity($new) !== $record['newIdentity'] || !chmod($new, $live['mode'])) throw ReleaseTree::changed();
        $record['newRevision'] = ReleaseTree::revision($files, $dirs, $live['mode']);
        $this->store->write('changes',$id,$review['changes']);
        $record = $this->store->log($record, 'publishing');
        $this->activate($old, $new, $record);
        return $this->store->finish($record) + ['switched'=>true];
    }

    public function rollback(array $record): array
    {
        $this->check();
        $old = dirname($this->link) . '/versions/' . $record['previous'];
        $new = dirname($old) . '/release-' . $record['id'];
        $active = ActiveRelease::target($this->link);
        if (!$record['retained'] || !in_array($record['status'], ['preparing','publishing','recovering','published'],true)) throw ReleaseTree::changed();
        if ($record['status'] === 'preparing') {
            if ($active !== $old) throw ReleaseTree::changed();
            if (file_exists($new) || is_link($new)) {
                if (StageLocation::identity($new) !== ($record['newIdentity'] ?? null)) throw ReleaseTree::changed();
                $this->store->discard($new);
            }
            $record['retained'] = false;
            $this->store->log($record,'cancelled');
            return ['cancelled'=>true];
        }
        if ($active === $new) {
            $this->activate($new, $old, $record, true);
        } elseif ($active !== $old || $record['status'] === 'published' || StageLocation::identity($old) !== $record['oldIdentity']) {
            throw ReleaseTree::changed();
        }
        $this->store->log($record, 'rolled back');
        return ['switched'=>true];
    }
}
