<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use FileMagician\Core\Storage\State;
use PDO;
use RuntimeException;

/** A client run ID is never a server process ID. Bind the marker to the authenticated scope. */
final class QueryControl
{
    public static function budget(?int $profileLimit, mixed $requested): int
    {
        if ($requested === '' || $requested === null) return $profileLimit ?? 30;
        $seconds = filter_var($requested, FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1, 'max_range'=>DatabaseAdapter::SQL_TIMEOUT]]);
        if (!$seconds) throw new RuntimeException('Choose a timeout from 1 to 1800 seconds.',400);
        return min($profileLimit ?? DatabaseAdapter::SQL_TIMEOUT, $seconds);
    }

    private static function marker(array $input): ?string
    {
        $id = $input['runId'] ?? '';
        if ($id==='') return null;
        if (!is_string($id) || !preg_match('/^[0-9a-f]{32}$/D',$id) || !isset($input['scope'])) {
            throw new RuntimeException('Invalid query handle.',400);
        }
        return hash_hmac('sha256',$id,$input['scope']);
    }

    public static function execute(?PDO $pdo,array $input,string $sql,callable $run): array
    {
        $marker = self::marker($input);
        $file = null;
        if ($marker) {
            $path = State::directory() . '/db-run-' . $marker;
            $file = @fopen($path,'x+b');
            if (!$file) throw new RuntimeException('Choose a new query handle.',409);
        }
        try {
            $deadline = hrtime(true) + $input['budget'] * 1_000_000_000;
            if ($pdo instanceof \Pdo\Sqlite && !empty($input['sqliteProgress'])) {
                self::native($pdo,$input['sqliteProgress'],$input['budget'],$path ?? null);
            } elseif ($pdo instanceof \Pdo\Sqlite) {
                $checks = 0;
                $pdo->createFunction('fm_running',static function () use ($file,$deadline,&$checks) {
                    if (($checks++ % 256)===0 && (hrtime(true)>$deadline || ($file && fstat($file)['size']))) {
                        throw new RuntimeException('The query was cancelled or reached its time limit.',409);
                    }
                    return 1;
                },1);
            }
            $prefix = $marker ? "/*fm:$marker*/ " : '';
            $result = $run($prefix.$sql,$prefix,$file);
            // Sorting and result conversion can run between engine cancellation checkpoints.
            if (hrtime(true)>$deadline || ($file && fstat($file)['size'])) {
                throw new RuntimeException('The query was cancelled or reached its time limit.',409);
            }
            return $result;
        } finally {
            if ($file) {
                flock($file,LOCK_EX);
                @unlink($path);
                fclose($file);
            }
        }
    }

    private static function native(\Pdo\Sqlite $db,array $extension,int $budget,?string $signal): void
    {
        [$path,$sha] = $extension;
        $error = new RuntimeException('Check the private SQLite progress extension, permissions and checksum.',503);
        $root = realpath(State::workspace());
        if (!$root || realpath($path)!==$path || !is_file($path) || (fileperms($path)&0022)
            || str_starts_with($path,rtrim($root,'/').'/') || str_starts_with($path,FM_PUBLIC.'/')
            || !hash_equals($sha,(string)@hash_file('sha256',$path))) throw $error;
        try {
            $db->loadExtension($path);
            $stmt = $db->prepare('SELECT fm_arm_progress(?,?)');
            $stmt->execute([$budget,$signal]);
            if ((int)$stmt->fetchColumn()!==1) throw $error;
        } catch (\Throwable) { throw $error; }
    }

    public static function cancel(?PDO $pdo,array $input): array
    {
        $marker = self::marker($input) ?? throw new RuntimeException('Select an active query.',400);
        $path = State::directory() . '/db-run-' . $marker;
        $file = is_link($path) ? false : @fopen($path,'r+b');
        $stale = ['requested'=>false,'message'=>'No matching active query. Queued statements stopped.'];
        if (!$file) return $stale;
        try {
            if (!flock($file,LOCK_EX|LOCK_NB) || !is_file($path)) return $stale;
            if (fwrite($file,'1')!==1 || !fflush($file)) throw new RuntimeException('Cannot signal this query.',503);
            if ($pdo===null) {
                return ['requested'=>true,'message'=>'Stop requested at the next SQLite scan checkpoint.'];
            }
            $checkpoint = ['requested'=>true,'message'=>'Stop signaled. The statement may already be finished.'];
            $pattern = "/*fm:$marker*/%";
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='pgsql') {
                $stmt = $pdo->prepare("SELECT pg_cancel_backend(pid)::int FROM pg_stat_activity WHERE datname=current_database()
                    AND usename=current_user AND state='active' AND pid<>pg_backend_pid() AND query LIKE ? LIMIT 1");
                $stmt->execute([$pattern]);
                if (!$stmt->fetchColumn()) return $checkpoint;
            } else {
                $stmt = $pdo->prepare("SELECT ID FROM information_schema.PROCESSLIST WHERE DB=DATABASE()
                    AND ID<>CONNECTION_ID() AND INFO LIKE ? LIMIT 1");
                $stmt->execute([$pattern]);
                $id = (int)$stmt->fetchColumn();
                if ($id<1) return $checkpoint;
                // Keep the issuing request's connection alive until KILL QUERY returns.
                $pdo->exec("KILL QUERY $id");
            }
            return ['requested'=>true,'message'=>'Cancellation requested. Waiting for the database.'];
        } finally { fclose($file); }
    }
}
