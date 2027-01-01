<?php
declare(strict_types=1);

namespace FileMagician\Modules\Releases\Services;

use FileMagician\Core\Storage\Database;
use FileMagician\Core\Storage\StageLocation;
use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\Storage;
use FileMagician\Core\Storage\WorkspacePaths;
use RuntimeException;

final class Staging
{
    public function __construct(private ReleaseStore $store, private ReleaseTree $tree) {}

    public function plan(?string $id = null, ?array $snapshot = null): array
    {
        $id ??= bin2hex(random_bytes(16));
        $destination = StageLocation::destination($this->store->dir, $id);
        if (WorkspacePaths::inside($destination, $this->store->live)
            || file_exists($destination) || is_link($destination) || dirname($destination) === '/'
            || stat(dirname($destination))['dev'] !== stat($this->store->live)['dev']) {
            throw new RuntimeException('Staging requires a separate private destination on the workspace filesystem.', 409);
        }
        if (count($this->store->records('stage')) >= 5) throw new RuntimeException('Remove an unused workspace first. The limit is five per project.', 409);
        $snapshot ??= $this->tree->scan($this->store->live);
        $estimate = 2 * $snapshot['bytes'] + strlen(json_encode($snapshot, JSON_THROW_ON_ERROR));
        $this->store->reserve($estimate);
        if (!is_writable(dirname($destination))) throw new RuntimeException('Grant PHP access to create a private staging folder beside state.', 503);
        return compact('id','destination','estimate','snapshot') + ['free'=>function_exists('disk_free_space') ? @disk_free_space($this->store->dir) : false];
    }

    public function create(string $id, string $revision, string $name): array
    {
        $plan = $this->plan($id);
        $stage = $this->begin($plan, $revision, $name);
        $root = $plan['destination'];
        $snapshot = $plan['snapshot'];
        foreach ($snapshot['dirs'] as $dir => $_) $this->copyFolder($root, (string)$dir);
        foreach ($snapshot['files'] as $path => $file) {
            $path = (string)$path;
            $backup = $this->store->dir . "/base-$id/" . hash('sha256', $path);
            ReleaseTree::copy($this->tree->path($this->store->live, $path), $backup, $file, 0600);
            ReleaseTree::copyDraft($backup, $this->tree->path($root, $path), $file['size']);
        }
        return $this->finish($stage, $snapshot);
    }

    public function begin(array $plan, string $revision, string $name, ?string $job = null): array
    {
        $id = $plan['id'];
        $name = trim($name);
        if ($name === '' || strlen($name) > 80 || preg_match('/[[:cntrl:]]/u', $name) !== 0) {
            throw new RuntimeException('Enter a workspace name up to 80 bytes.', 400);
        }
        $snapshot = $plan['snapshot'];
        if (!hash_equals($snapshot['revision'], $revision)) throw ReleaseTree::changed();
        $root = $plan['destination'];
        $base = $this->store->dir . "/base-$id";
        if (file_exists($this->store->dir . "/stage-$id.json") || file_exists($base) || is_link($base)) throw ReleaseTree::changed();
        $stage = compact('id','name','revision') + ['policy'=>$this->tree->policy,'version'=>bin2hex(random_bytes(16)),'status'=>'copying','created'=>microtime(true),
            'count'=>count($snapshot['files']), 'bytes'=>$snapshot['bytes'], 'preview'=>null];
        if ($job !== null) $stage['job'] = $job;
        $this->store->write('stage', $id, $stage);
        if (!@mkdir($root, 0700)) throw new RuntimeException('Cannot create the staging folder beside private state.', 507);
        $stage['identity'] = StageLocation::identity($root);
        $this->store->write('stage', $id, $stage);
        ReleaseStore::folder($base);
        return $stage;
    }

    public function copyFolder(string $root, string $dir): void
    {
        $parent = dirname("$root/$dir");
        if (realpath($parent) !== $parent || !@mkdir("$root/$dir", 0700)) throw new RuntimeException('Cannot copy staging folders.', 507);
    }

