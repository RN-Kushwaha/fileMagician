<?php
declare(strict_types=1);

namespace FileMagician\Modules\Database\Services;

use PDO;
use RuntimeException;

/** Build reviewed DDL from typed fields. Neither action accepts SQL text. */
final class TableDesigner
{
    public const COMMON = ['INT','BIGINT','VARCHAR(255)','TEXT','DECIMAL(10,2)','BOOLEAN','DATE','TIMESTAMP','JSON'];
    public const EXTRA = [
        'mysql'=>['SMALLINT','DOUBLE','DATETIME','BLOB','LONGTEXT'],
        'pgsql'=>['SMALLINT','DOUBLE PRECISION','TIMESTAMPTZ','JSONB','UUID','BYTEA'],
        'sqlite'=>['INTEGER','REAL','BLOB','NUMERIC'],
    ];

    public static function options(string $driver): array
    {
        return ['types'=>[...self::COMMON,...self::EXTRA[$driver]]];
    }

    private static function columnType(string $driver, array $field): string
    {
        $type = $field['type'] ?? null;
        if (!in_array($type,self::options($driver)['types'],true)) {
            throw new RuntimeException('Choose a supported column type.',400);
        }
        if ($type==='VARCHAR(255)') {
            $length = $field['length'] ?? 255;
            if (!is_int($length) || $length<1 || $length>16383) throw new RuntimeException('Use a VARCHAR length from 1 to 16383.',400);
            return "VARCHAR($length)";
        }
        if ($type==='DECIMAL(10,2)') {
            $precision = $field['precision'] ?? 10;
            $scale = $field['scale'] ?? 2;
            if (!is_int($precision) || $precision<1 || $precision>65 || !is_int($scale) || $scale<0 || $scale>min(30,$precision)) {
                throw new RuntimeException('Choose 1–65 total digits and up to 30 decimal places within that precision.',400);
            }
            return "DECIMAL($precision,$scale)";
        }
        return $type;
    }

