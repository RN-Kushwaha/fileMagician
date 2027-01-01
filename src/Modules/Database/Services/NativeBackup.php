<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use RuntimeException;

/** Never pass uploaded SQL to a client program. */
final class NativeBackup
{
    public static function availability(array $profile): ?string
    {
        $driver = $profile['driver'] ?? 'mysql';
        if ($driver==='sqlite') return class_exists(\SQLite3::class) ? 'SQLite online backup' : null;
        $binary = $profile['dumpPath'] ?? '';
        return function_exists('proc_open') && str_starts_with($binary,'/') && is_file($binary) && is_executable($binary)
            && in_array(basename($binary),$driver==='pgsql'?['pg_dump']:['mysqldump','mariadb-dump'],true) ? basename($binary) : null;
    }

    public static function prepare(#[\SensitiveParameter] array $profile,$stream): array
    {
        $driver = $profile['driver'] ?? 'mysql';
        DatabaseConnections::browse($profile,'test');
        if ($driver==='sqlite') {
            if (!class_exists(\SQLite3::class)) throw new RuntimeException('Enable the SQLite3 extension for online snapshots.',503);
            $file = workspace()->file($profile['path']);
            $path = stream_get_meta_data($stream)['uri'].'.snapshot';
            $source = new \SQLite3($file,SQLITE3_OPEN_READONLY);
            $source->enableExceptions(true);
            $source->busyTimeout(4000);
            $source->exec('PRAGMA trusted_schema=OFF; BEGIN');
            if ($source->querySingle('PRAGMA page_count')*$source->querySingle('PRAGMA page_size')>TransferFiles::LIMIT) {
                throw new RuntimeException('Use a native backup for databases larger than 512 MiB.',413);
            }
            $tmp = @fopen($path,'x+b');
            if (!$tmp) throw new RuntimeException('Cannot reserve private snapshot storage.',507);
            if (!@chmod($path,0600)) {
                fclose($tmp);
                @unlink($path);
                throw new RuntimeException('Cannot protect private snapshot storage.',507);
            }
            $copy = new \SQLite3($path,SQLITE3_OPEN_READWRITE);
            $copy->enableExceptions(true);
            try {
                $copy->exec('PRAGMA trusted_schema=OFF');
                if (!$source->backup($copy) || $copy->querySingle('PRAGMA integrity_check(1)')!=='ok'
                    || $copy->querySingle('SELECT count(*) FROM pragma_foreign_key_check')!==0) {
                    throw new RuntimeException('SQLite snapshot verification failed. Check integrity and references.',409);
                }
                $copy->exec('PRAGMA journal_mode=DELETE');
                $copy->close();
                if (@stream_copy_to_stream($tmp,$stream)!==fstat($tmp)['size'] || !@fflush($stream)) throw new RuntimeException('Cannot store snapshot.',507);
            } catch (RuntimeException $e) {
                throw $e;
            } catch (\Exception) {
                throw new RuntimeException('The SQLite snapshot failed. Check database locks, integrity and available space.',409);
            } finally {
                unset($copy);
                $source->close();
                fclose($tmp);
                foreach (['','-wal','-shm','-journal'] as $suffix) @unlink($path.$suffix);
            }
            $format = 'sqlite';
        } else {
            $binary = $profile['dumpPath'] ?? '';
            $pg = $driver==='pgsql';
            $tool = basename($binary);
            if (!self::availability($profile)) {
                throw new RuntimeException('Native export needs an administrator-configured dumpPath and process support. You can still back up table data.',503);
            }
            $host = $profile['host'];
            $user = $profile['user'];
            $port = $profile['port'];
            $ca = DatabaseConnections::certificate($profile);
            $db = $profile['schema'];
            $args = [$binary];
            if ($pg) {
                $namespace = str_replace('"','""',$profile['namespace']);
                array_push($args,"--host=$host","--port=$port","--username=$user","--dbname=$db",
                    '--schema="'.$namespace.'"','--format=custom','--no-password','--lock-wait-timeout=5000','--strict-names');
                $env = ['PGPASSWORD'=>$profile['password'],'PGCONNECT_TIMEOUT'=>'5','PGSSLMODE'=>$ca?'verify-full':'prefer'];
                if ($ca) $env['PGSSLROOTCERT'] = $ca;
                $format = 'dump';
            } else {
                if (str_starts_with($db,'-')) throw new RuntimeException('Use an external dump tool for this database name.',400);
                $maria = $tool==='mariadb-dump';
                if (strtolower($host)==='localhost' && $port!==3306) $host = '127.0.0.1';
                array_push($args,'--no-defaults',"--host=$host","--port=$port","--user=$user",'--single-transaction','--quick',
                    '--triggers','--events','--routines','--hex-blob','--skip-add-drop-table','--no-tablespaces','--skip-lock-tables');
                if ($maria && !empty($profile['dumpHistory'])) $args[] = '--dump-history';
                if (!$maria) $args[] = '--set-gtid-purged=OFF';
                if ($ca) array_push($args,"--ssl-ca=$ca",$maria?'--ssl-verify-server-cert':'--ssl-mode=VERIFY_IDENTITY');
                $args[] = $db;
                $env = ['MYSQL_PWD'=>$profile['password']];
                $format = 'sql';
            }
            self::execute($args,$env,$stream);
        }
        if (ftell($stream)<1 || ftell($stream)>TransferFiles::LIMIT) throw new RuntimeException('Snapshot empty or too large.',413);
        return ['format'=>$format,'count'=>0,'summary'=>[],'native'=>true,'sha256'=>hash_file('sha256',stream_get_meta_data($stream)['uri'])];
    }

    public static function execute(array $args,#[\SensitiveParameter] array $env,$stream,$input=null): void
    {
        $proc = @proc_open($args,[$input ?? ['pipe','r'],['pipe','w'],['pipe','w']],$pipes,null,$env,['bypass_shell'=>true]);
        if (!is_resource($proc)) throw new RuntimeException('Native backup tool unavailable.',503);
        if (!$input) fclose($pipes[0]);
        $deadline = microtime(true)+300;
        $exit = null;
        try {
            stream_set_blocking($pipes[1],false);
            stream_set_blocking($pipes[2],false);
            do {
                if (microtime(true)>$deadline || connection_aborted()) throw new RuntimeException('Native backup timed out or was interrupted.',409);
                $read = [$pipes[1],$pipes[2]];
                $write = $except = null;
                if (@stream_select($read,$write,$except,0,200000)===false) throw new RuntimeException('Backup stream interrupted.',503);
                foreach ($read as $pipe) {
                    $chunk = fread($pipe,65536);
                    if ($chunk===false) throw new RuntimeException('Failed to read the backup stream.',503);
                    if ($input || $pipe===$pipes[2]) continue;
                    if (ftell($stream)+strlen($chunk)>TransferFiles::LIMIT) throw new RuntimeException('Native backup exceeds 512 MiB.',413);
                    if (@fwrite($stream,$chunk)!==strlen($chunk)) throw new RuntimeException('Insufficient private storage.',507);
                }
                $status = proc_get_status($proc);
                if (!$status['running']) $exit ??= $status['exitcode'];
            } while ($status['running'] || !feof($pipes[1]));
        } finally {
            if ($exit===null) proc_terminate($proc);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }
        if ($input && $exit!==0) throw new RuntimeException('Restore stopped. Check the client version, dependencies, permissions and definers. The isolated copy may be incomplete.',409);
        if ($exit!==0 || (!$input && !fflush($stream))) throw new RuntimeException('Native backup failed. Check tool version, privileges and available space.',409);
    }
}
