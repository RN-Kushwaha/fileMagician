<?php
declare(strict_types=1);

namespace FileMagician\Modules\Releases\Services;

use FileMagician\Core\Jobs\JobBatch;
use FileMagician\Core\Storage\ActiveRelease;
use FileMagician\Core\Storage\StageLocation;
use FileMagician\Core\Storage\Storage;
use FileMagician\Modules\Files\Services\Workspace;
use RuntimeException;

/** Only creates private copies and read-only reviews. Publishing is never a queued operation. */
final class StagingJob
{
    private ReleaseStore $store;
    private ReleaseTree $tree;
    private Staging $staging;
    private array $input;
    private string $id;

    public function __construct(Workspace $fs, private JobBatch $batch)
    {
        $this->store = new ReleaseStore($fs->path('/'));
        $this->tree = new ReleaseTree($this->store->live, $batch->check(...));
        $this->staging = new Staging($this->store, $this->tree);
        $this->input = $batch->read('input');
        $this->id = $this->input['id'];
        StageLocation::validate($this->id);
    }

    private function owned(): ?array
    {
        if ($this->batch->state['kind'] !== 'stage_create'
            || !is_file($this->store->dir . "/stage-$this->id.json")) return null;
        $stage = $this->store->read('stage', $this->id);
        return ($stage['job'] ?? null) === $this->batch->state['id'] ? $stage : null;
    }

    public function committed(): ?array
    {
        $stage = $this->owned();
        return ($stage['status'] ?? '') === 'ready' ? ['id'=>$this->id] : null;
    }

    public function cleanup(): void
    {
        $stage = $this->owned();
        if ($stage && in_array($stage['status'], ['copying','removing'], true)) $this->staging->remove($stage);
    }

    public function advance(): ?array
    {
        foreach ($this->store->records('release') as $release) {
            if (in_array($release['status'], ['publishing','preparing','recovering'], true)) {
                throw new RuntimeException('Recover the interrupted release before continuing.', 409);
            }
        }
        $job = &$this->batch->state;
        if ($job['phase'] === 'prepare') {
            $job['policy'] = $this->tree->policy;
            $this->schedule('live', $this->store->live);
            return null;
        }
        if ($job['policy'] !== $this->tree->policy) throw ReleaseTree::changed();
        if ($job['phase'] === 'live' || $job['phase'] === 'draft') {
            $stage = $job['kind'] === 'stage_compare' ? $this->store->read('stage', $this->id) : null;
            $root = $stage ? $this->store->stagePath($stage) : null;
            $snapshot = $this->hashBatch($job['phase'] === 'live' ? $this->store->live : $root);
            if (!$snapshot) return null;
            if ($stage) {
                if ($job['phase'] === 'live') {
                    $this->schedule('draft', $root);
                    return null;
                }
                $review = $this->staging->compareSnapshots($stage, $this->batch->read('live'), $snapshot);
                $link = ActiveRelease::link();
                return ['stageId'=>$this->id] + Staging::review($review, $link ? new DirectoryPublisher($this->store, $this->tree, $link) : null);
            }
            if ($job['kind'] === 'stage_plan') {
                $plan = $this->staging->plan($this->id, $snapshot);
                unset($plan['snapshot']);
                return $plan + ['count'=>count($snapshot['files']), 'bytes'=>$snapshot['bytes'],
                    'skipped'=>$snapshot['skipped'], 'revision'=>$snapshot['revision']];
            }
            $this->batch->phase('initialize');
            return null;
        }
        $snapshot = $this->batch->read('live');
        $stage = $this->owned();
        if ($job['phase'] === 'initialize') {
            if (!$stage) {
                $plan = $this->staging->plan($this->id, $snapshot);
                $stage = $this->staging->begin($plan, $this->input['revision'], $this->input['name'], $job['id']);
            }
            $this->batch->phase('copy', count($snapshot['dirs']) + count($snapshot['files']));
            return null;
        }
        $root = StageLocation::destination($this->store->dir, $this->id);
        $base = $this->store->dir . "/base-$this->id";
        if (!$stage || $stage['status'] !== 'copying' || ($stage['identity'] ?? null) !== StageLocation::identity($root)
            || realpath($base) !== $base || $stage['revision'] !== $snapshot['revision']) throw ReleaseTree::changed();
        if ($job['phase'] === 'validate') {
            $this->store->reserve(0);
            return $this->staging->finish($stage, $snapshot);
        }
        $dirs = array_keys($snapshot['dirs']);
        $files = array_keys($snapshot['files']);
        while ($job['done'] < $job['total']) {
            $i = $job['done'];
            if ($i < count($dirs)) {
                if (!$this->batch->take(0)) break;
                $dir = (string)$dirs[$i];
                if (!is_dir("$root/$dir")) $this->staging->copyFolder($root, $dir);
                elseif (realpath("$root/$dir") !== "$root/$dir") throw ReleaseTree::changed();
            } else {
                $path = (string)$files[$i - count($dirs)];
                $file = $snapshot['files'][$path];
                if (!$this->batch->take($file['size'])) break;
                $backup = "$base/" . hash('sha256', $path);
                $this->copy($this->tree->path($this->store->live, $path), $backup, $file, true);
                $this->copy($backup, $this->tree->path($root, $path), $file, false);
            }
            ++$job['done'];
        }
        if ($job['done'] === $job['total']) $this->batch->phase('validate', 1);
        return null;
    }

    private function schedule(string $phase, string $root): void
    {
        $inventory = $this->tree->inventory($root);
        $this->batch->write($phase, $inventory);
        $this->batch->phase($phase, count($inventory['files']));
    }

    private function hashBatch(string $root): ?array
    {
        $job = &$this->batch->state;
        $tree = $this->batch->read($job['phase']);
        $files = array_keys($tree['files']);
        while ($job['done'] < $job['total']) {
            $path = (string)$files[$job['done']];
            $before = $tree['files'][$path];
            if (!$this->batch->take($before['size'])) break;
            $file = $this->tree->inspect($root, $path);
            if (!$file || $file['size'] !== $before['size'] || $file['mode'] !== $before['mode']) throw ReleaseTree::changed();
            $tree['files'][$path] = $file;
            ++$job['done'];
        }
        if ($job['done'] === $job['total']) {
            $tree['revision'] = ReleaseTree::revision($tree['files'], $tree['dirs'], $tree['mode'], $tree['skipped']);
        }
        $this->batch->write($job['phase'], $tree);
        return $tree['revision'] ? $tree : null;
    }

    /** An interrupted copy leaves either a disposable temporary file or the exact checked destination. */
    private function copy(string $source, string $target, array $file, bool $original): void
    {
        $tmp = $this->batch->dir . '/copy';
        Storage::discard($tmp);
        if (file_exists($target) || is_link($target)) {
            if (!is_file($target) || realpath($target) !== $target || stat($target)['nlink'] !== 1
                || hash_file('sha256', $target) !== $file['hash']) throw ReleaseTree::changed();
            return;
        }
        if ($original) ReleaseTree::copy($source, $tmp, $file, 0600);
        else ReleaseTree::copyDraft($source, $tmp, $file['size']);
        if (!rename($tmp, $target)) throw new RuntimeException('Cannot complete staging copy.', 507);
    }
}
