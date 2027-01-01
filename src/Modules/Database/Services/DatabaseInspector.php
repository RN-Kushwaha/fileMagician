<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Read-only object browser and explicitly reviewed, engine-specific maintenance. */
final class DatabaseInspector
{
    public const OPS = ['enginePlan','compareMetadata','sample','backupInfo','catalogColumns','inventory','viewRows','health','maintainPreview','maintainApply'];

    public static function dispatch(PDO $pdo,array $profile,string $op,array $input,callable $lookup): array
    {
        $driver = $profile['driver'] ?? 'mysql';
        $schema = $driver==='sqlite' ? 'main' : ($profile['namespace'] ?? $profile['schema']);
        $q = $driver==='mysql' ? MySqlBrowser::quote(...) : TableData::identifier(...);
        if ($op==='enginePlan') return EnginePlans::review($pdo,$profile,$input);
        if ($op==='compareMetadata') {
            $read = static fn(string $name) => $lookup($name) + ['metadata'=>SchemaMetadata::read($pdo,$driver,$schema,$name)];
            if (array_key_exists('tables',$input)) {
                $raw = $input['tables'];
                $tables = is_string($raw) && strlen($raw)<=40960 ? json_decode($raw,false,3) : null;
                if (isset($input['table']) || !is_array($tables) || !$tables || count($tables)>25
                    || array_filter($tables,static fn($name)=>!DatabaseConnections::validIdentifier($name))
                    || count(array_unique($tables))!==count($tables)) {
                    throw new RuntimeException('Choose 1–25 distinct tables for comparison.',400);
                }
                // Never bypass the adapter's table resolution and access checks. Return only a
                // complete prefix so the next request can resume from the first unread table.
                $deadline = hrtime(true) + 2_000_000_000;
                $definitions = [];
                $bytes = 0;
                foreach ($tables as $name) {
                    $definition = $read($name);
                    $length = strlen(json_encode($definition,JSON_THROW_ON_ERROR));
                    if ($length>1048576) throw new RuntimeException('Definition too large for a batch. Use Compare tables.',413);
                    if ($bytes+$length>1048576) break;
                    $definitions[] = $definition;
                    $bytes += $length;
                    if (hrtime(true)>=$deadline) break;
                }
                return compact('definitions','bytes');
            }
            $table = $input['table'] ?? null;
            if ($table!==null && !DatabaseConnections::validIdentifier($table)) throw new RuntimeException('Choose a table.',400);
            return $table===null ? ['metadata'=>SchemaMetadata::read($pdo,$driver,$schema,null)] : $read($table);
        }
        if ($op==='inventory' && $driver==='sqlite') {
            $pdo->createFunction('fm_digest',static fn($body)=>is_string($body) ? hash('sha256',$body) : null,1);
        }
        $fetch = static function (string $sql, array $args=[]) use ($pdo,$driver,$op) {
            if ($op==='inventory') {
                $digest = match ($driver) {
                    'mysql'=>"SHA2(CONVERT(definition USING utf8mb4),256)",
                    'pgsql'=>"encode(sha256(convert_to(definition,'UTF8')),'hex')",
                    'sqlite'=>'fm_digest(definition)',
                };
                $sql = "SELECT name,kind,CASE WHEN definition<>'' THEN $digest END AS fingerprint FROM ($sql) fm_items ORDER BY kind,name";
            }
            $query = $pdo->prepare($sql);
            $query->execute($args);
            return $query->fetchAll(PDO::FETCH_ASSOC);
        };
        if ($op==='backupInfo') {
            $tool = NativeBackup::availability($profile);
            $warnings = [];
            $coverage = match ($driver) {
                'mysql'=>$fetch("SELECT TABLE_TYPE AS kind,COALESCE(ENGINE,'') AS engine,COUNT(*) AS total
                    FROM information_schema.TABLES WHERE BINARY TABLE_SCHEMA=BINARY ? GROUP BY TABLE_TYPE, ENGINE
                    UNION ALL SELECT ROUTINE_TYPE,'',COUNT(*) FROM information_schema.ROUTINES WHERE BINARY ROUTINE_SCHEMA=BINARY ? GROUP BY ROUTINE_TYPE
                    UNION ALL SELECT 'Trigger','',COUNT(*) FROM information_schema.TRIGGERS WHERE BINARY TRIGGER_SCHEMA=BINARY ?
                    UNION ALL SELECT 'Event','',COUNT(*) FROM information_schema.EVENTS WHERE BINARY EVENT_SCHEMA=BINARY ?",array_fill(0,4,$schema)),
                'pgsql'=>$fetch("SELECT CASE c.relkind WHEN 'S' THEN 'Sequence' WHEN 'v' THEN 'View' WHEN 'm' THEN 'Materialized view'
                    WHEN 'p' THEN 'Partitioned table' ELSE 'Table' END AS kind,pg_get_userbyid(c.relowner) AS owner,COUNT(*) AS total
                    FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname=? AND c.relkind IN ('S','v','r','p','m')
                    AND CASE WHEN c.relkind='S' THEN has_sequence_privilege(c.oid,'SELECT') ELSE has_table_privilege(c.oid,'SELECT') END
                    GROUP BY c.relkind,c.relowner ORDER BY 1,2 LIMIT 100",[$schema]),
                'sqlite'=>$fetch('SELECT type AS kind,COUNT(*) AS total FROM main.sqlite_schema GROUP BY type'),
            };
            if ($driver==='mysql') {
                foreach ($coverage as $row) {
                    if ($row['kind']==='SYSTEM VERSIONED' && empty($profile['dumpHistory'])) $warnings[] = 'System-versioned history needs a separate history-aware backup.';
                    if ($row['engine']!=='' && $row['engine']!=='InnoDB') $warnings[] = $row['engine'].' detected. Pause writes and check transactional coverage.';
                }
                $warnings[] = 'Verify routines, triggers, events, definers and grants independently. Inspect SQL before importing on a clean, isolated server with events disabled.';
            }
            if ($driver==='pgsql') $warnings[] = 'Review pg_restore --list, map owners and roles, then use pg_restore --single-transaction --exit-on-error on a new isolated database. External dependencies and roles are separate.';
            return compact('tool','coverage','warnings') + ['recovery'=>ServerRecovery::available($profile),
                'debug'=>$driver==='pgsql' && ($profile['recovery']['debug'] ?? false)===true,'history'=>!empty($profile['dumpHistory']) && $tool==='mariadb-dump'];
        }
        if ($op==='catalogColumns') {
            $term = $input['search'] ?? '';
            $page = filter_var($input['page'] ?? 0,FILTER_VALIDATE_INT);
            if (!is_string($term) || strlen($term)>512 || $page===false || $page<0 || $page>10000) {
                throw new RuntimeException('Enter a shorter catalog search.',400);
            }
            $sql = match ($driver) {
                'mysql'=>"SELECT c.TABLE_NAME AS relation,c.COLUMN_NAME AS field_name,c.COLUMN_TYPE AS field_type
                    FROM information_schema.COLUMNS c JOIN information_schema.TABLES t
                    ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
                    WHERE BINARY c.TABLE_SCHEMA=BINARY ? AND t.TABLE_TYPE='BASE TABLE' AND FIND_IN_SET('select',LOWER(c.PRIVILEGES))>0",
                'pgsql'=>"SELECT c.relname AS relation,a.attname AS field_name,format_type(a.atttypid,a.atttypmod) AS field_type
                    FROM pg_class c JOIN pg_namespace n ON c.relnamespace=n.oid JOIN pg_attribute a ON a.attrelid=c.oid
                    WHERE n.nspname=? AND c.relkind IN ('r','p') AND a.attnum>0 AND NOT a.attisdropped AND has_table_privilege(c.oid,'SELECT')",
                'sqlite'=>"SELECT t.name AS relation,c.name AS field_name,c.type AS field_type
                    FROM pragma_table_list t JOIN pragma_table_xinfo(t.name,'main') c
                    WHERE t.schema='main' AND t.type='table' AND t.name NOT GLOB 'sqlite_*' AND c.hidden<>1",
            };
            $match = $driver==='mysql' ? "concat(relation,'.',field_name)" : "relation || '.' || field_name";
            $args = $driver==='sqlite' ? [] : [$schema];
            $args[] = '%'.strtr($term,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
            $rows = $fetch("SELECT * FROM ($sql) AS catalog WHERE LOWER($match) LIKE LOWER(?) ESCAPE '!'
                ORDER BY relation,field_name LIMIT 81 OFFSET ".($page*80),$args);
            return ['fields'=>array_slice($rows,0,80),'more'=>count($rows)>80];
        }
        if ($op==='sample') {
            $special = SpecialistTools::catalog($driver,$schema,$fetch);
            return SpecialistTools::sample($pdo,$driver,$schema,$input,$special,$fetch,$q);
        }
        if ($op==='inventory' || $op==='viewRows') {
            $sql = match ($driver) {
                'mysql'=>"SELECT TABLE_NAME AS name,'View' AS kind,VIEW_DEFINITION AS definition FROM information_schema.VIEWS WHERE BINARY TABLE_SCHEMA=BINARY ?",
                'pgsql'=>"SELECT c.relname AS name, CASE WHEN c.relkind='m' THEN 'Materialized view' ELSE 'View' END AS kind,pg_get_viewdef(c.oid) AS definition
                    FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
                    WHERE n.nspname=? AND c.relkind IN ('v','m') AND has_table_privilege(c.oid,'SELECT')",
                'sqlite'=>"SELECT name,'View' AS kind,sql AS definition FROM main.sqlite_schema WHERE type='view' AND name NOT GLOB 'sqlite_*'",
            };
            $args = $driver==='sqlite'?[]:[$schema];
            if ($op==='viewRows') {
                $name = $input['table'] ?? '';
                if (!DatabaseConnections::validIdentifier($name)) throw new RuntimeException('Choose a view.',400);
                $args[] = $name;
                $sql .= ' AND '.($driver==='mysql'?'BINARY TABLE_NAME=BINARY ?':($driver==='pgsql'?'c.relname=?':'name=?'));
            }
            $page = filter_var($input['inventoryPage'] ?? 0,FILTER_VALIDATE_INT);
            if ($page===false || $page<0 || $page>199) throw new RuntimeException('Choose a catalog page between 1 and 200.',400);
            $offset = $op==='inventory' ? $page*500 : 0;
            $views = $fetch($sql." ORDER BY 1 LIMIT 501 OFFSET $offset",$args);
            if ($op==='inventory') {
                $objects = match ($driver) {
                    'pgsql'=>$fetch("SELECT c.relname AS name,'Sequence' AS kind,NULL::text AS definition FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
                        WHERE n.nspname=? AND CASE WHEN c.relkind='S' THEN has_sequence_privilege(c.oid,'USAGE,SELECT') ELSE false END
                        UNION ALL SELECT p.proname||'('||pg_get_function_identity_arguments(p.oid)||')',CASE p.prokind WHEN 'p' THEN 'Procedure' ELSE 'Function' END,
                            CASE WHEN p.prokind IN ('f','p') THEN pg_get_functiondef(p.oid) END FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
                        WHERE n.nspname=? AND p.prokind IN ('f','p') AND has_function_privilege(p.oid,'EXECUTE')
                        UNION ALL SELECT e.extname,'Extension',e.extversion FROM pg_extension e JOIN pg_namespace n ON n.oid=e.extnamespace WHERE n.nspname=?
                        UNION ALL SELECT tablename||'.'||policyname,'Policy',row(cmd,roles,qual,with_check,permissive)::text FROM pg_policies WHERE schemaname=?
                        UNION ALL SELECT c.relname||'.'||t.tgname,'Trigger',pg_get_triggerdef(t.oid)
                            FROM pg_trigger t JOIN pg_class c ON t.tgrelid=c.oid JOIN pg_namespace n ON n.oid=c.relnamespace
                            WHERE n.nspname=? AND NOT t.tgisinternal AND has_table_privilege(c.oid,'SELECT')
                        UNION ALL SELECT t.typname,'Type',NULL FROM pg_type t JOIN pg_namespace n ON n.oid=t.typnamespace
                            WHERE n.nspname=? AND t.typtype IN ('d','e','r') AND has_type_privilege(t.oid,'USAGE')
                        ORDER BY 2,1 LIMIT 501 OFFSET $offset",array_fill(0,6,$schema)),
                    'mysql'=>$fetch("SELECT ROUTINE_NAME AS name,ROUTINE_TYPE AS kind,ROUTINE_DEFINITION AS definition FROM information_schema.ROUTINES WHERE BINARY ROUTINE_SCHEMA=BINARY ?
                        UNION ALL SELECT TABLE_NAME,'Sequence',NULL FROM information_schema.TABLES WHERE BINARY TABLE_SCHEMA=BINARY ? AND TABLE_TYPE='SEQUENCE'
                        UNION ALL SELECT TRIGGER_NAME,'Trigger',CONCAT(EVENT_MANIPULATION,ACTION_TIMING,EVENT_OBJECT_TABLE,ACTION_STATEMENT) FROM information_schema.TRIGGERS WHERE BINARY TRIGGER_SCHEMA=BINARY ?
                        UNION ALL SELECT EVENT_NAME,'Event',EVENT_DEFINITION FROM information_schema.EVENTS WHERE BINARY EVENT_SCHEMA=BINARY ?
                        ORDER BY 2,1 LIMIT 501 OFFSET $offset",array_fill(0,4,$schema)),
                    'sqlite'=>$fetch("SELECT name,'Trigger' AS kind,sql AS definition FROM main.sqlite_schema WHERE type='trigger'
                        UNION ALL SELECT name,'Virtual table',sql FROM main.sqlite_schema WHERE sql LIKE 'CREATE VIRTUAL TABLE%' ORDER BY 2,1 LIMIT 501 OFFSET $offset"),
                };
                return ['inventoryPage'=>$page,'views'=>array_slice($views,0,500),
                    'truncated'=>count($views)>500 || count($objects)>500,'objects'=>array_slice($objects,0,500)];
            }
            $name = $input['table'] ?? null;
            if (!in_array($name,array_column($views,'name'),true)) throw new RuntimeException('Choose a listed view.',404);
            $qualified = $q($schema).'.'.$q($name);
            $fields = match ($driver) {
                'mysql'=>$fetch("SELECT COLUMN_NAME AS name,DATA_TYPE AS type FROM information_schema.COLUMNS
                    WHERE BINARY TABLE_SCHEMA=BINARY ? AND BINARY TABLE_NAME=BINARY ? ORDER BY ORDINAL_POSITION LIMIT 129",[$schema,$name]),
                'pgsql'=>$fetch("SELECT a.attname AS name,t.typname AS type FROM pg_attribute a JOIN pg_type t ON a.atttypid=t.oid
                    WHERE a.attrelid=?::regclass AND a.attnum>0 AND NOT a.attisdropped ORDER BY a.attnum LIMIT 129",[$qualified]),
                'sqlite'=>$fetch("SELECT name,type FROM pragma_table_info(?,'main') LIMIT 129",[$name]),
            };
            $columns = [];
            foreach ($fields as $field) {
                $type = strtolower($field['type']);
                $columns[$field['name']] = $field + ['binary'=>in_array($type,[...MySqlBrowser::BINARY,'bytea'],true),
                    'text'=>true,'label'=>$type,'nullable'=>true,'key'=>'','generated'=>true,'auto'=>false];
            }
            return (new TableData($driver,$qualified,$columns,[],false,false))->rows($pdo,$input);
        }
        $name = $input['table'] ?? '';
        $editable = !empty($profile['maintenance']);
        if ($op==='health') {
            $health = $indexes = $checks = $storage = $replication = $subscriptions = [];
            $replicationEnabled = $driver!=='sqlite' && !empty($profile['replicationStatus']);
            if ($driver==='sqlite') {
                foreach (['page_count','page_size','freelist_count','journal_mode','auto_vacuum'] as $pragma) {
                    $health[] = ['setting'=>$pragma,'value'=>$pdo->query("PRAGMA $pragma")->fetchColumn()];
                }
                $storage = $fetch("SELECT name,CASE WHEN lower(sql) LIKE '%using fts%' THEN 'Full text'
                    WHEN lower(sql) LIKE '%using rtree%' THEN 'R-tree' ELSE 'Virtual table' END AS module
                    FROM main.sqlite_schema WHERE type='table' AND sql LIKE 'CREATE VIRTUAL TABLE%' ORDER BY name LIMIT 100");
                $indexes = $fetch("SELECT t.name AS relation,f.[from] AS child_column,f.[table] AS parent
                    FROM pragma_table_list t JOIN pragma_foreign_key_list(t.name,'main') f
                    WHERE t.schema='main' AND t.type='table' AND t.name NOT GLOB 'sqlite_*' AND f.seq=0
                    AND NOT EXISTS(SELECT 1 FROM pragma_index_list(t.name,'main') i JOIN pragma_index_info(i.name,'main') c
                        WHERE i.partial=0 AND c.seqno=0 AND c.name=f.[from])
                    AND NOT EXISTS(SELECT 1 FROM pragma_table_info(t.name,'main') a WHERE a.pk=1 AND a.name=f.[from]) LIMIT 100");
                if (($input['check'] ?? '')==='1') {
                    $checks = [...$fetch('PRAGMA quick_check(20)'),...$fetch("SELECT * FROM pragma_foreign_key_check LIMIT 20")];
                }
            } elseif ($driver==='pgsql') {
                $storage = $fetch("SELECT c.relname AS relation,pg_get_userbyid(c.relowner) AS owner,
                    CASE WHEN c.relispartition THEN 'Partition' WHEN c.relkind='p' THEN 'Partitioned' ELSE 'Table' END AS kind,
                    CASE WHEN c.relrowsecurity THEN 'Enabled' ELSE 'Off' END AS row_security,
                    (SELECT count(*) FROM pg_publication_tables pt WHERE pt.schemaname=n.nspname AND pt.tablename=c.relname) AS publications
                    FROM pg_class c JOIN pg_namespace n ON c.relnamespace=n.oid WHERE n.nspname=? AND c.relkind IN ('r','p')
                    AND has_table_privilege(c.oid,'SELECT') ORDER BY 1 LIMIT 100",[$schema]);
                $health = $fetch("SELECT relname AS name,pg_total_relation_size(relid) AS bytes,n_live_tup AS live_rows,n_dead_tup AS dead_rows,
                    last_autoanalyze,last_autovacuum FROM pg_stat_user_tables WHERE schemaname=? AND has_table_privilege(relid,'SELECT')
                    ORDER BY 2 DESC LIMIT 100",[$schema]);
                $indexes = $fetch("SELECT relname AS name,indexrelname AS index_name,idx_scan AS scans,pg_relation_size(indexrelid) AS bytes
                    FROM pg_stat_user_indexes WHERE schemaname=? AND has_table_privilege(relid,'SELECT') ORDER BY idx_scan LIMIT 100",[$schema]);
            } else {
                $storage = $fetch("SELECT TABLE_NAME AS relation,PARTITION_NAME AS partition_name,PARTITION_METHOD AS method,
                    TABLE_ROWS AS estimated_rows,DATA_LENGTH AS bytes FROM information_schema.PARTITIONS
                    WHERE BINARY TABLE_SCHEMA=BINARY ? AND PARTITION_NAME IS NOT NULL ORDER BY TABLE_NAME,PARTITION_ORDINAL_POSITION LIMIT 100",[$schema]);
                $health = $fetch("SELECT TABLE_NAME AS name,ENGINE AS engine,TABLE_ROWS AS estimated_rows,DATA_LENGTH AS data_bytes,
                    INDEX_LENGTH AS index_bytes,TABLE_COLLATION AS collation FROM information_schema.TABLES
                    WHERE BINARY TABLE_SCHEMA=BINARY ? AND TABLE_TYPE IN ('BASE TABLE','SYSTEM VERSIONED') ORDER BY DATA_LENGTH DESC LIMIT 100",[$schema]);
                try {
                    $indexes = $fetch("SELECT OBJECT_NAME AS name,INDEX_NAME AS index_name,COUNT_READ AS reads,COUNT_WRITE AS writes
                        FROM performance_schema.table_io_waits_summary_by_index_usage
                        WHERE OBJECT_SCHEMA=? AND INDEX_NAME IS NOT NULL ORDER BY COUNT_READ LIMIT 100",[$schema]);
                } catch (\PDOException) { /* Performance Schema is optional. */ }
            }
            // Optional catalog permissions can abort a PostgreSQL read transaction. Fetch these first.
            $special = SpecialistTools::catalog($driver,$schema,$fetch);
            $maria = $driver==='mysql' && stripos($pdo->getAttribute(PDO::ATTR_SERVER_VERSION),'MariaDB')!==false;
            if ($replicationEnabled) {
                try {
                    if ($driver==='pgsql') {
                        $replication = $fetch("SELECT state,sync_state,write_lag,flush_lag,replay_lag FROM pg_stat_replication LIMIT 50");
                        $replication[] = $fetch("SELECT pg_is_in_recovery()::int AS standby,pg_last_xact_replay_timestamp() AS last_replay")[0];
                        // Never select subconninfo, which may contain the publisher password.
                        $subscriptions = $fetch("SELECT subname AS subscription,subenabled::int AS enabled,subslotname AS slot
                            FROM pg_subscription WHERE subdbid=(SELECT oid FROM pg_database WHERE datname=current_database())
                            ORDER BY subname LIMIT 100");
                    } else {
                        $status = $pdo->query($maria?'SHOW SLAVE STATUS':'SHOW REPLICA STATUS');
                        $allowed = array_flip(['Replica_IO_Running','Replica_SQL_Running','Seconds_Behind_Source','Slave_IO_Running','Slave_SQL_Running','Seconds_Behind_Master']);
                        while (count($replication)<50 && ($row=$status->fetch(PDO::FETCH_ASSOC))) {
                            $replication[] = array_intersect_key($row,$allowed);
                        }
                        $status->closeCursor();
                        if ($maria) {
                            $cluster = $fetch("SHOW GLOBAL STATUS WHERE Variable_name IN ('wsrep_ready','wsrep_cluster_size','wsrep_cluster_status','wsrep_local_state_comment')");
                            if ($cluster) $replication[] = array_column($cluster,'Value','Variable_name');
                        }
                    }
                } catch (\PDOException) {
                    $replication = [['status'=>'Unavailable with this server version or privilege level']];
                }
            }
            return compact('maria','special','editable','health','indexes','checks','storage','replication','subscriptions','replicationEnabled');
        }
        if (!$editable) throw new RuntimeException('Maintenance is disabled on this profile.',403);
        if (!DatabaseConnections::validIdentifier($name)) throw new RuntimeException('Choose a base table.',400);
        $target = $q($schema).'.'.$q($name);
        if ($driver==='sqlite' && in_array($input['task'] ?? '',['ftsCheck','ftsOptimize','treeCheck'],true)) {
            $definition = $fetch("SELECT sql FROM main.sqlite_schema WHERE type='table' AND name=? AND sql LIKE 'CREATE VIRTUAL TABLE%'",[$name]);
            $ddl = $definition[0]['sql'] ?? '';
            $tree = $input['task']==='treeCheck';
            if (!preg_match($tree?'/\bUSING\s+rtree(?:_i32)?\s*\(/i':'/\bUSING\s+fts5\s*\(/i',$ddl)) {
                throw new RuntimeException('Select a supported virtual table.',400);
            }
            $command = $input['task']==='ftsOptimize' ? 'optimize' : 'integrity-check';
            $check = "INSERT INTO $target (".$q($name).") VALUES ('integrity-check')";
            $sql = $tree ? 'SELECT rtreecheck('.$pdo->quote($name).')'
                : "INSERT INTO $target (".$q($name).") VALUES ('$command')";
            $token = hash('sha256',serialize([$input['scope'],$sql,$ddl]));
            if ($op==='maintainPreview') return compact('sql','token');
            if (($input['preview'] ?? '')!==$token) throw new RuntimeException('Review the current virtual table first.',409);
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $current = $fetch("SELECT sql FROM main.sqlite_schema WHERE type='table' AND name=?",[$name]);
                if (($current[0]['sql'] ?? '')!==$ddl) throw new RuntimeException('Virtual table changed. Refresh and retry.',409);
                if ($tree) {
                    if ($pdo->query($sql)->fetchColumn()!=='ok') throw new RuntimeException('R-tree integrity check failed.',409);
                } else {
                    $pdo->exec($check);
                    if ($command==='optimize') {
                        $pdo->exec($sql);
                        $pdo->exec($check);
                    }
                }
                $pdo->exec($command==='optimize'?'COMMIT':'ROLLBACK');
                return ['applied'=>true,'messages'=>[['result'=>'Integrity check passed']]];
            } catch (\Throwable $error) {
                if ($pdo->inTransaction()) $pdo->exec('ROLLBACK');
                throw $error;
            }
        }
        $structure = $lookup($name);
        $actions = match ($driver) {
            'mysql'=>['analyze'=>"ANALYZE TABLE $target",'check'=>"CHECK TABLE $target QUICK"],
            'pgsql'=>['analyze'=>"ANALYZE $target",'vacuum'=>"VACUUM (ANALYZE) $target",'reindex'=>"REINDEX TABLE $target"],
            'sqlite'=>['analyze'=>"ANALYZE $target",'vacuum'=>'VACUUM main','reindex'=>"REINDEX $target"],
        };
        $sql = $actions[$input['task'] ?? ''] ?? throw new RuntimeException('Unsupported maintenance task.',400);
        $token = hash('sha256',serialize([$input['scope'],$sql,$structure['revision']]));
        if ($op==='maintainPreview') return compact('sql','token');
        if (($input['preview'] ?? '')!==$token) throw new RuntimeException('Review the current maintenance plan first.',409);
        if ($driver==='sqlite' && $sql==='VACUUM main') {
            $path = workspace()->file($profile['path']);
            if (@disk_free_space(dirname($path))<2*filesize($path)) throw new RuntimeException('Not enough free space to vacuum safely.',507);
        }
        if ($driver==='mysql') {
            $messages = $fetch($sql);
            foreach ($messages as $row) if ($row['Msg_type']==='error') throw new RuntimeException('Maintenance failed. Check server diagnostics.',409);
        } else $pdo->exec($sql);
        return ['applied'=>true,'messages'=>$messages ?? []];
    }
}
