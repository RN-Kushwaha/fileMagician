<?php
declare(strict_types=1);

namespace FileMagician\Core\Jobs;

use FileMagician\Core\Configuration\Projects;
use FileMagician\Core\Storage\StageLocation;
use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\Storage;
use FileMagician\Modules\Archives\Services\ArchiveJob;
use FileMagician\Modules\Archives\Services\BackupVerification;
use FileMagician\Modules\Files\Services\Workspace;
use FileMagician\Modules\Releases\Services\StagingJob;
use RuntimeException;
use Throwable;

/** A single private slot per authorized workspace. Status and cancellation never queue behind a worker. */
final class WorkspaceJobs
{
    private string $slot;
    private string $dir;
    private string $root;

    public function __construct()
    {
        if (Projects::managed() && !Projects::id()) throw new RuntimeException('Choose an approved project.', 403);
        $path = State::workspace();
        State::assertWorkspaceSelection($path);
        $this->root = realpath($path) ?: '';
        $identity = StageLocation::identity($this->root);
        $this->slot = 'jobs-' . hash('sha256', json_encode([$this->root, $identity, Projects::id(),
            StageLocation::id(), State::workspaceVersion()], JSON_THROW_ON_ERROR));
        $this->dir = State::directory() . '/' . $this->slot;
        if (is_link($this->dir) || (file_exists($this->dir) && (!is_dir($this->dir) || fileperms($this->dir) & 0077))) {
            throw new RuntimeException('Unsafe job directory.', 503);
        }
    }

    private function authorize(string $kind): void
    {
        if (Projects::mode() === 'readonly' && !in_array($kind, ['backup','verify'], true)) {
            throw new RuntimeException('This project is read-only.', 403);
        }
        if (str_starts_with($kind, 'stage_') && StageLocation::id()) throw new RuntimeException('Open the live project.', 403);
    }

    public function start(string $kind, array $fields, ?array $upload = null): array
    {
        $this->authorize($kind);
        $lock = State::lock($this->slot . '.lock', wait:false);
        if (!$lock) throw new RuntimeException('Another job is running. Check progress first.', 409);
        if (is_file("$this->dir/job")) {
            $prior = $this->load(checkOwner:false);
            // A closed browser may leave no owner able to drive or cancel the job.
            // Reconcile commit evidence and clean expired private copies under this
            // same slot lock. Never return the previous session's result.
            if (self::active($prior) && $prior['expires'] <= time()) {
                $prior = $this->advanceLocked($prior);
            }
            if (self::active($prior)) throw new RuntimeException('Resume or cancel the current job first.', 409);
        }
        if (!is_dir($this->dir) && !mkdir($this->dir, 0700)) throw new RuntimeException('Cannot create private job storage.', 507);
        $id = bin2hex(random_bytes(16));
        if (!mkdir("$this->dir/work-$id", 0700)) throw new RuntimeException('Cannot prepare the job.', 507);
        $job = ['id'=>$id, 'owner'=>sessionToken(), 'kind'=>$kind, 'status'=>'queued', 'phase'=>'prepare',
            'done'=>0, 'total'=>0, 'attempt'=>0, 'expires'=>time()+1800];
        $batch = new JobBatch($this->dir . '/work-' . $job['id'], $job);
        try {
            $batch->write('input', $fields);
            if ($kind === 'verify') {
                $source = BackupVerification::upload($upload ?? []);
                if (!move_uploaded_file($source, "$batch->dir/input.zip")) throw new RuntimeException('Cannot stage backup.', 507);
            }
            $this->save($job);
        } catch (Throwable $error) {
            Storage::discard($batch->dir);
            throw $error;
        }
        // Keep the previous result accessible until the new record is durable.
        foreach (new \FilesystemIterator($this->dir) as $old) {
            if (preg_match('/^work-[0-9a-f]{32}$/D', $old->getFilename()) && $old->getPathname() !== $batch->dir) {
                Storage::discard($old->getPathname());
            }
        }
        return $this->view($job);
    }