    public function finish(array $stage, array $snapshot): array
    {
        $id = $stage['id'];
        $revision = $stage['revision'];
        $root = StageLocation::destination($this->store->dir, $id);
        if ($this->tree->scan($this->store->live)['revision'] !== $revision || StageLocation::identity($root) !== $stage['identity']) {
            throw ReleaseTree::changed();
        }
        $this->store->assertLive();
        $draft = $this->tree->scan($root);
        if (array_keys($draft['dirs']) !== array_keys($snapshot['dirs']) || $draft['skipped'] || count($draft['files']) !== count($snapshot['files'])) {
            throw ReleaseTree::changed();
        }
        foreach ($snapshot['files'] as $path => $file) {
            if (($draft['files'][$path]['hash'] ?? null) !== $file['hash']) throw ReleaseTree::changed();
        }
        $this->store->write('base', $id, $snapshot);
        $stage['status'] = 'ready';
        $this->store->write('stage', $id, $stage);
        return ['id'=>$id];
    }

    public function remove(array $stage): array
    {
        $id = $stage['id'];
        $root = StageLocation::destination($this->store->dir, $id);
        if (is_link($root) || (file_exists($root) && StageLocation::identity($root) !== ($stage['identity'] ?? null))) {
            throw new RuntimeException('Check the replaced staging folder manually before removing it.', 409);
        }
        $stage['status'] = 'removing';
        $this->store->write('stage', $id, $stage);
        $state = State::directory();
        $history = 'history-' . hash('sha256', $root);
        foreach ([$root, $this->store->dir . "/assistant-$id", "$state/$history", "$state/generation-$history", $this->store->dir . "/base-$id",
            $this->store->dir . "/base-$id.json"] as $path) {
            $this->store->discard($path);
        }
        Database::open()?->users()?->forgetWorkspace($root);
        if (!unlink($this->store->dir . "/stage-$id.json")) throw new RuntimeException('Cannot finish cleanup.', 503);
        return ['removed'=>true];
    }

    private function marker(string $root, ?array $preview): ?string
    {
        $file = $preview['file'] ?? '';
        if (!isset($preview['challenge']) || !preg_match('/^fm-preview-[a-f0-9]{32}\.txt$/D', $file)) return null;
        $path = "$root/$file";
        clearstatcache(true);
        if (!is_file($path) || realpath($path) !== $path || filesize($path) !== 24 || stat($path)['nlink'] !== 1
            || @hash_file('sha256', $path) !== $preview['challenge']) return null;
        return $path;
    }

    /** The browser opens the marker. Never make server-side requests to user-supplied URLs. */
    public function preview(array $stage, string $url, string $code): array
    {
        $root = $this->store->stagePath($stage);
        if (DatabaseIsolation::check($this->store->live,$root)['risk']) {
            throw new RuntimeException('Matching database targets detected. Configure a separate staging database before checking a preview.',409);
        }
        $previous = $stage['preview'];
        if ($code !== '') {
            $preview = $stage['preview'];
            if (!$this->marker($root, $preview) || $preview['expires'] <= time()
                || !hash_equals($preview['challenge'], hash('sha256', trim($code)))) {
                throw new RuntimeException('The marker code is incorrect or expired. Start another check.', 400);
            }
            $stage['preview'] = ['url'=>$preview['url'],'verified'=>time()];

        } else {
            $url = rtrim(trim($url), '/') . '/';
            $parts = parse_url($url);
            if (strlen($url) > 1024 || !filter_var($url, FILTER_VALIDATE_URL) || !isset($parts['host'])
                || array_intersect(['user','pass','query','fragment'], array_keys($parts))
                || str_contains($url, '\\') || ($parts['scheme'] !== 'https'
                    && !($parts['scheme'] === 'http' && in_array($parts['host'], ['localhost','127.0.0.1','[::1]'], true)))) {
                throw new RuntimeException('Use a protected HTTPS folder URL or a local loopback URL without credentials or query parameters.', 400);
            }
            $secret = bin2hex(random_bytes(12));
            $marker = 'fm-preview-' . bin2hex(random_bytes(16)) . '.txt';
            $path = "$root/$marker";
            if (file_exists($path) || is_link($path) || !Storage::replaceStagedFile($root . '/.check-' . bin2hex(random_bytes(12)), $path, $secret, 0600)) {
                throw new RuntimeException('Cannot write a staging marker.', 503);
            }
            $stage['preview'] = ['url'=>$url,'file'=>$marker,'marker'=>$url . $marker,'challenge'=>hash('sha256',$secret),'expires'=>time()+600];
        }
        $this->store->write('stage', $stage['id'], $stage);
        if ($marker = $this->marker($root, $previous)) @unlink($marker);
        return ['saved'=>true];
    }

