<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Rebuild only portable objects. Uploaded DDL and expressions are never executed. */
final class RecoveryPlan
{
    public static function describe(PDO $pdo, TableData $data, array $structure): array
    {
        $ddl = $structure['ddl'] ?? '';
        $issues = [];
        if (!$ddl || preg_match('/\b(CHECK|PARTITION|GENERATED ALWAYS AS \(|DEFERRABLE|ON UPDATE|ON DELETE|WITHOUT ROWID|STRICT|SYSTEM VERSIONING|ON CONFLICT|EXCLUDE)\b/i',$ddl)) {
            $issues[] = 'special constraints or table options';
        }
        $columns = [];
        $next = 1;
        foreach ($structure['columns'] as $column) {
            $name = $column['name'];
            $field = $data->columns[$name];
            if ($field['generated']) $issues[] = 'generated columns';
            $default = $column['default'];
            if ($field['auto']) {
                $default = null;
                if ($data->driver==='mysql' && preg_match('/\bAUTO_INCREMENT=([0-9]+)/i',$ddl,$m)) $next = (int)$m[1];
                if ($data->driver==='sqlite' && stripos($ddl,'AUTOINCREMENT')!==false) {
                    $stmt = $pdo->prepare('SELECT seq FROM sqlite_sequence WHERE name=?');
                    $stmt->execute([$structure['table']]);
                    $next = 1+(int)$stmt->fetchColumn();
                }
                if ($data->driver==='pgsql') {
                    $stmt = $pdo->prepare("SELECT n.nspname,c.relname,s.seqincrement,
                        CASE WHEN c.relkind='S' THEN has_sequence_privilege(c.oid,'SELECT')::int ELSE 0 END FROM pg_sequence s JOIN pg_class c ON c.oid=s.seqrelid
                        JOIN pg_namespace n ON n.oid=c.relnamespace WHERE c.oid=pg_get_serial_sequence(?,?)::regclass");
                    $stmt->execute([$data->qualified,$name]);
                    $seq = $stmt->fetch(PDO::FETCH_NUM);
                    if (!$seq || (int)$seq[2]!==1) $issues[] = 'custom sequence';
                    elseif (!(int)$seq[3]) $issues[] = 'sequence state unavailable';
                    else {
                        try {
                            $next = (int)$pdo->query('SELECT last_value + is_called::int FROM ' . $data->quote($seq[0]) . '.' . $data->quote($seq[1]))->fetchColumn();
                        } catch (\PDOException) { throw new RuntimeException('Sequence read permission is required to back up this table.',403); }
                    }
                }
            }
            $columns[] = [$name,$field['label'],$field['nullable'],$field['auto'],$default];
        }
        $indexes = $uniqueConstraints = [];
        foreach ($structure['indexes'] as $index) {
            if (($index['primary'] ?? false) || ($data->driver==='mysql' && $index['name']==='PRIMARY')) continue;
            if (!($index['simple'] ?? true) || strtoupper($index['type'])!=='BTREE') $issues[] = 'specialized index';
            foreach ($index['columns'] as $col) {
                if (!empty($col['prefix']) || !empty($col['descending']) || !isset($data->columns[$col['name']])) $issues[] = 'special index order or expression';
            }
            if ($data->driver==='pgsql' && $index['unique'] && !empty($index['constraint'])) $uniqueConstraints[] = $index['name'];
            $indexes[] = [$index['name'],$index['unique'],array_column($index['columns'],'name')];
        }
        $keys = [];
        foreach ($structure['foreignKeys'] as $fk) {
            if ($fk['schema']!==$structure['schema']) $issues[] = 'external reference';
            $keys[] = [$fk['table'],$fk['columns']];
        }
        $primary = $data->primary;
        $serial = $data->driver==='sqlite' && stripos($ddl,'AUTOINCREMENT')!==false;
        return compact('columns','primary','indexes','uniqueConstraints','keys','issues','next','serial');
    }

    private static function check(bool $valid): void
    {
        if (!$valid) throw new RuntimeException('This archive needs native recovery. Check types, defaults, keys and dependencies.',400);
    }

    public static function type(string $label): string
    {
        self::check((bool)preg_match('/^(?:tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|real|float|double(?: precision)?|boolean|bool|char|character(?: varying)?|varchar|text|longtext|mediumtext|tinytext|jsonb?|uuid|date|time|datetime|timestamp|bytea|blob|longblob|mediumblob|varbinary|binary)(?:\(\d{1,5}(?:,\s?\d{1,2})?\))?(?: unsigned| with time zone| without time zone)?$/iD',$label));
        return $label;
    }

    private static function create(PDO $pdo,string $driver,string $schema,string $table,array $model,array $prior,array $collations): array
    {
        $q = static function ($name) use ($driver) {
            self::check(DatabaseConnections::validIdentifier($name) && strlen($name)<=($driver==='pgsql'?63:64));
            return $driver==='mysql' ? MySqlBrowser::quote($name) : TableData::identifier($name);
        };
        $list = static fn($names)=>implode(', ',array_map($q,$names));
        $qualified = $q($schema).'.'.$q($table);
        $parts = $columns = $after = [];
        $primary = $model['primary'] ?? null;
        $next = $model['next'] ?? 1;
        self::check(empty($model['issues']) && is_int($next) && $next>=1 && is_array($primary)
            && is_array($model['columns'] ?? null) && array_is_list($model['columns']) && $model['columns'] && count($model['columns'])<=128
            && is_array($model['indexes'] ?? null) && count($model['indexes'])<=128 && is_array($model['keys'] ?? null) && count($model['keys'])<=128);
        foreach ($primary as $key) self::check(is_string($key));
        $auto = false;
        foreach ($model['columns'] as $record) {
            self::check(is_array($record) && array_is_list($record) && count($record)===5);
            [$name,$type,$nullable,$generated,$default] = $record;
            $id = $q($name);
            self::check(!isset($columns[$name]) && is_bool($nullable) && is_bool($generated) && is_string($type));
            $columns[$name] = true;
            $def = "$id " . self::type($type).$collations[$name];
            if ($generated) {
                self::check(!$auto);
                $auto = true;
                $def .= match ($driver) {
                    'mysql'=>' AUTO_INCREMENT',
                    'pgsql'=>" GENERATED BY DEFAULT AS IDENTITY (START WITH $next)",
                    'sqlite'=>' PRIMARY KEY' . (!empty($model['serial'])?' AUTOINCREMENT':''),
                };
            }
            if (!$nullable) $def .= ' NOT NULL';
            if ($default!==null) {
                self::check(is_string($default) && strlen($default)<=4096);
                if ($driver==='mysql' && !preg_match('/^current_timestamp(?:\(\))?$/iD',$default)) $def .= ' DEFAULT '.$pdo->quote($default);
                elseif (preg_match("/^'((?:[^']|'')*)'(?:::(?:text|character varying))?$/D",$default,$m)) $def .= ' DEFAULT '.$pdo->quote(str_replace("''","'",$m[1]));
                else {
                    self::check((bool)preg_match('/^(?:null|true|false|[-+]?[0-9]+(?:\.[0-9]+)?|current_(?:date|time|timestamp)(?:\(\))?)$/iD',$default));
                    $def .= " DEFAULT $default";
                }
            }
            $parts[] = $def;
        }
        self::check(!array_diff($primary,array_keys($columns)));
        if ($primary && !($driver==='sqlite' && $auto)) $parts[] = 'PRIMARY KEY ('.$list($primary).')';
        $constraints = $model['uniqueConstraints'] ?? [];
        self::check(is_array($constraints) && array_is_list($constraints) && count($constraints)<=128);
        foreach ($model['indexes'] as $index) {
            self::check(is_array($index) && array_is_list($index) && count($index)===3);
            [$name,$unique,$cols] = $index;
            self::check(is_bool($unique) && is_array($cols) && count($cols)===count(array_filter($cols,'is_string')) && $cols && !array_diff($cols,array_keys($columns)));
            $uniqueSql = $unique ? 'UNIQUE ' : '';
            if ($driver==='mysql') $parts[] = $uniqueSql.'INDEX '.$q($name).' ('.$list($cols).')';
            elseif ($driver==='pgsql' && $unique && (!isset($model['uniqueConstraints']) || in_array($name,$constraints,true))) {
                $parts[] = 'CONSTRAINT '.$q($name).' UNIQUE ('.$list($cols).')';
            } elseif ($driver==='sqlite' && $unique && is_string($name) && str_starts_with($name,'sqlite_autoindex_')) {
                $parts[] = 'UNIQUE ('.$list($cols).')';
            } else {
                // SQLite qualifies the index name rather than the table in CREATE INDEX.
                $index = $driver==='sqlite' ? $q($schema).'.'.$q($name) : $q($name);
                $on = $driver==='sqlite' ? $q($table) : $qualified;
                $after[] = 'CREATE '.$uniqueSql.'INDEX '.$index.' ON '.$on.' ('.$list($cols).')';
            }
        }
        foreach ($model['keys'] as $key) {
            self::check(is_array($key) && array_is_list($key) && count($key)===2);
            [$parent,$pairs] = $key;
            self::check(is_string($parent) && isset($prior[$parent]) && is_array($pairs) && $pairs && count($pairs)<=32);
            foreach ($pairs as $pair) self::check(is_array($pair) && array_is_list($pair) && count($pair)===2 && is_string($pair[0]) && is_string($pair[1]));
            $parts[] = 'FOREIGN KEY ('.$list(array_column($pairs,0)).') REFERENCES ' .
                ($driver==='sqlite'?'':$q($schema).'.').$q($parent).' ('.$list(array_column($pairs,1)).')';
        }
        $suffix = $driver==='mysql'?' ENGINE=InnoDB'.($auto?" AUTO_INCREMENT=$next":''):'';
        return ["CREATE TABLE $qualified (\n  ".implode(",\n  ",$parts)."\n)$suffix",...$after];
    }

    public static function restore(PDO $pdo,string $driver,string $schema,callable $lookup,array $input,bool $apply): array
    {
        $occupied = match ($driver) {
            'mysql'=>'SELECT 1 FROM information_schema.tables WHERE table_schema=?
                UNION ALL SELECT 1 FROM information_schema.routines WHERE routine_schema=?
                UNION ALL SELECT 1 FROM information_schema.events WHERE event_schema=? LIMIT 1',
            'pgsql'=>'SELECT 1 FROM pg_namespace n WHERE n.nspname=? AND (
                EXISTS (SELECT 1 FROM pg_class c WHERE c.relnamespace=n.oid)
                OR EXISTS (SELECT 1 FROM pg_proc p WHERE p.pronamespace=n.oid)
                OR EXISTS (SELECT 1 FROM pg_type t WHERE t.typnamespace=n.oid)) LIMIT 1',
            'sqlite'=>"SELECT 1 FROM main.sqlite_schema WHERE name NOT GLOB 'sqlite_*' LIMIT 1",
        };
        $test = $pdo->prepare($occupied);
        $test->execute($driver==='sqlite'?[]:array_fill(0,$driver==='mysql'?3:1,$schema));
        if ($test->fetchColumn()!==false) throw new RuntimeException('Choose a fresh, empty destination. No existing objects can be replaced.',409);
        $file = $input['stream'];
        $digest = hash_init('sha256');
        $collations = new PortableCollations($pdo,$driver);
        $summary = $tables = $commands = $checks = $sequences = [];
        $count = $bytes = 0;
        $end = false;
        $header = true;
        while (($line=fgets($file,DataTransfer::RECORD+1))!==false) {
            self::check(!$end && str_ends_with($line,"\n"));
            $item = DataTransfer::decodeRecord($line, true);
            self::check(is_array($item));
            if ($header) {
                self::check(($item['format'] ?? '')===DataTransfer::FORMAT && ($item['driver'] ?? '')===$driver);
                $header = false;
            } elseif (isset($item['sha256'])) {
                self::check($item['sha256']===hash_final($digest) && ($item['count'] ?? null)===$count);
                $end = true;
                continue;
            } elseif (isset($item['table'])) {
                $table = $item['table'];
                $bytes += strlen($line);
                self::check($bytes<=2097152 && count($tables)<128 && DatabaseConnections::validIdentifier($table)
                    && !isset($tables[$table]) && is_array($item['model'] ?? null));
                $model = $item['model'];
                self::check(is_array($model['columns'] ?? null) && array_is_list($model['columns']) && count($model['columns'])<=128 && is_array($model['collations'] ?? []));
                foreach ($model['columns'] as $column) {
                    self::check(is_array($column) && DatabaseConnections::validIdentifier($column[0] ?? null) && is_string($column[1] ?? null));
                }
                $comparison = $collations->resolve($table,$model,$item['ddl'] ?? null);
                $commands = [...$commands,...self::create($pdo,$driver,$schema,$table,$model,$tables,$comparison)];
                if ($driver==='sqlite' && !empty($item['model']['serial'])) $sequences[$table] = $item['model']['next']-1;
                $tables[$table] = $comparison;
                $checks[$table] = hash_init('sha256');
                $summary[] = ['table'=>$table,'rows'=>0,'columns'=>array_column($item['model']['columns'],0)];
            } else {
                self::check($summary && array_is_list($item) && ++$count<=DataTransfer::ROWS);
                ++$summary[array_key_last($summary)]['rows'];
                hash_update($checks[$table],$line);
            }
            hash_update($digest,$line);
        }
        self::check($end && $tables && feof($file));
        $sql = implode(";\n",$commands).';';
        $revisions = [hash('sha256',$sql)];
        if (!$apply) return compact('summary','sql','count','revisions');
        if ($input['expected']!==$revisions) throw new RuntimeException('Plan changed. Review again.',409);
        try {
            foreach ($commands as $command) $pdo->exec($command);
            if ($driver==='mysql') $pdo->exec('START TRANSACTION');
            return self::verifyCopy($pdo,$driver,$lookup,$input,$summary,$tables,$collations,$checks,$sequences);
        } catch (\Throwable $error) {
            if ($driver!=='mysql') throw $error;
            // DDL commits independently on MySQL and MariaDB. Never drop an object on a failed restore.
            throw new RuntimeException('Restore incomplete. Schema objects may remain. Inspect the isolated copy and review a new empty destination before retrying.',409,$error);
        }
    }

