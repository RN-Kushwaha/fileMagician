<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;

/** Only operation names cross the API. Statements may contain credentials or customer data. */
final class DatabaseActivity
{
    public static function snapshot(PDO $pdo,string $driver,string $schema): array
    {
        $start = hrtime(true);
        $warnings = $sessions = $locks = [];
        $read = static function (string $sql, array $params=[]) use ($pdo) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };
        $verb = static function (string $column) {
            $sql = "CASE WHEN $column LIKE '/*fm:%*/ SELECT %' OR $column LIKE '/*fm:%*/ WITH %' THEN 'SELECT'";
            foreach (['SELECT','INSERT','UPDATE','DELETE','ALTER','CREATE','DROP','WITH','BEGIN','COMMIT','ROLLBACK','COPY','SHOW'] as $word) {
                $sql .= " WHEN UPPER(LTRIM($column)) LIKE '$word %' THEN '$word'";
            }
            return $sql . " ELSE 'Other' END";
        };
        if ($driver==='sqlite') {
            $stats = [];
            foreach (['page_size','page_count','freelist_count','journal_mode','locking_mode','busy_timeout','schema_version','foreign_keys'] as $key) {
                $stats[$key] = $pdo->query("PRAGMA $key")->fetchColumn();
            }
            $metrics = ['Database bytes'=>$stats['page_count']*$stats['page_size'],'Free bytes'=>$stats['freelist_count']*$stats['page_size'],
                'Page count'=>$stats['page_count'],'Page bytes'=>$stats['page_size'],'Journal'=>$stats['journal_mode'],
                'Locking mode'=>$stats['locking_mode'],'Busy timeout (ms)'=>$stats['busy_timeout'],'Schema version'=>$stats['schema_version'],
                'Foreign keys'=>$stats['foreign_keys']?'On':'Off'];
            $warnings[] = 'SQLite uses file locks. Other processes and their statements are unavailable. Locking mode describes this connection.';
        } elseif ($driver==='pgsql') {
            $stats = $read('SELECT numbackends,xact_commit,xact_rollback,blks_read,blks_hit,deadlocks,temp_bytes
                FROM pg_stat_database WHERE datname=current_database()')[0];
            $metrics = ['Sessions'=>$stats['numbackends'],'Commits'=>$stats['xact_commit'],'Rollbacks'=>$stats['xact_rollback'],
                'Blocks read'=>$stats['blks_read'],'Cache hits'=>$stats['blks_hit'],'Deadlocks'=>$stats['deadlocks'],'Temp bytes'=>$stats['temp_bytes']];
            $sessions = $read("SELECT pid AS id, usename AS account,state," . $verb('query') . " AS operation,
                GREATEST(0,EXTRACT(EPOCH FROM clock_timestamp()-query_start)::bigint) AS seconds,
                wait_event AS waiting, array_to_string(pg_blocking_pids(pid),', ') AS blockers
                FROM pg_stat_activity WHERE datname=current_database() AND pid<>pg_backend_pid()
                AND state IS NOT NULL AND state<>'idle' ORDER BY query_start LIMIT 100");
            $locks = $read("SELECT l.pid AS id,c.relname AS object,l.mode AS mode,
                CASE WHEN l.granted THEN 'Granted' ELSE 'Waiting' END AS status
                FROM pg_locks l JOIN pg_class c ON c.oid=l.relation JOIN pg_namespace n ON n.oid=c.relnamespace
                WHERE n.nspname=? AND l.database=(SELECT oid FROM pg_database WHERE datname=current_database())
                AND l.pid<>pg_backend_pid() AND has_table_privilege(c.oid,'SELECT') ORDER BY l.granted,l.pid LIMIT 100",[$schema]);
        } else {
            $stats = array_column($read("SHOW GLOBAL STATUS WHERE Variable_name IN
                ('Threads_connected','Threads_running','Queries','Slow_queries','Innodb_row_lock_current_waits','Uptime')"),'Value','Variable_name');
            $metrics = [];
            foreach ($stats as $name=>$value) $metrics[ucfirst(str_replace('_',' ',strtolower($name)))] = $value;
            $sessions = $read("SELECT ID AS id,USER AS account,COMMAND AS state," . $verb('INFO') . " AS operation,
                TIME AS seconds, STATE AS waiting FROM information_schema.PROCESSLIST
                WHERE BINARY DB=BINARY ? AND ID<>CONNECTION_ID() AND COMMAND<>'Sleep' ORDER BY TIME DESC LIMIT 100",[$schema]);
            $optional = static function ($sql,$label) use ($read,$schema,&$warnings) {
                try { return $read($sql,[$schema]); }
                catch (\PDOException) {
                    $warnings[] = "$label unavailable. Check server instrumentation and catalog permissions.";
                    return [];
                }
            };
            $io = $optional("SELECT SUM(COUNT_READ) AS reads,SUM(COUNT_WRITE) AS writes,
                ROUND(SUM(SUM_TIMER_WAIT)/1000000000,1) AS wait_ms FROM performance_schema.table_io_waits_summary_by_table
                WHERE BINARY OBJECT_SCHEMA=BINARY ?",'Performance Schema table I/O');
            if (isset($io[0]['reads'])) $metrics += ['Table reads'=>$io[0]['reads'],'Table writes'=>$io[0]['writes'],'Table wait (ms)'=>$io[0]['wait_ms']];
            $locks = $optional("SELECT t.PROCESSLIST_ID AS id, l.OBJECT_NAME AS object,l.LOCK_TYPE AS mode,l.LOCK_STATUS AS status
                FROM performance_schema.metadata_locks l JOIN performance_schema.threads t ON l.OWNER_THREAD_ID=t.THREAD_ID
                WHERE BINARY l.OBJECT_SCHEMA=BINARY ? AND t.PROCESSLIST_ID<>CONNECTION_ID()
                ORDER BY l.LOCK_STATUS DESC LIMIT 100",'Metadata locks');
            $maria = stripos($pdo->getAttribute(PDO::ATTR_SERVER_VERSION),'MariaDB')!==false;
            $waits = $optional($maria
                ? "SELECT r.trx_mysql_thread_id AS id,b.trx_mysql_thread_id AS blocker FROM information_schema.INNODB_LOCK_WAITS w
                    JOIN information_schema.INNODB_TRX r ON w.requesting_trx_id=r.trx_id
                    JOIN information_schema.INNODB_TRX b ON w.blocking_trx_id=b.trx_id
                    JOIN information_schema.PROCESSLIST p ON p.ID=r.trx_mysql_thread_id WHERE BINARY p.DB=BINARY ? LIMIT 100"
                : "SELECT t.PROCESSLIST_ID AS id,b.PROCESSLIST_ID AS blocker FROM performance_schema.data_lock_waits w
                    JOIN performance_schema.threads t ON t.THREAD_ID=w.REQUESTING_THREAD_ID
                    JOIN performance_schema.threads b ON b.THREAD_ID=w.BLOCKING_THREAD_ID
                    WHERE BINARY t.PROCESSLIST_DB=BINARY ? LIMIT 100",'Row lock waits');
            foreach ($waits as $wait) $locks[] = ['id'=>$wait['id'],'object'=>'InnoDB','mode'=>'Row wait','status'=>'Blocked by '.$wait['blocker']];
        }
        $metrics['Sample (ms)'] = round((hrtime(true)-$start)/1e6,1);
        return compact('metrics','sessions','locks','warnings');
    }
}