    private function reviewRoot(array $stage): string
    {
        if (($stage['policy'] ?? '') !== $this->tree->policy) {
            throw new RuntimeException('Exclusions changed. Create a fresh workspace.', 409);
        }
        return $this->store->stagePath($stage);
    }

    public function compare(array $stage): array
    {
        $root = $this->reviewRoot($stage);
        return $this->compareSnapshots($stage, $this->tree->scan($this->store->live), $this->tree->scan($root));
    }

    public function compareSnapshots(array $stage, array $live, array $draft): array
    {
        $root = $this->reviewRoot($stage);
        $base = $this->store->read('base', $stage['id']);
        $this->store->assertLive();
        $this->store->stagePath($stage);
        $revision = ReleaseTree::digest([$this->store->live, $this->store->identity, $stage['id'], $base['revision'], $live['revision'], $draft['revision']]);
        $changes = $rows = [];
        $conflicts = 0;
        foreach ($base['files'] + $live['files'] + $draft['files'] as $path => $_) {
            $path = (string)$path;
            $original = $base['files'][$path]['hash'] ?? null;
            $before = $live['files'][$path] ?? null;
            $after = $draft['files'][$path] ?? null;
            $current = $before['hash'] ?? null;
            $next = $after['hash'] ?? null;
            if ($original === $next && $current === $original) continue;
            if ($this->tree->excluded($path)) throw new RuntimeException('Exclusions changed. Create a fresh workspace.', 409);
            if ($next === $current) $kind = 'Already live';
            elseif ($next === $original) $kind = 'Live only';
            elseif ($original !== $current) {
                $kind = 'Conflict';
                ++$conflicts;
            } else {
                $kind = !$before ? 'Add' : (!$after ? 'Delete' : 'Update');
                if ($after) $after['mode'] = $before['mode'] ?? 0644;
                $changes[$path] = compact('before','after');
            }
            $rows[] = compact('path','kind') + ['size'=>$after['size'] ?? 0];
        }
        $isolation = DatabaseIsolation::check($this->store->live,$root);
        $skipped = array_values(array_unique([...$live['skipped'], ...$draft['skipped']]));
        return compact('revision','rows','changes','conflicts','skipped','isolation') + ['live'=>$live];
    }

    public static function review(array $review, ?DirectoryPublisher $directory): array
    {
        $review['directory'] = false;
        if ($directory) {
            try {
                $directory->candidate($review);
                $review['directory'] = true;
            } catch (RuntimeException $error) {
                $review['reason'] = $error->getMessage();
            }
        }
        $review['count'] = count($review['changes']);
        unset($review['changes'], $review['live']);
        return $review;
    }

    public function diff(array $stage, string $path): array
    {
        $base = $this->store->read('base', $stage['id']);
        $root = $this->reviewRoot($stage);
        $original = $this->store->dir . '/base-' . $stage['id'] . '/' . hash('sha256', $path);
        $files = ['base'=>isset($base['files'][$path]) ? $original : null,
            'live'=>$this->tree->path($this->store->live, $path), 'stage'=>$this->tree->path($root, $path)];
        $result = [];
        foreach ($files as $side => $file) {
            if (!$file || !is_file($file)) {
                $result[$side] = '';
                continue;
            }
            if (realpath($file) !== $file || filesize($file) > 524288) throw new RuntimeException('Preview limited to 512 KiB per text file.', 413);
            $text = file_get_contents($file, false, null, 0, 524289);
            if ($text === false || strlen($text) > 524288 || ReleaseTree::sensitive($text)) {
                throw new RuntimeException('Preview hidden for binary or potentially sensitive content.', 403);
            }
            $result[$side] = $text;
        }
        return $result;
    }
}