    private static function name(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[\pL_][\pL\pN_ ]*$/uD',$value) || strlen($value)>63 || trim($value)!==$value) {
            throw new RuntimeException('Use names up to 63 bytes starting with a letter or underscore.',400);
        }
        return $value;
    }

    private static function list(mixed $items, int $max): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items)>$max) throw new RuntimeException('Invalid table definition.',400);
        return $items;
    }

    private static function columns(mixed $items, array $fields): array
    {
        $names = self::list($items,16);
        if (!$names) throw new RuntimeException('Select at least one constraint column.',400);
        $seen = [];
        foreach ($names as $name) {
            if (!is_string($name) || !isset($fields[$name]) || isset($seen[$name])) {
                throw new RuntimeException('Choose distinct, existing columns for each key.',400);
            }
            $seen[$name] = true;
        }
        return $names;
    }

    private static function literal(PDO $pdo, mixed $value): string
    {
        if (!is_string($value) || strlen($value)>1024 || str_contains($value,"\0") || !preg_match('//u',$value)) {
            throw new RuntimeException('Enter a valid literal of up to 1024 bytes.',400);
        }
        $sql = $pdo->quote($value);
        if ($sql === false) throw new RuntimeException('Cannot quote this value.',400);
        return $sql;
    }

    private static function catalog(PDO $pdo, string $driver, array $existing): array
    {
        if ($driver==='sqlite' || !$existing['revision']) return [];
        $sql = $driver==='mysql'
            ? "SELECT CONSTRAINT_NAME AS name, CONSTRAINT_TYPE AS kind FROM information_schema.TABLE_CONSTRAINTS
                WHERE BINARY TABLE_SCHEMA=BINARY ? AND BINARY TABLE_NAME=BINARY ? AND CONSTRAINT_TYPE IN ('FOREIGN KEY','CHECK','UNIQUE')"
            : "SELECT c.conname AS name, CASE c.contype WHEN 'f' THEN 'FOREIGN KEY' WHEN 'c' THEN 'CHECK' ELSE 'UNIQUE' END AS kind
                FROM pg_constraint c JOIN pg_class t ON t.oid=c.conrelid JOIN pg_namespace n ON n.oid=t.relnamespace
                WHERE n.nspname=? AND t.relname=? AND c.contype IN ('u','f','c') AND c.conislocal AND c.coninhcount=0";
        $query = $pdo->prepare($sql . ' ORDER BY name LIMIT 1024');
        $query->execute([$existing['schema'],$existing['table']]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function design(PDO $pdo, string $driver, string $schema, callable $lookup,
        array $input, string $operation, string $scope): array
    {
        if ($operation==='designOptions') {
            $table = $input['table'];
            if (!DatabaseConnections::validIdentifier($table)) throw new RuntimeException('Choose an existing table.',400);
            $existing = $lookup($table);
            return ['columns'=>array_column($existing['columns'],'name'),'constraints'=>self::catalog($pdo,$driver,$existing)];
        }
        $apply = $operation==='designApply';
        $raw = $input['definition'] ?? null;
        $model = is_string($raw) && strlen($raw)<=65536 ? json_decode($raw,true,10) : null;
        if (!is_array($model) || !is_bool($model['create'] ?? null)) throw new RuntimeException('Enter a table definition.',400);
        $create = $model['create'];
        $table = $create ? self::name($model['table'] ?? null) : ($model['table'] ?? null);
        if (!DatabaseConnections::validIdentifier($table) || preg_match('/^sqlite_/i',$table)) throw new RuntimeException('Invalid table name.',400);
        $mysql = $driver==='mysql';
        $sqlite = $driver==='sqlite';
        $quote = $mysql ? MySqlBrowser::quote(...) : TableData::identifier(...);
        $names = static fn($items) => '(' . implode(', ',array_map($quote,$items)) . ')';
        $qualified = $quote($schema) . '.' . $quote($table);
        $parts = $fields = $primary = $taken = $revisions = [];
        $auto = null;
        $columns = self::list($model['columns'] ?? [],128);
        $rules = self::list($model['constraints'] ?? [],32);
        $removals = self::list($model['remove'] ?? [],32);
        if ($removals && ($create || $sqlite)) throw new RuntimeException('Cannot drop constraints in this mode.',400);
        if (!$create) {
            if ($apply && $driver==='pgsql') $pdo->exec("LOCK TABLE $qualified IN ACCESS EXCLUSIVE MODE");
            $existing = $lookup($table);
            if (!$existing['revision']) throw new RuntimeException('This table cannot be changed here.',400);
            $revisions[] = $existing['revision'];
            if ($removals) {
                $catalog = self::catalog($pdo,$driver,$existing);
                $maria = $mysql && stripos((string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION),'MariaDB')!==false;
                foreach ($removals as $item) {
                    if (!in_array($item,$catalog,true)) throw new RuntimeException('Constraint changed. Reopen the designer.',409);
                    $kind = $mysql ? match ($item['kind']) {
                        'CHECK'=>$maria ? 'CONSTRAINT' : 'CHECK', 'UNIQUE'=>'INDEX', 'FOREIGN KEY'=>'FOREIGN KEY',
                    } : 'CONSTRAINT';
                    $parts[] = 'DROP ' . $kind . ' ' . $quote($item['name']);
                }
            }
            $fields = array_column($existing['columns'],null,'name');
            foreach ($fields as $field) $taken[strtolower($field['name'])] = true;
        }
        foreach ($columns as $field) {
            $name = self::name($field['name'] ?? null);
            $type = self::columnType($driver,$field);
            if (isset($taken[strtolower($name)])) throw new RuntimeException('Use a distinct name for every column.',400);
            $taken[strtolower($name)] = true;
            $id = $quote($name);
            $key = ($field['primary'] ?? false) === true;
            $identity = ($field['auto'] ?? false) === true;
            $nullable = !$key && ($field['nullable'] ?? false) === true;
            $default = $field['default'] ?? 'none';
            if (!$create && ($key || $identity || !$nullable || !$sqlite)) throw new RuntimeException('Use Structure to change these columns.',400);
            if ($key) $primary[] = $name;
            if ($identity) {
                if (!$key || $auto || $default!=='none' || !in_array($type,['INT','INTEGER','BIGINT'],true)) {
                    throw new RuntimeException('Use one integer primary key without a default for automatic IDs.',400);
                }
                $auto = $name;
                if ($sqlite) $type = 'INTEGER';
            }
            $suffix = $identity ? match ($driver) {
                'pgsql'=>' GENERATED BY DEFAULT AS IDENTITY', 'mysql'=>' AUTO_INCREMENT', 'sqlite'=>' PRIMARY KEY AUTOINCREMENT',
            } : '';
            $suffix .= $nullable ? ' NULL' : ' NOT NULL';
            $suffix .= match ($default) {
                'none'=>'', 'literal'=>' DEFAULT ' . self::literal($pdo,$field['value'] ?? null),
                'now'=>' DEFAULT CURRENT_TIMESTAMP',
                default=>throw new RuntimeException('Choose a supported default.',400),
            };
            $fields[$name] = compact('name','nullable','type');
            $parts[] = "$id $type$suffix";
        }
        if (!$fields || ($auto && count($primary)!==1)) throw new RuntimeException('Add columns and use a single key for automatic IDs.',400);
        if ($primary && !($sqlite && $auto)) $parts[] = 'PRIMARY KEY ' . $names($primary);
        $constraints = [];
        foreach ($rules as $rule) {
            $name = self::name($rule['name'] ?? null);
            if (isset($constraints[strtolower($name)])) throw new RuntimeException('Use distinct constraint names.',400);
            $constraints[strtolower($name)] = true;
            $local = self::columns($rule['columns'] ?? null,$fields);
            $inline = !$create && $sqlite;
            if ($inline && (count($columns)!==1 || $local!==[$columns[0]['name']])) {
                throw new RuntimeException('SQLite can add constraints on one new nullable column at a time.',400);
            }
            $clause = 'CONSTRAINT ' . $quote($name) . ' ';
            switch ($rule['kind'] ?? '') {
                case 'unique':
                    if ($inline) throw new RuntimeException('Add a unique index in Structure.',400);
                    $clause .= 'UNIQUE ' . $names($local);
                    break;
                case 'check':
                    $op = $rule['operator'] ?? '';
                    if (count($local)!==1 || !in_array($op,['=','<>','>','<','>=','<=','BETWEEN','NOT BETWEEN'],true)) throw new RuntimeException('Choose one column and comparison for CHECK.',400);
                    if ($mysql) {
                        $version = (string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
                        $maria = stripos($version,'MariaDB')!==false;
                        if (version_compare(preg_replace('/^5\.5\.5-/','',$version),$maria?'10.2.1':'8.0.16','<')) {
                            throw new RuntimeException('This server cannot enforce CHECK constraints.',400);
                        }
                    }
                    $operand = $rule['operand'] ?? 'literal';
                    if ($operand==='column') {
                        $right = $rule['other'] ?? null;
                        if ($inline || !is_string($right) || !isset($fields[$right]) || $right===$local[0] || str_ends_with($op,'BETWEEN')) {
                            throw new RuntimeException('Compare two different columns on the same table.',400);
                        }
                        $value = $quote($right);
                    } elseif ($operand==='literal') {
                        $value = self::literal($pdo,$rule['value'] ?? null);
                        if (str_ends_with($op,'BETWEEN')) $value .= ' AND '.self::literal($pdo,$rule['upper'] ?? null);
                    } else throw new RuntimeException('Choose a comparison value or column.',400);
                    $clause .= 'CHECK (' . $quote($local[0]) . " $op $value)";
                    break;
                case 'foreign':
                    $target = $rule['table'] ?? null;
                    if (!DatabaseConnections::validIdentifier($target)) throw new RuntimeException('Choose a referenced table.',400);
                    $parent = $lookup($target);
                    if ($mysql && (!TableRows::supportsBatch($parent['engine']) || (!$create && !TableRows::supportsBatch($existing['engine'])))) {
                        throw new RuntimeException('Foreign keys require InnoDB tables.',400);
                    }
                    $revisions[$target] = $parent['revision'] ?? hash('sha256',serialize($parent['indexes']));
                    $remote = self::columns($rule['references'] ?? null,array_column($parent['columns'],null,'name'));
                    if (count($local)!==count($remote)) throw new RuntimeException('Match every foreign key column.',400);
                    $unique = false;
                    foreach ($parent['indexes'] as $index) {
                        if ($index['unique'] && ($index['simple'] ?? true) && array_column($index['columns'],'name')===$remote) $unique = true;
                    }
                    if (!$unique) throw new RuntimeException('Reference a primary or unique key in its original order.',400);
                    if (!$inline) $clause .= 'FOREIGN KEY ' . $names($local) . ' ';
                    $clause .= 'REFERENCES ' . ($sqlite ? '' : $quote($schema) . '.') . $quote($target) . ' ' . $names($remote);
                    foreach (['delete'=>'DELETE','update'=>'UPDATE'] as $key=>$action) {
                        $behavior = $rule[$key] ?? 'RESTRICT';
                        if (!in_array($behavior,['RESTRICT','CASCADE','SET NULL','NO ACTION'],true)) throw new RuntimeException('Invalid foreign key action.',400);
                        foreach ($local as $column) {
                            if ($behavior==='SET NULL' && !$fields[$column]['nullable']) throw new RuntimeException('SET NULL requires nullable source columns.',400);
                        }
                        $clause .= " ON $action $behavior";
                    }
                    break;
                default: throw new RuntimeException('Choose a supported constraint.',400);
            }
            $timing = $rule['timing'] ?? '';
            if ($timing!=='') {
                if ($mysql || ($rule['kind']!=='foreign' && !($driver==='pgsql' && $rule['kind']==='unique'))
                    || !in_array($timing,['IMMEDIATE','DEFERRED'],true)) {
                    throw new RuntimeException('Invalid constraint timing for this engine.',400);
                }
                $clause .= " DEFERRABLE INITIALLY $timing";
            }
            if ($inline) $parts[0] .= ' ' . $clause;
            else $parts[] = ($create ? '' : 'ADD ') . $clause;
        }
        if (!$parts || (!$create && !$rules && !$removals) || (!$create && $sqlite && count($columns)!==1)) throw new RuntimeException('Complete the columns and constraints before review.',400);
        $sql = $create ? "CREATE TABLE $qualified (\n  " . implode(",\n  ",$parts) . "\n)" . ($mysql ? ' ENGINE=InnoDB' : '')
            : "ALTER TABLE $qualified\n  " . ($sqlite ? 'ADD COLUMN ' : '') . implode(",\n  ",$parts);
        $token = hash('sha256',serialize([$scope,$sql,$revisions]));
        if (!$apply) return ['sql'=>$sql . ';','token'=>$token];
        if (($input['preview'] ?? '')!==$token) throw new RuntimeException('Review the current table and constraints before applying.',409);
        $pdo->exec($sql);
        return ['table'=>$table,'created'=>$create];
    }
}
