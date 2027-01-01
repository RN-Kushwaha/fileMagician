<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use FileMagician\Core\Storage\State;
use PDO;
use PDOException;
use RuntimeException;

/** Rehearse a trusted backup on an administrator-isolated, expendable server. */
final class ServerRecovery
{
    public static function available(#[\SensitiveParameter] array $profile): bool
    {
        $config = $profile['recovery'] ?? [];
        $client = ['pg_dump'=>'pg_restore','mariadb-dump'=>'mariadb','mysqldump'=>'mysql'][NativeBackup::availability($profile) ?? ''] ?? null;
        $path = $config['restorePath'] ?? null;
        $port = $config['port'] ?? null;
        return $client && ($config['trustedSource'] ?? false)===true
            && is_int($port) && $port>0 && $port<=65535 && $port!==$profile['port']
            && is_string($path) && str_starts_with($path,'/') && basename($path)===$client && is_file($path) && is_executable($path)
            && DatabaseConnections::validIdentifier($config['user'] ?? null) && $config['user']!==$profile['user']
            && is_string($config['password'] ?? null) && $config['password']!=='' && !str_contains($config['password'],"\0");
    }

    private static function versioned(PDO $pdo,string $schema,string $name): array
    {
        $table = MySqlBrowser::quote($schema).'.'.MySqlBrowser::quote($name);
        $ddl = $pdo->query("SHOW CREATE TABLE $table")->fetchColumn(1);
        if (!str_contains($ddl,'ENGINE=InnoDB')) {
            throw new RuntimeException('Use native tools for nontransactional versioning.',409);
        }
        $fields = [];
        foreach ($pdo->query("SHOW FULL COLUMNS FROM $table") as $field) {
            [$column,$label,$type,,$binary] = MySqlBrowser::columnMetadata($field);
            $fields[$column] = compact('label','type','binary')+['name'=>$column,'text'=>false];
        }
        [$start,$end,$transaction] = TemporalHistory::period($ddl,$fields);
        if ($transaction) throw new RuntimeException('Back up the transaction registry and transaction-based history together with native tools.',409);
        foreach ([$start,$end] as $key) {
            $fields[$key] ??= ['name'=>$key,'label'=>'timestamp(6)','type'=>'timestamp','binary'=>false,'text'=>false];
        }
        $primary = array_column($pdo->query("SHOW INDEX FROM $table WHERE Key_name='PRIMARY'")->fetchAll(PDO::FETCH_ASSOC),'Column_name');
        $data = new TableData('mysql',"$table FOR SYSTEM_TIME ALL",$fields,array_unique([...$primary,$start,$end]),false,true);
        return [$data,hash('sha256',$ddl)];
    }

    /** Called inside the adapter's read-only repeatable-read transaction. */
    public static function manifest(PDO $pdo,string $driver,string $schema,callable $lookup): array
    {
        $pg = $driver==='pgsql';
        $query = $pdo->prepare($pg
            ? "SELECT relname,'table' FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
                WHERE n.nspname=? AND c.relkind IN ('r','p','f') ORDER BY relname LIMIT 129"
            : "SELECT TABLE_NAME,TABLE_TYPE FROM information_schema.tables WHERE BINARY TABLE_SCHEMA=BINARY ?
                AND TABLE_TYPE NOT IN ('VIEW','SEQUENCE') ORDER BY TABLE_NAME LIMIT 129");
        $query->execute([$schema]);
        $names = $query->fetchAll(PDO::FETCH_NUM);
        if (!$names || count($names)>DataTransfer::TABLES) throw new RuntimeException('Rehearsals require 1 to 128 base tables.',409);
        $summary = [];
        $count = $bytes = 0;
        foreach ($names as [$name,$kind]) {
            $history = $kind==='SYSTEM VERSIONED';
            if ($history) {
                [$data,$shape] = self::versioned($pdo,$schema,$name);
            } else {
                [$data,$structure] = $lookup($name);
                if (!$pg && !$data->batchEditable) throw new RuntimeException('Rehearsals require transactional tables.',409);
                $model = RecoveryPlan::describe($pdo,$data,$structure);
                $shape = hash('sha256',serialize([array_keys($data->columns),array_column($structure['columns'],'label'),array_column($structure['columns'],'nullable'),
                    $data->primary,$model['keys'],$model['indexes'],$model['next']]));
            }
            $columns = array_keys($data->columns);
            $hash = hash_init('sha256');
            $rows = 0;
            foreach (DataTransfer::rows($pdo,$data,$columns) as $row) {
                $record = serialize($row);
                $bytes += strlen($record);
                if (++$count>DataTransfer::ROWS || $bytes>TransferFiles::LIMIT || connection_aborted()) {
                    throw new RuntimeException('Verification interrupted or exceeded two million rows or 512 MiB.',409);
                }
                ++$rows;
                hash_update($hash,$record);
            }
            $summary[] = ['table'=>$name,'rows'=>$rows,'history'=>$history,'shape'=>$shape,'digest'=>hash_final($hash)];
        }
        $objects = $pdo->prepare($pg
            ? "SELECT c.relkind::text AS kind,c.relname AS name,pg_get_userbyid(c.relowner) AS owner FROM pg_class c
                JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname=? AND c.relkind IN ('r','p','v','m','S')
                UNION ALL SELECT p.prokind::text,p.proname||'('||pg_get_function_identity_arguments(p.oid)||')',pg_get_userbyid(p.proowner)
                FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname=? ORDER BY 1,2 LIMIT 2001"
            : "SELECT 'view' AS kind,TABLE_NAME AS name,DEFINER AS owner FROM information_schema.views WHERE BINARY TABLE_SCHEMA=BINARY ?
                UNION ALL SELECT ROUTINE_TYPE,ROUTINE_NAME,DEFINER FROM information_schema.routines WHERE BINARY ROUTINE_SCHEMA=BINARY ?
                UNION ALL SELECT 'trigger',TRIGGER_NAME,DEFINER FROM information_schema.triggers WHERE BINARY TRIGGER_SCHEMA=BINARY ?
                UNION ALL SELECT 'event',EVENT_NAME,DEFINER FROM information_schema.events WHERE BINARY EVENT_SCHEMA=BINARY ?
                ORDER BY 1,2 LIMIT 2001");
        $objects->execute(array_fill(0,$pg?2:4,$schema));
        $objects = $objects->fetchAll(PDO::FETCH_ASSOC);
        if (count($objects)>2000) throw new RuntimeException('Verify more than 2,000 objects offline.',413);
        return compact('count','summary','objects') + RecoveryMetadata::capture($pdo,$driver,$schema);
    }

    private static function inspect(array $profile): array
    {
        return DatabaseConnections::browse($profile,'exportData',['format'=>'jsonl','manifest'=>true]);
    }

    public static function prepare(#[\SensitiveParameter] array $profile,$stream,array $input,string $scope): array
    {
        if (!self::available($profile)) throw new RuntimeException('Configure a trusted source and an isolated recovery server first.',403);
        $plan = $sql = null;
        if (isset($input['task'])) {
            if (!in_array($input['task'],['debug','rename','column','dropTrigger','dropProcedure','dropView','partition','publication','routine'],true)) {
                throw new RuntimeException('Unsupported rehearsal.',400);
            }
            $plan = array_intersect_key($input,array_flip(['task','table','target','type','nullable','defaultMode','defaultValue','parts','partitionMode','bounds','field']));
            if ($plan['task']==='debug') {
                if (($profile['driver'] ?? '')!=='pgsql' || ($profile['recovery']['debug'] ?? false)!==true) throw new RuntimeException('Procedure checks require an isolated PostgreSQL debug profile.',403);
                $routine = DatabaseConnections::browse($profile,'objectDetail',['kind'=>'procedure','name'=>$plan['target'] ?? '']);
                if ($routine['params'] || $routine['security_type']!=='INVOKER') throw new RuntimeException('Choose a no-argument invoker procedure.',400);
                $plan['definition'] = hash('sha256',$routine['definition']);
                $sql = 'BEGIN READ ONLY; CALL '.TableData::identifier($profile['namespace']).'.'.TableData::identifier($plan['target']).'(); ROLLBACK;';
            } else $sql = DatabaseConnections::browse($profile,'planObject',['scope'=>$scope]+$plan)['sql'];
        }
        return self::review($profile,self::capture($profile,$stream),$plan,$sql);
    }

    public static function capture(#[\SensitiveParameter] array $profile,$stream): array
    {
        $manifest = self::inspect($profile);
        if (in_array(true,array_column($manifest['summary'],'history'),true) &&
            (empty($profile['dumpHistory']) || NativeBackup::availability($profile)!=='mariadb-dump')) {
            throw new RuntimeException('Enable dumpHistory with a compatible mariadb-dump to retain system-versioned rows.',409);
        }
        $backup = NativeBackup::prepare($profile,$stream);
        if ($manifest!==self::inspect($profile)) throw new RuntimeException('Source changed during backup. Pause writes and retry.',409);
        return $manifest + $backup + ['trusted'=>($profile['recovery']['trustedSource'] ?? false)===true,
            'tool'=>NativeBackup::availability($profile)];
    }

    public static function review(#[\SensitiveParameter] array $profile,array $manifest,?array $plan = null,?string $sql = null): array
    {
        if (!self::available($profile)) throw new RuntimeException('Configure a trusted source and isolated server first.',403);
        if (empty($manifest['registered']) && (empty($manifest['trusted']) || $manifest['tool']!==NativeBackup::availability($profile))) {
            throw new RuntimeException('Download only. This archive was not captured from a trusted source with the matching native tool.',403);
        }
        $destination = 'fmrecover'.bin2hex(random_bytes(10));
        $review = bin2hex(random_bytes(24));
        $owner = $profile['recovery']['user'];
        $port = $profile['recovery']['port'];
        $ownerMap = $profile['recovery']['ownerMap'] ?? [];
        if (!is_array($ownerMap) || count($ownerMap)>128) throw new RuntimeException('Check the recovery owner map.',503);
        $accessPlan = RecoveryMetadata::accessPlan($manifest['access'],$destination,($profile['driver'] ?? '')==='pgsql',$ownerMap);
        return compact('plan','sql','destination','review','owner','port','accessPlan') + $manifest;
    }

    private static function audit(string $scope,array $meta,string $status): void
    {
        $path = State::directory().'/database-recovery.jsonl';
        $actor = loginCredentials()['email'] ?? 'operator';
        $line = json_encode([gmdate('c'),$actor,$scope,$meta['destination'],$meta['sha256'],$meta['plan']['task'] ?? 'restore',$status],JSON_THROW_ON_ERROR)."\n";
        if (is_link($path) || @file_put_contents($path,$line,FILE_APPEND|LOCK_EX)!==strlen($line)) {
            throw new RuntimeException('Recovery audit unavailable. Check private storage and the isolated destination.',507);
        }
    }

    private static function install(#[\SensitiveParameter] array $copy,string $client,$stream): void
    {
        $db = $copy['schema'];
        $host = $copy['host'];
        $port = $copy['port'];
        $user = $copy['user'];
        $password = $copy['password'];
        $args = [$client];
        if (($copy['driver'] ?? '')==='pgsql') {
            $admin = new PDO("pgsql:host=$host;port=$port;dbname=postgres;connect_timeout=5",$user,$password);
            if (!$admin->query("SELECT 1 FROM pg_roles WHERE rolname=current_user AND rolcreatedb AND NOT
                (rolsuper OR rolcreaterole OR rolreplication OR rolbypassrls) AND NOT EXISTS
                (SELECT 1 FROM pg_auth_members WHERE member=pg_roles.oid)")->fetchColumn()) {
                throw new RuntimeException('Use a dedicated unprivileged recovery login with CREATEDB only.',403);
            }
            $admin->exec("CREATE DATABASE $db TEMPLATE template0");
            $admin->exec("REVOKE ALL ON DATABASE $db FROM PUBLIC");
            if ($copy['namespace']==='public') {
                // A schema-scoped pg_dump creates public. Keep the template schema under a private, unused name.
                $fresh = new PDO("pgsql:host=$host;port=$port;dbname=$db;connect_timeout=5",$user,$password);
                $fresh->exec("SET lock_timeout='5s'; REVOKE ALL ON SCHEMA public FROM PUBLIC;
                    ALTER SCHEMA public RENAME TO fm_template_".bin2hex(random_bytes(8)));
            }
            array_push($args,"--host=$host","--port=$port","--username=$user","--dbname=$db",'--no-owner','--no-acl',
                '--single-transaction','--exit-on-error','--no-tablespaces','--no-publications','--no-subscriptions','--no-password');
            $env = ['PGPASSWORD'=>$password,'PGCONNECT_TIMEOUT'=>'5'];
        } else {
            $admin = new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$password,[PDO::ATTR_TIMEOUT=>5]);
            if (!in_array($admin->query('SELECT @@global.event_scheduler')->fetchColumn(),['OFF','DISABLED'],true)) {
                throw new RuntimeException('Disable events on the isolated recovery server.',403);
            }
            foreach ($admin->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
                if (!preg_match('/^GRANT USAGE ON \*\.\* TO |^GRANT [A-Z_, ]+ ON \x60fmrecover%\x60\.\* TO /i',$grant)
                    || stripos($grant,'WITH GRANT OPTION')!==false) {
                    throw new RuntimeException('Restrict the recovery user to the fmrecover% database prefix.',403);
                }
            }
            $admin->exec("CREATE DATABASE $db");
            array_push($args,'--no-defaults',"--host=$host","--port=$port","--user=$user",'--binary-mode','--local-infile=0',"--database=$db");
            $env = ['MYSQL_PWD'=>$password];
        }
        rewind($stream);
        NativeBackup::execute($args,$env,null,$stream);
    }

    /** Only a restored invoker procedure can be evaluated. Discard values, messages and all transaction changes. */
    private static function diagnose(#[\SensitiveParameter] array $copy,array $plan): array
    {
        $name = $plan['target'];
        $db = new PDO("pgsql:host=127.0.0.1;port={$copy['port']};dbname={$copy['schema']};connect_timeout=5",$copy['user'],$copy['password']);
        $db->beginTransaction();
        try {
            $db->exec("SET TRANSACTION READ ONLY; SET LOCAL statement_timeout=3000; SET LOCAL lock_timeout=1000; SET LOCAL search_path=pg_catalog");
            $check = $db->prepare("SELECT pg_get_functiondef(p.oid) FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
                JOIN pg_language l ON l.oid=p.prolang WHERE n.nspname=? AND p.proname=? AND p.prokind='p'
                AND p.pronargs=0 AND p.proallargtypes IS NULL AND NOT p.prosecdef AND l.lanname='plpgsql'
                AND pg_get_userbyid(p.proowner)=current_user");
            $check->execute([$copy['namespace'],$name]);
            $body = $check->fetchColumn();
            if (!$body || hash('sha256',$body)!==$plan['definition']) throw new RuntimeException('Check the exact PL/pgSQL routine and its signature.',409);
            $schema = TableData::identifier($copy['namespace']);
            $db->exec("SET LOCAL search_path=pg_catalog,$schema");
            $start = hrtime(true);
            try {
                $db->exec("CALL $schema.".TableData::identifier($name).'()');
                $trace = ['ok'=>true,'state'=>'00000','frames'=>[]];
            } catch (PDOException $error) {
                preg_match_all('/PL\/pgSQL (?:function|procedure) [^\n]*? line ([0-9]+) at ([A-Z ]+)/i',$error->errorInfo[2] ?? '',$matches,PREG_SET_ORDER);
                $frames = [];
                foreach (array_slice($matches,0,24) as $line) $frames[] = ['line'=>(int)$line[1],'operation'=>substr($line[2],0,40)];
                $trace = ['ok'=>false,'state'=>$error->errorInfo[0] ?? 'unknown','frames'=>$frames];
            }
            return $trace+['ms'=>round((hrtime(true)-$start)/1e6,2)];
        } finally { $db->rollBack(); }
    }

    public static function restore(#[\SensitiveParameter] array $profile,$stream,array $meta,string $scope): array
    {
        $db = $meta['destination'];
        if (!self::available($profile) || !preg_match('/^fmrecover[a-f0-9]{20}$/D',$db)) throw new RuntimeException('Invalid recovery configuration.',403);
        if (!isset($meta['sequences'],$meta['dependencies'])) throw new RuntimeException('Prepare a new review with the current verification checks.',409);
        $config = $profile['recovery'];
        $copy = ['host'=>'127.0.0.1','name'=>'Recovery','schema'=>$db,'ca'=>null,'verifiedCopy'=>true]
            + array_intersect_key($config,array_flip(['port','user','password'])) + array_intersect_key($profile,array_flip(['driver','namespace']));
        self::audit($scope,$meta,'started');
        $status = 'incomplete';
        try {
            self::install($copy,$config['restorePath'],$stream);
            $result = self::inspect($copy);
            if (!empty($meta['registered'])) {
                // A pinned file identifies the bytes but supplies no original row or object manifest.
                $status = 'restored · source comparison unavailable';
                return ['destination'=>$db,'status'=>$status,'count'=>$result['count'],'verified'=>false];
            }
            $expected = $meta['objects'];
            if (($profile['driver'] ?? '')==='pgsql') foreach ($expected as $i=>$object) $expected[$i]['owner'] = $copy['user'];
            if ($result['sequences']!==$meta['sequences'] || $result['dependencies']!==$meta['dependencies']) {
                throw new RuntimeException('Sequence state or dependency verification failed. Keep this copy isolated.',409);
            }
            if ($result['summary']!==$meta['summary'] || $result['objects']!==$expected) {
                throw new RuntimeException('Row, column, object or ownership verification failed. Keep this copy isolated.',409);
            }
            $status = 'verified';
            if (($meta['plan']['task'] ?? '')==='debug') {
                $status = 'diagnostic incomplete';
                $trace = self::diagnose($copy,$meta['plan']);
                $status = $trace['ok']?'procedure checked':'procedure error';
                return ['destination'=>$db,'status'=>$status,'count'=>$result['count'],'trace'=>$trace];
            }
            if ($meta['plan']) {
                $status = 'rehearsal incomplete';
                $input = ['scope'=>$scope]+$meta['plan'];
                $preview = DatabaseConnections::browse($copy,'planObject',$input);
                DatabaseConnections::browse($copy,'createObject',['preview'=>$preview['token']]+$input);
                $after = self::inspect($copy);
                $before = array_column($result['summary'],'digest','table');
                if ($input['task']==='rename') {
                    $before[$input['target']] = $before[$input['table']];
                    unset($before[$input['table']]);
                }
                $digests = array_column($after['summary'],'digest','table');
                ksort($before);
                ksort($digests);
                if ($before!==$digests) throw new RuntimeException('Data changed in rehearsal. Reject this change and keep the copy isolated.',409);
                $status = 'rehearsed';
            }
            return ['destination'=>$db,'status'=>$status,'count'=>$result['count']];
        } catch (PDOException) {
            throw new RuntimeException('Check isolated server permissions, availability and capacity. Existing databases are never replaced.',409);
        } finally {
            self::audit($scope,$meta,$status);
        }
    }
}