    private static function verifyCopy(PDO $pdo,string $driver,callable $lookup,array $input,array $summary,
        array $tables,PortableCollations $collations,array $checks,array $sequences): array
    {
        $file = $input['stream'];
        foreach ($summary as $entry) {
            $table = $entry['table'];
            [$data,$structure] = $lookup($table);
            $actual = ['columns'=>array_map(static fn($c)=>[$c['name'],$c['label']],$structure['columns']),
                'collations'=>$collations->capture($structure)];
            if ($collations->resolve($table,$actual,$structure['ddl'])!==$tables[$table]) {
                throw new RuntimeException("Restored column collations differ in $table. Inspect the isolated destination.",409);
            }
            $input['expected'][$table] = $data->revision;
        }
        rewind($file);
        $result = TransferReader::read($pdo,$driver,$lookup,$input,true);
        foreach ($summary as $entry) {
            $name = $entry['table'];
            [$data] = $lookup($name);
            $seen = 0;
            $actual = hash_init('sha256');
            foreach (DataTransfer::rows($pdo,$data,$entry['columns']) as $row) {
                hash_update($actual,json_encode($row,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION)."\n");
                ++$seen;
            }
            if ($seen!==$entry['rows'] || !hash_equals(hash_final($checks[$name]),hash_final($actual))) {
                throw new RuntimeException('Restored data did not match the archive. Row writes rolled back.',409);
            }
        }
        foreach ($sequences as $name=>$highest) {
            $write = $pdo->prepare('UPDATE sqlite_sequence SET seq=max(seq,CAST(? AS INTEGER)) WHERE name=?');
            $write->execute([$highest,$name]);
            if (!$write->rowCount()) $pdo->prepare('INSERT INTO sqlite_sequence(name,seq) VALUES(?,CAST(? AS INTEGER))')->execute([$name,$highest]);
        }
        if ($driver==='sqlite' && ($pdo->query('PRAGMA integrity_check(1)')->fetchColumn()!=='ok' || $pdo->query('PRAGMA foreign_key_check')->fetch())) {
            throw new RuntimeException('SQLite validation failed. Restore rolled back.',409);
        }
        return $result + ['verified'=>true,'verification'=>'rows and column collations'];
    }
}
