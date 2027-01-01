<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use FileMagician\Core\Storage\State;
use FileMagician\Modules\Database\Repositories\BackupCatalog;
use RuntimeException;

/** Private resumable spool, scoped to the caller, connection and project. */
final class TransferFiles
{
    public const LIMIT = 536870912;
    public const DATA_LIMIT = 4294967296;
    private const PART = 67108864;
    private const TTL = 3600;

    public static function dispatch(array $profile, string $operation, array $input, string $scope, string $connection): array
    {
        $root = State::directory() . '/database-transfers';
        if (is_link($root) || (!is_dir($root) && !@mkdir($root,0700) && !is_dir($root)) || (fileperms($root)&0077)) {
            throw new RuntimeException('A private transfer directory is required.',503);
        }
        $prefix = hash('sha256', $scope . session_id()) . '-';
        $new = in_array($operation,['openBackup','prepareRecovery','exportData','startUpload'],true);
        $id = $new ? bin2hex(random_bytes(24)) : ($input['transfer'] ?? null);
        if (!is_string($id) || !preg_match('/^[0-9a-f]{48}$/D',$id)) throw new RuntimeException('Invalid transfer.',400);
        $path = "$root/$prefix$id";
        if ($new) {
            $lock = State::lock('database-transfer.lock');
            try {
                $active = 0;
                foreach (new \DirectoryIterator($root) as $file) {
                    if ($file->isLink() || !$file->isFile() || !preg_match('/^[a-f0-9]{64}-[a-f0-9]{48}$/D',$file->getFilename())) continue;
                    if ($file->getMTime() < time()-self::TTL) {
                        $old = @fopen($file->getPathname(),'rb');
                        if ($old && flock($old,LOCK_EX|LOCK_NB)) self::remove($file->getPathname());
                        if ($old) fclose($old);
                    } else ++$active;
                }
                if ($active>=8) throw new RuntimeException('Finish an existing transfer or retry after it expires.',429);
                $stream = @fopen($path,'x+b');
                if ($stream) chmod($path,0600);
            } finally { fclose($lock); }
        } else {
            if (is_link($path) || !is_file($path) || filemtime($path)<time()-self::TTL) throw new RuntimeException('Transfer expired. Start again.',410);
            $stream = @fopen($path,'r+b');
        }
        if (!$stream || !flock($stream,LOCK_EX|LOCK_NB)) throw new RuntimeException('The transfer is busy. Retry shortly.',409);
        try {
            $state = $path . '.meta';
            if ($operation==='cancelTransfer') {
                self::remove($path);
                return ['cancelled'=>true];
            }
            if ($operation==='startUpload') {
                $length = filter_var($input['size'] ?? null,FILTER_VALIDATE_INT);
                $large = in_array($input['format'] ?? '',['csv','jsonl'],true);
                if (!$length || $length<1 || $length>($large?self::DATA_LIMIT:self::LIMIT)) {
                    throw new RuntimeException('Select a nonempty file up to 4 GiB for data or 512 MiB for backups.',413);
                }
                self::store($state,compact('length'));
                return ['transfer'=>$id];
            }
            if ($operation==='openBackup') {
                $backup = (new BackupCatalog($connection,$profile))->copy($input['archive'] ?? null,$stream);
                self::store($state,['archive'=>$input['archive']]+array_intersect_key($backup,array_flip(['format','sha256'])));
                return ['transfer'=>$id];
            }
            if ($operation==='prepareRecovery') {
                if (isset($input['archive'])) {
                    $catalog = new BackupCatalog($connection,$profile);
                    $revision = $catalog->requireRestore();
                    $manifest = $catalog->copy($input['archive'],$stream);
                    if ($manifest['format']==='sqlite') {
                        $destination = $input['destination'] ?? '';
                        rewind($stream);
                        $check = SqliteBrowser::recover(compact('stream','destination'),false);
                        $review = ['destination'=>$destination,'review'=>bin2hex(random_bytes(24)),'detail'=>$check['detail']]+$manifest;
                        fseek($stream,0,SEEK_END);
                    } else {
                        $review = ServerRecovery::review($profile,$manifest);
                    }
                    $review['policyRevision'] = $revision;
                    $review['archive'] = $input['archive'];
                } else {
                    $review = ServerRecovery::prepare($profile,$stream,$input,$scope);
                }
                $review['archive'] ??= false;
                unset($review['access']);
                self::store($state,$review);
                unset($review['plan']);
                return $review + ['transfer'=>$id,'bytes'=>ftell($stream)];
            }
            if ($operation==='exportData') {
                if (isset($input['sql'])) {
                    $result = DatabaseConnections::browse($profile,'query',['stream'=>$stream,'scope'=>$scope,'explain'=>'0'] + $input);
                } else {
                    $result = ($input['format'] ?? '')==='native' ? NativeBackup::prepare($profile,$stream)
                        : DatabaseConnections::browse($profile,$operation,['stream'=>$stream] + $input);
                }
                self::store($state,['archive'=>false]+array_intersect_key($result,array_flip(['format','sha256'])));
                return $result + ['transfer'=>$id,'bytes'=>ftell($stream)];
            }
            $meta = json_decode((string)@file_get_contents($state),true);
            if (!$meta) throw new RuntimeException('Transfer expired. Start again.',410);
            if ($operation==='restoreRecovery') {
                if (!isset($meta['review']) || ($input['preview'] ?? null)!==$meta['review']
                    || ($input['confirm'] ?? null)!==$meta['destination'] || !hash_equals($meta['sha256'],hash_file('sha256',$path))) {
                    throw new RuntimeException('Check the reviewed backup and type the exact destination name.',409);
                }
                self::store($state,array_intersect_key($meta,array_flip(['archive','format','sha256'])));
                $run = static function () use ($profile,$stream,$meta,$scope) {
                    if ($meta['format']==='sqlite') {
                        $result = SqliteBrowser::recover(['stream'=>$stream,'destination'=>$meta['destination']],true);
                        return ['destination'=>$result['id'],'status'=>'verified','count'=>0];
                    }
                    return ServerRecovery::restore($profile,$stream,$meta,$scope);
                };
                return isset($meta['policyRevision']) ? (new BackupCatalog($connection,$profile))->restore($meta,$run) : $run();
            }
            if ($operation==='downloadData' && isset($meta['format'])) {
                if (isset($meta['sha256']) && !hash_equals($meta['sha256'],hash_file('sha256',$path))) {
                    throw new RuntimeException('Archive changed. Prepare a new backup before downloading.',409);
                }
                // Older native download tickets lack provenance and cannot be checked after removal.
                if (isset($meta['sha256']) && !isset($meta['archive'])) throw new RuntimeException('Prepare a new download.',410);
                if (!empty($meta['archive'])) (new BackupCatalog($connection,$profile))->authorizeDownload($meta);
                $extension = $meta['format'];
                $size = fstat($stream)['size'];
                if (isset($input['part'])) {
                    $part = filter_var($input['part'],FILTER_VALIDATE_INT);
                    if (!in_array($extension,['csv','jsonl'],true) || !$part || $part<1 || $part>ceil($size/self::PART)) {
                        throw new RuntimeException('Select an available download part.',400);
                    }
                    $start = ($part-1)*self::PART;
                    if (fseek($stream,$start)!==0) throw new RuntimeException('Download unavailable.',409);
                    $size = min($size-$start,self::PART);
                    $extension .= sprintf('.part%03d',$part);
                    touch($path);
                }
                header('Content-Type: application/octet-stream');
                header('Content-Disposition: attachment; filename="fileMagician-data.' . $extension . '"');
                header('Content-Length: ' . $size);
                header('Cache-Control: no-store');
                if (function_exists('set_time_limit')) set_time_limit(DatabaseAdapter::SQL_TIMEOUT);
                if (isset($part)) {
                    stream_copy_to_stream($stream,fopen('php://output','wb'),$size);
                } else {
                    self::remove($path);
                    fpassthru($stream);
                }
                exit;
            }
            if (!isset($meta['length'])) throw new RuntimeException('This file is unavailable for import.',409);
            $length = $meta['length'];
            $offset = fstat($stream)['size'];
            if ($operation==='uploadStatus') {
                // Verify the complete prefix in bounded pieces before resuming from a reselected file.
                $start = filter_var($input['start'] ?? 0,FILTER_VALIDATE_INT);
                if ($start===false || $start<0 || $start>$offset || fseek($stream,$start)!==0) {
                    throw new RuntimeException('Invalid upload checkpoint.',409);
                }
                $hashes = [];
                while (ftell($stream)<$offset && count($hashes)<8) {
                    $block = fread($stream,min(4194304,$offset-ftell($stream)));
                    if ($block===false || $block==='') throw new RuntimeException('Cannot verify the uploaded data.',409);
                    $hashes[] = hash('sha256',$block);
                }
                touch($path);
                return compact('offset','length','hashes');
            }
            if ($operation==='uploadChunk') {
                $encoded = $input['chunk'] ?? null;
                $chunk = is_string($encoded) && strlen($encoded)<=700000 ? base64_decode($encoded,true) : false;
                $position = filter_var($input['offset'] ?? null,FILTER_VALIDATE_INT);
                if ($chunk===false || $chunk==='' || $offset!==$position || $offset+strlen($chunk)>$length) {
                    throw new RuntimeException('Upload offset or size changed. Start again.',409);
                }
                fseek($stream,0,SEEK_END);
                if (fwrite($stream,$chunk)!==strlen($chunk)) throw new RuntimeException('Cannot store the upload.',507);
                return ['offset'=>ftell($stream)];
            }
            if ($offset!==$length) throw new RuntimeException('Complete the upload before review.',409);
            if ($operation==='writeBlob') {
                if ($length>16777216 || isset($input['batch']) || !in_array($input['action'] ?? '',['edit','insert','duplicate'],true)) {
                    throw new RuntimeException('Select one row and a binary file up to 16 MiB.',400);
                }
                $result = DatabaseConnections::browse($profile,'rowWrite',['blobStream'=>$stream]+$input);
                self::remove($path);
                return $result;
            }
            $args = ['stream'=>$stream,'table'=>$input['table'] ?? null,'format'=>$input['format'] ?? null,
                'destination'=>$input['destination'] ?? null,'fresh'=>($input['fresh'] ?? '')==='1',
                'precise'=>($input['precise'] ?? '')==='1','mapping'=>$input['mapping'] ?? '{}','encoding'=>$input['encoding'] ?? 'UTF-8',
                'duplicates'=>$input['duplicates'] ?? 'reject','nullMarker'=>$input['nullMarker'] ?? '\N',
                'separator'=>$input['separator'] ?? ',','nulls'=>($input['nulls'] ?? '')==='1'];
            if ($length>self::LIMIT && !in_array($args['format'],['csv','jsonl'],true)) {
                throw new RuntimeException('Backups support up to 512 MiB.',413);
            }
            $snapshot = $args['format']==='sqlite';
            if ($snapshot && ($profile['driver'] ?? '')!=='sqlite') throw new RuntimeException('Select a SQLite connection.',400);
            if (function_exists('set_time_limit')) set_time_limit(DatabaseAdapter::SQL_TIMEOUT);
            touch($path);
            $binding = hash('sha256',serialize(array_slice($args,1)) . hash_file('sha256',$path));
            if ($operation==='reviewData') {
                self::store($state,compact('length'));
                $result = $snapshot ? SqliteBrowser::recover($args,false) : DatabaseConnections::browse($profile,$operation,$args);
                $token = bin2hex(random_bytes(24));
                self::store($state,compact('length','token','binding') + array_intersect_key($result,array_flip(['revisions','decisions'])));
                unset($result['revisions'],$result['decisions']);
                return $result + compact('token');
            }
            if ($operation!=='applyData' || !isset($meta['token']) || ($input['preview'] ?? '')!==$meta['token'] || $binding!==$meta['binding']) {
                throw new RuntimeException('Review this file and its destination before applying.',409);
            }
            self::store($state,compact('length'));
            $result = $snapshot ? SqliteBrowser::recover($args,true) : DatabaseConnections::browse($profile,$operation,$args + ['expected'=>$meta['revisions'],'decisions'=>$meta['decisions'] ?? null]);
            self::remove($path);
            return $result;
        } catch (\Throwable $error) {
            if ($new || $error->getCode()===410) self::remove($path);
            throw $error;
        } finally { fclose($stream); }
    }

    private static function store(string $path,array $meta): void
    {
        $json = json_encode($meta,JSON_THROW_ON_ERROR);
        if (@file_put_contents($path,$json)!==strlen($json)) throw new RuntimeException('Cannot save the transfer state.',507);
    }

    private static function remove(string $path): void
    {
        @unlink($path . '.meta');
        @unlink($path);
    }
}
