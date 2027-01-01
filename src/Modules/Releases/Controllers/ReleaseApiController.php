<?php
declare(strict_types=1);

namespace FileMagician\Modules\Releases\Controllers;

use FileMagician\Core\Http\PreviewResponse;
use FileMagician\Core\Jobs\WorkspaceJobs;
use FileMagician\Core\Storage\StageLocation;
use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\ActiveRelease;
use FileMagician\Modules\Files\Services\PublishBatch;
use FileMagician\Modules\Files\Services\Workspace;
use FileMagician\Modules\Releases\Services\DatabaseIsolation;
use FileMagician\Modules\Releases\Services\DirectoryPublisher;
use FileMagician\Modules\Releases\Services\FilePublisher;
use FileMagician\Modules\Releases\Services\ReleaseStore;
use FileMagician\Modules\Releases\Services\ReleaseTree;
use FileMagician\Modules\Releases\Services\Staging;
use RuntimeException;

final class ReleaseApiController
{
    public static function dispatch(): never
    {
        header('Cache-Control: no-store');
        respond(self::handle(...));
    }

    private static function field(string $key): string
    {
        $value = $_POST[$key] ?? '';
        if (!is_string($value) || strlen($value) > 2048 || !preg_match('//u', $value)) {
            throw new RuntimeException('Invalid release field.', 400);
        }
        return $value;
    }

    private static function scope(): string
    {
        return StageLocation::scope(realpath(\FileMagician\Core\Storage\State::workspace()) ?: '');
    }

