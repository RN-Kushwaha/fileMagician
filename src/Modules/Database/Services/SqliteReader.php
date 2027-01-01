<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use FileMagician\Core\Storage\State;
use RuntimeException;

/** The parent owns the workspace lock and cancel handle. The child owns one read-only SQLite connection. */
final class SqliteReader
{
    public static function run(array $profile,array $input): array
    {
        if (!SqliteBrowser::inScope($profile)) throw new RuntimeException('Connection unavailable.',404);
        $file = workspace()->file($profile['path']);
        $fields = array_intersect_key($input,array_flip(['sql','parameters','queryPage','calculation','group','measure','sort','explain','actual','budget','allowAnalyze']));
        $json = json_encode([$file,$fields],JSON_THROW_ON_ERROR);
        if (strlen($json)>131072) throw new RuntimeException('Query arguments too large.',413);
        return QueryControl::execute(null,$input,'',static fn($_,$marker,$signal)=>self::read($profile['phpCli'],$json,$signal,$input['budget']));
    }

    private static function read(string $binary,string $json,$signal,int $budget): array
    {
        $in = tmpfile();
        if (!$in || fwrite($in,$json)!==strlen($json) || !rewind($in)) throw new RuntimeException('Private query storage unavailable.',507);
        $error = new RuntimeException('SQLite reader unavailable. Check the PHP CLI path and SQLite driver.',503);
        $proc = @proc_open([$binary,FM_PUBLIC.'/index.php','--sqlite-read'],[$in,['pipe','w'],['file','/dev/null','a']],$pipes,null,
            ['FM_ROOT'=>State::workspace(),'FM_STATE'=>State::directory()],['bypass_shell'=>true]);
        fclose($in);
        if (!$proc) throw $error;
        $out = '';
        $deadline = hrtime(true)+$budget*1000000000;
        try {
            stream_set_blocking($pipes[1],false);
            do {
                if (hrtime(true)>$deadline || ($signal && fstat($signal)['size']) || connection_aborted()) {
                    throw new RuntimeException('The SQLite read was cancelled or timed out.',409);
                }
                $read = [$pipes[1]];
                $write = $except = null;
                if (@stream_select($read,$write,$except,0,50000)===false) throw $error;
                if ($read) $out .= fread($pipes[1],65536);
                if (strlen($out)>16777216) throw new RuntimeException('Select fewer rows or smaller values.',413);
            } while (!feof($pipes[1]));
        } finally {
            fclose($pipes[1]);
            if (proc_get_status($proc)['running']) proc_terminate($proc);
            proc_close($proc);
        }
        $reply = json_decode($out,true);
        if (isset($reply['error'])) throw new RuntimeException($reply['error'],$reply['status']);
        return $reply['result'] ?? throw $error;
    }

    public static function child(): never
    {
        if (PHP_SAPI!=='cli') exit(1);
        try {
            [$file,$input] = json_decode(stream_get_contents(STDIN,131073),true,8,JSON_THROW_ON_ERROR);
            $profile = SqliteBrowser::profile(['path'=>'reader.sqlite','name'=>'Reader']);
            $profile['workerFile'] = $file;
            $profile['querySeconds'] = $input['budget'];
            $profile['allowAnalyze'] = $input['allowAnalyze'];
            $result = DatabaseConnections::browse($profile,'query',$input);
            echo json_encode(compact('result'),JSON_THROW_ON_ERROR);
        } catch (RuntimeException $e) {
            echo json_encode(['error'=>$e->getMessage(),'status'=>$e->getCode()]);
        } catch (\Throwable) { exit(1); }
        exit;
    }
}
