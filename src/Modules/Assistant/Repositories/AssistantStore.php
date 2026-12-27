<?php
declare(strict_types=1);

namespace FileMagician\Modules\Assistant\Repositories;

use FileMagician\Core\Storage\StageLocation;
use FileMagician\Core\Storage\State;
use FileMagician\Core\Storage\Storage;
use FileMagician\Modules\Assistant\Providers\ModelClient;
use FileMagician\Modules\Releases\Services\ReleaseStore;
use FileMagician\Modules\Releases\Services\ReleaseTree;
use RuntimeException;

/** A project owns the provider profile. Only one staging copy can access a proposal. */
final class AssistantStore
{
    private string $project;
    private string $history;
    private const LIMIT = 20;
    private const SUMMARY = ['id','created','status','provider','model','mode','checkpoint'];
    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct()
    {
        $this->project = StageLocation::projectState();
        ReleaseStore::folder($this->project);
        $this->history = $this->project . '/assistant-' . StageLocation::id();
        if (!is_dir($this->history)) {
            $lock = $this->lock();
        }
        ReleaseStore::folder($this->history);
    }

    private function lock()
    {
        return State::lock('ai-' . hash('sha256', $this->project) . '.lock');
    }

    private function read(string $file): string
    {
        if (realpath($file) !== $file || !is_file($file) || (fileperms($file) & 0077) || stat($file)['nlink'] !== 1
            || ($data = @file_get_contents($file,false,null,0,1048577)) === false || strlen($data) > 1048576) {
            throw new RuntimeException('Private assistant data unavailable. Check permissions.', 503);
        }
        return $data;
    }

    private function write(string $file, #[\SensitiveParameter] string $data): void
    {
        $tmp = dirname($file) . '/.pending-' . bin2hex(random_bytes(16));
        if (strlen($data) > 1048576 || !Storage::replaceStagedFile($tmp, $file, $data, 0600)) {
            throw new RuntimeException('Cannot store assistant data. Check private storage.', 507);
        }
    }

    private function encryptionKey(bool $create): string
    {
        if (!function_exists('sodium_crypto_secretbox')) throw new RuntimeException('Enable PHP sodium to use provider credentials.', 503);
        $file = $this->project . '/assistant.key';
        if ($create && !file_exists($file) && !is_link($file)) $this->write($file, sodium_crypto_secretbox_keygen());
        $key = $this->read($file);
        if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) throw new RuntimeException('Invalid private key storage.', 503);
        return $key;
    }

    public function profile(): array
    {
        $file = $this->project . '/assistant.enc';
        if (!file_exists($file)) return [];
        $key = $this->encryptionKey(false);
        $data = $this->read($file);
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $plain = strlen($data) > $n ? sodium_crypto_secretbox_open(substr($data,$n),substr($data,0,$n),$key) : false;
        if (!$plain) throw new RuntimeException('Cannot open provider settings.', 503);
        return json_decode($plain,true,4,JSON_THROW_ON_ERROR);
    }

    public function settings(): array
    {
        $profile = $this->profile();
        unset($profile['key']);
        return $profile;
    }

