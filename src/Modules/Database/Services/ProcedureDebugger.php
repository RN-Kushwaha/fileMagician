<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use RuntimeException;
use Throwable;

/** The terminal owns both sessions. No shared debugger listener, web token or persistent connection. */
final class ProcedureDebugger
{
    public static function run(array $args): never
    {
        try {
            if (PHP_SAPI!=='cli' || !function_exists('pg_connect') || count($args)!==5 || !getenv('FM_DATABASES')
                || !getenv('FM_ROOT') || !getenv('FM_STATE')) throw new RuntimeException();
            [,,$id,$database,$routine] = $args;
            $profile = DatabaseConnections::profiles()[$id] ?? [];
            $config = $profile['recovery'] ?? [];
            if (($profile['driver'] ?? '')!=='pgsql' || ($config['debug'] ?? false)!==true || !ServerRecovery::available($profile)
                || !preg_match('/^fmrecover[a-f0-9]{20}$/D',$database) || !DatabaseConnections::validIdentifier($routine)) {
                throw new RuntimeException();
            }
            self::session($config,$database,$profile['namespace'],$routine);
        } catch (Throwable) {
            fwrite(STDERR,"Debug session unavailable or interrupted. Check the isolated database, recovery login, pgsql, pldbgapi and procedure.\n");
            exit(1);
        }
        exit(0);
    }

    private static function session(#[\SensitiveParameter] array $config,string $database,string $schema,string $routine): void
    {
        $quote = static fn(string $v)=>"'".addcslashes($v,"\\'")."'";
        $dsn = "host=127.0.0.1 port={$config['port']} dbname=$database connect_timeout=5 options='-csearch_path=pg_catalog'".
            ' user='.$quote($config['user']).' password='.$quote($config['password']);
        $debug = @pg_connect($dsn,PGSQL_CONNECT_FORCE_NEW);
        $target = @pg_connect($dsn,PGSQL_CONNECT_FORCE_NEW);
        if (!$debug || !$target) throw new RuntimeException();
        try {
            $query = static function ($db,string $sql,array $params=[]): array {
                $result = @pg_query_params($db,$sql,$params);
                if (!$result) throw new RuntimeException();
                return pg_fetch_all($result);
            };
            $query($debug,"SET statement_timeout=5000");
            $query($target,"BEGIN READ ONLY");
            $query($target,"SET LOCAL statement_timeout=120000");
            $query($target,"SET LOCAL lock_timeout=2000");
            $rows = $query($target,"SELECT p.oid,ext.nspname AS api FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
                JOIN pg_language l ON p.prolang=l.oid JOIN pg_roles r ON r.oid=p.proowner
                JOIN pg_database d ON d.datdba=r.oid AND d.datname=current_database()
                JOIN pg_extension e ON e.extname='pldbgapi' JOIN pg_namespace ext ON ext.oid=e.extnamespace
                WHERE n.nspname=$1 AND p.proname=$2 AND p.prokind='p' AND NOT p.prosecdef AND p.pronargs=0
                AND p.proallargtypes IS NULL AND l.lanname='plpgsql' AND r.rolname=current_user
                AND EXISTS (SELECT 1 FROM pg_class c WHERE c.relnamespace=ext.oid AND c.relname='breakpoint' AND c.relkind='c')
                AND NOT (r.rolsuper OR r.rolcreaterole OR r.rolreplication OR r.rolbypassrls)
                AND NOT EXISTS(SELECT 1 FROM pg_auth_members WHERE member=r.oid)",[$schema,$routine]);
            if (count($rows)!==1) throw new RuntimeException();
            $api = TableData::identifier($rows[0]['api']).'.pldbg_';
            // pldbgapi resolves its result composite types through the debugger session's path.
            $query($debug,'SET search_path=pg_catalog,'.TableData::identifier($rows[0]['api']));
            $query($target,"SELECT {$api}oid_debug($1::oid)",[$rows[0]['oid']]);
            $ns = TableData::identifier($schema);
            $query($target,"SET LOCAL search_path=pg_catalog,$ns");
            if (!pg_send_query($target,"CALL $ns.".TableData::identifier($routine).'()')) throw new RuntimeException();
            $deadline = hrtime(true)+110_000_000_000;
            for ($i=0;$i<500;++$i) {
                if (!pg_consume_input($target)) throw new RuntimeException();
                if (preg_match('/PLDBGBREAK:([0-9]+)\s*$/D',pg_last_notice($target),$m)) break;
                if (!pg_connection_busy($target)) throw new RuntimeException();
                usleep(10000);
            }
            if (!$m) throw new RuntimeException();
            $sid = (int)$query($debug,"SELECT {$api}attach_to_port($1::int) AS id",[$m[1]])[0]['id'];
            $op = 'wait_for_breakpoint';
            echo "Read-only isolated session. Values may be sensitive. Use next, step, stack, vars, break N, continue or quit.\n";
            while (hrtime(true)<$deadline) {
                $sql = match ($op) {
                    'get_variables'=>"SELECT name,linenumber,left(value,256) AS value FROM $api$op($sid) LIMIT 64",
                    'get_stack'=>"SELECT level,targetname,linenumber FROM $api$op($sid) LIMIT 32",
                    'set_breakpoint'=>"SELECT {$api}set_breakpoint($sid,$oid::oid,$line) AS enabled",
                    default=>"SELECT func,linenumber,targetname FROM $api$op($sid)",
                };
                $result = @pg_query($debug,$sql);
                if (!$result) {
                    if (!pg_consume_input($target) || pg_connection_busy($target)) throw new RuntimeException();
                    $done = pg_get_result($target);
                    if (!$done || pg_result_status($done)!==PGSQL_COMMAND_OK) throw new RuntimeException();
                    echo "Procedure finished. Rolling back.\n";
                    return;
                }
                $frames = pg_fetch_all($result);
                if (isset($frames[0]['func'])) {
                    $oid = (int)$frames[0]['func'];
                    $number = (int)$frames[0]['linenumber'];
                    // pldbgapi reports the next line one higher than its breakpoint input.
                    $frames[0]['linenumber'] = max(1,$number-1);
                    $frames[0]['source'] = $query($debug,'SELECT left(split_part(prosrc,chr(10),$1),512) AS code
                        FROM pg_proc WHERE oid=$2 AND proowner=(SELECT oid FROM pg_roles WHERE rolname=current_user)',
                        [$frames[0]['linenumber'],$oid])[0]['code'] ?? null;
                }
                echo json_encode($frames,JSON_INVALID_UTF8_SUBSTITUTE)."\n> ";
                $read = [STDIN];
                $write = $except = null;
                $remaining = max(0,(int)(($deadline-hrtime(true))/1e9));
                if (!stream_select($read,$write,$except,$remaining)) break;
                $command = trim((string)fgets(STDIN,64));
                if ($command==='quit' || feof(STDIN)) break;
                if (isset($oid) && preg_match('/^break ([1-9][0-9]{0,5})$/D',$command,$parts)) {
                    $line = (int)$parts[1];
                    $op = 'set_breakpoint';
                } else {
                    $op = match ($command) {
                        'step'=>'step_into','next'=>'step_over','continue'=>'continue','vars'=>'get_variables','stack'=>'get_stack',
                        default=>throw new RuntimeException(),
                    };
                }
            }
        } finally {
            // Disconnecting rolls back the target even on a lost terminal or debugger error.
            if (isset($sid) && pg_connection_busy($target)) @pg_query($debug,"SELECT {$api}abort_target($sid)");
            if (pg_connection_busy($target)) @pg_cancel_query($target);
            @pg_close($debug);
            @pg_close($target);
        }
    }
}
