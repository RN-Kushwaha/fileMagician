<?php
declare(strict_types=1);

namespace FileMagician\Modules\Assistant\Services;

use FileMagician\Core\Storage\StageLocation;
use FileMagician\Core\Storage\State;
use FileMagician\Modules\Releases\Services\DatabaseIsolation;
use FileMagician\Modules\Releases\Services\ReleaseTree;
use RuntimeException;

/** Development only. The host defines the complete argument vector per live project. */
final class LocalTasks
{
    public static function available(): array
    {
        if (!defined('FM_LOCAL_DEV') || defined('FM_PACKAGED') || PHP_SAPI !== 'cli-server'
            || !function_exists('proc_open') || !function_exists('proc_terminate') || !function_exists('proc_get_status')
            || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1') return [];
        $config = json_decode(getenv('FILEMAGICIAN_DEV_TASKS') ?: '{}',true,6);
        $tasks = [];
        $commands = $config[StageLocation::live()] ?? [];
        if (!is_array($commands)) return [];
        foreach ($commands as $name=>$args) {
            if (!is_string($name) || !preg_match('/^[a-zA-Z][a-zA-Z0-9 _-]{0,47}$/D',$name) || !is_array($args)
                || !array_is_list($args) || !$args || count($args)>32 || count(array_filter($args,'is_string')) !== count($args)
                || !str_starts_with($args[0],'/') || str_contains(implode('',$args),"\0")
                || !is_file($args[0]) || !is_executable($args[0])) continue;
            $tasks[] = ['name'=>$name,'args'=>$args,'id'=>ReleaseTree::digest([$name,$args])];
        }
        return $tasks;
    }

    public static function run(string $id): array
    {
        $task = array_column(self::available(),null,'id')[$id] ?? throw new RuntimeException('Local task unavailable.',403);
        $lock = State::lock('development-task.lock');
        $workspace = State::lock('workspace.lock');
        $root = StageLocation::root();
        StageLocation::verify($root);
        if (DatabaseIsolation::check(StageLocation::live(),$root)['risk']) {
            throw new RuntimeException('Matching database targets detected. Isolate staging before running checks.',409);
        }
        // An empty or relative PATH entry can resolve tools inside the editable working directory.
        $path = array_filter(explode(PATH_SEPARATOR,getenv('PATH') ?: ''),static fn($dir)=>str_starts_with($dir,'/'));
        $process = @proc_open($task['args'], [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['redirect',1]],
            $pipes,$root,['PATH'=>implode(PATH_SEPARATOR,$path) ?: '/usr/bin:/bin','CI'=>'1']);
        if (!is_resource($process)) throw new RuntimeException('Cannot start the configured task.',503);
        $output = '';
        $deadline = microtime(true)+30;
        try {
            stream_set_blocking($pipes[1],false);
            do {
                $status = proc_get_status($process);
                $output .= stream_get_contents($pipes[1],65537-strlen($output));
                if (strlen($output)>65536 || microtime(true)>$deadline) {
                    proc_terminate($process,9);
                    throw new RuntimeException('Task exceeded 30 seconds or 64 KiB of output.',413);
                }
                if ($status['running']) usleep(20000);
            } while ($status['running']);
        } finally {
            fclose($pipes[1]);
            proc_close($process);
        }
        return ['code'=>$status['exitcode'],'output'=>preg_match('//u',$output) ? $output : 'Binary output suppressed.'];
    }
}