    public function configure(string $version, string $provider, string $model, #[\SensitiveParameter] string $key, bool $remove): array
    {
        $lock = $this->lock();
        $file = $this->project . '/assistant.enc';
        $old = $this->profile();
        if (($old['version'] ?? '') !== $version) throw new RuntimeException('Settings changed. Reload the assistant.', 409);
        if ($remove) {
            if ($old && !unlink($file)) throw new RuntimeException('Cannot remove provider settings.',503);
            $secret = $this->project . '/assistant.key';
            if (file_exists($secret) && !unlink($secret)) throw new RuntimeException('Cannot remove the private encryption key.',503);
            return [];
        }
        ModelClient::provider($provider);
        if ($key === '' && $provider === ($old['provider'] ?? null)) $key = $old['key'];
        if (!preg_match('/^[!-~]{12,512}$/D',$key)) throw new RuntimeException('Enter the API key for this provider.',400);
        if (ReleaseTree::sensitive($model) || !preg_match('~^[a-zA-Z0-9][a-zA-Z0-9._:/-]{0,127}$~D',$model) || str_contains($model, '..')
            || str_contains($model,$key) || (isset($old['key']) && str_contains($model,$old['key']))) {
            throw new RuntimeException('Enter a valid model ID.',400);
        }
        $secret = $this->encryptionKey(true);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $version = bin2hex(random_bytes(16));
        $data = json_encode(compact('provider','model','version','key'),JSON_THROW_ON_ERROR);
        $this->write($file, $nonce . sodium_crypto_secretbox($data,$nonce,$secret));
        return compact('provider','model','version');
    }

    public function begin(array $record, string $version): void
    {
        // Same lock order as apply. Never hold either lock during a provider request.
        $workspace = State::lock('workspace.lock', false);
        $lock = $this->lock();
        if (($this->profile()['version'] ?? null) !== $version) throw new RuntimeException('Provider changed. Preview the request again.',409);
        $path = $this->project . '/assistant-rate.json';
        $recent = file_exists($path) ? json_decode($this->read($path), true, 3, JSON_THROW_ON_ERROR) : [];
        $recent = array_values(array_filter($recent, static fn($at)=>$at > time()-60));
        if (count($recent) >= 6) throw new RuntimeException('Six requests per minute per project. Wait before retrying.',429);
        // Allow for the bounded response, escaped text, paths and metadata before spending provider credits.
        $store = new ReleaseStore(StageLocation::live());
        $store->reserve(strlen(json_encode($record,self::JSON)) + 327680);
        $recent[] = time();
        $this->write($path,json_encode($recent,JSON_THROW_ON_ERROR));
        $this->persist($record);
    }

    public function save(array $record): array
    {
        $lock = $this->lock();
        return $this->persist($record);
    }

    /** Invalidate first so an interruption can only leave a missing, rebuildable index. */
    private function persist(array $record): array
    {
        $id = $record['id'];
        StageLocation::validate($id);
        $rows = $this->summaries();
        $index = $this->history . '/summaries.json';
        if (file_exists($index) && !unlink($index)) throw new RuntimeException('Cannot update assistant history.',503);
        $this->write($this->history . '/' . $id . '.json',json_encode($record,self::JSON));
        $rows[$id] = self::summary($record);
        uasort($rows,static fn($a,$b)=>$b['created'] <=> $a['created']);
        foreach (array_slice($rows,self::LIMIT,null,true) as $expired=>$row) {
            StageLocation::validate($expired);
            if (!unlink($this->history . '/' . $expired . '.json')) throw new RuntimeException('Cannot prune assistant history.',503);
            unset($rows[$expired]);
        }
        $this->write($index,json_encode($rows,self::JSON));
        return array_values($rows);
    }

    public function get(string $id): array
    {
        StageLocation::validate($id);
        $path = "$this->history/$id.json";
        if (!is_file($path)) throw new RuntimeException('Unknown proposal in this workspace.',404);
        $record = json_decode($this->read($path),true,12,JSON_THROW_ON_ERROR);
        if ($record['id'] !== $id || $record['stage'] !== StageLocation::id()) throw new RuntimeException('Invalid proposal.',409);
        return $record;
    }

    public function history(): array
    {
        $lock = $this->lock();
        return array_values($this->summaries());
    }

    private static function summary(array $record): array
    {
        return array_intersect_key($record,array_flip(self::SUMMARY));
    }

    /** Read only small summaries on the common path. A record is opened on demand. */
    private function summaries(): array
    {
        $index = $this->history . '/summaries.json';
        if (is_file($index)) return json_decode($this->read($index),true,4,JSON_THROW_ON_ERROR);
        $rows = [];
        foreach (new \DirectoryIterator($this->history) as $entry) {
            if (!preg_match('/^([a-f0-9]{32})\.json$/D',$entry->getFilename(),$m)) continue;
            $rows[$m[1]] = self::summary($this->get($m[1]));
        }
        uasort($rows,static fn($a,$b)=>$b['created'] <=> $a['created']);
        if ($rows) $this->write($index,json_encode($rows,self::JSON));
        return $rows;
    }
}