    private function load(?string $id = null, bool $checkOwner = true): array
    {
        $path = "$this->dir/job";
        if (!is_file($path) || realpath($path) !== $path || filesize($path) > 16384) {
            throw new RuntimeException('No job in this workspace.', 404);
        }
        $job = json_decode(file_get_contents($path), true, 6, JSON_THROW_ON_ERROR);
        if (($id !== null && $job['id'] !== $id) || ($checkOwner && PHP_SAPI !== 'cli' && $job['owner'] !== sessionToken())) {
            throw new RuntimeException('Job unavailable in this workspace.', 404);
        }
        if (!preg_match('/^[0-9a-f]{32}$/D', $job['id'])) throw new RuntimeException('Invalid job record.', 409);
        $work = $this->dir . '/work-' . $job['id'];
        if (realpath($work) !== $work || !is_dir($work) || fileperms($work) & 0077) {
            throw new RuntimeException('Private job storage unavailable.', 409);
        }
        $this->authorize($job['kind']);
        return $job;
    }

    private function save(array $job): void
    {
        if (!Storage::replaceStagedFile("$this->dir/.next", "$this->dir/job", json_encode($job, JSON_THROW_ON_ERROR), 0600)) {
            throw new RuntimeException('Cannot record job progress.', 507);
        }
    }

    private static function active(array $job): bool
    {
        return in_array($job['status'], ['queued','running'], true);
    }

    private function view(array $job): array
    {
        $view = array_intersect_key($job, array_flip(['id','kind','status','phase','done','total','expires','message']));
        if ($job['status'] === 'completed') {
            $view['result'] = (new JobBatch($this->dir . '/work-' . $job['id'], $job))->read('result');
        }
        $view['worker'] = is_file("$this->dir/worker") && filemtime("$this->dir/worker") > time() - 75;
        return $view;
    }

    public function status(?string $id = null): array
    {
        return $this->view($this->load($id));
    }

    public function cancel(string $id): array
    {
        $job = $this->load($id);
        if (!self::active($job)) return $this->view($job);
        if (!@touch("$this->dir/work-$id/cancel")) throw new RuntimeException('Could not request cancellation.', 507);
        return $this->step($id);
    }

    public function download(string $id): array
    {
        $lock = State::lock($this->slot . '.lock', false);
        $job = $this->load($id);
        $path = "$this->dir/work-$id/backup.zip";
        if ($job['status'] !== 'completed' || $job['kind'] !== 'backup' || time() >= $job['expires']
            || realpath($path) !== $path || !($stream = @fopen($path, 'rb'))) {
            throw new RuntimeException('Backup unavailable. Create a new backup.', 410);
        }
        return ['bytes'=>fstat($stream)['size'], 'stream'=>$stream];
    }

    public function step(string $id): array
    {
        $lock = State::lock($this->slot . '.lock', wait:false);
        $job = $this->load($id);
        if (!self::active($job)) return $this->view($job);
        if (!$lock) return $this->view($job) + ['busy'=>true];
        return $this->advanceLocked($job);
    }

