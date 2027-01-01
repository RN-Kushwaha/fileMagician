<?php
declare(strict_types=1);

namespace FileMagician\Modules\Releases\Services;

use FileMagician\Core\Configuration\Config;
use FileMagician\Core\Storage\Database;
use FileMagician\Core\Storage\StageLocation;
use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\Storage;
use RuntimeException;

/** Private release metadata, snapshots and per-release backups. Caller holds the workspace lock. */
final class ReleaseStore
{
    public readonly string $dir;
    public readonly int $keep;
    public readonly string $identity;

    public function __construct(public readonly string $live)
    {
        $this->dir = StageLocation::scope($live);
        $this->identity = StageLocation::identity($live);
        $this->keep = max(1, min(30, (int)(Config::get('FM_RELEASE_KEEP') ?: 5)));
        self::folder($this->dir);
    }

    public function target(): string
    {
        return ReleaseTree::digest([$this->live, $this->identity]);
    }

    public function assertLive(): void
    {
        if (StageLocation::identity($this->live) !== $this->identity || StageLocation::scope($this->live) !== $this->dir) {
            throw ReleaseTree::changed();
        }
    }

    public static function folder(string $dir): void
    {
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) || realpath($dir) !== $dir || (fileperms($dir) & 0077)) {
            throw new RuntimeException('A private release directory is unavailable.', 503);
        }
    }

    public function read(string $kind, string $id): array
    {
        StageLocation::validate($id);
        $file = "$this->dir/$kind-$id.json";
        if (realpath($file) !== $file || !is_file($file)) throw new RuntimeException('Unknown workspace or release.', 404);
        return json_decode(file_get_contents($file), true, 12, JSON_THROW_ON_ERROR);
    }

    public function write(string $kind, string $id, array $data): void
    {
        StageLocation::validate($id);
        $tmp = "$this->dir/.pending-" . bin2hex(random_bytes(16));
        if (!Storage::replaceStagedFile($tmp, "$this->dir/$kind-$id.json", json_encode($data, JSON_THROW_ON_ERROR), 0600)) {
            throw new RuntimeException('Cannot save release history. Check available disk space.', 507);
        }
    }

    public function records(string $kind): array
    {
        $rows = [];
        foreach (new \DirectoryIterator($this->dir) as $file) {
            if (preg_match("/^$kind-([0-9a-f]{32})\\.json$/D", $file->getFilename(), $m)) {
                $rows[] = $this->read($kind, $m[1]);
            }
        }
        usort($rows, static fn($a,$b) => $b['created'] <=> $a['created']);
        return $rows;
    }

    public function stagePath(array $stage): string
    {
        $root = StageLocation::destination($this->dir, $stage['id']);
        if ($stage['status'] !== 'ready' || StageLocation::identity($root) !== $stage['identity']) {
            throw new RuntimeException('The staging workspace is incomplete or changed.', 409);
        }
        return $root;
    }

    public function checkSpace(int $bytes): void
    {
        $free = function_exists('disk_free_space') ? @disk_free_space($this->dir) : false;
        if ($free !== false && $free < $bytes + 1048576) throw new RuntimeException('Not enough free space for this operation.', 507);
    }

    public function reserve(int $bytes): void
    {
        $this->checkSpace($bytes);
        if ($bytes > ReleaseTree::limit()) throw new RuntimeException('Staging and release storage quota exceeded.', 507);
        $total = $bytes;
        $entries = 0;
        $device = stat($this->dir)['dev'];
        $measure = function (string $dir, int $depth = 0) use (&$measure, &$total, &$entries, $device): void {
            if ($depth > 40 || stat($dir)['dev'] !== $device || realpath($dir) !== $dir) throw ReleaseTree::changed();
            foreach (new \FilesystemIterator($dir) as $entry) {
                if (++$entries > 100000) throw new RuntimeException('Remove unused staging workspaces or release backups.', 507);
                if ($entry->isLink()) continue;
                if ($entry->isDir()) $measure($entry->getPathname(), $depth+1);
                else $total += $entry->getSize();
                if ($total > ReleaseTree::limit()) throw new RuntimeException('Staging and release storage quota exceeded.', 507);
            }
        };
        try {
            $measure($this->dir);
            foreach ($this->records('stage') as $stage) {
                if ($stage['status'] === 'removing' || !isset($stage['identity'])) {
                    throw new RuntimeException('Remove the incomplete workspace before continuing.', 409);
                }
                $root = StageLocation::destination($this->dir, $stage['id']);
                if (StageLocation::identity($root) !== $stage['identity']) throw ReleaseTree::changed();
                $measure($root);
            }
        } finally {
            $measure = null;
        }
    }

    /** Only unlink links themselves. Never recurse through mounts or replaced roots. */
    public function discard(string $path): void
    {
        $remaining = 100000;
        $this->discardItem($path, stat($this->dir)['dev'], 0, $remaining);
    }

    private function discardItem(string $path, int $device, int $depth, int &$remaining): void
    {
        clearstatcache(true);
        if (!file_exists($path) && !is_link($path)) return;
        $stat = @lstat($path);
        if (!$stat || $stat['dev'] !== $device || $depth > 48 || --$remaining < 0 || realpath(dirname($path)) !== dirname($path)) {
            throw new RuntimeException('Check the cleanup path, mounts and folder depth before retrying.', 409);
        }
        if (is_link($path) || !is_dir($path)) {
            $removed = @unlink($path);
        } else {
            if (realpath($path) !== $path) throw ReleaseTree::changed();
            foreach (new \FilesystemIterator($path) as $item) {
                $this->discardItem($item->getPathname(), $device, $depth+1, $remaining);
            }
            $removed = @rmdir($path);
        }
        if (!$removed) throw new RuntimeException('Could not finish cleanup. Check permissions and retry.', 503);
    }

    public function log(array $record, string $status): array
    {
        $record['status'] = $status;
        $record['updated'] = microtime(true);
        $this->write('release', $record['id'], $record);
        Database::log('release', $record['id'], 200, '', $status);
        return $record;
    }

    public function finish(array $record): array
    {
        $this->log($record, 'published');
        $result = ['id'=>$record['id']];
        try {
            $this->prune();
        } catch (\Throwable $error) {
            error_log('Release retention cleanup failed: ' . $error->getMessage());
            $result['warning'] = 'Published. Check private backup permissions. Retention cleanup failed.';
        }
        return $result;
    }

    private function prune(): void
    {
        $count = 0;
        foreach ($this->records('release') as $i => $record) {
            $id = $record['id'];
            if ($record['status'] === 'cancelled' && $i >= 100) @unlink("$this->dir/release-$id.json");
            if (!in_array($record['status'], ['published','rolled back'], true)) continue;
            if (++$count > $this->keep || $i >= 100) {
                if ($record['retained']) {
                    $record['retained'] = false;
                    $this->write('release', $id, $record);
                }
                $this->discard("$this->dir/backup-$id");
                $this->discard("$this->dir/changes-$id.json");
            }
            if ($i >= 100) @unlink("$this->dir/release-$id.json");
        }
    }
}
