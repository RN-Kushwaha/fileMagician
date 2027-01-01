<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Plans contain catalog identifiers and fixed grammar only. Only new objects can be applied here. */
final class ObjectPlan
{
    public static function dispatch(PDO $pdo,string $driver,string $schema,array $input,callable $lookup,bool $apply,array $profile=[]): array
    {
        $mysql = $driver==='mysql';
        $pg = $driver==='pgsql';
        $quote = $mysql ? MySqlBrowser::quote(...) : TableData::identifier(...);
        $table = $input['table'] ?? '';
        $task = $input['task'] ?? '';
        $target = $input['target'] ?? '';
        if (!DatabaseConnections::validIdentifier($table) || !is_string($task)
            || !DatabaseConnections::validIdentifier($target) || strlen($target)>($pg?63:64)
            || preg_match('/^sqlite_/i',$target)) throw new RuntimeException('Select a table and enter a valid object name.',400);
        $structure = $lookup($table);
        $prefix = $quote($schema).'.';
        $source = $prefix.$quote($table);
        $dest = $prefix.$quote($target);
        $fields = array_column($structure['columns'],null,'name');
        $notes = [];
        $dependencies = [];
        if ($task==='constraint' && $driver==='sqlite') {
            return SqliteRebuild::plan($pdo,$profile,$input,$structure,'',$apply);
        }
        if (in_array($task,['column','rename'],true)) {
            $dependencies = MigrationReview::steps($pdo,$driver,$structure,$task==='column'?$target:null);
            $notes[] = 'Review visible same-schema dependencies. View matches on SQLite and MySQL are text-based. Check external references and routines separately.';
        }
        $allowed = false;
        if (in_array($task,['copy','view'],true)) {
            $selection = $input['selection'] ?? '';
            $columns = is_string($selection) && strlen($selection)<=32768 ? json_decode($selection,true,3) : null;
            if (!is_array($columns) || !array_is_list($columns) || !$columns || count($columns)>128
                || count(array_filter($columns,'is_string'))!==count($columns) || count(array_unique($columns))!==count($columns)
                || array_diff($columns,array_keys($fields))) throw new RuntimeException('Select distinct source columns.',400);
            $read = 'SELECT '.implode(', ',array_map($quote,$columns))." FROM $source";
            if ($task==='copy') {
                $sql = "CREATE TABLE $dest".($mysql?' ENGINE=InnoDB':'')." AS $read";
                $notes[] = 'Data copy only. Keys, indexes, grants, generated expressions and triggers are excluded. Allow space for the full result.';
            } else {
                $sql = $mysql ? "CREATE SQL SECURITY INVOKER VIEW $dest AS $read" : "CREATE VIEW $dest".
                    ($pg?' WITH (security_invoker=true)':'')." AS $read";
                if ($pg && (int)$pdo->query('SHOW server_version_num')->fetchColumn()<150000) throw new RuntimeException('Invoker views require PostgreSQL 15 or newer.',400);
                $notes[] = 'The view follows changes to these source columns. Review its permissions after creation.';
            }
            $allowed = true;
        } elseif ($task==='routine' && ($pg || $mysql)) {
            $sql = $pg ? "CREATE PROCEDURE $dest(OUT total bigint) LANGUAGE SQL SECURITY INVOKER AS ".$pdo->quote("SELECT COUNT(*) FROM $source")
                : "CREATE PROCEDURE $dest() SQL SECURITY INVOKER SELECT COUNT(*) AS total FROM $source";
            $notes[] = 'Row count procedure. The caller must have read access to the source table.';
        } elseif ($task==='publication' && $pg) {
            $sql = 'CREATE PUBLICATION '.$quote($target)." FOR TABLE $source";
            $notes[] = 'Publishes changes to one table. Review replica identity and WAL settings. No subscription is created.';
        } elseif ($task==='partition' && $mysql) {
            if ($target!==$table) throw new RuntimeException('Review the chosen table.',400);
            $sql = "ALTER TABLE $source ".EnginePlans::partition($pdo,$schema,$table,$fields,$input);
            $notes[] = 'Allow space for a full rebuild. Check foreign keys and include partition columns in every unique key.';
        } elseif ($task==='temporal' && $mysql && stripos($pdo->getAttribute(PDO::ATTR_SERVER_VERSION),'MariaDB')!==false) {
            $end = $input['end'] ?? '';
            $type = match ($input['periodType'] ?? '') {
                'timestamp'=>'TIMESTAMP(6)',
                'transaction'=>'BIGINT UNSIGNED',
                default=>throw new RuntimeException('Select the system-time period type.',400),
            };
            if (!DatabaseConnections::validIdentifier($end) || strlen($end)>64 || strcasecmp($target,$end)===0
                || isset($fields[$target]) || isset($fields[$end])) throw new RuntimeException('Choose two new, distinct period columns.',400);
            $start = $quote($target);
            $finish = $quote($end);
            $sql = "ALTER TABLE $source ADD COLUMN $start $type GENERATED ALWAYS AS ROW START, ".
                "ADD COLUMN $finish $type GENERATED ALWAYS AS ROW END, ADD PERIOD FOR SYSTEM_TIME ($start,$finish), ADD SYSTEM VERSIONING";
            $notes[] = 'Administrator review only. Transaction-based versioning requires InnoDB and a separate backup of the transaction registry.';
            if ($apply) throw new RuntimeException('Apply history changes with native tools.',403);
            return ['sql'=>$sql.';','notes'=>$notes,'scriptOnly'=>true,'canApply'=>false];
        } elseif ($task==='rename') {
            $sql = "ALTER TABLE $source RENAME TO ".($mysql?$dest:$quote($target));
            $notes[] = 'Review application queries, dependent views, grants, routines and references before renaming.';
        } elseif ($task==='column') {
            $field = $fields[$target] ?? throw new RuntimeException('Select a column.',400);
            if ($field['extra'] || $field['key']==='PRI') throw new RuntimeException('Handle generated, automatic and primary fields with native tools.',400);
            $type = $input['type'] ?? '';
            if (!is_string($type)) throw new RuntimeException('Choose a type.',400);
            $type = RecoveryPlan::type($type);
            $nullable = ($input['nullable'] ?? '')==='1';
            $null = $nullable?'NULL':'NOT NULL';
            $default = $input['defaultValue'] ?? '';
            if (!is_string($default) || strlen($default)>512 || str_contains($default,"\0")) throw new RuntimeException('Invalid literal default.',400);
            $literal = match ($input['defaultMode'] ?? '') {
                'literal'=>$pdo->quote($default),
                'now'=>'CURRENT_TIMESTAMP',
                'none'=>null,
                default=>throw new RuntimeException('Choose a default mode.',400),
            };
            $col = $quote($target);
            $notes[] = MigrationReview::conversion($pdo,$driver,$source,$col,$type,$nullable);
            $definition = "$col $type $null".($literal===null?'':" DEFAULT $literal");
            if ($mysql) $sql = "ALTER TABLE $source MODIFY COLUMN $definition";
            elseif ($pg) {
                $alter = "ALTER COLUMN $col";
                $sql = "ALTER TABLE $source\n  $alter DROP DEFAULT,\n  $alter TYPE $type USING CAST($col AS $type),\n  $alter ".($nullable?'DROP':'SET').' NOT NULL'
                    .($literal===null?'':",\n  $alter SET DEFAULT $literal");
            } else {
                $plan = SqliteRebuild::plan($pdo,$profile,$input,$structure,$definition,$apply);
                if (!$apply) {
                    $plan['dependencies'] = $dependencies;
                    $plan['notes'] = [...$notes,...$plan['notes']];
                }
                return $plan;
            }
            $notes[] = 'Verify existing values fit the new type and length. Check NULLs, rounding, collation, comments, default changes and dependent keys. Conversion can lose data.';
        } elseif (in_array($task,['dropView','dropTrigger','dropProcedure'],true)) {
            $sql = match ($task) {
                'dropView'=>"DROP VIEW $dest",
                'dropTrigger'=>'DROP TRIGGER '.($pg?$quote($target)." ON $source":$dest),
                'dropProcedure'=>!$mysql && !$pg ? throw new RuntimeException('No procedures for SQLite.',400) : "DROP PROCEDURE $dest".($pg?'()':''),
            };
            $notes[] = 'Removal is permanent. Verify the exact object, signature and dependents in a restored copy first.';
        } else throw new RuntimeException('Unsupported object plan.',400);
        $token = hash('sha256',serialize([$input['scope'],$structure['revision'],$sql,$dependencies]));
        if (!$apply) return ['sql'=>$sql.';','token'=>$token,'notes'=>$notes,'dependencies'=>$dependencies,'canApply'=>$allowed];
        if (!$allowed && empty($profile['verifiedCopy'])) throw new RuntimeException('This operation is available for offline review only.',403);
        if (($input['preview'] ?? '')!==$token) throw new RuntimeException('Review the current plan first.',409);
        $pdo->exec($sql);
        return ['applied'=>true];
    }
}