    private function advanceLocked(array $job): array
    {
        $batch = new JobBatch($this->dir . '/work-' . $job['id'], $job);
        $release = str_starts_with($job['kind'], 'stage_');
        $write = in_array($job['kind'], ['extract','compress'], true) && $job['phase'] === 'publish';
        $operation = null;
        $advancing = false;
        $result = null;
        try {
            // Yield a busy slice before recording an attempt. A waiting job must
            // not tie up a PHP worker or spend its interrupted-write retries.
            try {
                $fs = Workspace::configured(readOnly:!$write,wait:false);
            } catch (RuntimeException $error) {
                if ($error->getCode() === 429) return $this->view($job) + ['busy'=>true];
                throw $error;
            }
            if ($fs->path('/') !== $this->root) throw new RuntimeException('Workspace changed.', 409);
            if ($release) {
                $copyLock = State::lock(basename(StageLocation::scope($this->root)) . '.lock',wait:false);
                if (!$copyLock) return $this->view($job) + ['busy'=>true];
            }
            $job['status'] = 'running';
            ++$job['attempt'];
            $this->save($job);
            $batch->state = $job;
            if ($release) {
                $operation = new StagingJob($fs, $batch);
            } else {
                $operation = new ArchiveJob($fs, $batch);
            }
            $result = $operation->committed();
            if ($result === null) {
                $batch->check();
                if ($job['attempt'] > 3) throw new RuntimeException('Job interrupted too many times.', 409);
                $advancing = true;
                $result = $operation->advance();
            }
            $job = $batch->state;
            $job['attempt'] = 0;
        } catch (Throwable $error) {
            // An exception after the filesystem commit (e.g. updating activity)
            // must not turn a successful operation into a repeatable failure.
            if ($advancing) $result = $operation->committed();
            $job['status'] = $batch->cancelled() ? 'cancelled' : ($batch->expired() ? 'timed_out' : 'failed');
            $job['message'] = match ($job['status']) {
                'cancelled'=>'Operation cancelled.', 'timed_out'=>'Operation timed out.',
                default=>$error instanceof RuntimeException && $error->getCode() >= 400 ? $error->getMessage() : 'The job could not finish.',
            };
            if ($result === null && $release && $operation) {
                try { $operation->cleanup(); }
                catch (Throwable) { $job['message'] .= ' Review the incomplete copy in Releases.'; }
            }
        }
        // A failed status write leaves the old cursor and commit evidence for recovery.
        if ($result !== null) {
            unset($job['message']);
            $batch->write('result', $result);
            $job['status'] = 'completed';
            $job['done'] = $job['total'];
        }
        $this->save($job);
        if (!self::active($job)) {
            foreach (new \FilesystemIterator($batch->dir) as $item) {
                if ($job['status'] === 'completed' && ($item->getFilename() === 'result'
                    || ($job['kind'] === 'backup' && $item->getFilename() === 'backup.zip'))) continue;
                Storage::discard($item->getPathname());
            }
        }
        return $this->view($job);
    }

    public static function worker(array $argv): int
    {
        try {
            $config = State::lock('workspace-config.lock', false, false);
            if (!$config) return 0;
            if (isset($argv[2]) && $argv[2] !== '-') Projects::select($argv[2]);
            if (isset($argv[3])) StageLocation::select($argv[3], 'files');
            $runner = new self();
            if (!is_dir($runner->dir) && !@mkdir($runner->dir, 0700) && !is_dir($runner->dir)) return 1;
            $lease = State::lock($runner->slot . '.worker.lock', wait:false);
            if (!$lease) return 0;
            touch("$runner->dir/worker");
            if (!is_file("$runner->dir/job")) return 0;
            $job = $runner->load();
            $start = hrtime(true);
            for ($count = 0; $count < 32 && self::active($job) && hrtime(true) - $start < 15000000000; ++$count) {
                $job = $runner->step($job['id']);
                if (!empty($job['busy'])) break;
                gc_collect_cycles();
            }
            // Leave a grace period for a polling browser to observe a timeout.
            if (!self::active($job) && time() >= $job['expires'] + 300) {
                $lock = State::lock($runner->slot . '.lock', wait:false);
                if ($lock && $runner->load()['id'] === $job['id']) {
                    unlink("$runner->dir/job");
                    Storage::discard($runner->dir . '/work-' . $job['id']);
                }
            }
            echo $job['status'] . PHP_EOL;
            return $job['status'] === 'failed' ? 1 : 0;
        } catch (Throwable $error) {
            fwrite(STDERR, "Workspace worker unavailable. Check the approved workspace and private state.\n");
            return 1;
        }
    }
}