    private static function handle(): array|PreviewResponse
    {
        $action = self::field('action');
        $id = self::field('id');
        if ($action === 'create') {
            StageLocation::validate($id);
            $plan = $_SESSION['releasePlans'][$id] ?? null;
            if (isset($plan['job'])) {
                $completed = (new WorkspaceJobs())->status($plan['job']);
                if ($completed['kind'] !== 'stage_plan' || $completed['status'] !== 'completed'
                    || $completed['result']['id'] !== $id) throw ReleaseTree::changed();
                $plan['revision'] = $completed['result']['revision'];
            }
            if (!$plan || $plan['expires'] <= time() || $plan['revision'] !== self::field('revision')
                || $plan['scope'] !== self::scope()) {
                throw new RuntimeException('Review a new staging plan before creating a copy.', 409);
            }
            unset($_SESSION['releasePlans'][$id]);
        }
        if (self::field('background') === '1' && in_array($action, ['plan','create','compare'], true)) {
            if ($action === 'plan') $id = bin2hex(random_bytes(16));
            StageLocation::validate($id);
            $fields = compact('id') + ['revision'=>self::field('revision'), 'name'=>self::field('name')];
            $job = (new WorkspaceJobs())->start('stage_' . $action, $fields);
            if ($action === 'plan') {
                $plans = array_slice($_SESSION['releasePlans'] ?? [], -9, null, true);
                $plans[$id] = ['scope'=>self::scope(), 'job'=>$job['id'], 'expires'=>time()+900];
                $_SESSION['releasePlans'] = $plans;
            }
            session_write_close();
            return $job;
        }
        if ($action !== 'plan') session_write_close();
        $workspace = in_array($action, ['list','details','diff','compare','isolation','plan','create'], true)
            ? Workspace::configured(readOnly:true) : workspace();
        $store = new ReleaseStore($workspace->path('/'));
        // Copies read the live tree and write only private, unpublished paths. Serialize
        // quota checks and creation within this scope. Only ready records can be selected.
        if ($action === 'plan' || $action === 'create') {
            $copyLock = State::lock(basename($store->dir) . '.lock', $action === 'create');
        }
        $tree = new ReleaseTree($store->live);
        $staging = new Staging($store, $tree);
        $publisher = new FilePublisher($store, $tree, $workspace);
        $link = ActiveRelease::link();
        $directory = $link ? new DirectoryPublisher($store, $tree, $link) : null;
        $releases = in_array($action, ['details','diff','compare'], true) ? [] : $store->records('release');
        $pending = $latest = null;
        foreach ($releases as $record) {
            if ($record['status'] === 'published') $latest ??= $record['id'];
            if (in_array($record['status'], ['publishing','preparing','recovering'], true)) $pending = $record['id'];
        }
        if ($action === 'list') {
            $stages = $store->records('stage');
            foreach ($stages as &$stage) {
                $stage['path'] = StageLocation::destination($store->dir, $stage['id']);
                $stage['editor'] = routeUrl('manager', ['stage'=>$stage['id']]);
                $stage['assistant'] = routeUrl('assistant', ['stage'=>$stage['id']]);
                unset($stage['job'], $stage['version'], $stage['identity'], $stage['policy'], $stage['preview']['challenge']);
            }
            foreach ($releases as &$release) {
                unset($release['target'], $release['oldIdentity'], $release['newIdentity']);
            }
            return compact('stages','releases','pending','latest') + ['keep'=>$store->keep,'live'=>$store->live];
        }
        if ($pending && !in_array($action, ['details', 'rollback'], true)) {
            throw new RuntimeException('Recover the interrupted release before continuing.', 409);
        }
        if ($action === 'plan') {
            $plan = $staging->plan();
            $snapshot = $plan['snapshot'];
            unset($plan['snapshot']);
            $plans = array_slice($_SESSION['releasePlans'] ?? [], -9, null, true);
            $plans[$plan['id']] = ['scope'=>$store->dir,'revision'=>$snapshot['revision'],'expires'=>time()+900];
            $_SESSION['releasePlans'] = $plans;
            session_write_close();
            return $plan + ['count'=>count($snapshot['files']), 'revision'=>$snapshot['revision'],
                'bytes'=>$snapshot['bytes'], 'skipped'=>$snapshot['skipped']];
        }
        StageLocation::validate($id);
        if ($action === 'details') {
            $rows = [];
            foreach ($store->read('changes', $id) as $path=>$entry) {
                $rows[] = ['path'=>(string)$path,'kind'=>!$entry['before'] ? 'Add' : (!$entry['after'] ? 'Delete' : 'Update')];
            }
            return ['rows'=>$rows];
        }
        if (in_array($action, ['remove','publish','rollback','preview'], true) && self::field('confirm') !== $id) {
            throw new RuntimeException('Confirm this operation for the selected workspace or release.', 400);
        }
        if ($pending && $id !== $pending) {
            throw new RuntimeException('Recover the interrupted release before continuing.', 409);
        }
        if ($action === 'rollback') {
            $record = $store->read('release', $id);
            if (!$pending && ($id !== $latest || (new PublishBatch($workspace))->hasQueuedChanges())) {
                throw new RuntimeException('Finish queued edits and roll back active releases newest first.', 409);
            }
            if (($record['method'] ?? '') === 'directory') {
                if (!$directory) throw new RuntimeException('Restore the configured release link first.', 409);
                return $directory->rollback($record);
            }
            return $publisher->rollback($record);
        }
        if ($action === 'create') return $staging->create($id, self::field('revision'), self::field('name'));
        $stage = $store->read('stage', $id);
        if ($action === 'remove') return $staging->remove($stage);
        if ($action === 'isolation') return DatabaseIsolation::check($store->live,$store->stagePath($stage));
        if ($action === 'preview') return $staging->preview($stage, self::field('url'), self::field('code'));
        if ($action === 'diff') return new PreviewResponse($staging->diff($stage, self::field('path')), ['base','live','stage']);
        if ($action === 'compare') {
            $review = $staging->compare($stage);
            return Staging::review($review, $directory);
        }
        if ($action === 'publish') {
            $review = $staging->compare($stage);
            if (!hash_equals($review['revision'], self::field('revision'))) throw ReleaseTree::changed();
            if ($review['conflicts'] && self::field('keepLive') !== '1') {
                throw new RuntimeException('Resolve conflicts or explicitly keep the live versions.', 409);
            }
            if (!$review['changes']) throw new RuntimeException('There are no publishable file changes.', 409);
            if ((new PublishBatch($workspace))->hasQueuedChanges()) {
                throw new RuntimeException('Finish reviewing queued live edits before publishing a release.', 409);
            }
            unset($review['rows'], $review['skipped']);
            return match (self::field('method')) {
                '', 'files' => $publisher->publish($stage, $review),
                'directory' => $directory ? $directory->publish($stage, $review)
                    : throw new RuntimeException('Static directory switching is not configured.', 409),
                default => throw new RuntimeException('Unknown release method.', 400),
            };
        }
        throw new RuntimeException('Unknown release operation.', 400);
    }
}
