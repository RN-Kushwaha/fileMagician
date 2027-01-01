<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Repositories;

use FileMagician\Core\Storage\State;
use FileMagician\Modules\Database\Services\DatabaseConnections;
use FileMagician\Modules\Database\Services\NativeBackup;
use FileMagician\Modules\Database\Services\ServerRecovery;
use FileMagician\Modules\Database\Services\TransferFiles;
use RuntimeException;
use Throwable;

/** Private native archives. Only an authenticated catalog entry can authorize a read. */
final class BackupCatalog
{
    private const DEFAULTS = ['minutes'=>0,'keep'=>7,'days'=>30,'restore'=>false,'revision'=>''];
    private readonly string $key;
    private readonly string $dir;

    public function __construct(string $id, #[\SensitiveParameter] private readonly array $profile)
    {
        if (empty($profile['backups'])) throw new RuntimeException('Enable backupRoot for this workspace in FM_DATABASES.',403);
        $this->key = 'database-backups-'.QueryLibrary::scope($id,$profile);
        $this->dir = State::directory().'/'.$this->key;
        if (is_link($this->dir) || (!is_dir($this->dir) && !@mkdir($this->dir,0700) && !is_dir($this->dir))
            || realpath($this->dir)!==$this->dir || (fileperms($this->dir)&0077)) {
            throw new RuntimeException('Private archive directory unavailable.',503);
        }
    }

    private function lock()
    {
        return State::lock($this->key.'-job.lock',wait:false)
            ?? throw new RuntimeException('A backup operation is already running.',409);
    }

    private function read(): array
    {
        return DatabaseVault::readAll($this->key) + ['policy'=>self::DEFAULTS,'archives'=>[],'last'=>null];
    }

    public function catalog(): array
    {
        $data = $this->read();
        $sqlite = ($this->profile['driver'] ?? '')==='sqlite';
        unset($data['expired'],$data['pending']);
        $data['tool'] = NativeBackup::availability($this->profile);
        $data['recovery'] = $sqlite || ServerRecovery::available($this->profile);
        try {
            $data['archives'] += $this->registered();
        } catch (RuntimeException $error) {
            $data['warning'] = $error->getMessage();
        }
        $notes = [];
        if (isset($data['attempt'])) {
            $notes[] = 'Restore in progress or incomplete. Inspect '.$data['attempt']['destination'].' before retrying.';
        }
        if ($data['policy']['minutes'] && ($data['protected']['at'] ?? 0)<time()-86400*$data['policy']['days']) {
            $notes[] = 'Restore test overdue. Verify a scheduled copy within the retention period.';
        }
        if (isset($data['extra'])) $notes[] = 'Retention exception active. One extra restore-tested archive is kept beyond the count or age limit.';
        $data['notice'] = implode(' ',$notes);
        $data['archives'] = array_values($data['archives']);
        return $data;
    }

    /** A host operator pins older native downloads by digest, outside all web uploads. */
    private function registered(): array
    {
        $hashes = $this->profile['recovery']['trustedArchives'] ?? [];
        if (!$hashes || ($this->profile['driver'] ?? '')==='sqlite' || !ServerRecovery::available($this->profile)) return [];
        if (!is_array($hashes) || !array_is_list($hashes) || count($hashes)>10) throw new RuntimeException('Check trustedArchives configuration.',503);
        $dir = State::directory().'/trusted-archives';
        if (realpath($dir)!==$dir || !is_dir($dir) || (fileperms($dir)&0077)) throw new RuntimeException('Check private trusted archive storage.',503);
        $entries = [];
        foreach ($hashes as $sha256) {
            if (!is_string($sha256) || !preg_match('/^[a-f0-9]{64}$/D',$sha256)) throw new RuntimeException('Check trusted archive digests.',503);
            $stat = @lstat($dir.'/'.$sha256);
            if (!$stat || ($stat['mode'] & 0170077)!==0100000 || $stat['nlink']!==1 || $stat['size']<1 || $stat['size']>TransferFiles::LIMIT) {
                throw new RuntimeException('Check the registered file and its private permissions.',409);
            }
            $entries[$sha256] = ['id'=>$sha256,'sha256'=>$sha256,'at'=>$stat['mtime'],'bytes'=>$stat['size'],
                'registered'=>true,'format'=>($this->profile['driver'] ?? '')==='pgsql'?'dump':'sql'];
        }
        return $entries;
    }

    public function configure(array $input): array
    {
        $lock = $this->lock();
        $minutes = filter_var($input['minutes'] ?? null,FILTER_VALIDATE_INT);
        $keep = filter_var($input['keep'] ?? null,FILTER_VALIDATE_INT);
        $days = filter_var($input['days'] ?? null,FILTER_VALIDATE_INT);
        $restore = ($input['restore'] ?? '')==='1';
        if (!in_array($minutes,[0,60,360,720,1440,10080],true) || $keep<1 || $keep>30 || $days<1 || $days>365
            || !in_array($input['restore'] ?? '',['0','1'],true)) throw new RuntimeException('Choose a supported interval, 1–30 copies and 1–365 days.',400);
        if ($minutes && !NativeBackup::availability($this->profile)) throw new RuntimeException('Configure native backup support first.',409);
        if ($restore && !$this->catalog()['recovery']) throw new RuntimeException('Configure isolated recovery first.',403);
        $policy = compact('minutes','keep','days','restore')+['revision'=>bin2hex(random_bytes(16))];
        DatabaseVault::change($this->key,static function ($data) use ($policy,$input) {
            if (($input['revision'] ?? null)!==($data['policy']['revision'] ?? '')) throw new RuntimeException('Backup settings changed. Reload them.',409);
            $data['policy'] = $policy;
            return $data;
        });
        return $this->catalog();
    }

    /** A failed or interrupted run gets a bounded retry delay without advancing the successful backup time. */
    public function due(): ?int
    {
        $data = $this->read();
        $minutes = $data['policy']['minutes'];
        if (!$minutes) return null;
        $last = $data['last'];
        $next = ($last['at'] ?? 0) + (($last['status'] ?? '')==='saved' ? $minutes*60 : 900);
        return $next <= time() ? $next : null;
    }

    private function start(string $id,bool $scheduled): void
    {
        DatabaseVault::change($this->key,static function ($data) use ($id,$scheduled) {
            // A crash after rename but before publication must not strand a full archive.
            $data['pending'] = $id;
            if ($scheduled) $data['last'] = ['status'=>'started','at'=>time()];
            return $data;
        });
    }

    /** Unpublished files (including interrupted snapshots) are never candidates for restore. */
    private function cleanup(array $expired = []): void
    {
        foreach (new \FilesystemIterator($this->dir) as $file) {
            if (preg_match('/^([a-f0-9]{32})\.(?:archive|json|part(?:\.snapshot(?:-wal|-shm|-journal)?)?)$/D',$file->getFilename(),$m)
                && (str_contains($file->getFilename(),'.part') || isset($expired[$m[1]]))
                && !$file->isLink() && $file->isFile() && !@unlink($file->getPathname())) {
                throw new RuntimeException('Cannot remove an expired or partial archive. Check private storage.',507);
            }
        }
    }

    public function save(bool $scheduled = false): bool
    {
        $lock = $this->lock();
        if ($scheduled && $this->due()===null) return false;
        $state = $this->read();
        $expired = $state['expired'] ?? [];
        if (isset($state['pending'])) $expired[$state['pending']] = true;
        $this->cleanup($expired);
        if (!$scheduled && count(array_filter($state['archives'],static fn($a)=>!$a['scheduled']))>=10) {
            throw new RuntimeException('Ten manual archives saved. Remove an old manual backup first.',409);
        }
        $id = bin2hex(random_bytes(16));
        $base = $this->dir.'/'.$id;
        $this->start($id,$scheduled);
        try {
            $stream = @fopen($base.'.part','x+b');
            if (!$stream || !chmod($base.'.part',0600)) throw new RuntimeException('Cannot reserve private backup storage.',507);
            $manifest = ($this->profile['driver'] ?? '')==='sqlite'
                ? NativeBackup::prepare($this->profile,$stream) : ServerRecovery::capture($this->profile,$stream);
            $bytes = ftell($stream);
            if (!fflush($stream) || !fsync($stream) || $bytes!==fstat($stream)['size']
                || !hash_equals($manifest['sha256'],hash_file('sha256',$base.'.part'))) {
                throw new RuntimeException('Incomplete native backup. Check free space.',507);
            }
            fclose($stream);
            $json = json_encode($manifest,JSON_THROW_ON_ERROR);
            if (strlen($json)>4194304) throw new RuntimeException('Backup manifest exceeds 4 MiB.',413);
            $out = @fopen($base.'.json','xb');
            if (!$out || !chmod($base.'.json',0600) || @fwrite($out,$json)!==strlen($json) || !fsync($out)
                || !rename($base.'.part',$base.'.archive')) throw new RuntimeException('Cannot publish the backup.',507);
            fclose($out);
            $at = time();
            $entry = compact('id','at','bytes','scheduled')+['sha256'=>$manifest['sha256'],'format'=>$manifest['format'],
                'manifest'=>hash('sha256',$json),'trusted'=>$manifest['trusted'] ?? true];
            $archives = [$id=>$entry]+$state['archives'];
            $extra = $state['extra'] ?? null;
            if ($scheduled) {
                $extra = null;
                $kept = 0;
                foreach ($archives as $key=>$item) {
                    if (!$item['scheduled']) continue;
                    if (++$kept<=$state['policy']['keep'] && $item['at']>=$at-$state['policy']['days']*86400) continue;
                    if (($state['protected']['id'] ?? null)===$key && $state['protected']['sha256']===$item['sha256']) {
                        $extra = $key;
                    } else unset($archives[$key]);
                }
            }
            DatabaseVault::change($this->key,static function ($data) use ($archives,$scheduled,$at,$extra) {
                unset($data['pending']);
                $data['expired'] = array_fill_keys(array_keys(array_diff_key($data['archives'] ?? [],$archives)),true);
                $data['archives'] = $archives;
                $data['extra'] = $extra;
                if ($scheduled) $data['last'] = ['status'=>'saved','at'=>$at];
                return $data;
            });
        } catch (Throwable $e) {
            if (isset($stream) && is_resource($stream)) fclose($stream);
            if (isset($out) && is_resource($out)) fclose($out);
            $this->cleanup([$id=>true]);
            DatabaseVault::change($this->key,static function ($data) use ($scheduled) {
                unset($data['pending']);
                if ($scheduled) $data['last'] = ['status'=>'failed','at'=>time()];
                return $data;
            });
            throw $e;
        }
        $this->cleanup(array_diff_key($state['archives'],$archives));
        return true;
    }

    public function remove(array $input): array
    {
        $lock = $this->lock();
        $id = $input['archive'] ?? null;
        DatabaseVault::change($this->key,static function ($data) use ($id,$input) {
            if (!is_string($id) || !isset($data['archives'][$id]) || $data['archives'][$id]['scheduled']
                || ($input['confirm'] ?? '')!==$data['archives'][$id]['sha256']) {
                throw new RuntimeException('Confirm the selected manual backup.',409);
            }
            $data['expired'][$id] = true;
            unset($data['archives'][$id]);
            if (($data['verified']['id'] ?? null)===$id) unset($data['verified']);
            return $data;
        });
        $this->cleanup([$id=>true]);
        return $this->catalog();
    }

    public function requireRestore(?string $revision = null): string
    {
        $policy = $this->read()['policy'];
        if (!$policy['restore'] || ($revision!==null && $revision!==$policy['revision'])) {
            throw new RuntimeException('Check saved restore permissions and review the archive again.',403);
        }
        return $policy['revision'];
    }

    private function authorized(array $ticket): array
    {
        $id = $ticket['archive'] ?? '';
        $entry = strlen($id)===64 ? ($this->registered()[$id] ?? null) : ($this->read()['archives'][$id] ?? null);
        if (!$entry || !hash_equals($entry['sha256'],$ticket['sha256'])) {
            throw new RuntimeException('Backup removed or expired. Choose a current archive.',410);
        }
        return $entry;
    }

    /** Removal and rotation revoke pending downloads. An already authorized stream may finish. */
    public function authorizeDownload(array $ticket): void
    {
        $lock = $this->lock();
        $this->authorized($ticket);
    }

    /** Serialize policy changes, deletion and rotation with the restore and its verification record. */
    public function restore(array $ticket,callable $run): array
    {
        $lock = $this->lock();
        $this->requireRestore($ticket['policyRevision']);
        $entry = $this->authorized($ticket);
        $identity = array_intersect_key($entry,array_flip(['id','sha256']));
        DatabaseVault::change($this->key,static function ($data) use ($identity,$ticket) {
            $data['attempt'] = $identity+['destination'=>$ticket['destination'],'at'=>time()];
            return $data;
        });
        $result = $run();
        try {
            $expired = [];
            DatabaseVault::change($this->key,static function ($data) use ($entry,$identity,$result,&$expired) {
                unset($data['attempt']);
                if ($result['status']!=='verified' || !empty($entry['registered'])) return $data;
                $data['verified'] = $identity+['at'=>time()];
                if ($entry['scheduled']) {
                    $data['protected'] = $data['verified'];
                    $extra = $data['extra'] ?? null;
                    if ($extra && $extra!==$entry['id']) {
                        $data['expired'][$extra] = $expired[$extra] = true;
                        unset($data['archives'][$extra],$data['extra']);
                    }
                }
                return $data;
            });
            if ($expired) $this->cleanup($expired);
            $result['catalog'] = $this->catalog();
        } catch (RuntimeException) {
            // The destination already exists. Never suggest blindly repeating the restore.
            $result['warning'] = 'Check the backup catalog and private storage. Retention update or cleanup failed.';
        }
        return $result;
    }

    /** Copy to a session-bound ticket before releasing the retention lock. */
    public function copy(mixed $id,$stream): array
    {
        $lock = $this->lock();
        if (is_string($id) && strlen($id)===64 && ($entry = $this->registered()[$id] ?? null)) {
            $this->copyVerified(State::directory().'/trusted-archives/'.$id,$entry,$stream);
            return ['registered'=>true,'native'=>true,'format'=>$entry['format'],'sha256'=>$id,
                'summary'=>[],'count'=>0,'objects'=>[],'sequences'=>[],'dependencies'=>[],'access'=>[]];
        }
        $entry = is_string($id) ? ($this->read()['archives'][$id] ?? null) : null;
        if (!$entry || !preg_match('/^[a-f0-9]{32}$/D',$id)) throw new RuntimeException('Archive unavailable for this connection.',404);
        $base = $this->dir.'/'.$id;
        foreach (['.json','.archive'] as $ext) {
            $stat = @lstat($base.$ext);
            if (!$stat || ($stat['mode'] & 0170077)!==0100000 || $stat['nlink']!==1) throw new RuntimeException('Unsafe or missing archive.',409);
        }
        $json = file_get_contents($base.'.json',false,null,0,4194305);
        if (!$json || !hash_equals($entry['manifest'],hash('sha256',$json)) || $stat['size']!==$entry['bytes']) {
            throw new RuntimeException('Backup metadata or size changed.',409);
        }
        $this->copyVerified($base.'.archive',$entry,$stream);
        return json_decode($json,true,32,JSON_THROW_ON_ERROR);
    }

    private function copyVerified(string $path,array $entry,$stream): void
    {
        $file = fopen($path,'rb');
        if (!$file || @stream_copy_to_stream($file,$stream,TransferFiles::LIMIT+1)!==$entry['bytes'] || !fflush($stream)) {
            throw new RuntimeException('Cannot stage the saved backup. Check free space.',507);
        }
        if (!hash_equals($entry['sha256'],hash_file('sha256',stream_get_meta_data($stream)['uri']))) {
            throw new RuntimeException('Archive integrity check failed.',409);
        }
    }

    public static function worker(): never
    {
        try {
            if (PHP_SAPI!=='cli' || !getenv('FM_ROOT') || !getenv('FM_STATE') || !getenv('FM_DATABASES')) throw new RuntimeException();
            $worker = State::lock('database-backup-worker.lock',wait:false);
            if (!$worker) exit("Backup worker already active.\n");
            $config = State::lock('workspace-config.lock',false);
            $jobs = $due = [];
            $failed = false;
            foreach (DatabaseConnections::profiles() as $id=>$profile) {
                if (empty($profile['backups'])) continue;
                try {
                    $jobs[$id] = new self($id,$profile);
                    $next = $jobs[$id]->due();
                    if ($next!==null) $due[$id] = $next;
                } catch (Throwable) {
                    // A damaged catalog must not stop other connections from being backed up.
                    fwrite(STDERR,"Cannot read backup settings for $id. Check private storage.\n");
                    $failed = true;
                }
            }
            asort($due);
            foreach ($due as $id=>$_) {
                if ($jobs[$id]->save(true)) {
                    fwrite(STDOUT,"Saved backup for $id.\n");
                    exit((int)$failed);
                }
            }
            if ($failed) exit(1);
            exit("No backups due.\n");
        } catch (Throwable) {
            fwrite(STDERR,"Backup failed. Check the profile, native tools, workspace and private storage.\n");
            exit(1);
        }
    }
}
